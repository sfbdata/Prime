<?php

declare(strict_types=1);

namespace App\Voto\Repository;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\Entity\MensagemDaMesa;
use App\Voto\Entity\UnidadeDaAssembleia;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Mensagens do Canal com a mesa. Toda busca filtra pelo escritório (o link do morador roda com o TenantFilter
 * desligado: aqui o filtro é explícito).
 *
 * @extends ServiceEntityRepository<MensagemDaMesa>
 */
class MensagemDaMesaRepository extends ServiceEntityRepository
{
    public const LIMITE_DO_CANAL = 200;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MensagemDaMesa::class);
    }

    public function salvar(MensagemDaMesa $entidade, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entidade);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /** Quantas mensagens a unidade já mandou nesta assembleia (o limite é por unidade e por assembleia). */
    public function contarDaUnidade(UnidadeDaAssembleia $unidade): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('m.unidade = :unidade AND m.assembleia = :assembleia AND m.tenant = :tenant')
            ->setParameter('unidade', $unidade)
            ->setParameter('assembleia', $unidade->getAssembleia())
            ->setParameter('tenant', $unidade->getTenant())
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * As mensagens da própria unidade (o morador só vê as dele), da mais recente para a mais antiga.
     *
     * @return list<MensagemDaMesa>
     */
    public function daUnidade(UnidadeDaAssembleia $unidade): array
    {
        /** @var list<MensagemDaMesa> $lista */
        $lista = $this->createQueryBuilder('m')
            ->addSelect('p')
            ->leftJoin('m.pauta', 'p')
            ->andWhere('m.unidade = :unidade AND m.assembleia = :assembleia AND m.tenant = :tenant')
            ->setParameter('unidade', $unidade)
            ->setParameter('assembleia', $unidade->getAssembleia())
            ->setParameter('tenant', $unidade->getTenant())
            ->orderBy('m.criadaEm', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $lista;
    }

    /**
     * As mensagens que a pessoa vê no cartão, da mais recente para a mais antiga, até {@see LIMITE_DO_CANAL}: todas as
     * das assembleias que ela conduz e, nas outras, só as que ela escreveu ou que foram encaminhadas a ela. O recorte
     * vem na consulta, antes do limite (a pessoa nunca perde a própria mensagem para as dos outros).
     *
     * @param list<int> $conduz  assembleias em que a pessoa tem o nível Editar
     * @param list<int> $outras  as demais assembleias do canal dela
     *
     * @return list<MensagemDaMesa>
     */
    public function doCanal(Tenant $tenant, User $pessoa, array $conduz, array $outras): array
    {
        $consulta = $this->recorteDoCanal($tenant, $pessoa, $conduz, $outras);
        if (null === $consulta) {
            return [];
        }

        /** @var list<MensagemDaMesa> $lista */
        $lista = $consulta
            ->addSelect('p', 'a')
            ->leftJoin('m.pauta', 'p')
            ->orderBy('m.criadaEm', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults(self::LIMITE_DO_CANAL)
            ->getQuery()
            ->getResult();

        return $lista;
    }

    /**
     * Quantas mensagens do mesmo recorte de {@see doCanal()} ainda esperam resposta, sem o limite da lista (o selo do
     * cartão conta todas).
     *
     * @param list<int> $conduz
     * @param list<int> $outras
     */
    public function aguardandoNoCanal(Tenant $tenant, User $pessoa, array $conduz, array $outras): int
    {
        $consulta = $this->recorteDoCanal($tenant, $pessoa, $conduz, $outras);

        return null === $consulta ? 0 : (int) $consulta
            ->select('COUNT(m.id)')
            ->andWhere('m.resposta IS NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param list<int> $conduz
     * @param list<int> $outras
     */
    private function recorteDoCanal(Tenant $tenant, User $pessoa, array $conduz, array $outras): ?QueryBuilder
    {
        $consulta = $this->createQueryBuilder('m')
            ->join('m.assembleia', 'a')
            ->andWhere('m.tenant = :tenant')
            ->setParameter('tenant', $tenant);
        $ou = $consulta->expr()->orX();
        if ([] !== $conduz) {
            $ou->add('a.id IN (:conduz)');
            $consulta->setParameter('conduz', $conduz);
        }
        if ([] !== $outras) {
            $ou->add('a.id IN (:outras) AND (m.autor = :pessoa OR m.encaminhadaPara = :pessoa)');
            $consulta->setParameter('outras', $outras)->setParameter('pessoa', $pessoa);
        }

        return 0 === $ou->count() ? null : $consulta->andWhere($ou);
    }

    /** A mensagem do escritório, travada (SELECT ... FOR UPDATE) para responder e encaminhar sem corrida. */
    public function buscarDoEscritorioTravada(int $id, Tenant $tenant): ?MensagemDaMesa
    {
        $mensagem = $this->createQueryBuilder('m')
            ->andWhere('m.id = :id AND m.tenant = :tenant')
            ->setParameter('id', $id)
            ->setParameter('tenant', $tenant)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $mensagem instanceof MensagemDaMesa ? $mensagem : null;
    }
}
