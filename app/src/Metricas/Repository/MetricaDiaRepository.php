<?php

declare(strict_types=1);

namespace App\Metricas\Repository;

use App\Metricas\Entity\MetricaDia;
use App\Metricas\Enum\TipoDeMetrica;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MetricaDia>
 */
class MetricaDiaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MetricaDia::class);
    }

    /**
     * Soma 1 na contagem do dia. Um comando só (a mesma contagem chega de várias abas ao mesmo tempo): a linha nasce com 1
     * ou, se o par (dia, tipo, chave) já existe, o total sobe.
     */
    public function somarUm(\DateTimeImmutable $dia, TipoDeMetrica $tipo, string $chave): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO metrica_dia (dia, tipo, chave, total) VALUES (:dia, :tipo, :chave, 1)
             ON CONFLICT (dia, tipo, chave) DO UPDATE SET total = metrica_dia.total + 1',
            ['dia' => $dia->format('Y-m-d'), 'tipo' => $tipo->value, 'chave' => $chave],
        );
    }

    /** Quantas chaves diferentes o tipo já tem no dia (teto das origens, que vêm de fora). */
    public function quantasChaves(\DateTimeImmutable $dia, TipoDeMetrica $tipo): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM metrica_dia WHERE dia = :dia AND tipo = :tipo',
            ['dia' => $dia->format('Y-m-d'), 'tipo' => $tipo->value],
        );
    }

    public function chaveExiste(\DateTimeImmutable $dia, TipoDeMetrica $tipo, string $chave): bool
    {
        return $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT 1 FROM metrica_dia WHERE dia = :dia AND tipo = :tipo AND chave = :chave',
            ['dia' => $dia->format('Y-m-d'), 'tipo' => $tipo->value, 'chave' => $chave],
        ) !== false;
    }

    /**
     * Total por dia dos tipos pedidos, no período (datas inclusivas).
     *
     * @param list<TipoDeMetrica> $tipos
     *
     * @return list<array{dia: string, tipo: string, total: int}>
     */
    public function totaisPorDia(\DateTimeImmutable $de, \DateTimeImmutable $ate, array $tipos): array
    {
        /** @var list<array{dia: string, tipo: string, total: int|string}> $linhas */
        $linhas = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT dia::text AS dia, tipo, SUM(total) AS total FROM metrica_dia
             WHERE dia BETWEEN :de AND :ate AND tipo IN (:tipos)
             GROUP BY dia, tipo ORDER BY dia',
            ['de' => $de->format('Y-m-d'), 'ate' => $ate->format('Y-m-d'), 'tipos' => array_map(static fn (TipoDeMetrica $t): string => $t->value, $tipos)],
            ['tipos' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $l): array => ['dia' => $l['dia'], 'tipo' => $l['tipo'], 'total' => (int) $l['total']], $linhas);
    }

    /**
     * Soma por chave de um tipo no período, da maior para a menor (datas inclusivas).
     *
     * @return list<array{chave: string, total: int}>
     */
    public function somasPorChave(TipoDeMetrica $tipo, \DateTimeImmutable $de, \DateTimeImmutable $ate): array
    {
        /** @var list<array{chave: string, total: int|string}> $linhas */
        $linhas = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT chave, SUM(total) AS total FROM metrica_dia
             WHERE tipo = :tipo AND dia BETWEEN :de AND :ate
             GROUP BY chave HAVING SUM(total) > 0 ORDER BY total DESC, chave',
            ['tipo' => $tipo->value, 'de' => $de->format('Y-m-d'), 'ate' => $ate->format('Y-m-d')],
        );

        return array_map(static fn (array $l): array => ['chave' => $l['chave'], 'total' => (int) $l['total']], $linhas);
    }
}
