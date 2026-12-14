<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedSiteDoDia;
use App\MasterMed\Enum\OrigemDaVisita;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Visitas por dia e origem das contas do Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedSiteDoDia>
 */
class MedSiteDoDiaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedSiteDoDia::class);
    }

    public function daContaNoDia(MedConta $conta, \DateTimeImmutable $dia, OrigemDaVisita $origem): ?MedSiteDoDia
    {
        return $this->findOneBy(['conta' => $conta, 'dia' => $dia, 'origem' => $origem]);
    }

    /**
     * Visitas e contatos entre os dois dias (inclusive), somados por conta e origem, numa consulta só. Só contas vivas.
     *
     * @return array<int, array<string, array{visitas: int, contatos: int}>> id interno da conta => origem => totais
     */
    public function somaPorContaVivaEOrigemEntre(\DateTimeImmutable $desde, \DateTimeImmutable $ate): array
    {
        $linhas = $this->createQueryBuilder('s')
            ->select('IDENTITY(s.conta) AS contaId, s.origem AS origem, SUM(s.visitas) AS visitas, SUM(s.contatos) AS contatos')
            ->join('s.conta', 'k')
            ->andWhere('k.situacao IN (:vivas)')
            ->andWhere('s.dia BETWEEN :desde AND :ate')
            ->setParameter('vivas', MedContaRepository::SITUACOES_VIVAS)
            ->setParameter('desde', $desde->setTime(0, 0), 'date_immutable')
            ->setParameter('ate', $ate->setTime(0, 0), 'date_immutable')
            ->groupBy('s.conta, s.origem')
            ->getQuery()
            ->getArrayResult();

        $saida = [];
        foreach ($linhas as $linha) {
            $origem = $linha['origem'] instanceof OrigemDaVisita ? $linha['origem']->value : (string) $linha['origem'];
            $saida[(int) $linha['contaId']][$origem] = ['visitas' => (int) $linha['visitas'], 'contatos' => (int) $linha['contatos']];
        }

        return $saida;
    }
}
