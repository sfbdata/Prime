<?php

declare(strict_types=1);

namespace App\Contribua\Repository;

use App\Contribua\Entity\AssinaturaDeEspaco;
use App\Contribua\Enum\FormaDePagamentoDoEspaco;
use App\Contribua\Gateway\SituacaoDaAssinatura;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Assinaturas de espaço. A entidade é TenantAware: na tela do escritório o filtro de tenant já restringe.
 * O webhook e a conciliação rodam sem usuário (filtro desligado) e por isso todas as consultas daqui
 * filtram o tenant explicitamente quando recebem um; a lista do Master passa pela `VisaoDoMaster`.
 *
 * @extends ServiceEntityRepository<AssinaturaDeEspaco>
 */
class AssinaturaDeEspacoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AssinaturaDeEspaco::class);
    }

    public function salvar(AssinaturaDeEspaco $assinatura, bool $flush = false): void
    {
        $this->getEntityManager()->persist($assinatura);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remover(AssinaturaDeEspaco $assinatura, bool $flush = false): void
    {
        $this->getEntityManager()->remove($assinatura);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function doEscritorio(int $tenantId, int $id): ?AssinaturaDeEspaco
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.id = :id')->setParameter('id', $id)
            ->andWhere('IDENTITY(a.tenant) = :tenant')->setParameter('tenant', $tenantId)
            ->getQuery()->getOneOrNullResult();
    }

    /** @return list<AssinaturaDeEspaco> as do escritório, da mais nova para a mais antiga */
    public function doTenant(int $tenantId): array
    {
        return $this->createQueryBuilder('a')
            ->join('a.plano', 'p')->addSelect('p')
            ->andWhere('IDENTITY(a.tenant) = :tenant')->setParameter('tenant', $tenantId)
            ->orderBy('a.criadaEm', 'DESC')->addOrderBy('a.id', 'DESC')
            ->getQuery()->getResult();
    }

    public function porIdNoGateway(string $gateway, string $idDaAssinatura): ?AssinaturaDeEspaco
    {
        return $this->findOneBy(['gateway' => $gateway, 'idDaAssinatura' => $idDaAssinatura]);
    }

    /**
     * O pedido que abriu este checkout no gateway (o id que `iniciar` devolveu), em qualquer situação: quem
     * chama decide se ele ainda pode receber a assinatura. Sem filtro de tenant de propósito, como o
     * `porIdNoGateway`: o id do checkout é do gateway e o pedido achado traz o próprio escritório.
     */
    public function porIdDoCheckout(string $gateway, string $idDoCheckout): ?AssinaturaDeEspaco
    {
        return $this->findOneBy(['gateway' => $gateway, 'idDoCheckout' => $idDoCheckout]);
    }

    /**
     * Os pedidos ainda sem assinatura ligada, do mais novo para o mais antigo: é a eles que um aviso de
     * "assinatura criada" se prende quando o gateway não diz o checkout de origem, só a referência. Inclui o
     * pedido que o Master confirmou à mão antes do aviso chegar (Ativa sem assinatura ligada).
     *
     * @return list<AssinaturaDeEspaco>
     */
    public function semAssinaturaNoGateway(int $tenantId, string $gateway): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('IDENTITY(a.tenant) = :tenant')->setParameter('tenant', $tenantId)
            ->andWhere('a.gateway = :gateway')->setParameter('gateway', $gateway)
            ->andWhere('a.idDaAssinatura IS NULL')
            ->andWhere('a.situacao IN (:abertas)')->setParameter('abertas', [SituacaoDaAssinatura::Aguardando, SituacaoDaAssinatura::Ativa])
            ->orderBy('a.criadaEm', 'DESC')->addOrderBy('a.id', 'DESC')
            ->getQuery()->getResult();
    }

    /**
     * O que a conciliação reconsulta: tudo que tem assinatura no gateway e ainda pode mudar.
     *
     * @return list<AssinaturaDeEspaco>
     */
    public function paraConciliar(): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.idDaAssinatura IS NOT NULL')
            ->andWhere('a.situacao IN (:abertas)')
            ->setParameter('abertas', [SituacaoDaAssinatura::Aguardando, SituacaoDaAssinatura::Ativa, SituacaoDaAssinatura::Inadimplente])
            // A mais antiga revista primeiro, sempre na mesma ordem.
            ->orderBy('a.atualizadaEm', 'ASC')->addOrderBy('a.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * Os Pix recorrentes ligados ao gateway, ainda sem pagamento, criados até `$limite` (o tempo limite já passou):
     * a conciliação os encerra. Os mais antigos primeiro, sempre na mesma ordem.
     *
     * @return list<AssinaturaDeEspaco>
     */
    public function pixAguardandoCriadosAte(\DateTimeImmutable $limite): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.formaDePagamento = :pix')->setParameter('pix', FormaDePagamentoDoEspaco::Pix)
            ->andWhere('a.situacao = :aguardando')->setParameter('aguardando', SituacaoDaAssinatura::Aguardando)
            ->andWhere('a.idDaAssinatura IS NOT NULL')
            ->andWhere('a.criadaEm <= :limite')->setParameter('limite', $limite)
            ->orderBy('a.criadaEm', 'ASC')->addOrderBy('a.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * Assinaturas ainda vivas de escritórios excluídos (soft delete, quarentena de 365 dias): o gateway
     * seguiria cobrando o cartão durante a quarentena inteira.
     *
     * @return list<AssinaturaDeEspaco>
     */
    public function vivasDeEscritoriosExcluidos(): array
    {
        return $this->createQueryBuilder('a')
            ->join('a.tenant', 't')->addSelect('t')
            ->andWhere('t.excluidoEm IS NOT NULL')
            ->andWhere('a.situacao IN (:vivas)')
            ->setParameter('vivas', [SituacaoDaAssinatura::Aguardando, SituacaoDaAssinatura::Ativa, SituacaoDaAssinatura::Inadimplente])
            ->getQuery()->getResult();
    }

    /** @return list<int> escritórios com alguma assinatura que já valeu (para revisar o plano vigente) */
    public function escritoriosComAssinaturaPaga(): array
    {
        $linhas = $this->createQueryBuilder('a')
            ->select('DISTINCT IDENTITY(a.tenant) AS tenant')
            ->andWhere('a.pagaAte IS NOT NULL')
            ->getQuery()->getScalarResult();

        return array_map(static fn (array $linha): int => (int) $linha['tenant'], $linhas);
    }

    /**
     * As assinaturas pagas que ainda podem valer: Ativa ou Inadimplente (cobrança recusada, em carência), da
     * mais nova para a mais antiga. Quem chama decide se cada uma vale hoje (`vigenteEm`). Para o filtro
     * "Pagantes" do Painel do Master, que a chama pela `VisaoDoMaster` (todos os escritórios).
     *
     * @return list<AssinaturaDeEspaco>
     */
    public function pagasQuePodemValer(): array
    {
        return $this->createQueryBuilder('a')
            ->join('a.plano', 'p')->addSelect('p')
            ->andWhere('a.situacao IN (:pagas)')
            ->setParameter('pagas', [SituacaoDaAssinatura::Ativa, SituacaoDaAssinatura::Inadimplente])
            ->andWhere('a.pagaAte IS NOT NULL')
            ->orderBy('a.criadaEm', 'DESC')->addOrderBy('a.id', 'DESC')
            ->getQuery()->getResult();
    }

    /** @return list<AssinaturaDeEspaco> os últimos pedidos de todos os escritórios (modal do Master) */
    public function ultimos(int $quantos): array
    {
        return $this->createQueryBuilder('a')
            ->join('a.plano', 'p')->addSelect('p')
            ->join('a.tenant', 't')->addSelect('t')
            ->orderBy('a.criadaEm', 'DESC')->addOrderBy('a.id', 'DESC')
            ->setMaxResults($quantos)
            ->getQuery()->getResult();
    }
}
