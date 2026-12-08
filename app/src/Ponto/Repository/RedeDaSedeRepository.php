<?php

declare(strict_types=1);

namespace App\Ponto\Repository;

use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\RedeDaSede;
use App\Ponto\UseCase\LimparRedesDaSedeUseCase;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * As redes vistas nas sedes (`ponto_rede_da_sede`, spec `ponto-sem-gps-rede-do-escritorio.md` §3). A gravação é por
 * DBAL, em transação própria: não dá `flush()` na unidade de trabalho de quem chama, e um erro do banco desfaz só esta
 * linha, sem fechar o EntityManager. A consulta da rede conhecida ({@see self::sedeDaRedeConhecida()}, §4.1) filtra por
 * escritório na observação e na sede. A única instrução sem filtro por escritório é a limpeza
 * ({@see self::apagarAnterioresA()}), global de propósito.
 *
 * Não é `final`: o teste do UseCase mocka o repositório do domínio (skill criar-repository).
 *
 * @extends ServiceEntityRepository<RedeDaSede>
 */
class RedeDaSedeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RedeDaSede::class);
    }

    /**
     * Anota a observação numa transação curta, só dela (dentro de uma transação já aberta, vira um ponto de
     * salvamento). A mesma pessoa, sede, rede e dia de novo só atualiza a hora (A3). A entidade não entra no
     * EntityManager.
     */
    public function anotarEmTransacaoPropria(RedeDaSede $observacao): void
    {
        $this->getEntityManager()->getConnection()->transactional(static function (Connection $conexao) use ($observacao): void {
            $conexao->executeStatement(
                'INSERT INTO ponto_rede_da_sede (tenant_id, sede_id, user_id, rede, dia, vista_em)
                 VALUES (:tenant, :sede, :pessoa, :rede, :dia, :vista)
                 ON CONFLICT (sede_id, rede, user_id, dia) DO UPDATE SET vista_em = EXCLUDED.vista_em',
                [
                    'tenant' => $observacao->getTenant()->getId(),
                    'sede'   => $observacao->getSede()->getId(),
                    'pessoa' => $observacao->getUser()->getId(),
                    'rede'   => $observacao->getRede(),
                    'dia'    => $observacao->getDia(),
                    'vista'  => $observacao->getVistaEm(),
                ],
                [
                    'tenant' => ParameterType::INTEGER,
                    'sede'   => ParameterType::INTEGER,
                    'pessoa' => ParameterType::INTEGER,
                    'rede'   => ParameterType::STRING,
                    'dia'    => Types::DATE_IMMUTABLE,
                    'vista'  => Types::DATETIME_IMMUTABLE,
                ],
            );
        });
    }

    /**
     * A sede ativa do escritório em que a rede é conhecida (spec §4.1), ou nulo. Conhecida (C1): nas observações do corte
     * da limpeza para cá ({@see LimparRedesDaSedeUseCase::corte()}, `dia >= hoje - 14`), vista em 2 dias diferentes ou
     * por 2 pessoas diferentes. Só sede ativa do escritório da sessão (C2): o filtro por escritório vale na observação e
     * na sede. A mesma rede conhecida em mais de uma sede (C3): a vista por último; no empate, a de menor id. Cada sede
     * pode ter várias redes conhecidas (C4): a consulta é por rede.
     */
    public function sedeDaRedeConhecida(Tenant $escritorio, string $rede, \DateTimeImmutable $hoje): ?Sede
    {
        $sede = $this->getEntityManager()->createQueryBuilder()
            ->select('s', 'MAX(r.vistaEm) AS HIDDEN ultimaVista')
            ->from(Sede::class, 's')
            ->join(RedeDaSede::class, 'r', Join::WITH, 'r.sede = s')
            ->where('r.tenant = :escritorio')
            ->andWhere('s.tenant = :escritorio')
            ->andWhere('s.removidaEm IS NULL')
            ->andWhere('r.rede = :rede')
            ->andWhere('r.dia >= :corte')
            ->groupBy('s.id')
            ->having('COUNT(DISTINCT r.dia) >= 2 OR COUNT(DISTINCT r.user) >= 2')
            ->orderBy('ultimaVista', 'DESC')
            ->addOrderBy('s.id', 'ASC')
            ->setParameter('escritorio', $escritorio)
            ->setParameter('rede', $rede)
            ->setParameter('corte', LimparRedesDaSedeUseCase::corte($hoje), Types::DATE_IMMUTABLE)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $sede instanceof Sede ? $sede : null;
    }

    /**
     * Apaga, numa instrução só e sem carregar entidade, as observações de dia anterior ao corte (spec §3.4, L1). A do
     * dia do corte fica (L2).
     *
     * Exceção consciente ao filtro por escritório (L3): é a limpeza da plataforma, de todos os escritórios de uma vez,
     * chamada só pela tarefa agendada. Não lê nem devolve dado de nenhum escritório, só a contagem.
     *
     * @return int quantas linhas saíram
     */
    public function apagarAnterioresA(\DateTimeImmutable $dia): int
    {
        return (int) $this->createQueryBuilder('r')
            ->delete()
            ->where('r.dia < :dia')
            ->setParameter('dia', $dia, Types::DATE_IMMUTABLE)
            ->getQuery()
            ->execute();
    }
}
