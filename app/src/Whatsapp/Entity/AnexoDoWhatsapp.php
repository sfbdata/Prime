<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use Doctrine\ORM\Mapping as ORM;

/**
 * O arquivo de uma mensagem. Nasce `baixando` com o id da mídia na Meta (o endereço de download vale 5 minutos, o id
 * permite pedir outro) e fica `disponivel` quando o worker o guarda no armazenamento, com o tipo medido pelo conteúdo.
 * `chave` é o nome cunhado pelo storage, lido pela `ChavesDeWhatsapp`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'whatsapp_anexo')]
#[ORM\Index(name: 'idx_whatsapp_anexo_mensagem', columns: ['mensagem_id'])]
#[ORM\Index(name: 'idx_whatsapp_anexo_tenant', columns: ['tenant_id'])]
class AnexoDoWhatsapp implements TenantAware
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $chave = null;

    #[ORM\Column(name: 'tamanho_bytes', type: 'bigint', nullable: true)]
    private ?int $tamanhoBytes = null;

    #[ORM\Column(length: 64, nullable: true, options: ['fixed' => true])]
    private ?string $sha256 = null;

    #[ORM\Column(length: 12, enumType: SituacaoDoAnexo::class)]
    private SituacaoDoAnexo $situacao = SituacaoDoAnexo::Baixando;

    #[ORM\Column(name: 'apagado_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $apagadoEm = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'apagado_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $apagadoPor = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
        private Tenant $tenant,
        #[ORM\ManyToOne(targetEntity: MensagemDoWhatsapp::class)]
        #[ORM\JoinColumn(name: 'mensagem_id', nullable: false, onDelete: 'CASCADE')]
        private MensagemDoWhatsapp $mensagem,
        #[ORM\Column(name: 'media_id_meta', length: 64, nullable: true)]
        private ?string $mediaIdMeta,
        /** O tipo que a Meta declarou; o worker troca pelo medido no conteúdo. */
        #[ORM\Column(length: 100)]
        private string $mime,
        #[ORM\Column(name: 'nome_original', length: 255, nullable: true)]
        private ?string $nomeOriginal = null,
    ) {
        if ($mensagem->getTenant() !== $tenant) {
            throw new \InvalidArgumentException('A mensagem é de outro escritório.');
        }
    }

    /** O arquivo foi guardado: a chave, o tamanho e o tipo vêm do que o storage MEDIU, não do que a Meta disse. */
    public function disponibilizar(string $chave, int $tamanhoBytes, string $mime, string $sha256): void
    {
        $this->chave = $chave;
        $this->tamanhoBytes = $tamanhoBytes;
        $this->mime = mb_substr($mime, 0, 100);
        $this->sha256 = $sha256;
        $this->situacao = SituacaoDoAnexo::Disponivel;
    }

    /** Não deu para baixar ou o arquivo foi recusado (tipo perigoso, grande demais, hash diferente do da Meta). */
    public function falhar(): void
    {
        $this->situacao = SituacaoDoAnexo::Falha;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function getMensagem(): MensagemDoWhatsapp
    {
        return $this->mensagem;
    }

    public function getMediaIdMeta(): ?string
    {
        return $this->mediaIdMeta;
    }

    public function getChave(): ?string
    {
        return $this->chave;
    }

    public function getNomeOriginal(): ?string
    {
        return $this->nomeOriginal;
    }

    public function getMime(): string
    {
        return $this->mime;
    }

    public function getTamanhoBytes(): ?int
    {
        return $this->tamanhoBytes;
    }

    public function getSha256(): ?string
    {
        return $this->sha256;
    }

    public function getSituacao(): SituacaoDoAnexo
    {
        return $this->situacao;
    }

    public function getApagadoEm(): ?\DateTimeImmutable
    {
        return $this->apagadoEm;
    }

    public function getApagadoPor(): ?User
    {
        return $this->apagadoPor;
    }
}
