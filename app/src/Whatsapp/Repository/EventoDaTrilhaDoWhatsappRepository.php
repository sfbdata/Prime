<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EventoDaTrilhaDoWhatsapp>
 */
class EventoDaTrilhaDoWhatsappRepository extends ServiceEntityRepository
{
    /** Classe da trava advisory da corrente (primeiro argumento de `pg_advisory_xact_lock`; o segundo é o tenant). */
    private const CLASSE_TRAVA = 6201;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EventoDaTrilhaDoWhatsapp::class);
    }

    /**
     * O hash do último evento do escritório, com a corrente travada até o fim da transação: dois eventos ao mesmo
     * tempo (o worker e uma pessoa na tela) não podem apontar para o mesmo anterior. Exige transação aberta.
     */
    public function ultimoHashTravando(Tenant $tenant): ?string
    {
        $conexao = $this->getEntityManager()->getConnection();
        if (!$conexao->isTransactionActive()) {
            throw new \LogicException('A trilha do WhatsApp só acrescenta dentro de uma transação.');
        }
        $conexao->executeStatement('SELECT pg_advisory_xact_lock(?, ?)', [self::CLASSE_TRAVA, $tenant->getId()]);

        $hash = $conexao->fetchOne(
            'SELECT hash FROM whatsapp_trilha WHERE tenant_id = ? ORDER BY id DESC LIMIT 1',
            [$tenant->getId()],
        );

        return \is_string($hash) ? $hash : null;
    }

    /** Quantos eventos desta ação o escritório teve desde o momento (o teto dos envios de teste usa). */
    public function quantasDesde(Tenant $tenant, string $acao, \DateTimeImmutable $desde): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->andWhere('e.tenant = :tenant')
            ->andWhere('e.acao = :acao')
            ->andWhere('e.criadoEm >= :desde')
            ->setParameter('tenant', $tenant)
            ->setParameter('acao', $acao)
            ->setParameter('desde', $desde)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function salvar(EventoDaTrilhaDoWhatsapp $evento): void
    {
        $em = $this->getEntityManager();
        $em->persist($evento);
        $em->flush();
    }

    /**
     * Confere a corrente do escritório inteira, da primeira à última linha, e devolve o id do primeiro evento que
     * não bate (o próprio hash ou o elo com o anterior), ou nulo se a corrente está íntegra.
     */
    public function primeiroEloQuebrado(Tenant $tenant): ?int
    {
        $anterior = null;
        $consulta = $this->createQueryBuilder('e')
            ->andWhere('e.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('e.id', 'ASC')
            ->getQuery();

        foreach ($consulta->toIterable() as $evento) {
            \assert($evento instanceof EventoDaTrilhaDoWhatsapp);
            if ($evento->getHashAnterior() !== $anterior || !$evento->hashConfere()) {
                return $evento->getId();
            }
            $anterior = $evento->getHash();
            $this->getEntityManager()->detach($evento);
        }

        return null;
    }
}
