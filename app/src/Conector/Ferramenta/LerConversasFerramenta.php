<?php

declare(strict_types=1);

namespace App\Conector\Ferramenta;

use App\Conector\DTO\ChamadaDoConector;
use App\Conector\DTO\RespostaDaFerramenta;
use App\Conector\Exception\ErroDaFerramenta;
use App\Conector\Service\ConversasDoWhatsappNoConector;
use App\Conector\Service\SegredoNasListas;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\FiltrosDaCentral;
use App\Whatsapp\UseCase\ListarConversasDaCentralUseCase;

/**
 * `ler_conversas` (`docs/specs/mcp-remoto-oauth.md`, 6.10; PR 2.8 da spec whatsapp-api-oficial-1812, B12). Só leitura.
 * A lista da central de WhatsApp pelo {@see ListarConversasDaCentralUseCase}: só as conversas que a pessoa vê (B4), até
 * as {@see ListarConversasDaCentralUseCase::LIMITE_DA_LISTA} mais recentes, com o filtro dos chips da tela
 * ({@see FiltrosDaCentral}).
 *
 * De cada conversa: o primeiro nome do contato (nunca o telefone), a situação, o responsável, a pasta (só para quem a
 * vê) e as pendências (não lidas, não respondida, sem responsável). A conversa ligada a pasta em segredo de justiça sai
 * e só a contagem aparece ({@see SegredoNasListas}, 6.2, regra 3). A lista é paginada. Quando a pessoa vê mais conversas
 * do que o limite da lista, as mais antigas ficam de fora e a resposta diz isso em `cortada`.
 *
 * O resumo da última mensagem não sai quando ela foi apagada: a central grava o resumo com a mensagem e não o refaz
 * quando ela é apagada ({@see MensagemDoWhatsappRepository::conversasComAUltimaApagada()}; auditoria de 18/12/2026, B14).
 */
final class LerConversasFerramenta implements FerramentaDoConector
{
    public const NOME = 'ler_conversas';

    /** O filtro da ferramenta => o chip da central ({@see FiltrosDaCentral::CHIPS}). */
    public const FILTROS = [
        'todas' => 'todas',
        'nao_lidas' => 'nlidas',
        'minhas' => 'minhas',
        'sem_responsavel' => 'sem',
        'em_atendimento' => 'atend',
        'aguardando' => 'aguard',
        'finalizadas' => 'fim',
    ];

    public const ORCAMENTO_POR_PAGINA = 30_000;
    public const ITENS_POR_PAGINA = 50;

    public function __construct(
        private readonly ConversasDoWhatsappNoConector $whatsapp,
        private readonly ListarConversasDaCentralUseCase $listar,
        private readonly ConversaDoWhatsappRepository $conversas,
        private readonly SegredoNasListas $segredo,
        private readonly MensagemDoWhatsappRepository $mensagens,
    ) {
    }

    public function nome(): string
    {
        return self::NOME;
    }

    public function titulo(): string
    {
        return 'Ler as conversas do WhatsApp';
    }

    public function descricao(): string
    {
        return 'Lista as conversas do WhatsApp do escritório com situação, responsável, pasta e pendências (não lidas, não respondida, sem responsável). '
            . 'Só as conversas que a pessoa vê, até as ' . ListarConversasDaCentralUseCase::LIMITE_DA_LISTA . ' mais recentes; quando há mais, "cortada" vem verdadeiro e as mais antigas ficam de fora. '
            . 'O filtro é o mesmo dos botões da central: todas (padrão), nao_lidas, minhas, sem_responsavel, em_atendimento, aguardando ou finalizadas. '
            . 'Do contato sai só o primeiro nome, nunca o telefone. Conversa ligada a pasta em segredo de justiça não sai: só a contagem aparece. '
            . 'Para ler uma conversa, use ler_conversa com o conversa_id. Quando a lista for longa, peça a página seguinte em "pagina". '
            . ConversasDoWhatsappNoConector::AVISO_DE_TERCEIRO;
    }

    public function esquemaDeEntrada(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'filtro' => ['type' => 'string', 'enum' => array_keys(self::FILTROS), 'description' => 'Quais conversas. Padrão: todas.'],
                'pagina' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A página da lista; use o proxima_pagina da resposta anterior.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function executar(array $argumentos, ChamadaDoConector $chamada): RespostaDaFerramenta
    {
        ConversasDoWhatsappNoConector::exigirCampos($argumentos, ['filtro', 'pagina']);
        $filtro = $argumentos['filtro'] ?? 'todas';
        if (!\is_string($filtro) || !isset(self::FILTROS[$filtro])) {
            throw ErroDaFerramenta::filtroInvalido('filtro');
        }
        $pagina = ConversasDoWhatsappNoConector::paginaPedida($argumentos);
        $this->whatsapp->exigirAlcance($chamada, self::NOME);

        $escritorio = $chamada->contexto->escritorio;
        $lista = $this->listar->executar($chamada->contexto->pessoa, $escritorio, null);
        // O caso de uso corta a lista no limite; o contador `todas` conta antes do corte.
        $cortada = $lista['contadores']['todas'] > \count($lista['conversas']);
        $itens = array_values(array_filter($lista['conversas'], static fn (array $item): bool => FiltrosDaCentral::passa(self::FILTROS[$filtro], $item)));
        $porId = $this->entidades($chamada, $itens);
        $semSegredo = $this->segredo->tirarDe(
            array_values(array_filter($itens, static fn (array $item): bool => isset($porId[(int) $item['id']]))),
            static fn (array $item): ?int => $porId[(int) $item['id']]->getPasta()?->getId(),
            $escritorio,
        );
        $comApagada = array_flip($this->mensagens->conversasComAUltimaApagada($escritorio, array_map(static fn (array $item): int => (int) $item['id'], $semSegredo['itens'])));
        $todos = array_map(fn (array $item): array => $this->item($item, $porId[(int) $item['id']], $chamada, isset($comApagada[(int) $item['id']])), $semSegredo['itens']);
        [$daPagina, $proxima] = ConversasDoWhatsappNoConector::pagina($todos, $pagina, self::ORCAMENTO_POR_PAGINA, self::ITENS_POR_PAGINA);

        return new RespostaDaFerramenta(
            [
                'filtro' => $filtro,
                'pagina' => $pagina,
                'total' => \count($todos),
                'conversas' => $daPagina,
                'omitidas_por_segredo_de_justica' => $semSegredo['em_segredo'],
                'cortada' => $cortada,
                'aviso' => ConversasDoWhatsappNoConector::AVISO_DE_TERCEIRO,
            ],
            $proxima,
            ['conversas' => \count($todos), 'em_segredo' => $semSegredo['em_segredo']],
            ['conversa' => array_map(static fn (array $c): int => $c['conversa_id'], $daPagina)],
        );
    }

    /**
     * As entidades das conversas da lista, numa consulta só, pelo id e pelo escritório da chamada.
     *
     * @param list<array<string, mixed>> $itens
     *
     * @return array<int, ConversaDoWhatsapp>
     */
    private function entidades(ChamadaDoConector $chamada, array $itens): array
    {
        $ids = array_map(static fn (array $item): int => (int) $item['id'], $itens);
        if ($ids === []) {
            return [];
        }
        $porId = [];
        foreach ($this->conversas->findBy(['tenant' => $chamada->contexto->escritorio, 'id' => $ids]) as $conversa) {
            $porId[(int) $conversa->getId()] = $conversa;
        }

        return $porId;
    }

    /**
     * Uma conversa da lista, só com o que pode sair: sem telefone, sem a cor e as iniciais da tela.
     *
     * @param array<string, mixed> $item o item da {@see \App\Whatsapp\Service\ApresentacaoDaCentral::item()}
     *
     * @return array<string, mixed>
     */
    private function item(array $item, ConversaDoWhatsapp $conversa, ChamadaDoConector $chamada, bool $ultimaApagada): array
    {
        $escritorio = $chamada->contexto->escritorio;
        $responsavel = $item['responsavel'];
        $resumo = $ultimaApagada ? null : $conversa->getUltimaMensagemResumo();

        return [
            'conversa_id' => (int) $conversa->getId(),
            'contato' => $this->whatsapp->contato($conversa, $escritorio),
            'situacao' => $item['situacao']['texto'],
            'finalizada' => $item['finalizada'],
            'responsavel' => \is_array($responsavel) ? $this->whatsapp->rotulo($escritorio, (string) $responsavel['nome'], 'Sem nome') : null,
            'e_minha' => $item['ehMinha'],
            'pasta' => $this->whatsapp->pasta($chamada, $conversa),
            'pendencias' => [
                'nao_lidas' => $item['naoLidas'],
                'nao_respondida' => FiltrosDaCentral::passa('naoresp', $item),
                'sem_responsavel' => FiltrosDaCentral::passa('sem', $item),
            ],
            'bloqueado' => $item['bloqueado'],
            'ultima_mensagem_em' => $item['ultimaEm'],
            'ultima_de' => match ($item['ultimaDe']) {
                'cli' => 'cliente',
                'nos' => 'escritorio',
                'nota' => 'nota',
                default => null,
            },
            'ultima_mensagem' => $resumo === null || trim($resumo) === '' ? null : $this->whatsapp->rotulo($escritorio, $resumo, ''),
        ];
    }
}
