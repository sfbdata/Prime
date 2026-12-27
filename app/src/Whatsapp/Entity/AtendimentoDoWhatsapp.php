<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Exception\DadoInvalidoNoWhatsappException;
use Doctrine\ORM\Mapping as ORM;

/**
 * Um atendimento: o trecho da conversa entre a primeira mensagem do cliente e a finalização, com protocolo próprio
 * (`2026-000123`, sequência por escritório e por ano, numerada pela `NumeracaoDeAtendimentos`).
 */
#[ORM\Entity]
#[ORM\Table(name: 'whatsapp_atendimento')]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_atendimento_protocolo', columns: ['tenant_id', 'ano', 'sequencia'])]
#[ORM\Index(name: 'idx_whatsapp_atendimento_conversa', columns: ['conversa_id'])]
class AtendimentoDoWhatsapp implements TenantAware
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'assumido_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $assumidoEm = null;

    #[ORM\Column(name: 'primeira_resposta_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $primeiraRespostaEm = null;

    #[ORM\Column(name: 'finalizado_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $finalizadoEm = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'responsavel_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $responsavel = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'finalizado_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $finalizadoPor = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
        private Tenant $tenant,
        #[ORM\ManyToOne(targetEntity: ConversaDoWhatsapp::class)]
        #[ORM\JoinColumn(name: 'conversa_id', nullable: false, onDelete: 'CASCADE')]
        private ConversaDoWhatsapp $conversa,
        #[ORM\Column(type: 'smallint')]
        private int $ano,
        #[ORM\Column(type: 'integer')]
        private int $sequencia,
        #[ORM\Column(name: 'aberto_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $abertoEm,
    ) {
        if ($conversa->getTenant() !== $tenant) {
            throw new \InvalidArgumentException('A conversa é de outro escritório.');
        }
    }

    /** O protocolo que a tela e o cliente veem: o ano e a sequência com seis dígitos. */
    public function getProtocolo(): string
    {
        return \sprintf('%d-%06d', $this->ano, $this->sequencia);
    }

    public function estaAberto(): bool
    {
        return null === $this->finalizadoEm;
    }

    /** Quem pega o atendimento: só o primeiro conta (o "Assumir" e a troca de responsável são do PR 2.3). */
    public function assumir(User $responsavel, \DateTimeImmutable $momento): void
    {
        if (null !== $this->responsavel) {
            return;
        }
        $this->responsavel = $responsavel;
        $this->assumidoEm ??= $momento;
    }

    /**
     * "Finalizar atendimento" (F47): grava quando e quem. O protocolo fica com este atendimento; a próxima mensagem do
     * cliente abre outro, com protocolo novo, salvo se a equipe reabrir este antes.
     *
     * @throws DadoInvalidoNoWhatsappException o atendimento já está finalizado
     */
    public function finalizar(User $por, \DateTimeImmutable $momento): void
    {
        $this->exigirAberto();
        $this->finalizadoEm = $momento;
        $this->finalizadoPor = $por;
    }

    /**
     * "Reabrir atendimento": o MESMO atendimento volta a ficar aberto e mantém o protocolo (decisão do Coordenador para o
     * PR 2.3). A regra fica toda aqui: se um dia reabrir passar a abrir protocolo novo, só este método muda.
     *
     * @throws DadoInvalidoNoWhatsappException o atendimento não está finalizado
     */
    public function reabrir(): void
    {
        if ($this->estaAberto()) {
            throw new DadoInvalidoNoWhatsappException('whatsapp.recusa.atendimento_aberto');
        }
        $this->finalizadoEm = null;
        $this->finalizadoPor = null;
    }

    private function exigirAberto(): void
    {
        if (!$this->estaAberto()) {
            throw new DadoInvalidoNoWhatsappException('whatsapp.recusa.atendimento_finalizado');
        }
    }

    /** A primeira resposta do escritório marca o tempo de resposta do atendimento; as seguintes não mudam nada. */
    public function registrarResposta(\DateTimeImmutable $momento): void
    {
        $this->primeiraRespostaEm ??= $momento;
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

    public function getAno(): int
    {
        return $this->ano;
    }

    public function getSequencia(): int
    {
        return $this->sequencia;
    }

    public function getAbertoEm(): \DateTimeImmutable
    {
        return $this->abertoEm;
    }

    public function getAssumidoEm(): ?\DateTimeImmutable
    {
        return $this->assumidoEm;
    }

    public function getPrimeiraRespostaEm(): ?\DateTimeImmutable
    {
        return $this->primeiraRespostaEm;
    }

    public function getFinalizadoEm(): ?\DateTimeImmutable
    {
        return $this->finalizadoEm;
    }

    public function getResponsavel(): ?User
    {
        return $this->responsavel;
    }

    public function getFinalizadoPor(): ?User
    {
        return $this->finalizadoPor;
    }
}
