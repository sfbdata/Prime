<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\RespostaDoMedAOrdem;
use App\MasterMed\Entity\MedIntegracao;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\SentidoDaIntegracao;
use App\MasterMed\Enum\ViaDoResultado;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Manda uma ordem do Master ao Med pela API 2 (spec master-med 7.0, 7.2(b) e 7.3): `POST /api/bluejus/v1/ordens`,
 * assinada com o par `MED_ORDENS_*` ({@see ConexaoComOMed}) e pelo cliente `med.client` (10 s, 15 s de teto, sem
 * redirecionamento). O corpo sai com os mesmos bytes em todo reenvio; só o instante e a assinatura mudam.
 *
 * Não envia: sem conexão configurada (nem conta tentativa), ordem já encerrada ou com o prazo vencido.
 *
 * As respostas:
 * - 200 `executada` ou `recusada` (com ou sem `"repetido":true`): confirmada ou recusada, via resposta;
 * - 200 em qualquer outro formato: entregue (o resultado vem pelo fato ou pela conferência), com registro de segurança;
 * - 422: recusada com o código do `erro` (ou `recusada_pelo_med`), sem reenvio;
 * - 401, 413, 429, 5xx, outro status, falha de transporte ou tempo esgotado: nova tentativa com espera crescente
 *   ({@see EsperaDoReenvioDaOrdem}); o 401 vai ao registro de segurança (chave ou relógio errado).
 * A resposta `executada` também muda o patrocínio ou a recompensa da ordem, pelo ponto único {@see ConfirmadorDaOrdemDoMed}.
 * A cada 200, a ligação desta chave no sentido das ordens fica ativa. Ordem que não dá para montar (dados que não
 * abrem, conta do pedido que sumiu do espelho, em qualquer tipo) expira na hora, com registro de segurança.
 *
 * Nada do corpo enviado ou recebido, da assinatura, do segredo ou dos dados da ordem vai para log.
 */
final class EnviadorDeOrdensAoMed
{
    public const CAMINHO = '/api/bluejus/v1/ordens';

    public const MOTIVO_ILEGIVEL = 'motivo_ilegivel';

    public const RECUSADA_PELO_MED = 'recusada_pelo_med';

    /**
     * Os limites da chamada, passados em todo `request()`: valem mesmo quando o endereço escapa do `scope` do
     * `med.client` (o padrão do Symfony seguiria 20 redirecionamentos levando os cabeçalhos X-Bluejus-* e o corpo).
     */
    public const OPCOES_DA_CHAMADA = ['timeout' => 10, 'max_duration' => 15, 'max_redirects' => 0];

    /** Corpo de resposta acima disso nem é lido como resultado (a resposta do Med cabe em poucas dezenas de bytes). */
    private const LIMITE_DA_RESPOSTA = 4096;

    public function __construct(
        #[Target('med.client')]
        private readonly HttpClientInterface $http,
        private readonly ConexaoComOMed $conexao,
        private readonly AssinaturaDoMed $assinatura,
        private readonly CofreDasOrdensDoMed $cofre,
        private readonly MedIntegracaoRepository $integracoes,
        private readonly RegistroDeSegurancaDoMed $registro,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $relogio,
        /** Muda o patrocínio e a recompensa quando a confirmação chega; nulo só onde nada disso importa (testes). */
        private readonly ?ConfirmadorDaOrdemDoMed $confirmador = null,
    ) {
    }

    /**
     * Manda a ordem e grava o que o Med respondeu. Devolve falso só quando a chamada saiu e ficou sem resposta (falha de
     * transporte ou tempo esgotado): a volta do reenvio para ali, sem gastar o prazo das outras com o Med fora do ar.
     *
     * Antes de aplicar a resposta, relê a ordem no banco: se outro caminho já a encerrou durante a chamada (o fato
     * `ordem.confirmada`, a conferência, a expiração), a resposta tardia não muda nada (nem tentativa, nem entregue).
     */
    public function enviar(MedOrdem $ordem): bool
    {
        $agora = InstanteDoMed::noFusoDoSistema($this->relogio->now());
        if (!$this->conexao->configurada() || !$ordem->estaAberta() || $ordem->getExpiraEm() <= $agora) {
            return true;
        }
        $corpo = $this->corpo($ordem);
        if ($corpo === null) {
            $this->gravar(fn () => $this->expirarOrdemQueNaoMonta($ordem));

            return true;
        }
        $resposta = $this->chamar($ordem, $corpo, $agora);
        if ($this->encerradaDuranteAChamada($ordem)) {
            return $resposta !== null;
        }
        $this->gravar(fn () => $this->aplicar($ordem, $resposta, $agora));

        return $resposta !== null;
    }

    private function encerradaDuranteAChamada(MedOrdem $ordem): bool
    {
        $this->em->refresh($ordem);

        return !$ordem->estaAberta();
    }

    /**
     * O corpo da ordem, com `dados` decifrado; nulo quando a ordem não dá para montar. A conta do corpo é a `contaNoMed`
     * do envelope cifrado, nunca a relação: se a conta saiu do espelho (SET NULL) ou a relação diverge do envelope, a
     * ordem não monta (sem isso, uma ordem para uma conta iria como "todas as contas").
     */
    private function corpo(MedOrdem $ordem): ?string
    {
        $envelope = $this->envelopeDecifrado($ordem);
        if ($envelope === null || !$this->contaConfere($ordem, $envelope[0])) {
            return null;
        }

        try {
            return json_encode([
                'versao' => 1,
                'id' => $ordem->getIdDaOrdem(),
                'tipo' => $ordem->getTipo(),
                'conta' => $envelope[0],
                'dados' => $envelope[1],
                'pedidaPor' => $ordem->getPedidaPorNome(),
                'pedidaEm' => $this->emUtc($ordem->getPedidaEm()),
            ], ListaFechadaDasOrdens::FLAGS_DO_JSON);
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * O envelope interno guardado em `dados` ({@see ListaFechadaDasOrdens::envelope()}): [contaNoMed, dados]. Nulo
     * quando não abre ou não tem exatamente as duas chaves no formato.
     *
     * @return array{0: ?int, 1: \stdClass}|null
     */
    private function envelopeDecifrado(MedOrdem $ordem): ?array
    {
        $cifrado = $ordem->getDados();
        $json = $cifrado === null ? null : $this->cofre->decifrar($cifrado);
        if ($json === null) {
            return null;
        }
        try {
            $envelope = json_decode($json, false, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!$envelope instanceof \stdClass || array_keys(get_object_vars($envelope)) !== ['contaNoMed', 'dados']) {
            return null;
        }
        $conta = $envelope->contaNoMed;

        return ($conta === null || \is_int($conta)) && $envelope->dados instanceof \stdClass ? [$conta, $envelope->dados] : null;
    }

    /** A relação com o espelho tem de bater com a conta do envelope; conta obrigatória no tipo não pode faltar. */
    private function contaConfere(MedOrdem $ordem, ?int $contaNoMed): bool
    {
        if ($contaNoMed === null) {
            return $ordem->getConta() === null && !$this->exigeConta($ordem->getTipo());
        }

        return $ordem->getConta()?->getIdNoMed() === $contaNoMed;
    }

    /** Conta obrigatória no tipo: sem ela (a conta saiu do espelho), a ordem iria como "todas as contas". */
    private function exigeConta(string $tipo): bool
    {
        return $tipo !== 'aviso.publicar' && !str_starts_with($tipo, 'patrocinio.');
    }

    private function chamar(MedOrdem $ordem, string $corpo, \DateTimeImmutable $agora): ?RespostaDoMedAOrdem
    {
        $instante = $this->emUtc($agora);
        $id = $ordem->getIdDaOrdem();
        try {
            $resposta = $this->http->request('POST', $this->conexao->url() . self::CAMINHO, self::OPCOES_DA_CHAMADA + [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-Bluejus-Chave' => $this->conexao->idDaChave(),
                    'X-Bluejus-Instante' => $instante,
                    'X-Bluejus-Mensagem' => $id,
                    'X-Bluejus-Assinatura' => $this->assinatura->assinar($instante, $id, 'POST', self::CAMINHO, $corpo, $this->conexao->segredo()),
                ],
                'body' => $corpo,
            ]);

            $status = $resposta->getStatusCode();
            $cabecalhos = $resposta->getHeaders(false);

            return new RespostaDoMedAOrdem($status, $this->corpoDentroDoLimite($resposta, $cabecalhos), $this->retryAfter($cabecalhos));
        } catch (ExceptionInterface) {
            return null;
        }
    }

    /**
     * O corpo da resposta, em qualquer status, só até o limite: `Content-Length` declarado acima dele nem é lido; sem o
     * cabeçalho (resposta em pedaços), lê pedaço a pedaço e cancela ao passar do limite. Nos dois casos o corpo fica
     * vazio, isto é, fora do formato.
     *
     * @param array<string, list<string>> $cabecalhos
     */
    private function corpoDentroDoLimite(ResponseInterface $resposta, array $cabecalhos): string
    {
        return LeituraLimitadaDaResposta::corpo($this->http, $resposta, $cabecalhos, self::LIMITE_DA_RESPOSTA) ?? '';
    }

    /**
     * Verdadeiro quando o `Content-Length` declarado passa do limite ou não é um número.
     *
     * @param array<string, list<string>> $cabecalhos
     */
    public static function declaradaGrande(array $cabecalhos): bool
    {
        return LeituraLimitadaDaResposta::declaradaGrande($cabecalhos, self::LIMITE_DA_RESPOSTA);
    }

    /** @param array<string, list<string>> $cabecalhos */
    private function retryAfter(array $cabecalhos): ?int
    {
        $valor = trim($cabecalhos['retry-after'][0] ?? '');

        return preg_match('/^\d{1,6}$/D', $valor) === 1 ? (int) $valor : null;
    }

    private function aplicar(MedOrdem $ordem, ?RespostaDoMedAOrdem $resposta, \DateTimeImmutable $agora): void
    {
        if ($resposta === null) {
            $this->agendarNovaTentativa($ordem, null, $agora);

            return;
        }
        match ($resposta->status) {
            200 => $this->aplicarAceite($ordem, $resposta->corpo, $agora),
            422 => $this->aplicarRecusaDoFormato($ordem, $resposta->corpo, $agora),
            default => $this->agendarNovaTentativa($ordem, $resposta, $agora),
        };
    }

    private function aplicarAceite(MedOrdem $ordem, string $corpo, \DateTimeImmutable $agora): void
    {
        $this->registrarNaIntegracao($agora);
        $ordem->marcarEntregue($agora);
        $resultado = $this->resultado($corpo);
        if ($resultado === null) {
            $this->registro->anomaliaNaOrdem(200, 'resposta_fora_do_formato', $ordem->getIdDaOrdem(), $ordem->getTipo());

            return;
        }
        if ($ordem->registrarResposta($resultado[0], $agora, $resultado[1], ViaDoResultado::Resposta) && $resultado[0]) {
            $this->confirmador?->confirmada($ordem, $agora);
        }
    }

    /**
     * O resultado do 200: [confirmada, motivo da recusa]. Nulo fora do formato fechado: chave a mais, resultado
     * desconhecido, `repetido` diferente de `true`, corpo grande ou que não é JSON.
     *
     * @return array{0: bool, 1: ?string}|null
     */
    private function resultado(string $corpo): ?array
    {
        $json = $this->jsonDaResposta($corpo);
        if ($json === null || (\array_key_exists('repetido', $json) && $json['repetido'] !== true)) {
            return null;
        }
        unset($json['repetido']);
        if ($json === ['resultado' => 'executada']) {
            return [true, null];
        }
        if (\count($json) === 2 && ($json['resultado'] ?? null) === 'recusada' && \array_key_exists('motivo', $json)) {
            return [false, $this->codigoLegivel($json['motivo'], self::MOTIVO_ILEGIVEL)];
        }

        return null;
    }

    /** @return array<string, mixed>|null o objeto JSON da resposta; nulo quando não é um objeto */
    private function jsonDaResposta(string $corpo): ?array
    {
        if (\strlen($corpo) > self::LIMITE_DA_RESPOSTA) {
            return null;
        }
        try {
            $json = json_decode($corpo, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($json) && $json !== [] && !array_is_list($json) ? $json : null;
    }

    private function aplicarRecusaDoFormato(MedOrdem $ordem, string $corpo, \DateTimeImmutable $agora): void
    {
        $motivo = $this->codigoLegivel($this->jsonDaResposta($corpo)['erro'] ?? null, self::RECUSADA_PELO_MED);
        $ordem->registrarResposta(false, $agora, $motivo, ViaDoResultado::Resposta);
        $this->registro->anomaliaNaOrdem(422, $motivo, $ordem->getIdDaOrdem(), $ordem->getTipo());
    }

    private function codigoLegivel(mixed $codigo, string $senao): string
    {
        return \is_string($codigo) && preg_match(ListaFechadaDasOrdens::PADRAO_DO_CODIGO, $codigo) === 1 ? $codigo : $senao;
    }

    private function agendarNovaTentativa(MedOrdem $ordem, ?RespostaDoMedAOrdem $resposta, \DateTimeImmutable $agora): void
    {
        $retryAfter = $resposta?->status === 429 ? $resposta->retryAfter : null;
        $espera = EsperaDoReenvioDaOrdem::segundos($ordem->getTentativas() + 1, $retryAfter);
        $ordem->agendarNovaTentativa($agora->modify(\sprintf('+%d seconds', $espera)));
        if ($resposta?->status === 401) {
            $this->registro->anomaliaNaOrdem(401, 'assinatura_recusada_pelo_med', $ordem->getIdDaOrdem(), $ordem->getTipo());
        }
    }

    private function expirarOrdemQueNaoMonta(MedOrdem $ordem): void
    {
        $ordem->expirar();
        $this->registro->anomaliaNaOrdem(null, 'ordem_nao_monta', $ordem->getIdDaOrdem(), $ordem->getTipo());
    }

    /** A ligação desta chave no sentido das ordens: criada no primeiro 200, ativa a cada um. */
    private function registrarNaIntegracao(\DateTimeImmutable $agora): void
    {
        $idDaChave = mb_substr($this->conexao->idDaChave(), 0, 40);
        $integracao = $this->integracoes->daChaveENoSentido($idDaChave, SentidoDaIntegracao::Ordens);
        if ($integracao === null) {
            $integracao = new MedIntegracao($idDaChave, SentidoDaIntegracao::Ordens, $agora, $agora);
            $this->em->persist($integracao);
        }
        $integracao->registrarOrdemEntregue($agora);
    }

    /** Grava a mudança da ordem no escopo de plataforma: a resposta vira um registro da auditoria, sem escritório. */
    private function gravar(callable $mudanca): void
    {
        $this->escopoDePlataforma->executar(function () use ($mudanca): void {
            $mudanca();
            $this->em->flush();
        });
    }

    private function emUtc(\DateTimeImmutable $instante): string
    {
        return $instante->setTimezone(new \DateTimeZone('UTC'))->format(InstanteDoMed::FORMATO_DO_INSTANTE);
    }
}
