<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Enum\SituacaoDaConversa;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A conversa do escritório com um contato: uma só por contato, que atravessa os atendimentos. Guarda o que a lista da
 * central mostra sem ler as mensagens (o resumo da última, a hora, se está lida, se o cliente espera resposta).
 */
#[ORM\Entity(repositoryClass: ConversaDoWhatsappRepository::class)]
#[ORM\Table(name: 'whatsapp_conversa')]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_conversa_contato', columns: ['contato_id'])]
#[ORM\Index(name: 'idx_whatsapp_conversa_lista', columns: ['tenant_id', 'arquivada', 'ultima_mensagem_em'])]
class ConversaDoWhatsapp implements TenantAware
{
    public const TAMANHO_DO_RESUMO = 140;
    public const RESUMO_DA_APAGADA = 'Mensagem apagada';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
    private Tenant $tenant;

    #[ORM\ManyToOne(targetEntity: ContatoDoWhatsapp::class)]
    #[ORM\JoinColumn(name: 'contato_id', nullable: false, onDelete: 'CASCADE')]
    private ContatoDoWhatsapp $contato;

    #[ORM\ManyToOne(targetEntity: Pasta::class)]
    #[ORM\JoinColumn(name: 'pasta_id', nullable: true, onDelete: 'SET NULL')]
    private ?Pasta $pasta = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'responsavel_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $responsavel = null;

    #[ORM\ManyToOne(targetEntity: AtendimentoDoWhatsapp::class)]
    #[ORM\JoinColumn(name: 'atendimento_atual_id', nullable: true, onDelete: 'SET NULL')]
    private ?AtendimentoDoWhatsapp $atendimentoAtual = null;

    #[ORM\Column(length: 12, enumType: SituacaoDaConversa::class)]
    private SituacaoDaConversa $situacao = SituacaoDaConversa::Aberta;

    #[ORM\Column(type: 'boolean')]
    private bool $arquivada = false;

    #[ORM\Column(type: 'boolean')]
    private bool $fixada = false;

    #[ORM\Column(type: 'boolean')]
    private bool $lida = true;

    #[ORM\Column(name: 'ultima_mensagem_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $ultimaMensagemEm = null;

    /** Abre e fecha a janela de 24 horas em que o escritório responde sem modelo aprovado. */
    #[ORM\Column(name: 'ultima_do_cliente_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $ultimaDoClienteEm = null;

    #[ORM\Column(name: 'ultima_mensagem_resumo', length: self::TAMANHO_DO_RESUMO, nullable: true)]
    private ?string $ultimaMensagemResumo = null;

    #[ORM\Column(name: 'nao_respondida', type: 'boolean')]
    private bool $naoRespondida = false;

    public function __construct(Tenant $tenant, ContatoDoWhatsapp $contato)
    {
        if ($contato->getTenant() !== $tenant) {
            throw new \InvalidArgumentException('O contato é de outro escritório.');
        }
        $this->tenant = $tenant;
        $this->contato = $contato;
    }

    /**
     * Uma mensagem do cliente chegou: a conversa volta para a lista como não lida, esperando resposta, e a janela de
     * 24 horas conta dali. Mensagem antiga que chega atrasada (a Meta reenvia) não volta o relógio.
     */
    public function receberDoCliente(\DateTimeImmutable $momento, string $resumo): void
    {
        $this->lida = false;
        $this->naoRespondida = true;
        if (null === $this->ultimaDoClienteEm || $momento > $this->ultimaDoClienteEm) {
            $this->ultimaDoClienteEm = $momento;
        }
        if (null === $this->ultimaMensagemEm || $momento >= $this->ultimaMensagemEm) {
            $this->ultimaMensagemEm = $momento;
            $this->ultimaMensagemResumo = '' === $resumo ? null : mb_substr($resumo, 0, self::TAMANHO_DO_RESUMO);
        }
    }

    /** O escritório respondeu: a conversa sai de "não respondida" e mostra a resposta na lista. */
    public function responder(\DateTimeImmutable $momento, string $resumo): void
    {
        $this->naoRespondida = false;
        $this->lida = true;
        if (null === $this->ultimaMensagemEm || $momento >= $this->ultimaMensagemEm) {
            $this->ultimaMensagemEm = $momento;
            $this->ultimaMensagemResumo = mb_substr($resumo, 0, self::TAMANHO_DO_RESUMO);
        }
    }

    /**
     * Quem responde primeiro uma conversa sem responsável passa a ser o responsável (como no desenho, decisão do
     * Coordenador para o PR 2.2). Devolve verdadeiro só quando a conversa mudou de mãos agora, para a trilha registrar.
     */
    public function assumirSeLivre(User $usuario, \DateTimeImmutable $momento): bool
    {
        if (null !== $this->responsavel) {
            return false;
        }
        $this->responsavel = $usuario;
        $this->atendimentoAtual?->assumir($usuario, $momento);

        return true;
    }

    /** As mensagens foram apagadas a pedido do contato (B6): a lista não mostra mais o começo da última. */
    public function esquecerResumo(): void
    {
        $this->ultimaMensagemResumo = null;
    }

    /** A mensagem apagada era a última da lista ("Apagar aqui", PR 2.4a): o começo dela some da lista. */
    public function esquecerResumoSeForDa(\DateTimeImmutable $momento): void
    {
        $segundo = 'Y-m-d H:i:s';
        if (null !== $this->ultimaMensagemEm && $momento->format($segundo) === $this->ultimaMensagemEm->format($segundo)) {
            $this->ultimaMensagemResumo = self::RESUMO_DA_APAGADA;
        }
    }

    /** Alguém da equipe abriu a conversa. */
    public function marcarLida(): void
    {
        $this->lida = true;
    }

    /** Um atendimento novo começa: a conversa reabre e passa a apontar para ele. */
    public function comecarAtendimento(AtendimentoDoWhatsapp $atendimento): void
    {
        if ($atendimento->getConversa() !== $this) {
            throw new \InvalidArgumentException('O atendimento é de outra conversa.');
        }
        $this->atendimentoAtual = $atendimento;
        $this->situacao = SituacaoDaConversa::Aberta;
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

    public function getPasta(): ?Pasta
    {
        return $this->pasta;
    }

    public function getResponsavel(): ?User
    {
        return $this->responsavel;
    }

    public function getAtendimentoAtual(): ?AtendimentoDoWhatsapp
    {
        return $this->atendimentoAtual;
    }

    public function getSituacao(): SituacaoDaConversa
    {
        return $this->situacao;
    }

    public function isArquivada(): bool
    {
        return $this->arquivada;
    }

    public function isFixada(): bool
    {
        return $this->fixada;
    }

    public function isLida(): bool
    {
        return $this->lida;
    }

    public function getUltimaMensagemEm(): ?\DateTimeImmutable
    {
        return $this->ultimaMensagemEm;
    }

    public function getUltimaDoClienteEm(): ?\DateTimeImmutable
    {
        return $this->ultimaDoClienteEm;
    }

    public function getUltimaMensagemResumo(): ?string
    {
        return $this->ultimaMensagemResumo;
    }

    public function isNaoRespondida(): bool
    {
        return $this->naoRespondida;
    }
}
