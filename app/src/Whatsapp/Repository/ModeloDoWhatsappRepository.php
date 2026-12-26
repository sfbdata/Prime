<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Enum\SituacaoDoModelo;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Os modelos do escritório. O escritório vai explícito em toda consulta: o worker do webhook não tem sessão.
 *
 * @extends ServiceEntityRepository<ModeloDoWhatsapp>
 */
class ModeloDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ModeloDoWhatsapp::class);
    }

    /** @return list<ModeloDoWhatsapp> */
    public function doEscritorio(Tenant $tenant): array
    {
        return $this->findBy(['tenant' => $tenant], ['nome' => 'ASC', 'idioma' => 'ASC']);
    }

    /** @return list<ModeloDoWhatsapp> Os que podem ser enviados agora. */
    public function aprovados(Tenant $tenant): array
    {
        return $this->findBy(['tenant' => $tenant, 'situacao' => SituacaoDoModelo::Aprovado], ['nome' => 'ASC', 'idioma' => 'ASC']);
    }

    /** O modelo pelo id, só se for do escritório. */
    public function doEscritorioPorId(Tenant $tenant, int $id): ?ModeloDoWhatsapp
    {
        return $this->findOneBy(['tenant' => $tenant, 'id' => $id]);
    }

    public function porMetaId(Tenant $tenant, string $metaId): ?ModeloDoWhatsapp
    {
        return $this->findOneBy(['tenant' => $tenant, 'metaId' => $metaId]);
    }

    public function porNomeEIdioma(Tenant $tenant, string $nome, string $idioma): ?ModeloDoWhatsapp
    {
        return $this->findOneBy(['tenant' => $tenant, 'nome' => $nome, 'idioma' => $idioma]);
    }

    /**
     * O modelo pelo id da Meta, só nos escritórios cuja conexão é da conta `wabaId` que mandou o aviso: um aviso de
     * outra conta não muda modelo nenhum daqui. O worker não tem sessão; a conta é o filtro.
     *
     * Só a conexão conectada ou suspensa conta (as mesmas do índice único do `waba_id`): o `desconectar()` mantém o
     * `wabaId`, e a conta que passou a outro escritório não pode mexer na cópia velha dos modelos de quem desconectou
     * (auditoria de 18/12/2026, B2).
     *
     * @return list<ModeloDoWhatsapp>
     */
    public function daContaPorMetaId(string $wabaId, string $metaId): array
    {
        return $this->createQueryBuilder('m')
            ->innerJoin(ConexaoWhatsapp::class, 'c', 'WITH', 'c.tenant = m.tenant')
            ->andWhere('c.wabaId = :waba')
            ->andWhere('c.situacao IN (:ocupam)')
            ->andWhere('m.metaId = :meta')
            ->setParameter('waba', $wabaId)
            ->setParameter('ocupam', [SituacaoDaConexao::Conectada->value, SituacaoDaConexao::Suspensa->value])
            ->setParameter('meta', $metaId)
            ->getQuery()
            ->getResult();
    }
}
