<?php

declare(strict_types=1);

namespace App\Ponto\Repository;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\CadastroFacialDoPonto;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * O cadastro facial por pessoa e escritório (M19.1). Toda consulta recebe o escritório E a pessoa: nenhuma lê o
 * cadastro de outra pessoa nem de outro escritório, e nenhuma busca por id.
 *
 * @extends ServiceEntityRepository<CadastroFacialDoPonto>
 */
// Não-final: o teste do UseCase mocka o repositório do domínio (skill criar-repository).
class CadastroFacialDoPontoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CadastroFacialDoPonto::class);
    }

    /** O cadastro da pessoa no escritório, ou null (ainda não decidiu, ou excluiu). Só leitura. */
    public function daPessoa(Tenant $escritorio, User $pessoa): ?CadastroFacialDoPonto
    {
        $resultado = $this->consultaDaPessoa($escritorio, $pessoa)->getQuery()->getOneOrNullResult();

        return $resultado instanceof CadastroFacialDoPonto ? $resultado : null;
    }

    /**
     * O mesmo cadastro, travado até o fim da transação e relido do banco. Só dentro de uma transação: autorizar,
     * recusar, excluir e gravar o template da mesma pessoa no mesmo escritório esperam um pelo outro, e nenhum grava o
     * template em cima de uma recusa que acabou de entrar.
     *
     * Primeiro a trava consultiva da dupla (escritório, pessoa), que vale também quando a linha ainda não existe: sem
     * ela, dois primeiros cliques ao mesmo tempo bateriam em `uniq_ponto_cadastro_facial_pessoa` (e o erro fecharia o
     * EntityManager). A chave é de 64 bits (`hashtextextended`), outro espaço que o da trava de dois inteiros da trilha
     * do Ponto, que vem depois. Depois, SELECT ... FOR UPDATE na linha.
     */
    public function daPessoaTravado(Tenant $escritorio, User $pessoa): ?CadastroFacialDoPonto
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'SELECT pg_advisory_xact_lock(hashtextextended(:chave, 0))',
            ['chave' => sprintf('ponto_cadastro_facial:%d:%d', $escritorio->getId() ?? 0, $pessoa->getId() ?? 0)],
        );
        $resultado = $this->consultaDaPessoa($escritorio, $pessoa)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $resultado instanceof CadastroFacialDoPonto ? $resultado : null;
    }

    public function salvar(CadastroFacialDoPonto $cadastro, bool $flush = false): void
    {
        $this->getEntityManager()->persist($cadastro);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /** Apaga a linha (com o template) na hora. */
    public function remover(CadastroFacialDoPonto $cadastro, bool $flush = false): void
    {
        $this->getEntityManager()->remove($cadastro);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    private function consultaDaPessoa(Tenant $escritorio, User $pessoa): QueryBuilder
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.tenant = :escritorio')
            ->andWhere('c.user = :pessoa')
            ->setParameter('escritorio', $escritorio)
            ->setParameter('pessoa', $pessoa);
    }
}
