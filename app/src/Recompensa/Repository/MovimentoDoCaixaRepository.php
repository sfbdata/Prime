<?php

declare(strict_types=1);

namespace App\Recompensa\Repository;

use App\Recompensa\Entity\MovimentoDoCaixa;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * O livro do caixa de recompensas. Só grava e consulta. Sem filtro de tenant de propósito: é dado GLOBAL da plataforma,
 * lido só pelo Master (ver {@see MovimentoDoCaixa}).
 *
 * @extends ServiceEntityRepository<MovimentoDoCaixa>
 */
class MovimentoDoCaixaRepository extends ServiceEntityRepository
{
    /** Chave da trava do caixa (advisory lock): todo pedido que mexe no saldo passa por ela, um de cada vez. */
    private const TRAVA_DO_CAIXA = 'recompensa_caixa';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MovimentoDoCaixa::class);
    }

    public function salvar(MovimentoDoCaixa $movimento, bool $flush = false): void
    {
        $this->getEntityManager()->persist($movimento);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Segura o caixa até o fim da transação: dois pedidos que mexem no saldo ao mesmo tempo passam um de cada vez, e
     * nunca se paga acima do que há. Precisa estar dentro de uma transação (a trava cai no COMMIT).
     */
    public function travar(): void
    {
        $this->getEntityManager()->getConnection()->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::TRAVA_DO_CAIXA]);
    }

    /** Entradas menos saídas, em centavos (zero com o caixa vazio; pode ser negativo só se alguém gravar à mão). */
    public function saldoCentavos(): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(CASE WHEN tipo = ? THEN valor_centavos ELSE -valor_centavos END), 0) FROM recompensa_caixa_movimento',
            [MovimentoDoCaixa::TIPO_ENTRADA],
        );
    }

    /**
     * Do mais recente para o mais antigo.
     *
     * @return list<MovimentoDoCaixa>
     */
    public function ultimos(int $limite): array
    {
        return array_values($this->createQueryBuilder('m')
            ->orderBy('m.criadoEm', 'DESC')->addOrderBy('m.id', 'DESC')
            ->setMaxResults($limite)
            ->getQuery()->getResult());
    }
}
