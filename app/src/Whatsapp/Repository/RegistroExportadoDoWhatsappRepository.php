<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\RegistroExportadoDoWhatsapp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Os registros exportados. `porCodigo` e `porTokenDeValidacao` servem à validação pública (sem login, sem escritório na
 * sessão: o código e o token são únicos no banco inteiro); quem baixa o PDF passa por `doEscritorio`.
 *
 * @extends ServiceEntityRepository<RegistroExportadoDoWhatsapp>
 */
class RegistroExportadoDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RegistroExportadoDoWhatsapp::class);
    }

    public function porCodigo(string $codigo): ?RegistroExportadoDoWhatsapp
    {
        return $this->findOneBy(['codigo' => $codigo]);
    }

    public function porTokenDeValidacao(string $token): ?RegistroExportadoDoWhatsapp
    {
        return $this->findOneBy(['tokenValidacao' => $token]);
    }

    /** O registro pelo id, só se for do escritório. */
    public function doEscritorio(Tenant $tenant, int $id): ?RegistroExportadoDoWhatsapp
    {
        return $this->findOneBy(['id' => $id, 'tenant' => $tenant]);
    }

    /** Conferido sem filtro de escritório: o código é único no banco inteiro. */
    public function existeCodigo(string $codigo): bool
    {
        return false !== $this->getEntityManager()->getConnection()
            ->fetchOne('SELECT 1 FROM whatsapp_registro_exportado WHERE codigo = ?', [$codigo]);
    }

    public function salvar(RegistroExportadoDoWhatsapp $registro, bool $flush = false): void
    {
        $this->getEntityManager()->persist($registro);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
