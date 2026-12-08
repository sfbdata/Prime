<?php

declare(strict_types=1);

namespace App\Ponto\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Enum\MotivoDaRecusaDeGps;
use App\Ponto\Repository\BatidaRecusadaRepository;
use App\Shared\Contract\TenantAware;
use Doctrine\ORM\Mapping as ORM;

/**
 * Uma batida recusada por GPS (spec `ponto-recusas-de-gps.md`): a pessoa, o escritório, a hora em que o pedido chegou
 * ao servidor, o motivo e a precisão do GPS. Nenhuma coordenada, sede, distância, IP ou texto livre.
 *
 * A linha nunca muda depois de gravada (`readOnly`). Quem grava é o {@see BatidaRecusadaRepository}, por DBAL e em
 * transação própria, para a gravação nunca dar `flush()` na unidade de trabalho da batida nem fechar o EntityManager
 * se o banco recusar a linha. Sai com a pessoa e com o escritório (FKs `ON DELETE CASCADE`).
 */
#[ORM\Entity(repositoryClass: BatidaRecusadaRepository::class, readOnly: true)]
#[ORM\Table(name: 'ponto_batida_recusada')]
#[ORM\Index(name: 'idx_ponto_batida_recusada_ocorrida', columns: ['tenant_id', 'ocorrida_em'])]
class BatidaRecusada implements TenantAware
{
    /** O maior número que cabe em `precisao_gps` (NUMERIC(10, 2)), o mesmo tipo da precisão da batida gravada. */
    public const PRECISAO_MAXIMA = 99999999.99;

    /** Quanto tempo a linha fica guardada (spec §10.1, G1): depois disso, a limpeza diária apaga. */
    public const GUARDA_EM_MESES = 12;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'precisao_gps', type: 'decimal', precision: 10, scale: 2, nullable: true)]
    private ?string $precisaoGps;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(name: 'tenant_id', nullable: false, onDelete: 'CASCADE')]
        private Tenant $tenant,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(name: 'ocorrida_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $ocorridaEm,
        #[ORM\Column(length: 30, enumType: MotivoDaRecusaDeGps::class)]
        private MotivoDaRecusaDeGps $motivo,
        ?float $precisaoGps,
    ) {
        $this->precisaoGps = self::precisaoGravavel($precisaoGps);
    }

    /**
     * R9: a precisão entra só quando é um número finito maior que zero que cabe na coluna, com duas casas; qualquer
     * outra (ausente, zero, negativa, infinita, NaN, grande demais) fica nula. A conferência é sobre o valor já
     * arredondado: 0,004 viraria "0.00", que não é maior que zero.
     */
    private static function precisaoGravavel(?float $precisao): ?string
    {
        if ($precisao === null || !is_finite($precisao) || round($precisao, 2) <= 0 || round($precisao, 2) > self::PRECISAO_MAXIMA) {
            return null;
        }

        return number_format(round($precisao, 2), 2, '.', '');
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getOcorridaEm(): \DateTimeImmutable
    {
        return $this->ocorridaEm;
    }

    public function getMotivo(): MotivoDaRecusaDeGps
    {
        return $this->motivo;
    }

    /** Em metros, com duas casas, ou nula. */
    public function getPrecisaoGps(): ?string
    {
        return $this->precisaoGps;
    }
}
