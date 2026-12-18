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
use App\Whatsapp\Service\DigitandoNaCentral;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Psr\Clock\ClockInterface;

/**
 * A lista da central (PR 2.2), consultada a cada 5 segundos (A11): as conversas que a pessoa vê (B4), os KPIs e os
 * contadores dos chips contados no banco sobre todas elas (sem teto), e só as 300 primeiras carregadas, na ordem do
 * desenho. Com busca, também os
 * quatro grupos de resultados (conversas, mensagens, documentos, fotos e vídeos). PR 2.3: as arquivadas entram só com
 * "Mostrar arquivadas", e os contadores trazem também um chip por etiqueta usada (`etq:<id>`), contado no banco.
 */
final readonly class ListarConversasDaCentralUseCase
{
    public const LIMITE_DA_LISTA = 300;

    /** O termo da busca vai inteiro a três LIKE: acima disto ele é cortado (nenhum nome ou trecho útil passa daqui). */
    public const TAMANHO_DA_BUSCA = 100;

    /** Os KPIs do desenho e os chips da lista, contados no banco ({@see ConversaDoWhatsappRepository::contagemDaCentral()}). */
    private const KPIS = ['abertas', 'naoresp', 'sem', 'minhas'];
    private const CHIPS = ['todas', 'nlidas', 'minhas', 'sem', 'atend', 'aguard', 'fim'];

    public function __construct(
        private ConversaDoWhatsappRepository $conversas,
        private MensagemDoWhatsappRepository $mensagens,
        private VisibilidadeDasConversas $visibilidade,
        private ApresentacaoDaCentral $apresentacao,
        private BuscaDaCentral $busca,
        private DigitandoNaCentral $digitando,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function executar(User $usuario, Tenant $tenant, ?string $termo, bool $comArquivadas = false): array
    {
        $ids = $this->visibilidade->idsVisiveis($this->conversas->consultaDaCentral($tenant, $comArquivadas), 'c', $usuario, $tenant);
        $contagem = $this->conversas->contagemDaCentral($tenant, $ids, $usuario);
        $termo = trim(mb_substr((string) $termo, 0, self::TAMANHO_DA_BUSCA));

        return [
            'agora' => $this->relogio->now()->format(\DATE_ATOM),
            'kpis' => self::escolher($contagem, self::KPIS),
            'contadores' => [...self::escolher($contagem, self::CHIPS), ...$this->conversas->contagemPorEtiqueta($tenant, $ids)],
            'conversas' => $this->itens($usuario, $tenant, \array_slice($ids, 0, self::LIMITE_DA_LISTA)),
            'busca' => '' === $termo ? null : $this->busca->buscar($tenant, $usuario, $ids, $termo),
        ];
    }

    /**
     * As primeiras conversas da lista, no formato da tela, na ordem dos ids.
     *
     * @param list<int> $ids
     *
     * @return list<array<string, mixed>>
     */
    private function itens(User $usuario, Tenant $tenant, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        /** @var list<ConversaDoWhatsapp> $conversas */
        $conversas = $this->conversas->consultaDaCentral($tenant, true)->andWhere('c.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getResult();
        $direcoes = $this->mensagens->direcaoDaUltima($tenant, $ids);
        $digitando = $this->digitando->porConversa($tenant, $usuario);
        $naoLidas = $this->mensagens->naoLidasPorConversa($tenant, array_values(array_map(
            static fn (ConversaDoWhatsapp $c): int => (int) $c->getId(),
            array_filter($conversas, static fn (ConversaDoWhatsapp $c): bool => !$c->isLida()),
        )));

        return array_map(
            fn (ConversaDoWhatsapp $c): array => $this->apresentacao->item($c, $usuario, $direcoes[(int) $c->getId()] ?? null, $naoLidas[(int) $c->getId()] ?? 0)
                + ['digitando' => $digitando[(int) $c->getId()] ?? null],
            $conversas,
        );
    }

    /**
     * @param array<string, int> $contagem
     * @param list<string>       $chaves
     *
     * @return array<string, int>
     */
    private static function escolher(array $contagem, array $chaves): array
    {
        return array_combine($chaves, array_map(static fn (string $chave): int => $contagem[$chave] ?? 0, $chaves));
    }
}
