<?php

declare(strict_types=1);

namespace App\Conector\Ferramenta;

use App\Conector\DTO\ChamadaDoConector;
use App\Conector\DTO\RespostaDaFerramenta;
use App\Conector\Exception\ErroDaFerramenta;
use App\Conector\Service\ConversasDoWhatsappNoConector;
use App\Conector\Service\SegredoNasListas;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use App\Whatsapp\UseCase\ListarConversasDaCentralUseCase;
use Doctrine\ORM\Tools\Pagination\Paginator;

/**
 * `buscar_mensagens` (`docs/specs/mcp-remoto-oauth.md`, 6.10; PR 2.8 da spec whatsapp-api-oficial-1812, B12). Só
 * leitura. Procura só nas conversas que a pessoa vê (B4, pela {@see VisibilidadeDasConversas}, como a lista da central),
 * em três grupos de até {@see POR_GRUPO} itens:
 *  - `conversas`, com `contato`: o nome do contato tem o termo (o telefone nunca é procurado nem devolvido);
 *  - `mensagens`, com `texto` ou período: o texto da mensagem (do cliente, nossa ou nota interna) tem o termo;
 *  - `arquivos`, com `arquivo`: o nome do arquivo tem o termo; saem só nome, tipo e tamanho.
 * O `contato` também restringe os outros dois grupos às conversas achadas; o período (`de`, `ate`) vale para mensagens e
 * arquivos. Conversa ligada a pasta em segredo de justiça sai da busca e só a contagem aparece (6.2, regra 3).
 *
 * A busca olha só as {@see ListarConversasDaCentralUseCase::LIMITE_DA_LISTA} conversas visíveis mais recentes, na ordem
 * da central, cortadas na consulta; quando há mais, a resposta diz `cortada` (auditoria de 18/12/2026, B11). O termo de
 * texto é procurado no texto cru, também com cara de CPF: a decisão e o porquê estão em
 * {@see MensagemDoWhatsappRepository::paraABuscaDoConector()} (B12).
 */
final class BuscarMensagensFerramenta implements FerramentaDoConector
{
    public const NOME = 'buscar_mensagens';

    public const POR_GRUPO = 30;
    public const TAMANHO_DO_TRECHO = 300;
    public const SEM_FILTRO = 'Diga o que procurar: texto, contato, arquivo ou período (de e ate).';

    private const CAMPOS = ['texto', 'contato', 'arquivo', 'de', 'ate'];

    public function __construct(
        private readonly ConversasDoWhatsappNoConector $whatsapp,
        private readonly ConversaDoWhatsappRepository $conversas,
        private readonly MensagemDoWhatsappRepository $mensagens,
        private readonly VisibilidadeDasConversas $visibilidade,
        private readonly SegredoNasListas $segredo,
    ) {
    }

    public function nome(): string
    {
        return self::NOME;
    }

    public function titulo(): string
    {
        return 'Buscar mensagens do WhatsApp';
    }

    public function descricao(): string
    {
        return 'Procura nas conversas do WhatsApp que a pessoa vê, por texto da mensagem (inclui as notas internas), nome do contato, nome do arquivo ou período '
            . '(de e ate em AAAA-MM-DD). Use ao menos um. Devolve até ' . self::POR_GRUPO . ' conversas, ' . self::POR_GRUPO . ' mensagens e ' . self::POR_GRUPO . ' arquivos, '
            . 'com o total de cada grupo. Do contato sai só o primeiro nome e o telefone nunca é procurado nem devolvido; do arquivo, só nome, tipo e tamanho. '
            . 'Conversa ligada a pasta em segredo de justiça não entra: só a contagem aparece. '
            . 'Procura só nas ' . ListarConversasDaCentralUseCase::LIMITE_DA_LISTA . ' conversas mais recentes que a pessoa vê; quando há mais, "cortada" vem verdadeiro e as mais antigas ficam de fora. '
            . 'O texto é procurado no original, sem a máscara: um CPF ou outro documento pode ser buscado, mas sai mascarado no trecho. '
            . 'Para ler a conversa inteira, use ler_conversa. ' . ConversasDoWhatsappNoConector::AVISO_DE_TERCEIRO;
    }

    public function esquemaDeEntrada(): array
    {
        $termo = static fn (string $descricao): array => ['type' => 'string', 'minLength' => 2, 'maxLength' => 100, 'description' => $descricao];

        return [
            'type' => 'object',
            'properties' => [
                'texto' => $termo('Um trecho do texto das mensagens.'),
                'contato' => $termo('Parte do nome do contato.'),
                'arquivo' => $termo('Parte do nome do arquivo enviado ou recebido.'),
                'de' => ['type' => 'string', 'format' => 'date', 'description' => 'Primeiro dia do período, AAAA-MM-DD.'],
                'ate' => ['type' => 'string', 'format' => 'date', 'description' => 'Último dia do período, AAAA-MM-DD.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function executar(array $argumentos, ChamadaDoConector $chamada): RespostaDaFerramenta
    {
        $pedido = self::pedido($argumentos);
        $this->whatsapp->exigirAlcance($chamada, self::NOME);
        $escritorio = $chamada->contexto->escritorio;
        [$visiveis, $cortada] = $this->visiveis($chamada);
        $semSegredo = $this->segredo->tirarDe($visiveis, static fn (ConversaDoWhatsapp $c): ?int => $c->getPasta()?->getId(), $escritorio);
        $alvo = $pedido['contato'] === null ? $semSegredo['itens'] : self::comONome($semSegredo['itens'], $pedido['contato']);
        $porId = [];
        foreach ($alvo as $conversa) {
            $porId[(int) $conversa->getId()] = $conversa;
        }

        $dados = ['conversas' => null, 'mensagens' => null, 'arquivos' => null];
        if ($pedido['contato'] !== null) {
            $dados['conversas'] = ['total' => \count($alvo), 'itens' => array_map(fn (ConversaDoWhatsapp $c): array => $this->conversa($c, $chamada), \array_slice($alvo, 0, self::POR_GRUPO))];
        }
        if ($pedido['texto'] !== null || $pedido['de'] !== null || $pedido['ate'] !== null) {
            $dados['mensagens'] = $this->mensagensDa($escritorio, $porId, $pedido);
        }
        if ($pedido['arquivo'] !== null) {
            $dados['arquivos'] = $this->arquivosDa($escritorio, $porId, $pedido);
        }
        $dados['omitidas_por_segredo_de_justica'] = $semSegredo['em_segredo'];
        $dados['cortada'] = $cortada;
        $dados['aviso'] = ConversasDoWhatsappNoConector::AVISO_DE_TERCEIRO;

        return new RespostaDaFerramenta($dados, contagens: [
            'conversas' => (int) ($dados['conversas']['total'] ?? 0),
            'mensagens' => (int) ($dados['mensagens']['total'] ?? 0),
            'arquivos' => (int) ($dados['arquivos']['total'] ?? 0),
            'em_segredo' => $semSegredo['em_segredo'],
        ]);
    }

    /**
     * Os filtros conferidos; ao menos um. O `ate` vira o começo do dia seguinte (o último dia entra inteiro).
     *
     * @param array<string, mixed> $argumentos
     *
     * @return array{texto: ?string, contato: ?string, arquivo: ?string, de: ?\DateTimeImmutable, ate: ?\DateTimeImmutable}
     *
     * @throws ErroDaFerramenta
     */
    private static function pedido(array $argumentos): array
    {
        ConversasDoWhatsappNoConector::exigirCampos($argumentos, self::CAMPOS);
        $pedido = ['texto' => self::termo($argumentos, 'texto'), 'contato' => self::termo($argumentos, 'contato'), 'arquivo' => self::termo($argumentos, 'arquivo'),
            'de' => self::dia($argumentos, 'de'), 'ate' => self::dia($argumentos, 'ate')?->modify('+1 day')];
        if ($pedido['de'] !== null && $pedido['ate'] !== null && $pedido['de'] >= $pedido['ate']) {
            throw ErroDaFerramenta::filtroInvalido('ate');
        }
        if (array_filter($pedido, static fn (mixed $valor): bool => $valor !== null) === []) {
            throw ErroDaFerramenta::recusada(self::SEM_FILTRO);
        }

        return $pedido;
    }

    /** @param array<string, mixed> $argumentos */
    private static function termo(array $argumentos, string $campo): ?string
    {
        if (!\array_key_exists($campo, $argumentos)) {
            return null;
        }
        $valor = $argumentos[$campo];
        $termo = \is_string($valor) ? trim($valor) : '';
        if (mb_strlen($termo) < 2 || mb_strlen($termo) > 100) {
            throw ErroDaFerramenta::filtroInvalido($campo);
        }

        return $termo;
    }

    /** @param array<string, mixed> $argumentos */
    private static function dia(array $argumentos, string $campo): ?\DateTimeImmutable
    {
        if (!\array_key_exists($campo, $argumentos)) {
            return null;
        }
        $valor = $argumentos[$campo];
        $dia = \is_string($valor) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $valor) : false;
        if ($dia === false || $dia->format('Y-m-d') !== $valor) {
            throw ErroDaFerramenta::filtroInvalido($campo);
        }

        return $dia;
    }

    /**
     * As conversas que a pessoa vê, como a lista da central: a consulta corta pela B4 e no limite da lista (uma a mais,
     * só para saber se cortou), e a que entrou pela pasta passa de novo pelo cadeado.
     *
     * @return array{0: list<ConversaDoWhatsapp>, 1: bool} as conversas e se a consulta cortou
     */
    private function visiveis(ChamadaDoConector $chamada): array
    {
        $pessoa = $chamada->contexto->pessoa;
        $escritorio = $chamada->contexto->escritorio;
        $qb = $this->conversas->consultaDaCentral($escritorio);
        $this->visibilidade->restringir($qb, 'c', $pessoa, $escritorio);
        /** @var list<ConversaDoWhatsapp> $conversas */
        // A consulta da central junta as etiquetas (uma linha por etiqueta): o Paginator corta por conversa, não por linha.
        $conversas = iterator_to_array(new Paginator($qb->setMaxResults(ListarConversasDaCentralUseCase::LIMITE_DA_LISTA + 1), fetchJoinCollection: true), false);
        $cortada = \count($conversas) > ListarConversasDaCentralUseCase::LIMITE_DA_LISTA;
        $conversas = \array_slice($conversas, 0, ListarConversasDaCentralUseCase::LIMITE_DA_LISTA);

        return [array_values(array_filter($conversas, fn (ConversaDoWhatsapp $c): bool => $this->visibilidade->podeVer($pessoa, $escritorio, $c))), $cortada];
    }

    /**
     * @param list<ConversaDoWhatsapp> $conversas
     *
     * @return list<ConversaDoWhatsapp>
     */
    private static function comONome(array $conversas, string $termo): array
    {
        $minusculo = mb_strtolower($termo);

        return array_values(array_filter($conversas, static function (ConversaDoWhatsapp $c) use ($minusculo): bool {
            $contato = $c->getContato();

            return str_contains(mb_strtolower(trim((string) ($contato->getNome() ?? $contato->getNomeNoWhatsapp()))), $minusculo);
        }));
    }

    /** @return array<string, mixed> */
    private function conversa(ConversaDoWhatsapp $conversa, ChamadaDoConector $chamada): array
    {
        return [
            'conversa_id' => (int) $conversa->getId(),
            'contato' => $this->whatsapp->contato($conversa, $chamada->contexto->escritorio),
            'pasta' => $this->whatsapp->pasta($chamada, $conversa),
            'ultima_mensagem_em' => ConversasDoWhatsappNoConector::data($conversa->getUltimaMensagemEm()),
        ];
    }

    /**
     * @param array<int, ConversaDoWhatsapp>                                                                                    $porId
     * @param array{texto: ?string, contato: ?string, arquivo: ?string, de: ?\DateTimeImmutable, ate: ?\DateTimeImmutable} $pedido
     *
     * @return array{total: int, itens: list<array<string, mixed>>}
     */
    private function mensagensDa(Tenant $escritorio, array $porId, array $pedido): array
    {
        $achadas = $this->mensagens->paraABuscaDoConector($escritorio, array_keys($porId), $pedido['texto'], $pedido['de'], $pedido['ate'], self::POR_GRUPO);

        return ['total' => $achadas['total'], 'itens' => array_map(fn (MensagemDoWhatsapp $m): array => [
            'conversa_id' => (int) $m->getConversa()->getId(),
            'contato' => $this->whatsapp->contato($m->getConversa(), $escritorio),
            'mensagem_id' => (int) $m->getId(),
            'de' => ConversasDoWhatsappNoConector::de($m->getDirecao()),
            'momento' => $m->getMomento()->format(\DateTimeInterface::ATOM),
            'trecho' => $this->trecho($escritorio, $m->getTexto(), $pedido['texto']),
        ], $achadas['itens'])];
    }

    /**
     * @param array<int, ConversaDoWhatsapp>                                                                                    $porId
     * @param array{texto: ?string, contato: ?string, arquivo: ?string, de: ?\DateTimeImmutable, ate: ?\DateTimeImmutable} $pedido
     *
     * @return array{total: int, itens: list<array<string, mixed>>}
     */
    private function arquivosDa(Tenant $escritorio, array $porId, array $pedido): array
    {
        $achados = $this->mensagens->anexosParaABuscaDoConector($escritorio, array_keys($porId), (string) $pedido['arquivo'], $pedido['de'], $pedido['ate'], self::POR_GRUPO);

        return ['total' => $achados['total'], 'itens' => array_map(fn (AnexoDoWhatsapp $a): array => [
            'conversa_id' => (int) $a->getMensagem()->getConversa()->getId(),
            'contato' => $this->whatsapp->contato($a->getMensagem()->getConversa(), $escritorio),
            'mensagem_id' => (int) $a->getMensagem()->getId(),
            'sentido' => $a->getMensagem()->getDirecao() === DirecaoDaMensagem::Entrada ? 'recebido' : 'enviado',
            'momento' => $a->getMensagem()->getMomento()->format(\DateTimeInterface::ATOM),
        ] + $this->whatsapp->anexo($escritorio, $a), $achados['itens'])];
    }

    /** O trecho em volta do achado, já protegido: mascara antes de cortar, e procura o termo no texto mascarado. */
    private function trecho(Tenant $escritorio, ?string $texto, ?string $termo): ?string
    {
        $protegido = $this->whatsapp->texto($escritorio, $texto);
        if ($protegido === null) {
            return null;
        }
        $protegido = (string) preg_replace('/\s+/u', ' ', $protegido);
        $posicao = $termo === null ? false : mb_stripos($protegido, $termo);
        $inicio = $posicao === false ? 0 : max(0, $posicao - 60);
        $trecho = mb_substr($protegido, $inicio, self::TAMANHO_DO_TRECHO);

        return ($inicio > 0 ? '…' : '') . $trecho . ($inicio + self::TAMANHO_DO_TRECHO < mb_strlen($protegido) ? '…' : '');
    }
}
