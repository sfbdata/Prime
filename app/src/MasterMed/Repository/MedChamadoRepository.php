<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Enum\SituacaoDoChamado;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Espelho dos chamados das contas do Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedChamado>
 */
class MedChamadoRepository extends ServiceEntityRepository
{
    private const MAIOR_ID_NO_MED = 2_147_483_647;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedChamado::class);
    }

    /** Número acima do que a coluna guarda não é chamado nenhum: devolve nulo em vez de erro do banco. */
    public function porIdNoMed(int $idNoMed): ?MedChamado
    {
        if ($idNoMed > self::MAIOR_ID_NO_MED) {
            return null;
        }

        return $this->findOneBy(['idNoMed' => $idNoMed]);
    }

    /**
     * Todos os chamados das contas do produto, já com a conta (a conferência diária compara com o retrato do Med).
     *
     * @return list<MedChamado>
     */
    public function todosDoProduto(string $produto): array
    {
        return array_values($this->createQueryBuilder('h')
            ->addSelect('c')
            ->innerJoin('h.conta', 'c')
            ->andWhere('c.produto = :produto')
            ->setParameter('produto', $produto)
            ->orderBy('h.idNoMed', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /**
     * Os chamados não concluídos de conta viva, do mais novo para o mais antigo, com a conta e o último pedido do
     * Master na mesma consulta (sem N+1).
     *
     * @return list<MedChamado>
     */
    public function naoConcluidosDeContasVivas(): array
    {
        return array_values($this->createQueryBuilder('h')
            ->addSelect('c', 'o')
            ->innerJoin('h.conta', 'c')
            ->leftJoin('h.ultimaOrdem', 'o')
            ->andWhere('c.situacao IN (:vivas)')
            ->andWhere('h.situacao <> :concluido')
            ->setParameter('vivas', MedContaRepository::SITUACOES_VIVAS)
            ->setParameter('concluido', SituacaoDoChamado::Concluido)
            ->orderBy('h.abertoEm', 'DESC')
            ->addOrderBy('h.id', 'DESC')
            ->getQuery()
            ->getResult());
    }

    /**
     * Os orçamentos aceitos entre `$desde` (inclusive) e `$ate` (exclusive) nas contas vivas, concluídos ou não, por
     * conta: id interno da conta => soma em centavos (minutos x valor da hora / 60, arredondado por chamado).
     *
     * @return array<int, float>
     */
    public function ajustesAprovadosPorContaViva(\DateTimeImmutable $desde, \DateTimeImmutable $ate): array
    {
        $linhas = $this->createQueryBuilder('h')
            ->select('IDENTITY(h.conta) AS conta', 'h.minutos AS minutos', 'h.valorDaHoraCentavos AS valor')
            ->innerJoin('h.conta', 'c')
            ->andWhere('c.situacao IN (:vivas)')
            ->andWhere('h.aprovadoEm >= :desde')
            ->andWhere('h.aprovadoEm < :ate')
            ->andWhere('h.minutos > 0')
            ->andWhere('h.valorDaHoraCentavos > 0')
            ->setParameter('vivas', MedContaRepository::SITUACOES_VIVAS)
            ->setParameter('desde', $desde)
            ->setParameter('ate', $ate)
            ->getQuery()
            ->getArrayResult();

        $porConta = [];
        foreach ($linhas as $linha) {
            $conta = (int) $linha['conta'];
            $porConta[$conta] = ($porConta[$conta] ?? 0.0) + round((float) $linha['minutos'] * (float) $linha['valor'] / 60);
        }

        return $porConta;
    }
}
