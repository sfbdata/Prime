<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\TenantAware;
use App\Termo\Entity\AceiteTermo;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * O número de WhatsApp de UM escritório na Meta (spec whatsapp-api-oficial-1812, §4.1). Uma por escritório.
 *
 * É pelo `phoneNumberId` que o webhook acha o escritório ({@see ConexaoWhatsappRepository::buscarPorPhoneNumberId()}),
 * conferindo o `wabaId`. O token da Meta só existe aqui cifrado pelo {@see \App\Whatsapp\Service\CofreDoWhatsapp}, com o
 * escritório e o `phoneNumberId` nos dados associados: por isso o `phoneNumberId` não muda depois de conectado. Nunca
 * entra em DTO, tela, log, trilha ou backup.
 */
#[ORM\Entity(repositoryClass: ConexaoWhatsappRepository::class)]
#[ORM\Table(name: 'whatsapp_conexao')]
#[ORM\UniqueConstraint(name: 'uq_whatsapp_conexao_phone_number_id', columns: ['phone_number_id'])]
class ConexaoWhatsapp implements TenantAware
{
    /** Limite de envio "sem teto" (nível TIER_UNLIMITED da Meta), no mesmo -1 que a Meta usa. */
    public const LIMITE_SEM_TETO = -1;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(length: 16, enumType: SituacaoDaConexao::class)]
    private SituacaoDaConexao $situacao = SituacaoDaConexao::Conectando;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $numeroE164 = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $phoneNumberId = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $wabaId = null;

    /** Base64 do token cifrado (CofreDoWhatsapp). Nulo antes de conectar e depois de desconectar. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $tokenCifrado = null;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $versaoDaChave = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $nomeExibido = null;

    /** Nome pedido à Meta e ainda não aprovado (A5). */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $nomeEmAnalise = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $contaVerificada = false;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $qualidade = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $limiteDeDestinatarios = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $conectadaEm;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $desconectadaPor = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $desconectadaEm = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $atualizadaEm;

    public function __construct(
        #[ORM\OneToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
        private Tenant $tenant,
        #[ORM\Column(length: 16, enumType: OrigemDaConexao::class)]
        private OrigemDaConexao $origem,
        #[ORM\ManyToOne(targetEntity: AceiteTermo::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?AceiteTermo $aceite,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $conectadaPor,
    ) {
        $this->conectadaEm = new \DateTimeImmutable();
        $this->atualizadaEm = $this->conectadaEm;
    }

    /**
     * O número ficou pronto na Meta. O token chega já cifrado com o `phoneNumberId` deste mesmo número; trocar o número
     * de uma conexão é desconectar e conectar de novo.
     */
    public function concluir(string $numeroE164, string $phoneNumberId, string $wabaId, string $tokenCifrado, int $versaoDaChave, ?string $nomeExibido): void
    {
        $this->exigirNumeroDestaConexao($phoneNumberId);
        $this->numeroE164 = $numeroE164;
        $this->phoneNumberId = $phoneNumberId;
        $this->wabaId = $wabaId;
        $this->tokenCifrado = $tokenCifrado;
        $this->versaoDaChave = $versaoDaChave;
        $this->nomeExibido = $nomeExibido;
        $this->situacao = SituacaoDaConexao::Conectada;
        $this->desconectadaEm = null;
        $this->desconectadaPor = null;
        $this->tocar();
    }

    /** Apaga o token. O número, as conversas e o histórico ficam. */
    public function desconectar(?User $por): void
    {
        $this->tokenCifrado = null;
        $this->versaoDaChave = null;
        $this->situacao = SituacaoDaConexao::Desconectada;
        $this->desconectadaPor = $por;
        $this->desconectadaEm = new \DateTimeImmutable();
        $this->tocar();
    }

    /** Uma nova conexão começa pelo aceite dos termos, sobre a mesma linha do escritório. */
    public function recomecar(OrigemDaConexao $origem, ?AceiteTermo $aceite, ?User $por): void
    {
        $this->origem = $origem;
        $this->aceite = $aceite;
        $this->conectadaPor = $por;
        $this->conectadaEm = new \DateTimeImmutable();
        $this->situacao = SituacaoDaConexao::Conectando;
        $this->tocar();
    }

    /** O que a Meta diz do número (perfil, qualidade, limite, selo). */
    public function atualizarDaMeta(?string $nomeExibido, ?string $qualidade, ?int $limiteDeDestinatarios, bool $contaVerificada): void
    {
        $this->nomeExibido = $nomeExibido;
        $this->qualidade = $qualidade;
        $this->limiteDeDestinatarios = $limiteDeDestinatarios;
        $this->contaVerificada = $contaVerificada;
        $this->tocar();
    }

    /** O limite de envio que a Meta mandou por aviso; {@see self::LIMITE_SEM_TETO} quando não há teto. */
    public function registrarLimite(?int $limiteDeDestinatarios): void
    {
        $this->limiteDeDestinatarios = $limiteDeDestinatarios;
        $this->tocar();
    }

    /** A qualidade do número lida na Meta (GREEN, YELLOW, RED, UNKNOWN). */
    public function registrarQualidade(?string $qualidade): void
    {
        $this->qualidade = null === $qualidade ? null : mb_substr($qualidade, 0, 10);
        $this->tocar();
    }

    /**
     * A Meta reativou a conta (`account_update`, REINSTATE): a conexão suspensa volta a conectada, se o token ainda
     * está guardado. Desconectada pelo escritório não volta por aviso.
     */
    public function reativar(): bool
    {
        if (SituacaoDaConexao::Suspensa !== $this->situacao || null === $this->tokenCifrado) {
            return false;
        }
        $this->situacao = SituacaoDaConexao::Conectada;
        $this->tocar();

        return true;
    }

    public function pedirNome(?string $nome): void
    {
        $this->nomeEmAnalise = $nome;
        $this->tocar();
    }

    public function suspender(): void
    {
        $this->situacao = SituacaoDaConexao::Suspensa;
        $this->tocar();
    }

    /**
     * Se os avisos da Meta (mensagens, carimbos, mídia) desta conexão são gravados: conectada ou suspensa pela Meta, com o
     * token guardado. A suspensão trava o envio, não o recebimento: com a conta travada a Meta pode ainda entregar, e
     * uma suspensão que não foi desfeita (aviso de reativação perdido) não pode fazer o escritório perder mensagens.
     */
    public function recebeAvisos(): bool
    {
        return \in_array($this->situacao, [SituacaoDaConexao::Conectada, SituacaoDaConexao::Suspensa], true) && null !== $this->tokenCifrado;
    }

    public function estaConectada(): bool
    {
        return SituacaoDaConexao::Conectada === $this->situacao && null !== $this->tokenCifrado;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getOrigem(): OrigemDaConexao
    {
        return $this->origem;
    }

    public function getSituacao(): SituacaoDaConexao
    {
        return $this->situacao;
    }

    public function getNumeroE164(): ?string
    {
        return $this->numeroE164;
    }

    public function getPhoneNumberId(): ?string
    {
        return $this->phoneNumberId;
    }

    public function getWabaId(): ?string
    {
        return $this->wabaId;
    }

    /** Só para o CofreDoWhatsapp: o blob cifrado, nunca o token. */
    public function getTokenCifrado(): ?string
    {
        return $this->tokenCifrado;
    }

    public function getVersaoDaChave(): ?int
    {
        return $this->versaoDaChave;
    }

    public function getNomeExibido(): ?string
    {
        return $this->nomeExibido;
    }

    public function getNomeEmAnalise(): ?string
    {
        return $this->nomeEmAnalise;
    }

    public function isContaVerificada(): bool
    {
        return $this->contaVerificada;
    }

    public function getQualidade(): ?string
    {
        return $this->qualidade;
    }

    public function getLimiteDeDestinatarios(): ?int
    {
        return $this->limiteDeDestinatarios;
    }

    public function getAceite(): ?AceiteTermo
    {
        return $this->aceite;
    }

    public function getConectadaPor(): ?User
    {
        return $this->conectadaPor;
    }

    public function getConectadaEm(): \DateTimeImmutable
    {
        return $this->conectadaEm;
    }

    public function getDesconectadaPor(): ?User
    {
        return $this->desconectadaPor;
    }

    public function getDesconectadaEm(): ?\DateTimeImmutable
    {
        return $this->desconectadaEm;
    }

    public function getAtualizadaEm(): \DateTimeImmutable
    {
        return $this->atualizadaEm;
    }

    private function exigirNumeroDestaConexao(string $phoneNumberId): void
    {
        if (null !== $this->phoneNumberId && $this->phoneNumberId !== $phoneNumberId && null !== $this->tokenCifrado) {
            throw new \DomainException('Para trocar o número, desconecte o atual antes.');
        }
    }

    private function tocar(): void
    {
        $this->atualizadaEm = new \DateTimeImmutable();
    }
}
