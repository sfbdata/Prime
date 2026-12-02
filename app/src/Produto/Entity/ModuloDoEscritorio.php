<?php

declare(strict_types=1);

namespace App\Produto\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Produto\Repository\ModuloDoEscritorioRepository;
use App\Shared\Contract\Auditavel;
use App\Shared\Contract\TenantAware;
use Doctrine\ORM\Mapping as ORM;

/**
 * Módulo do escritório ligado ou desligado pelo usuário primário (Configurações > Módulos do escritório, spec
 * configuracoes-m8-secoes-e-finblue §3). É a terceira trava, depois do produto contratado ({@see Contratacao}) e das
 * "Telas e recursos" do Master: só esconde dentro do que o escritório já tem, nunca libera o que as outras desligaram.
 *
 * Uma linha por escritório e módulo ({@see \App\Produto\Service\CatalogoDeModulos}). Sem linha = ligado. Religar
 * mantém a linha (com `ligado = true`) para guardar quem e quando, como o desenho mostra. Auditável: cada mudança vai
 * ao registro de auditoria do escritório.
 */
#[ORM\Entity(repositoryClass: ModuloDoEscritorioRepository::class)]
#[ORM\Table(name: 'modulo_do_escritorio')]
#[ORM\UniqueConstraint(name: 'uniq_modulo_do_escritorio_tenant_modulo', columns: ['tenant_id', 'modulo'])]
#[ORM\Index(name: 'idx_modulo_do_escritorio_alterado_por', columns: ['alterado_por_id'])]
class ModuloDoEscritorio implements Auditavel, TenantAware
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $ligado = true;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'alterado_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $alteradoPor = null;

    #[ORM\Column(name: 'alterado_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $alteradoEm;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(name: 'tenant_id', nullable: false, onDelete: 'CASCADE')]
        private Tenant $tenant,
        #[ORM\Column(length: 30)]
        private string $modulo,
    ) {
        $this->alteradoEm = new \DateTimeImmutable();
    }

    public function alterar(bool $ligado, ?User $por, \DateTimeImmutable $em): void
    {
        $this->ligado = $ligado;
        $this->alteradoPor = $por;
        $this->alteradoEm = $em;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getModulo(): string
    {
        return $this->modulo;
    }

    /** Rótulo do registro de auditoria. */
    public function getNome(): string
    {
        return 'Módulo ' . $this->modulo;
    }

    public function estaLigado(): bool
    {
        return $this->ligado;
    }

    public function getAlteradoPor(): ?User
    {
        return $this->alteradoPor;
    }

    public function getAlteradoEm(): \DateTimeImmutable
    {
        return $this->alteradoEm;
    }
}
