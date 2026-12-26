<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Repository\RegistroExportadoDoWhatsappRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * O selo de uma conversa exportada em PDF (spec whatsapp-api-oficial-1812, §4.5 e §9 O5; F51, F104, E23 do desenho).
 *
 * `codigo` (`WA-<ano>-<8 caracteres>`) é o que a pessoa digita na validação pública; `token_validacao` (64 hex de
 * `random_bytes(32)`) é o endereço do QR. `sha256` é do arquivo PDF guardado; `sha256_conteudo` é a impressão do conteúdo
 * transcrito ({@see \App\Whatsapp\Service\ImpressaoDoConteudo}), a que o PDF mostra no selo. O PDF fica no armazenamento,
 * pela chave em `arquivo_chave` ({@see \App\Whatsapp\Armazenamento\ChavesDeWhatsapp::registroExportado()}).
 */
#[ORM\Entity(repositoryClass: RegistroExportadoDoWhatsappRepository::class)]
#[ORM\Table(name: 'whatsapp_registro_exportado')]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_registro_exportado_codigo', columns: ['codigo'])]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_registro_exportado_token', columns: ['token_validacao'])]
#[ORM\Index(name: 'idx_whatsapp_registro_exportado_conversa', columns: ['tenant_id', 'conversa_id'])]
class RegistroExportadoDoWhatsapp implements TenantAware
{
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

    #[ORM\ManyToOne(targetEntity: AtendimentoDoWhatsapp::class)]
    #[ORM\JoinColumn(name: 'atendimento_id', nullable: true, onDelete: 'SET NULL')]
    private ?AtendimentoDoWhatsapp $atendimento;

    #[ORM\Column(length: 20)]
    private string $codigo;

    #[ORM\Column(name: 'token_validacao', length: 64, options: ['fixed' => true])]
    private string $tokenValidacao;

    /** Do arquivo PDF: só existe depois de gerado, junto com a chave ({@see guardarArquivo()}). */
    #[ORM\Column(length: 64, options: ['fixed' => true])]
    private string $sha256 = '';

    #[ORM\Column(name: 'sha256_conteudo', length: 64, options: ['fixed' => true])]
    private string $sha256Conteudo;

    #[ORM\Column(name: 'com_notas_internas', type: 'boolean')]
    private bool $comNotasInternas;

    /** Nome cunhado pelo storage; vazio só entre a criação e {@see guardarArquivo()}, antes de persistir. */
    #[ORM\Column(name: 'arquivo_chave', length: 255)]
    private string $arquivoChave = '';

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'emitido_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $emitidoPor;

    #[ORM\Column(name: 'emitido_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $emitidoEm;

    public function __construct(
        ConversaDoWhatsapp $conversa,
        string $codigo,
        string $tokenValidacao,
        string $sha256Conteudo,
        bool $comNotasInternas,
        User $emitidoPor,
        \DateTimeImmutable $emitidoEm,
    ) {
        $tenant = $conversa->getTenant() ?? throw new \LogicException('Conversa do WhatsApp sem escritório.');
        foreach ([$tokenValidacao, $sha256Conteudo] as $hex) {
            if (!self::ehHex64($hex)) {
                throw new \InvalidArgumentException('Token e impressões do registro têm 64 hexadecimais minúsculos.');
            }
        }
        $this->tenant = $tenant;
        $this->conversa = $conversa;
        $this->atendimento = $conversa->getAtendimentoAtual();
        $this->codigo = $codigo;
        $this->tokenValidacao = $tokenValidacao;
        $this->sha256Conteudo = $sha256Conteudo;
        $this->comNotasInternas = $comNotasInternas;
        $this->emitidoPor = $emitidoPor;
        $this->emitidoEm = $emitidoEm;
    }

    /** O PDF foi gravado: guarda o nome que o storage cunhou e o sha256 do arquivo (uma vez só). */
    public function guardarArquivo(string $chave, string $sha256): void
    {
        if ('' !== $this->arquivoChave) {
            throw new \LogicException('O registro exportado já tem arquivo.');
        }
        if ('' === $chave || !self::ehHex64($sha256)) {
            throw new \InvalidArgumentException('Chave de arquivo vazia ou sha256 inválido.');
        }
        $this->arquivoChave = $chave;
        $this->sha256 = $sha256;
    }

    private static function ehHex64(string $valor): bool
    {
        return 1 === preg_match('/^[a-f0-9]{64}$/', $valor);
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

    public function getAtendimento(): ?AtendimentoDoWhatsapp
    {
        return $this->atendimento;
    }

    public function getCodigo(): string
    {
        return $this->codigo;
    }

    public function getTokenValidacao(): string
    {
        return $this->tokenValidacao;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function getSha256Conteudo(): string
    {
        return $this->sha256Conteudo;
    }

    public function isComNotasInternas(): bool
    {
        return $this->comNotasInternas;
    }

    public function getArquivoChave(): string
    {
        return $this->arquivoChave;
    }

    public function getEmitidoPor(): ?User
    {
        return $this->emitidoPor;
    }

    public function getEmitidoEm(): \DateTimeImmutable
    {
        return $this->emitidoEm;
    }
}
