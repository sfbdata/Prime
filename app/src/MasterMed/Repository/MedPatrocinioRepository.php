<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Entity\MedPatrocinio;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Os patrocínios do espaço do Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedPatrocinio>
 */
class MedPatrocinioRepository extends ServiceEntityRepository
{
    private const MAIOR_ID = 2_147_483_647;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedPatrocinio::class);
    }

    /** Número acima do que a coluna guarda não é patrocínio nenhum: devolve nulo em vez de erro do banco. */
    public function porId(int $id): ?MedPatrocinio
    {
        if ($id < 1 || $id > self::MAIOR_ID) {
            return null;
        }

        return $this->find($id);
    }

    /**
     * Todos os patrocínios, do mais novo para o mais antigo (como o desenho, que põe o novo em cima), com o último pedido
     * do Master na mesma consulta (sem N+1).
     *
     * @return list<MedPatrocinio>
     */
    public function todos(): array
    {
        return array_values($this->createQueryBuilder('p')
            ->addSelect('o')
            ->leftJoin('p.ultimaOrdem', 'o')
            ->orderBy('p.criadoEm', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->getQuery()
            ->getResult());
    }

    /** O patrocínio cuja última ordem é esta (o ponto único da confirmação). */
    public function daUltimaOrdem(MedOrdem $ordem): ?MedPatrocinio
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.ultimaOrdem = :ordem')
            ->setParameter('ordem', $ordem)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Os patrocínios cuja última ordem está na lista, numa consulta só (a trilha de auditoria).
     *
     * @param list<MedOrdem> $ordens
     *
     * @return array<int, MedPatrocinio> id da ordem => patrocínio
     */
    public function porUltimaOrdemDe(array $ordens): array
    {
        if ($ordens === []) {
            return [];
        }
        $patrocinios = $this->createQueryBuilder('p')
            ->andWhere('p.ultimaOrdem IN (:ordens)')
            ->setParameter('ordens', $ordens)
            ->getQuery()
            ->getResult();

        $mapa = [];
        foreach ($patrocinios as $patrocinio) {
            $mapa[(int) $patrocinio->getUltimaOrdem()?->getId()] = $patrocinio;
        }

        return $mapa;
    }

    /**
     * Os patrocínios cadastrados desde o instante, do mais novo para o mais antigo, até o teto (a trilha de auditoria).
     *
     * @return list<MedPatrocinio>
     */
    public function cadastradosDesde(\DateTimeImmutable $desde, int $limite): array
    {
        return array_values($this->createQueryBuilder('p')
            ->andWhere('p.criadoEm >= :desde')
            ->setParameter('desde', $desde)
            ->orderBy('p.criadoEm', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult());
    }
}
