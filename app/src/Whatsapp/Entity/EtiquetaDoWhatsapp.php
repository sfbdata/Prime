<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\Auditavel;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Exception\DadoInvalidoNoWhatsappException;
use App\Whatsapp\Repository\EtiquetaDoWhatsappRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Etiqueta das conversas do escritório (C23 do desenho, "+ Criar etiqueta"; spec whatsapp-api-oficial-1812, §4.3).
 * O nome é único no escritório sem diferença de maiúscula: o índice único funcional `(tenant_id, lower(nome))` vem da
 * migration Version20261218155000, por SQL cru, porque o Doctrine não mapeia índice funcional.
 */
#[ORM\Entity(repositoryClass: EtiquetaDoWhatsappRepository::class)]
#[ORM\Table(name: 'whatsapp_etiqueta')]
class EtiquetaDoWhatsapp implements TenantAware, Auditavel
{
    public const TAMANHO_DO_NOME = 40;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(length: self::TAMANHO_DO_NOME)]
    private string $nome;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
        private Tenant $tenant,
        string $nome,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'criada_por_id', nullable: true, onDelete: 'SET NULL')]
        private ?User $criadaPor,
        #[ORM\Column(name: 'criada_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $criadaEm,
    ) {
        $this->nome = self::normalizarNome($nome);
    }

    /**
     * O nome sem espaço nas pontas, de 1 a 40 caracteres.
     *
     * @throws DadoInvalidoNoWhatsappException
     */
    public static function normalizarNome(string $nome): string
    {
        $limpo = trim($nome);
        $tamanho = mb_strlen($limpo);
        if ($tamanho < 1 || $tamanho > self::TAMANHO_DO_NOME) {
            throw new DadoInvalidoNoWhatsappException('whatsapp.recusa.etiqueta_nome');
        }

        return $limpo;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function getNome(): string
    {
        return $this->nome;
    }

    public function getCriadaPor(): ?User
    {
        return $this->criadaPor;
    }

    public function getCriadaEm(): \DateTimeImmutable
    {
        return $this->criadaEm;
    }
}
