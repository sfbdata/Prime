<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ContatoDoWhatsapp>
 */
class ContatoDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ContatoDoWhatsapp::class);
    }

    /**
     * O contato do escritório pelo telefone ou, sem ele, pelo BSUID. O escritório vai explícito na consulta: o worker
     * roda sem sessão e o filtro de tenant está desligado.
     */
    public function doEscritorio(Tenant $tenant, ?string $telefoneE164, ?string $bsuid): ?ContatoDoWhatsapp
    {
        foreach (['telefoneE164' => $telefoneE164, 'bsuid' => $bsuid] as $campo => $valor) {
            if (null === $valor || '' === $valor) {
                continue;
            }
            $contato = $this->findOneBy(['tenant' => $tenant, $campo => $valor]);
            if (null !== $contato) {
                return $contato;
            }
        }

        return null;
    }

    /** Pelo id, só se for do escritório (o worker e o caso de uso não contam com o filtro de tenant). */
    public function doEscritorioPorId(Tenant $tenant, int $id): ?ContatoDoWhatsapp
    {
        return $this->findOneBy(['tenant' => $tenant, 'id' => $id]);
    }
}
