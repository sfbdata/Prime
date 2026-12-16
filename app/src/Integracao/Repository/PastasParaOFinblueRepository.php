<?php

declare(strict_types=1);

namespace App\Integracao\Repository;

use App\Entity\Tenant\Tenant;
use App\Integracao\DTO\CursorDasPastas;
use App\Pasta\Entity\Pasta;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * As pastas que o FinBlue pode ler (contrato §4.1, item 2), sempre com o escritório EXPLÍCITO: a rota não tem
 * sessão, então o filtro de escritório do Doctrine não está ligado, e o escritório vem do token.
 *
 * Nunca saem: a pasta excluída, a com cadeado e a com processo em segredo de justiça ({@see PastaVisivelAoFinblue}, a
 * mesma regra dos documentos). Os filtros valem também com `desde`: a pasta que entra em segredo some das leituras
 * seguintes.
 *
 * Ordem fixa: `alterada_em` (a última alteração, ou a criação se nunca alterada) e, no empate, `id`.
 */
class PastasParaOFinblueRepository
{
    private const ALTERADA = 'COALESCE(p.modificadoEm, p.criadoEm)';

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Uma página, já com clientes, processos e responsável carregados (sem uma consulta por pasta).
     *
     * @return list<Pasta> até `$limite` pastas, na ordem do contrato
     */
    public function pagina(Tenant $tenant, ?\DateTimeImmutable $desde, ?CursorDasPastas $cursor, int $limite): array
    {
        $qb = $this->visiveis($tenant)
            ->select('p.id AS id', self::ALTERADA . ' AS alterada')
            ->orderBy('alterada', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->setMaxResults($limite);
        $this->aplicarDesde($qb, $desde);
        $this->aplicarCursor($qb, $cursor);
        $ids = array_map(static fn (array $linha): int => (int) $linha['id'], $qb->getQuery()->getArrayResult());

        return $this->carregar($tenant, $ids);
    }

    private function visiveis(Tenant $tenant): QueryBuilder
    {
        return PastaVisivelAoFinblue::aplicar($this->em->createQueryBuilder()->from(Pasta::class, 'p'), 'p', $tenant);
    }

    private function aplicarDesde(QueryBuilder $qb, ?\DateTimeImmutable $desde): void
    {
        if ($desde !== null) {
            $qb->andWhere(self::ALTERADA . ' >= :desde')->setParameter('desde', $desde);
        }
    }

    private function aplicarCursor(QueryBuilder $qb, ?CursorDasPastas $cursor): void
    {
        if ($cursor !== null) {
            $qb->andWhere('(' . self::ALTERADA . ' > :cursorEm OR (' . self::ALTERADA . ' = :cursorEm AND p.id > :cursorId))')
                ->setParameter('cursorEm', $cursor->alteradaEm)
                ->setParameter('cursorId', $cursor->id);
        }
    }

    /**
     * @param list<int> $ids
     *
     * @return list<Pasta> na ordem dos ids
     */
    private function carregar(Tenant $tenant, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        /** @var list<Pasta> $pastas */
        $pastas = $this->em->createQueryBuilder()
            ->select('p', 'c', 'pp', 'pr', 'r')
            ->from(Pasta::class, 'p')
            ->leftJoin('p.clientes', 'c')
            ->leftJoin('p.pastaProcessos', 'pp')
            ->leftJoin('pp.processo', 'pr')
            ->leftJoin('p.responsavel', 'r')
            ->where('p.tenant = :tenant')
            ->andWhere('p.id IN (:ids)')
            ->setParameter('tenant', $tenant)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
        $porId = [];
        foreach ($pastas as $pasta) {
            $porId[(int) $pasta->getId()] = $pasta;
        }

        return array_values(array_filter(array_map(static fn (int $id): ?Pasta => $porId[$id] ?? null, $ids)));
    }
}
