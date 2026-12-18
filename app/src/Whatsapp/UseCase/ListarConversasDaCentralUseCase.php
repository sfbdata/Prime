<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\BuscaDaCentral;
use App\Whatsapp\Service\FiltrosDaCentral;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Psr\Clock\ClockInterface;

/**
 * A lista da central (PR 2.2), consultada a cada 5 segundos (A11): as conversas que a pessoa vê (B4), os KPIs e os
 * contadores dos chips calculados sobre todas elas, e as 300 primeiras na ordem do desenho. Com busca, também os
 * quatro grupos de resultados (conversas, mensagens, documentos, fotos e vídeos). PR 2.3: as arquivadas entram só com
 * "Mostrar arquivadas", e os contadores trazem também um chip por etiqueta usada (`etq:<id>`).
 */
final readonly class ListarConversasDaCentralUseCase
{
    public const LIMITE_DA_LISTA = 300;

    public function __construct(
        private ConversaDoWhatsappRepository $conversas,
        private MensagemDoWhatsappRepository $mensagens,
        private VisibilidadeDasConversas $visibilidade,
        private ApresentacaoDaCentral $apresentacao,
        private BuscaDaCentral $busca,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function executar(User $usuario, Tenant $tenant, ?string $termo, bool $comArquivadas = false): array
    {
        $visiveis = $this->visiveis($usuario, $tenant, $comArquivadas);
        $ids = array_map(static fn (ConversaDoWhatsapp $c): int => (int) $c->getId(), $visiveis);
        $direcoes = $this->mensagens->direcaoDaUltima($tenant, $ids);
        $naoLidas = $this->mensagens->naoLidasPorConversa($tenant, array_values(array_map(
            static fn (ConversaDoWhatsapp $c): int => (int) $c->getId(),
            array_filter($visiveis, static fn (ConversaDoWhatsapp $c): bool => !$c->isLida()),
        )));
        $itens = array_map(
            fn (ConversaDoWhatsapp $c): array => $this->apresentacao->item($c, $usuario, $direcoes[(int) $c->getId()] ?? null, $naoLidas[(int) $c->getId()] ?? 0),
            $visiveis,
        );
        $termo = trim((string) $termo);

        return [
            'agora' => $this->relogio->now()->format(\DATE_ATOM),
            'kpis' => FiltrosDaCentral::contar($itens, FiltrosDaCentral::KPIS),
            'contadores' => FiltrosDaCentral::contar($itens, [...FiltrosDaCentral::CHIPS, ...FiltrosDaCentral::chavesDeEtiqueta($itens)]),
            'conversas' => \array_slice($itens, 0, self::LIMITE_DA_LISTA),
            'busca' => '' === $termo ? null : $this->busca->buscar($tenant, $itens, $termo),
        ];
    }

    /**
     * As conversas que a pessoa vê, na ordem da consulta. A consulta já corta pela regra B4; a conversa que entrou só
     * pela pasta passa de novo pelo cadeado da pasta.
     *
     * @return list<ConversaDoWhatsapp>
     */
    private function visiveis(User $usuario, Tenant $tenant, bool $comArquivadas): array
    {
        $qb = $this->conversas->consultaDaCentral($tenant, $comArquivadas);
        $this->visibilidade->restringir($qb, 'c', $usuario, $tenant);
        /** @var list<ConversaDoWhatsapp> $conversas */
        $conversas = $qb->getQuery()->getResult();

        return array_values(array_filter($conversas, fn (ConversaDoWhatsapp $c): bool => $this->visibilidade->podeVer($usuario, $tenant, $c)));
    }
}
