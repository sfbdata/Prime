<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EventoDaTrilhaDoWhatsapp>
 */
class EventoDaTrilhaDoWhatsappRepository extends ServiceEntityRepository
{
    /** Classe da trava advisory da corrente (primeiro argumento de `pg_advisory_xact_lock`; o segundo é o tenant). */
    private const CLASSE_TRAVA = 6201;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EventoDaTrilhaDoWhatsapp::class);
    }

    /**
     * O hash do último evento do escritório, com a corrente travada até o fim da transação: dois eventos ao mesmo
     * tempo (o worker e uma pessoa na tela) não podem apontar para o mesmo anterior. Exige transação aberta.
     */
    public function ultimoHashTravando(Tenant $tenant): ?string
    {
        $conexao = $this->getEntityManager()->getConnection();
        if (!$conexao->isTransactionActive()) {
            throw new \LogicException('A trilha do WhatsApp só acrescenta dentro de uma transação.');
        }
        $conexao->executeStatement('SELECT pg_advisory_xact_lock(?, ?)', [self::CLASSE_TRAVA, $tenant->getId()]);

        $hash = $conexao->fetchOne(
            'SELECT hash FROM whatsapp_trilha WHERE tenant_id = ? ORDER BY id DESC LIMIT 1',
            [$tenant->getId()],
        );

        return \is_string($hash) ? $hash : null;
    }

    /** Quantos eventos desta ação o escritório teve desde o momento (o teto dos envios de teste usa). */
    public function quantasDesde(Tenant $tenant, string $acao, \DateTimeImmutable $desde): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->andWhere('e.tenant = :tenant')
            ->andWhere('e.acao = :acao')
            ->andWhere('e.criadoEm >= :desde')
            ->setParameter('tenant', $tenant)
            ->setParameter('acao', $acao)
            ->setParameter('desde', $desde)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Se a automática já saiu para esta conversa (um contato tem uma conversa só): no mesmo atendimento, ou em qualquer
     * atendimento desde `$desde` (no máximo uma de cada tipo por contato a cada 24 horas, para um robô do outro lado
     * não entrar em laço depois do Finalizar). A conversa entra no filtro pelo índice dela; o atendimento fica nos dados.
     *
     * Primeiro olha sem trava: se já saiu, o webhook segue sem esperar ninguém. Só quando ainda não saiu (vai sair agora)
     * trava a corrente do escritório, como {@see ultimoHashTravando()}, e olha de novo: dois avisos da Meta ao mesmo
     * tempo não enxergam os dois "ainda não". Exige transação aberta.
     */
    public function enviouAutomatica(Tenant $tenant, int $conversaId, string $acao, int $atendimentoId, \DateTimeImmutable $desde): bool
    {
        $conexao = $this->getEntityManager()->getConnection();
        if (!$conexao->isTransactionActive()) {
            throw new \LogicException('A trilha do WhatsApp só é conferida dentro de uma transação.');
        }
        $sql = "SELECT 1 FROM whatsapp_trilha WHERE conversa_ref = ? AND tenant_id = ? AND acao = ? AND (dados->>'atendimento_id' = ? OR criado_em >= ?) LIMIT 1";
        $parametros = [$conversaId, $tenant->getId(), $acao, (string) $atendimentoId, $desde->format('Y-m-d H:i:s')];
        if (false !== $conexao->fetchOne($sql, $parametros)) {
            return true;
        }
        $conexao->executeStatement('SELECT pg_advisory_xact_lock(?, ?)', [self::CLASSE_TRAVA, $tenant->getId()]);

        return false !== $conexao->fetchOne($sql, $parametros);
    }

    public function salvar(EventoDaTrilhaDoWhatsapp $evento): void
    {
        $em = $this->getEntityManager();
        $em->persist($evento);
        $em->flush();
    }

    /**
     * Os eventos mais recentes do escritório (janela "Auditoria e registro de uso"), do mais novo para o mais antigo. Com
     * `$usuarioRef`, só os daquela pessoa (escopo "Meus registros").
     *
     * @return list<EventoDaTrilhaDoWhatsapp>
     */
    public function recentes(Tenant $tenant, ?int $usuarioRef, int $limite = 60): array
    {
        $qb = $this->createQueryBuilder('e')
            ->leftJoin('e.usuario', 'u')
            ->addSelect('u')
            ->andWhere('e.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('e.id', 'DESC')
            ->setMaxResults($limite);
        if (null !== $usuarioRef) {
            $qb->andWhere('e.usuarioRef = :usuario')->setParameter('usuario', $usuarioRef);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Quantos eventos o escritório tem em cada categoria (valor curto da coluna), com o mesmo filtro de pessoa.
     *
     * @return array<string, int>
     */
    public function contarPorCategoria(Tenant $tenant, ?int $usuarioRef): array
    {
        $sql = 'SELECT categoria, COUNT(*) AS total FROM whatsapp_trilha WHERE tenant_id = ?';
        $parametros = [$tenant->getId()];
        if (null !== $usuarioRef) {
            $sql .= ' AND usuario_ref = ?';
            $parametros[] = $usuarioRef;
        }
        $contagens = [];
        foreach ($this->getEntityManager()->getConnection()->fetchAllAssociative($sql . ' GROUP BY categoria', $parametros) as $linha) {
            $contagens[(string) $linha['categoria']] = (int) $linha['total'];
        }

        return $contagens;
    }

    /**
     * Confere a corrente do escritório inteira, da primeira à última linha, e devolve o id do primeiro evento que
     * não bate (o próprio hash ou o elo com o anterior), ou nulo se a corrente está íntegra.
     */
    public function primeiroEloQuebrado(Tenant $tenant): ?int
    {
        $anterior = null;
        $consulta = $this->createQueryBuilder('e')
            ->andWhere('e.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('e.id', 'ASC')
            ->getQuery();

        foreach ($consulta->toIterable() as $evento) {
            \assert($evento instanceof EventoDaTrilhaDoWhatsapp);
            if ($evento->getHashAnterior() !== $anterior || !$evento->hashConfere()) {
                return $evento->getId();
            }
            $anterior = $evento->getHash();
            $this->getEntityManager()->detach($evento);
        }

        return null;
    }
}
