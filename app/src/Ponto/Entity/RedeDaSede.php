<?php

declare(strict_types=1);

namespace App\Ponto\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\Repository\RedeDaSedeRepository;
use App\Shared\Contract\TenantAware;
use Doctrine\ORM\Mapping as ORM;

/**
 * Uma rede vista numa sede (spec `ponto-sem-gps-rede-do-escritorio.md` §3.2): a pessoa bateu o ponto pelo GPS, dentro
 * da sede, e o pedido veio desta rede, neste dia. Uma linha por escritório, sede, rede, pessoa e dia.
 *
 * A rede é o valor embaralhado do {@see \App\Ponto\Service\RedeDoPedido}: o IP puro nunca é guardado. Nenhuma
 * coordenada, precisão, navegador ou texto livre.
 *
 * Quem grava é o {@see RedeDaSedeRepository}, por DBAL e em transação própria, para a gravação nunca dar `flush()` na
 * unidade de trabalho da batida. Sai com a sede, a pessoa e o escritório (FKs `ON DELETE CASCADE`) e pela limpeza
 * diária, depois de {@see self::GUARDA_EM_DIAS} dias.
 */
#[ORM\Entity(repositoryClass: RedeDaSedeRepository::class, readOnly: true)]
#[ORM\Table(name: 'ponto_rede_da_sede')]
#[ORM\UniqueConstraint(name: 'uniq_ponto_rede_da_sede_observacao', columns: ['sede_id', 'rede', 'user_id', 'dia'])]
#[ORM\Index(name: 'idx_ponto_rede_da_sede_rede', columns: ['tenant_id', 'rede'])]
class RedeDaSede implements TenantAware
{
    /** Por quantos dias a observação vale (decisão de 08/12/2026): depois disso, a limpeza diária apaga. */
    public const GUARDA_EM_DIAS = 14;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $dia;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(name: 'tenant_id', nullable: false, onDelete: 'CASCADE')]
        private Tenant $tenant,
        #[ORM\ManyToOne(targetEntity: Sede::class)]
        #[ORM\JoinColumn(name: 'sede_id', nullable: false, onDelete: 'CASCADE')]
        private Sede $sede,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(length: 64)]
        private string $rede,
        #[ORM\Column(name: 'vista_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $vistaEm,
    ) {
        if (preg_match('/^[0-9a-f]{64}$/', $rede) !== 1) {
            throw new \InvalidArgumentException('A rede da sede é sempre o valor embaralhado, nunca o IP.');
        }
        $this->dia = $vistaEm->setTime(0, 0);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getSede(): Sede
    {
        return $this->sede;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getRede(): string
    {
        return $this->rede;
    }

    /** O dia da observação: o da chegada do pedido ao servidor (A3). */
    public function getDia(): \DateTimeImmutable
    {
        return $this->dia;
    }

    public function getVistaEm(): \DateTimeImmutable
    {
        return $this->vistaEm;
    }
}
