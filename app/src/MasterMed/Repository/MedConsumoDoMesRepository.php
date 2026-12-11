<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedConsumoDoMes;
use App\MasterMed\Entity\MedConta;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Consumo mensal agregado das contas do Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedConsumoDoMes>
 */
class MedConsumoDoMesRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedConsumoDoMes::class);
    }

    public function daContaNoMes(MedConta $conta, string $mes): ?MedConsumoDoMes
    {
        return $this->findOneBy(['conta' => $conta, 'mes' => $mes]);
    }

    /** Verdadeiro quando a conta já tem consumo de um mês posterior ao pedido (`AAAA-MM` ordena como texto). */
    public function temMesPosteriorA(MedConta $conta, string $mes): bool
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.conta = :conta')
            ->andWhere('c.mes > :mes')
            ->setParameter('conta', $conta)
            ->setParameter('mes', $mes)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    /**
     * Totais da plataforma em um mês (Visão geral e Desempenho).
     *
     * @return array{atendimentos: int, documentos: int, armazenamentoUsado: int}
     */
    public function totaisDoMes(string $mes): array
    {
        $linha = $this->createQueryBuilder('c')
            ->select('COALESCE(SUM(c.atendimentos), 0) AS atendimentos, COALESCE(SUM(c.documentos), 0) AS documentos, COALESCE(SUM(c.armazenamentoUsado), 0) AS armazenamento')
            ->andWhere('c.mes = :mes')
            ->setParameter('mes', $mes)
            ->getQuery()
            ->getSingleResult();

        return [
            'atendimentos' => (int) $linha['atendimentos'],
            'documentos' => (int) $linha['documentos'],
            'armazenamentoUsado' => (int) $linha['armazenamento'],
        ];
    }

    /**
     * Apaga o consumo de meses anteriores ao corte (retenção de 36 meses). Devolve quantas linhas apagou.
     */
    public function apagarAnterioresA(string $mesDeCorte): int
    {
        return (int) $this->createQueryBuilder('c')
            ->delete()
            ->andWhere('c.mes < :corte')
            ->setParameter('corte', $mesDeCorte)
            ->getQuery()
            ->execute();
    }
}
