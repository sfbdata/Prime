<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\RetratoDoMed;
use App\MasterMed\Enum\SecaoDaConferencia;
use App\MasterMed\Exception\ConferenciaInterrompida;
use App\MasterMed\Exception\FatoRecusado;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Lê o retrato inteiro do Med para a conferência diária (spec master-med 7.2(a) e 7.3), seção por seção, na ordem de
 * {@see SecaoDaConferencia}, página por página: `GET /api/bluejus/v1/retrato?secao=<s>[&depois=<cursor>]&limite=500`,
 * assinado como na seção 7.0 com o par `MED_ORDENS_*` (método GET, corpo vazio, caminho com a consulta exatamente como
 * enviado). Só lê e confere: nada toca o espelho aqui.
 *
 * Cada resposta 200 tem de ser EXATAMENTE `{"versao":1,"secao","itens","proximo"}`, cada item EXATAMENTE
 * `{"tipo","dados"}`, com o tipo da seção e `dados` na lista fechada do tipo ({@see ListaFechadaDosFatos}). Qualquer
 * desvio, cursor repetido, item repetido ou teto estourado abandona a conferência inteira; status diferente de 200 ou
 * falha de transporte a faz falhar ({@see ConferenciaInterrompida}). Nada do corpo, da assinatura ou do segredo sai.
 */
final class LeitorDoRetratoDoMed
{
    public const CAMINHO = '/api/bluejus/v1/retrato';

    public const LIMITE_POR_PAGINA = 500;

    /** Os limites de cada chamada (valem mesmo fora do `scope` do `med.client`): sem redirecionamento. */
    public const OPCOES_DA_CHAMADA = ['timeout' => 30, 'max_duration' => 60, 'max_redirects' => 0];

    /** Uma página acima disso abandona a conferência (500 itens cabem com folga). */
    public const TETO_DA_RESPOSTA = 4 * 1024 * 1024;

    public const TETO_DE_PAGINAS_POR_SECAO = 400;

    /** O retrato inteiro fica em memória antes de aplicar: o worker do agendador roda com 256M (e --memory-limit 192M). */
    public const TETO_DE_ITENS = 20_000;

    /**
     * Quanto a memória do processo pode crescer durante a leitura antes de abandonar (`retrato_grande_demais`), antes
     * de o worker cair. Conta a partir do início da leitura: o processo do worker já começa com a sua própria memória.
     */
    public const TETO_DE_MEMORIA = 96 * 1024 * 1024;

    /** A memória nunca passa desta fração do `memory_limit` do PHP, qualquer que seja a do início (o worker usa 256M). */
    public const FRACAO_DO_LIMITE_DO_PHP = 0.75;

    /** Quanto a leitura do retrato inteiro pode durar, em segundos: o worker do agendador é um só e as outras tarefas esperam. */
    public const PRAZO_DA_LEITURA = 600;

    /** O cursor opaco do Med: inteiro não negativo ou texto que vai na URL sem codificar (assinado como enviado). */
    private const PADRAO_DO_CURSOR = '/^[A-Za-z0-9._~-]{1,200}$/D';

    /** O tipo dos itens de cada seção; `inscricoes` ainda sem chaves fechadas (só `itens: []`). */
    private const TIPO_DA_SECAO = [
        'contas' => 'conta.atualizada',
        'usuarios' => 'usuario.atualizado',
        'inscricoes' => null,
        'consumo' => 'consumo.do_mes',
        'chamados' => 'chamado.atualizado',
        'artigos' => 'artigo.atualizado',
        'indicacoes' => 'indicacao.atualizada',
    ];

    public function __construct(
        #[Target('med.client')]
        private readonly HttpClientInterface $http,
        private readonly ConexaoComOMed $conexao,
        private readonly AssinaturaDoMed $assinatura,
        private readonly ListaFechadaDosFatos $listaFechada,
        private readonly ClockInterface $relogio,
        private readonly int $tetoDeItens = self::TETO_DE_ITENS,
        private readonly int $tetoDePaginasPorSecao = self::TETO_DE_PAGINAS_POR_SECAO,
        private readonly int $tetoDeMemoria = self::TETO_DE_MEMORIA,
        private readonly int $prazoDaLeitura = self::PRAZO_DA_LEITURA,
    ) {
    }

    /** O retrato inteiro, já conferido; lança {@see ConferenciaInterrompida} no primeiro desvio. */
    public function ler(): RetratoDoMed
    {
        $itens = [];
        $inicios = [];
        $total = 0;
        $memoriaMaxima = $this->memoriaMaxima();
        $prazo = $this->relogio->now()->getTimestamp() + $this->prazoDaLeitura;
        foreach (SecaoDaConferencia::cases() as $secao) {
            [$itens[$secao->value], $inicios[$secao->value]] = $this->lerSecao($secao, $total, $memoriaMaxima, $prazo);
        }

        return new RetratoDoMed($itens, $inicios, $total);
    }

    /**
     * @return array{0: list<FatoDoMed>, 1: \DateTimeImmutable} os itens da seção e o instante da primeira página
     */
    private function lerSecao(SecaoDaConferencia $secao, int &$total, int $memoriaMaxima, int $prazo): array
    {
        [$itens, $chaves, $cursoresVistos, $cursor, $inicio] = [[], [], [], null, null];
        for ($pagina = 1; ; ++$pagina) {
            $instante = $this->relogio->now()->setTimezone(new \DateTimeZone('UTC'));
            if ($instante->getTimestamp() > $prazo) {
                throw ConferenciaInterrompida::prazoEsgotado();
            }
            $inicio ??= $instante;
            $envelope = $this->pagina($secao, $cursor, $instante);
            foreach ($this->itensDaPagina($secao, $envelope->itens, $instante) as $fato) {
                $this->exigirItemNovo($secao, $fato, $chaves);
                $itens[] = $fato;
            }
            $total += \count($envelope->itens);
            $cursor = $this->proximo($envelope->proximo);
            $this->exigirDentroDosTetos($cursor, $cursoresVistos, $pagina, $total, $memoriaMaxima);
            if ($cursor === null) {
                return [$itens, $inicio];
            }
            $cursoresVistos[$cursor] = true;
        }
    }

    /**
     * O mesmo `proximo` duas vezes na seção abandona (o Med andaria em círculo); 400 páginas numa seção, mais de
     * 20 000 itens no total ou a memória do processo crescendo mais de 96 MiB na leitura também.
     *
     * @param array<array-key, true> $cursoresVistos
     */
    private function exigirDentroDosTetos(?string $cursor, array $cursoresVistos, int $pagina, int $total, int $memoriaMaxima): void
    {
        if ($cursor !== null && isset($cursoresVistos[$cursor])) {
            throw ConferenciaInterrompida::abandonada(ConferenciaInterrompida::CURSOR_REPETIDO);
        }
        $paginasDemais = $cursor !== null && $pagina >= $this->tetoDePaginasPorSecao;
        if ($total > $this->tetoDeItens || $paginasDemais || memory_get_usage(true) > $memoriaMaxima) {
            throw ConferenciaInterrompida::abandonada(ConferenciaInterrompida::RETRATO_GRANDE_DEMAIS);
        }
    }

    /**
     * O crescimento permitido a partir do início da leitura, sem passar de 75% do `memory_limit` do PHP: um processo que
     * já começa pesado abandona antes de cair por falta de memória (o que deixaria a conferência `rodando`).
     */
    private function memoriaMaxima(): int
    {
        $maxima = memory_get_usage(true) + $this->tetoDeMemoria;
        $limiteDoPhp = self::emBytes((string) \ini_get('memory_limit'));

        return $limiteDoPhp > 0 ? min($maxima, (int) ($limiteDoPhp * self::FRACAO_DO_LIMITE_DO_PHP)) : $maxima;
    }

    /** `256M`, `1G`, `524288` em bytes; `-1` (sem limite) ou valor ilegível vira 0. */
    private static function emBytes(string $valor): int
    {
        if (preg_match('/^\s*(\d+)\s*([KMG]?)\s*$/iD', $valor, $partes) !== 1) {
            return 0;
        }

        return (int) $partes[1] * match (strtoupper($partes[2])) {
            'K' => 1024,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            default => 1,
        };
    }

    /** Uma página pedida, assinada e lida, com o envelope conferido. */
    private function pagina(SecaoDaConferencia $secao, ?string $cursor, \DateTimeImmutable $instante): \stdClass
    {
        $consulta = 'secao=' . $secao->value . ($cursor === null ? '' : '&depois=' . $cursor) . '&limite=' . self::LIMITE_POR_PAGINA;
        $envelope = $this->envelope($this->pedir(self::CAMINHO . '?' . $consulta, $instante));
        if ($envelope->secao !== $secao->value) {
            throw ConferenciaInterrompida::abandonada(ConferenciaInterrompida::SECAO_TROCADA);
        }

        return $envelope;
    }

    /** O corpo cru da resposta 200 (até o teto); o caminho com a consulta é o mesmo texto na URL e na assinatura. */
    private function pedir(string $caminhoComConsulta, \DateTimeImmutable $instante): string
    {
        $textoDoInstante = $instante->format(InstanteDoMed::FORMATO_DO_INSTANTE);
        $mensagem = self::uuid();
        try {
            $resposta = $this->http->request('GET', $this->conexao->url() . $caminhoComConsulta, self::OPCOES_DA_CHAMADA + [
                'headers' => [
                    'Accept' => 'application/json',
                    'X-Bluejus-Chave' => $this->conexao->idDaChave(),
                    'X-Bluejus-Instante' => $textoDoInstante,
                    'X-Bluejus-Mensagem' => $mensagem,
                    'X-Bluejus-Assinatura' => $this->assinatura->assinar($textoDoInstante, $mensagem, 'GET', $caminhoComConsulta, '', $this->conexao->segredo()),
                ],
            ]);
            $status = $resposta->getStatusCode();
            if ($status !== 200) {
                $resposta->cancel();

                throw ConferenciaInterrompida::status($status);
            }
            $corpo = LeituraLimitadaDaResposta::corpo($this->http, $resposta, $resposta->getHeaders(false), self::TETO_DA_RESPOSTA);
        } catch (ExceptionInterface) {
            throw ConferenciaInterrompida::semResposta();
        }

        return $corpo ?? throw ConferenciaInterrompida::abandonada(ConferenciaInterrompida::RESPOSTA_GRANDE_DEMAIS);
    }

    /** O envelope com EXATAMENTE `versao` (1), `secao`, `itens` (lista) e `proximo`. */
    private function envelope(string $corpo): \stdClass
    {
        try {
            $envelope = json_decode($corpo, false, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ConferenciaInterrompida::abandonada(ConferenciaInterrompida::FORMATO_INVALIDO);
        }
        if (!$envelope instanceof \stdClass || !self::temExatamente($envelope, ['itens', 'proximo', 'secao', 'versao'])
            || $envelope->versao !== 1 || !\is_array($envelope->itens) || !array_is_list($envelope->itens)) {
            throw ConferenciaInterrompida::abandonada(ConferenciaInterrompida::FORMATO_INVALIDO);
        }

        return $envelope;
    }

    /**
     * Os itens da página já conferidos, como fatos com o instante do pedido da página.
     *
     * @param list<mixed> $itens
     *
     * @return list<FatoDoMed>
     */
    private function itensDaPagina(SecaoDaConferencia $secao, array $itens, \DateTimeImmutable $instante): array
    {
        $tipo = self::TIPO_DA_SECAO[$secao->value];
        if ($tipo === null) {
            return $itens === [] ? [] : throw ConferenciaInterrompida::abandonada(ConferenciaInterrompida::INSCRICAO_COM_ITEM);
        }

        // O item do retrato não tem identificador próprio de mensagem: o campo fica vazio.
        return array_map(fn (mixed $item): FatoDoMed => new FatoDoMed('', 1, $tipo, $instante, $this->dadosDoItem($item, $tipo)), $itens);
    }

    /** @return array<string, mixed> os `dados` do item, na lista fechada do tipo */
    private function dadosDoItem(mixed $item, string $tipo): array
    {
        if (!$item instanceof \stdClass || !self::temExatamente($item, ['dados', 'tipo']) || !$item->dados instanceof \stdClass) {
            throw ConferenciaInterrompida::abandonada(ConferenciaInterrompida::FORMATO_INVALIDO);
        }
        if ($item->tipo !== $tipo) {
            throw ConferenciaInterrompida::abandonada(ConferenciaInterrompida::TIPO_INVALIDO);
        }
        try {
            return $this->listaFechada->validar($tipo, $item->dados);
        } catch (FatoRecusado $recusa) {
            throw ConferenciaInterrompida::abandonada($recusa->codigo . ':' . $recusa->campoSeguro());
        }
    }

    /**
     * O mesmo registro duas vezes na seção abandona: contas por `id`, usuários por (`conta`, `id`), consumo por
     * (`conta`, `mes`), os demais por `id`.
     *
     * @param array<array-key, true> $chaves
     */
    private function exigirItemNovo(SecaoDaConferencia $secao, FatoDoMed $fato, array &$chaves): void
    {
        $chave = match ($secao) {
            SecaoDaConferencia::Usuarios => $fato->inteiro('conta') . ':' . $fato->inteiro('id'),
            SecaoDaConferencia::Consumo => $fato->inteiro('conta') . ':' . $fato->texto('mes'),
            default => (string) $fato->inteiro('id'),
        };
        if (isset($chaves[$chave])) {
            throw ConferenciaInterrompida::abandonada(ConferenciaInterrompida::ITEM_REPETIDO);
        }
        $chaves[$chave] = true;
    }

    /** O `proximo` como texto da consulta; nulo na última página. Fora do formato abandona. */
    private function proximo(mixed $proximo): ?string
    {
        if ($proximo === null) {
            return null;
        }
        if (\is_int($proximo) && $proximo >= 0) {
            return (string) $proximo;
        }
        if (\is_string($proximo) && preg_match(self::PADRAO_DO_CURSOR, $proximo) === 1) {
            return $proximo;
        }

        throw ConferenciaInterrompida::abandonada(ConferenciaInterrompida::FORMATO_INVALIDO);
    }

    /** @param list<string> $chaves em ordem alfabética */
    private static function temExatamente(\stdClass $objeto, array $chaves): bool
    {
        $recebidas = array_map('strval', array_keys(get_object_vars($objeto)));
        sort($recebidas);

        return $recebidas === $chaves;
    }

    /** UUID v4 em minúsculas (o `X-Bluejus-Mensagem` de cada pedido). */
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
