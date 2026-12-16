<?php

declare(strict_types=1);

namespace App\Integracao\Repository;

use App\Entity\Tenant\Tenant;
use App\Integracao\Entity\IntegracaoFinblue;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * O vínculo de cada escritório com o FinBlue. A busca pelo escritório é da tela (sessão do primário); as buscas pelo
 * resumo do código e do token são da API do FinBlue, em que o escritório ainda não é conhecido: é a linha achada que
 * o diz, e quem chama confere o resumo de novo com `hash_equals` ({@see IntegracaoFinblue::tokenConfere()}).
 *
 * @extends ServiceEntityRepository<IntegracaoFinblue>
 */
class IntegracaoFinblueRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, IntegracaoFinblue::class);
    }

    public function doEscritorio(Tenant $tenant): ?IntegracaoFinblue
    {
        return $this->findOneBy(['tenant' => $tenant]);
    }

    /**
     * A linha do código, travada até o fim da transação (`SELECT ... FOR UPDATE`): duas trocas do mesmo código ao mesmo
     * tempo não geram dois tokens. Exige transação aberta.
     */
    public function porCodigoParaTrocar(string $resumo): ?IntegracaoFinblue
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.codigoResumo = :resumo')
            ->setParameter('resumo', $resumo)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();
    }

    /**
     * A linha do escritório como está no banco agora, travada até o fim da transação: quem responde "Enviar ao FinBlue?"
     * não pode cruzar com um vínculo novo, que apaga as respostas e pode ser de outra conta. Exige transação aberta.
     */
    public function doEscritorioParaResponder(Tenant $tenant): ?IntegracaoFinblue
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    public function porToken(string $resumo): ?IntegracaoFinblue
    {
        return $this->findOneBy(['tokenResumo' => $resumo]);
    }

    public function existeCodigo(string $resumo): bool
    {
        return $this->count(['codigoResumo' => $resumo]) > 0;
    }

    /**
     * As últimas linhas do registro de auditoria desta integração, da mais nova para a mais antiga, com o nome de quem
     * agiu (nulo quando foi o FinBlue, sem pessoa). SQL cru: o escritório vai explícito. Filtra pela classe e pelo
     * escritório, não pelo id: a linha da criação sai com `entity_id` nulo (o id nasce no INSERT, depois do onFlush da
     * auditoria), e o escritório tem uma integração só (índice único), que nunca é apagada.
     *
     * @return list<array{changes: ?string, created_at: string, actor: ?string}>
     */
    public function linhasDaAuditoria(IntegracaoFinblue $integracao, int $maximo): array
    {
        /** @var list<array{changes: ?string, created_at: string, actor: ?string}> */
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT a.changes, a.created_at, u.full_name AS actor
               FROM audit_log a
               LEFT JOIN "user" u ON u.id = a.actor_user_id
              WHERE a.entity_class = :classe AND a.tenant_id = :tenant
              ORDER BY a.created_at DESC, a.id DESC
              LIMIT ' . max(1, $maximo),
            ['classe' => IntegracaoFinblue::class, 'tenant' => $integracao->getTenant()->getId()],
        );
    }

    /**
     * Uma transação em volta da troca do código (a trava de {@see porCodigoParaTrocar()} só vale dentro dela). Na
     * conexão, e não no `wrapInTransaction` do EntityManager: o código errado é o caso comum, e aquele fecharia o
     * EntityManager a cada recusa. Quem grava dá o próprio `flush` dentro da ação.
     *
     * @template T
     *
     * @param callable(): T $acao
     *
     * @return T
     */
    public function emTransacao(callable $acao): mixed
    {
        $conexao = $this->getEntityManager()->getConnection();
        $conexao->beginTransaction();
        try {
            $resultado = $acao();
            $conexao->commit();

            return $resultado;
        } catch (\Throwable $erro) {
            $conexao->rollBack();

            throw $erro;
        }
    }

    public function salvar(IntegracaoFinblue $integracao, bool $flush = false): void
    {
        $this->getEntityManager()->persist($integracao);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
