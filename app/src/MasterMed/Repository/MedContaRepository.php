<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedConta;
use App\MasterMed\Enum\SituacaoDaConta;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Espelho das contas do Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedConta>
 */
class MedContaRepository extends ServiceEntityRepository
{
    /** Valores de `SituacaoDaConta` das contas que o painel mostra. */
    public const SITUACOES_VIVAS = ['ativa', 'em_teste', 'suspensa'];

    private const MAIOR_ID_NO_MED = 2_147_483_647;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedConta::class);
    }

    /** Número acima do que a coluna guarda (integer do PostgreSQL) não é conta nenhuma: devolve nulo em vez de erro do banco. */
    public function porIdNoMed(string $produto, int $idNoMed): ?MedConta
    {
        if ($idNoMed > self::MAIOR_ID_NO_MED) {
            return null;
        }

        return $this->findOneBy(['produto' => $produto, 'idNoMed' => $idNoMed]);
    }

    /**
     * Todas as contas do produto no espelho (a conferência diária compara com o retrato inteiro do Med).
     *
     * @return list<MedConta>
     */
    public function todasDoProduto(string $produto): array
    {
        return array_values($this->createQueryBuilder('c')
            ->andWhere('c.produto = :produto')
            ->setParameter('produto', $produto)
            ->orderBy('c.idNoMed', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /**
     * Quantas contas há em cada situação (Visão geral).
     *
     * @return array<string, int> valor da situação => total
     */
    public function totaisPorSituacao(): array
    {
        $linhas = $this->createQueryBuilder('c')
            ->select('c.situacao AS situacao, COUNT(c.id) AS total')
            ->groupBy('c.situacao')
            ->getQuery()
            ->getArrayResult();

        $saida = [];
        foreach ($linhas as $linha) {
            $situacao = $linha['situacao'];
            \assert($situacao instanceof SituacaoDaConta);
            $saida[$situacao->value] = (int) $linha['total'];
        }

        return $saida;
    }

    /**
     * Contas de uma situação, mais recentes primeiro.
     *
     * @return list<MedConta>
     */
    public function daSituacao(SituacaoDaConta $situacao, int $limite = 50): array
    {
        return array_values($this->createQueryBuilder('c')
            ->andWhere('c.situacao = :situacao')
            ->setParameter('situacao', $situacao)
            ->orderBy('c.criadaEm', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult());
    }

    /**
     * Contas "vivas" do painel (ativa, em teste ou suspensa), por nome. As excluídas (em quarentena ou eliminadas)
     * ficam fora de tudo no painel do Master.
     *
     * @return list<MedConta>
     */
    public function vivas(): array
    {
        return array_values($this->createQueryBuilder('c')
            ->andWhere('c.situacao IN (:vivas)')
            ->setParameter('vivas', self::SITUACOES_VIVAS)
            ->orderBy('c.nomeDoMedico', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /**
     * As contas com esses ids internos, em qualquer situação (a eliminada também), numa consulta só.
     *
     * @param list<int> $ids
     *
     * @return array<int, MedConta> id interno => conta
     */
    public function porIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $porId = [];
        foreach ($this->findBy(['id' => $ids]) as $conta) {
            $porId[(int) $conta->getId()] = $conta;
        }

        return $porId;
    }

    /**
     * Contas criadas desde `$desde`, em qualquer situação (a eliminada também), da mais nova para a mais velha. Só para
     * a trilha de auditoria.
     *
     * @return list<MedConta>
     */
    public function criadasDesde(\DateTimeImmutable $desde, int $limite): array
    {
        return array_values($this->createQueryBuilder('c')
            ->andWhere('c.criadaEm >= :desde')
            ->setParameter('desde', $desde, 'date_immutable')
            ->orderBy('c.criadaEm', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult());
    }
}
