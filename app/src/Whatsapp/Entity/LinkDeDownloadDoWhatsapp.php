<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Repository\LinkDeDownloadDoWhatsappRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * "Pacote com link seguro" (spec whatsapp-api-oficial-1812, §4.5): os anexos da conversa num ZIP, baixado pelo contato
 * sem login por 7 dias. O banco guarda só o sha256 do token (o token vai na mensagem e nunca volta a ser mostrado);
 * cada download conta em `downloads` e entra na trilha.
 */
#[ORM\Entity(repositoryClass: LinkDeDownloadDoWhatsappRepository::class)]
#[ORM\Table(name: 'whatsapp_link_de_download')]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_link_de_download_token', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_whatsapp_link_de_download_conversa', columns: ['tenant_id', 'conversa_id'])]
class LinkDeDownloadDoWhatsapp implements TenantAware
{
    public const DIAS_DE_VALIDADE = 7;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
    private Tenant $tenant;

    #[ORM\ManyToOne(targetEntity: ConversaDoWhatsapp::class)]
    #[ORM\JoinColumn(name: 'conversa_id', nullable: false, onDelete: 'CASCADE')]
    private ConversaDoWhatsapp $conversa;

    #[ORM\Column(name: 'token_hash', length: 64, options: ['fixed' => true])]
    private string $tokenHash;

    /** @var list<int> ids de whatsapp_anexo */
    #[ORM\Column(type: 'json')]
    private array $anexos;

    #[ORM\Column(name: 'expira_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $expiraEm;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'criado_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $criadoPor;

    #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $criadoEm;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $downloads = 0;

    /** @param list<int> $anexos */
    public function __construct(ConversaDoWhatsapp $conversa, string $token, array $anexos, User $criadoPor, \DateTimeImmutable $agora)
    {
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $token)) {
            throw new \InvalidArgumentException('O token do pacote tem 64 hexadecimais minúsculos.');
        }
        if ([] === $anexos) {
            throw new \InvalidArgumentException('O pacote precisa de pelo menos um arquivo.');
        }
        $this->tenant = $conversa->getTenant() ?? throw new \LogicException('Conversa do WhatsApp sem escritório.');
        $this->conversa = $conversa;
        $this->tokenHash = self::hashDo($token);
        $this->anexos = array_map('intval', $anexos);
        $this->criadoPor = $criadoPor;
        $this->criadoEm = $agora;
        $this->expiraEm = $agora->modify('+' . self::DIAS_DE_VALIDADE . ' days');
    }

    /** O que o banco guarda e por onde o link é achado: sha256 hex do token. */
    public static function hashDo(string $token): string
    {
        return hash('sha256', $token);
    }

    public function expirouEm(\DateTimeImmutable $agora): bool
    {
        return $agora >= $this->expiraEm;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function getConversa(): ConversaDoWhatsapp
    {
        return $this->conversa;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    /** @return list<int> */
    public function getAnexos(): array
    {
        return $this->anexos;
    }

    public function getExpiraEm(): \DateTimeImmutable
    {
        return $this->expiraEm;
    }

    public function getCriadoPor(): ?User
    {
        return $this->criadoPor;
    }

    public function getCriadoEm(): \DateTimeImmutable
    {
        return $this->criadoEm;
    }

    public function getDownloads(): int
    {
        return $this->downloads;
    }
}
