<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedAviso;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\EstadoDaOrdem;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Os avisos da Central de Notificações. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedAviso>
 */
class MedAvisoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedAviso::class);
    }

    /**
     * Todos os avisos, do mais novo para o mais antigo, com o pedido do Master na mesma consulta (sem N+1).
     *
     * @return list<MedAviso>
     */
    public function todos(): array
    {
        return array_values($this->createQueryBuilder('a')
            ->addSelect('o')
            ->leftJoin('a.ultimaOrdem', 'o')
            ->orderBy('a.criadoEm', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->getQuery()
            ->getResult());
    }

    /** O aviso cuja ordem é esta (o ponto único da confirmação). */
    public function daUltimaOrdem(MedOrdem $ordem): ?MedAviso
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.ultimaOrdem = :ordem')
            ->setParameter('ordem', $ordem)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Os avisos cuja ordem está na lista, numa consulta só (a trilha de auditoria).
     *
     * @param list<MedOrdem> $ordens
     *
     * @return array<int, MedAviso> id da ordem => aviso
     */
    public function porUltimaOrdemDe(array $ordens): array
    {
        if ($ordens === []) {
            return [];
        }
        $avisos = $this->createQueryBuilder('a')
            ->andWhere('a.ultimaOrdem IN (:ordens)')
            ->setParameter('ordens', $ordens)
            ->getQuery()
            ->getResult();

        $mapa = [];
        foreach ($avisos as $aviso) {
            $mapa[(int) $aviso->getUltimaOrdem()?->getId()] = $aviso;
        }

        return $mapa;
    }

    /**
     * Já existe um aviso com este título e este texto criado de `$desde` em diante, ou ainda esperando o Med (proteção
     * contra envio duplicado: aviso publicado não se retira)? O que o Med recusou não conta: não saiu para ninguém, e o
     * Master pode pedir o mesmo de novo.
     */
    public function existeIgualDesde(string $titulo, string $texto, \DateTimeImmutable $desde): bool
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->leftJoin('a.ultimaOrdem', 'o')
            ->andWhere('a.titulo = :titulo')
            ->andWhere('a.texto = :texto')
            ->andWhere('o.id IS NULL OR o.estado <> :recusada')
            ->andWhere('a.criadoEm >= :desde OR o.estado IN (:abertas)')
            ->setParameter('titulo', $titulo)
            ->setParameter('texto', $texto)
            ->setParameter('desde', $desde)
            ->setParameter('recusada', EstadoDaOrdem::Recusada)
            ->setParameter('abertas', [EstadoDaOrdem::Pendente, EstadoDaOrdem::Entregue])
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }
}
