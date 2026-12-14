<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedFatoRecebido;
use App\MasterMed\Enum\ResultadoDoFato;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Recibos das mensagens recebidas do Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedFatoRecebido>
 */
class MedFatoRecebidoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedFatoRecebido::class);
    }

    public function porIdDaMensagem(string $idDaMensagem): ?MedFatoRecebido
    {
        return $this->findOneBy(['idDaMensagem' => $idDaMensagem]);
    }

    public function contarDesde(ResultadoDoFato $resultado, \DateTimeImmutable $desde): int
    {
        return (int) $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->andWhere('f.resultado = :resultado')
            ->andWhere('f.recebidoEm >= :desde')
            ->setParameter('resultado', $resultado)
            ->setParameter('desde', $desde)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Apaga os recibos recebidos antes do corte (retenção de 90 dias). Devolve quantas linhas apagou.
     */
    public function apagarRecebidosAntesDe(\DateTimeImmutable $corte): int
    {
        return (int) $this->createQueryBuilder('f')
            ->delete()
            ->andWhere('f.recebidoEm < :corte')
            ->setParameter('corte', $corte)
            ->getQuery()
            ->execute();
    }

    /**
     * Mensagens do Med recusadas desde `$desde`, da mais nova para a mais velha, com a conta na mesma consulta. Teto
     * próprio: uma enxurrada de recusas não pode esconder as ações do Master na trilha.
     *
     * @return list<MedFatoRecebido>
     */
    public function recusadosDesde(\DateTimeImmutable $desde, int $limite): array
    {
        return array_values($this->createQueryBuilder('f')
            ->addSelect('c')
            ->leftJoin('f.conta', 'c')
            ->andWhere('f.resultado = :resultado')
            ->andWhere('f.recebidoEm >= :desde')
            ->setParameter('resultado', ResultadoDoFato::Recusado)
            ->setParameter('desde', $desde)
            ->orderBy('f.recebidoEm', 'DESC')
            ->addOrderBy('f.id', 'DESC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult());
    }
}
