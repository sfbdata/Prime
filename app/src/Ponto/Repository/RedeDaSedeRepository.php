<?php

declare(strict_types=1);

namespace App\Ponto\Repository;

use App\Ponto\Entity\RedeDaSede;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * As redes vistas nas sedes (`ponto_rede_da_sede`, spec `ponto-sem-gps-rede-do-escritorio.md` §3). A gravação é por
 * DBAL, em transação própria: não dá `flush()` na unidade de trabalho de quem chama, e um erro do banco desfaz só esta
 * linha, sem fechar o EntityManager. A única instrução sem filtro por escritório é a limpeza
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
