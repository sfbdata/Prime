<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Enum\OrigemDoConsentimento;
use App\Whatsapp\Enum\TipoDeConsentimento;
use Doctrine\ORM\Mapping as ORM;

/**
 * Um registro de consentimento do contato: quando foi dado ou retirado, por onde e por quem (a prova da LGPD e da
 * política da Meta para mensagem ativa). Só se cria; a situação atual fica em `ContatoDoWhatsapp::consentimento`.
 * As telas que gravam aqui são do PR 3.x; o 2.1 cria a tabela.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'whatsapp_consentimento')]
#[ORM\Index(name: 'idx_whatsapp_consentimento_contato', columns: ['contato_id'])]
class ConsentimentoDoWhatsapp implements TenantAware
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
        private Tenant $tenant,
        #[ORM\ManyToOne(targetEntity: ContatoDoWhatsapp::class)]
        #[ORM\JoinColumn(name: 'contato_id', nullable: false, onDelete: 'CASCADE')]
        private ContatoDoWhatsapp $contato,
        #[ORM\Column(length: 10, enumType: TipoDeConsentimento::class)]
        private TipoDeConsentimento $tipo,
        #[ORM\Column(length: 20, enumType: OrigemDoConsentimento::class)]
        private OrigemDoConsentimento $origem,
        #[ORM\Column(name: 'registrado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $registradoEm,
        #[ORM\Column(name: 'texto_da_declaracao', type: 'text', nullable: true)]
        private ?string $textoDaDeclaracao = null,
        #[ORM\Column(name: 'importacao_chave', length: 255, nullable: true)]
        private ?string $importacaoChave = null,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'registrado_por_id', nullable: true, onDelete: 'SET NULL')]
        private ?User $registradoPor = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function getContato(): ContatoDoWhatsapp
    {
        return $this->contato;
    }

    public function getTipo(): TipoDeConsentimento
    {
        return $this->tipo;
    }

    public function getOrigem(): OrigemDoConsentimento
    {
        return $this->origem;
    }

    public function getRegistradoEm(): \DateTimeImmutable
    {
        return $this->registradoEm;
    }

    public function getTextoDaDeclaracao(): ?string
    {
        return $this->textoDaDeclaracao;
    }

    public function getImportacaoChave(): ?string
    {
        return $this->importacaoChave;
    }

    public function getRegistradoPor(): ?User
    {
        return $this->registradoPor;
    }
}
