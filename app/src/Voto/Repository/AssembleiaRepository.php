<?php

declare(strict_types=1);

namespace App\Voto\Repository;

use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Enum\CenarioDaAssembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Assembleia>
 */
// Não-final: os testes de UseCase do Voto o substituem por mock.
class AssembleiaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Assembleia::class);
    }

    public function salvar(Assembleia $entidade, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entidade);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /** O estado do banco agora, para conferir regras depois de esperar uma trava; as coleções voltam a ser lidas do banco. */
    public function reler(Assembleia $assembleia): void
    {
        $this->getEntityManager()->refresh($assembleia);
    }

    public function remover(Assembleia $entidade, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entidade);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * As assembleias do escritório, mais recentes primeiro.
     *
     * @return list<Assembleia>
     */
    public function listarDoEscritorio(Tenant $tenant, int $limite = 100): array
    {
        /** @var list<Assembleia> $assembleias */
        $assembleias = $this->createQueryBuilder('a')
            ->andWhere('a.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('a.criadaEm', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult();

        return $assembleias;
    }

    /**
     * Os rascunhos do escritório (com as pautas, numa consulta só), mais recentes primeiro.
     *
     * @return list<Assembleia>
     */
    public function rascunhosDoEscritorio(Tenant $tenant): array
    {
        /** @var list<Assembleia> $rascunhos */
        $rascunhos = $this->createQueryBuilder('a')
            ->leftJoin('a.pautas', 'p')
            ->addSelect('p')
            ->andWhere('a.tenant = :tenant')
            ->andWhere('a.estado = :rascunho')
            ->setParameter('tenant', $tenant)
            ->setParameter('rascunho', EstadoDaAssembleia::Rascunho)
            ->orderBy('a.criadaEm', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $rascunhos;
    }

    /**
     * Para as estatísticas do Master: as assembleias PUBLICADAS e que não são simulação, de todos os escritórios
     * (arquivadas entram), da categoria pedida ou de todas. Sem filtro de escritório: quem chama exigiu o Master e
     * suspendeu o TenantFilter durante toda a leitura.
     *
     * @return list<Assembleia>
     */
    public function listarParaEstatisticasDoMaster(?CenarioDaAssembleia $categoria): array
    {
        $consulta = $this->createQueryBuilder('a')
            ->andWhere('a.estado = :publicada')->setParameter('publicada', EstadoDaAssembleia::Publicada)
            ->andWhere('a.simulacao = false')
            ->orderBy('a.criadaEm', 'DESC')->addOrderBy('a.id', 'DESC');
        if (null !== $categoria) {
            $consulta->andWhere('a.cenario = :categoria')->setParameter('categoria', $categoria);
        }
        /** @var list<Assembleia> $assembleias */
        $assembleias = $consulta->getQuery()->getResult();

        return $assembleias;
    }

    /**
     * O escritório tem assembleia em andamento: publicada e que ainda não acabou ({@see Assembleia::acabou()}). Com ela
     * o dono não desliga o Voto (spec docs/specs/multiproduto-contratacao-e-voto.md, §9, regra 7). O filtro do "acabou"
     * é no PHP: depende das pautas e do relógio, e um escritório tem poucas publicadas.
     */
    public function existeAbertaNoEscritorio(Tenant $tenant): bool
    {
        /** @var list<Assembleia> $publicadas */
        $publicadas = $this->createQueryBuilder('a')
            ->andWhere('a.tenant = :tenant')->setParameter('tenant', $tenant)
            ->andWhere('a.estado = :publicada')->setParameter('publicada', EstadoDaAssembleia::Publicada)
            ->getQuery()
            ->getResult();
        foreach ($publicadas as $assembleia) {
            if (!$assembleia->acabou()) {
                return true;
            }
        }

        return false;
    }

    /** Guarda de posse: a assembleia pelo id, só se for do escritório (senão null, e quem chama responde 404). */
    public function buscarDoEscritorio(int $id, Tenant $tenant): ?Assembleia
    {
        return $this->findOneBy(['id' => $id, 'tenant' => $tenant]);
    }

    /**
     * As assembleias do escritório com estes ids, numa consulta só (id de outro escritório não vem).
     *
     * @param list<int> $ids
     *
     * @return list<Assembleia>
     */
    public function doEscritorioPorIds(Tenant $tenant, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        /** @var list<Assembleia> $assembleias */
        $assembleias = $this->createQueryBuilder('a')
            ->andWhere('a.tenant = :tenant')
            ->andWhere('a.id IN (:ids)')
            ->setParameter('tenant', $tenant)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        return $assembleias;
    }

    /**
     * A assembleia de um documento que o BlueJus assinou (validação pública da lista de presença), de qualquer escritório. Só
     * chame com o id que veio de dentro da assinatura conferida. A rota já roda sem o filtro de escritório
     * ({@see \App\Voto\EventListener\CedulaSemTenantFilterListener}). Histórico excluído conta como não encontrada.
     */
    public function buscarPublicadaComHistorico(int $id): ?Assembleia
    {
        return $this->findOneBy(['id' => $id, 'estado' => EstadoDaAssembleia::Publicada, 'historicoExcluidoEm' => null]);
    }

    /** O código é público e globalmente único; suspende e restaura o filtro da sessão de outro escritório. */
    public function buscarPublicadaPeloCodigo(string $codigo): ?Assembleia
    {
        if (1 !== preg_match('/^[a-f0-9]{32}$/', $codigo)) {
            return null;
        }
        $filtros = $this->getEntityManager()->getFilters();
        $ligado = $filtros->isEnabled('tenant');
        if ($ligado) {
            $filtros->suspend('tenant');
        }
        try {
            // Histórico excluído: o portal trata a casca como não encontrada (sem dizer que houve exclusão).
            return $this->findOneBy(['codigoPublico' => $codigo, 'estado' => EstadoDaAssembleia::Publicada, 'historicoExcluidoEm' => null]);
        } finally {
            if ($ligado) {
                $filtros->restore('tenant');
            }
        }
    }
}
