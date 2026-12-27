<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Cliente\Entity\Cliente;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\TenantAware;
use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Enum\SituacaoDoConsentimento;
use App\Whatsapp\Enum\TipoDeConsentimento;
use App\Whatsapp\Repository\ContatoDoWhatsappRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Uma pessoa com quem o escritório conversa pelo WhatsApp. É achada pelo telefone (E.164, só dígitos) ou pelo
 * identificador de usuário da Meta (BSUID), um por escritório; ao menos um dos dois existe.
 *
 * Não é `Auditavel` de propósito: o `audit_log` sobrevive à purga do escritório e copiaria o nome e o telefone. O que
 * acontece com o contato vai para a trilha do WhatsApp, que sai junto com o escritório.
 */
#[ORM\Entity(repositoryClass: ContatoDoWhatsappRepository::class)]
#[ORM\Table(name: 'whatsapp_contato')]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_contato_telefone', columns: ['tenant_id', 'telefone_e164'])]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_contato_bsuid', columns: ['tenant_id', 'bsuid'])]
#[ORM\Index(name: 'idx_whatsapp_contato_cliente', columns: ['cliente_id'])]
class ContatoDoWhatsapp implements TenantAware
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
    private Tenant $tenant;

    /** Só dígitos, com o código do país (`5561999998888`). */
    #[ORM\Column(name: 'telefone_e164', length: 16, nullable: true)]
    private ?string $telefoneE164;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $bsuid;

    /** O nome que o escritório deu. Vazio: a tela usa o do WhatsApp. */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $nome = null;

    #[ORM\Column(name: 'nome_no_whatsapp', length: 120, nullable: true)]
    private ?string $nomeNoWhatsapp = null;

    #[ORM\ManyToOne(targetEntity: Cliente::class)]
    #[ORM\JoinColumn(name: 'cliente_id', nullable: true, onDelete: 'SET NULL')]
    private ?Cliente $cliente = null;

    #[ORM\Column(name: 'foto_chave', length: 255, nullable: true)]
    private ?string $fotoChave = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $observacoes = null;

    #[ORM\Column(length: 12, enumType: SituacaoDoConsentimento::class)]
    private SituacaoDoConsentimento $consentimento = SituacaoDoConsentimento::Sem;

    #[ORM\Column(name: 'bloqueado_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $bloqueadoEm = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'bloqueado_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $bloqueadoPor = null;

    #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $criadoEm;

    public function __construct(Tenant $tenant, ?TelefoneE164 $telefone, ?string $bsuid, \DateTimeImmutable $criadoEm)
    {
        if (null === $telefone && (null === $bsuid || '' === $bsuid)) {
            throw new \InvalidArgumentException('O contato precisa do telefone ou do identificador da Meta.');
        }
        $this->tenant = $tenant;
        $this->telefoneE164 = $telefone?->digitos;
        $this->bsuid = $bsuid;
        $this->criadoEm = $criadoEm;
    }

    /**
     * Completa o que a Meta mandou de novo: o nome do perfil (que a pessoa troca quando quer) e o identificador ou o
     * telefone que ainda faltava. Nunca troca um telefone ou BSUID que já existe.
     */
    public function atualizarDoWhatsapp(?string $nomeNoWhatsapp, ?TelefoneE164 $telefone, ?string $bsuid): void
    {
        if (null !== $nomeNoWhatsapp && '' !== $nomeNoWhatsapp) {
            $this->nomeNoWhatsapp = mb_substr($nomeNoWhatsapp, 0, 120);
        }
        $this->telefoneE164 ??= $telefone?->digitos;
        if (null === $this->bsuid && null !== $bsuid && '' !== $bsuid) {
            $this->bsuid = $bsuid;
        }
    }

    /** O nome que o escritório deu ao contato (a planilha importada, a tela). Vazio volta a usar o do WhatsApp. */
    public function definirNome(?string $nome): void
    {
        $nome = null === $nome ? '' : trim((string) preg_replace('/\s+/u', ' ', $nome));
        $this->nome = '' === $nome ? null : mb_substr($nome, 0, 120);
    }

    /**
     * O escritório corrigiu o cadastro pelo painel "Dados do contato" (F77, PR 2.4b): o nome vazio volta ao nome do
     * WhatsApp; o telefone nulo mantém o atual (como no desenho, campo vazio não apaga o número). A unicidade do
     * telefone no escritório e a forma E.164 são conferidas no caso de uso.
     */
    public function corrigir(?string $nome, ?TelefoneE164 $telefone): void
    {
        $nome = null === $nome ? '' : trim($nome);
        $this->nome = '' === $nome ? null : mb_substr($nome, 0, 120);
        if (null !== $telefone) {
            $this->telefoneE164 = $telefone->digitos;
        }
    }

    /** A foto escolhida pela equipe (F78): a chave do arquivo novo; devolve a anterior, para sair depois do COMMIT. */
    public function trocarFoto(string $chave): ?string
    {
        $anterior = $this->fotoChave;
        $this->fotoChave = $chave;

        return $anterior;
    }

    /** As observações internas do painel (F83): só a equipe vê. Vazio apaga. */
    public function anotar(?string $observacoes): void
    {
        $observacoes = null === $observacoes ? '' : trim($observacoes);
        $this->observacoes = '' === $observacoes ? null : $observacoes;
    }

    /**
     * O escritório bloqueou o número: ele deixa de mandar mensagens ao escritório e o escritório não manda para ele
     * (§9 O2). A regra de quem pode bloquear e a da janela da Meta ficam no caso de uso; aqui só a situação.
     */
    public function bloquear(?User $por, \DateTimeImmutable $em): void
    {
        if (null !== $this->bloqueadoEm) {
            return;
        }
        $this->bloqueadoEm = $em;
        $this->bloqueadoPor = $por;
    }

    public function desbloquear(): void
    {
        $this->bloqueadoEm = null;
        $this->bloqueadoPor = null;
    }

    /**
     * A situação atual do consentimento. Quem chama grava também o registro em `whatsapp_consentimento` (a prova),
     * na mesma transação.
     */
    public function mudarConsentimento(TipoDeConsentimento $tipo): void
    {
        $this->consentimento = TipoDeConsentimento::Concedido === $tipo
            ? SituacaoDoConsentimento::Concedido
            : SituacaoDoConsentimento::Retirado;
    }

    /** O contato pediu ao escritório para não receber mensagens: sai do envio em massa (3.1); a conversa segue (B15). */
    public function estaDescadastrado(): bool
    {
        return SituacaoDoConsentimento::Retirado === $this->consentimento;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function getTelefoneE164(): ?string
    {
        return $this->telefoneE164;
    }

    public function getBsuid(): ?string
    {
        return $this->bsuid;
    }

    public function getNome(): ?string
    {
        return $this->nome;
    }

    public function getNomeNoWhatsapp(): ?string
    {
        return $this->nomeNoWhatsapp;
    }

    /** O nome para mostrar: o do escritório, senão o do WhatsApp, senão o telefone. */
    public function getNomeParaMostrar(): string
    {
        return $this->nome ?? $this->nomeNoWhatsapp ?? ('+' . $this->telefoneE164);
    }

    public function getCliente(): ?Cliente
    {
        return $this->cliente;
    }

    public function getFotoChave(): ?string
    {
        return $this->fotoChave;
    }

    public function getObservacoes(): ?string
    {
        return $this->observacoes;
    }

    public function getConsentimento(): SituacaoDoConsentimento
    {
        return $this->consentimento;
    }

    public function getBloqueadoEm(): ?\DateTimeImmutable
    {
        return $this->bloqueadoEm;
    }

    public function getBloqueadoPor(): ?User
    {
        return $this->bloqueadoPor;
    }

    public function estaBloqueado(): bool
    {
        return null !== $this->bloqueadoEm;
    }

    public function getCriadoEm(): \DateTimeImmutable
    {
        return $this->criadoEm;
    }
}
