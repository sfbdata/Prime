<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\Auditavel;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Enum\SituacaoDaCampanha;
use App\Whatsapp\Enum\TipoDeCampanha;
use App\Whatsapp\Repository\CampanhaDoWhatsappRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Um envio em massa de modelo aprovado (aba Envios, spec §4.6 e §8 linha 3.1): o público, o modelo, os valores das
 * variáveis e a situação da fila. Os contatos ficam em {@see DestinoDaCampanha}, materializados na criação: quem
 * estava fora da lista naquele momento fica registrado com o motivo.
 *
 * `variaveis` guarda um valor para cada `{{n}}` do modelo; `{nome}` dentro de um valor vira o nome do contato.
 * `publico` é `{"tipo": "todos"}` (a etiqueta entra com o PR 2.3). `total` é quantos estavam na fila ao criar.
 */
#[ORM\Entity(repositoryClass: CampanhaDoWhatsappRepository::class)]
#[ORM\Table(name: 'whatsapp_campanha')]
#[ORM\Index(name: 'idx_whatsapp_campanha_situacao', columns: ['tenant_id', 'situacao'])]
class CampanhaDoWhatsapp implements TenantAware, Auditavel
{
    /** O marcador que, dentro do valor de uma variável, vira o nome do contato. */
    public const NOME_DO_CONTATO = '{nome}';

    public const PUBLICO_TODOS = 'todos';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
    private Tenant $tenant;

    #[ORM\Column(length: 10, enumType: TipoDeCampanha::class)]
    private TipoDeCampanha $tipo;

    #[ORM\ManyToOne(targetEntity: ModeloDoWhatsapp::class)]
    #[ORM\JoinColumn(name: 'modelo_id', nullable: true, onDelete: 'SET NULL')]
    private ?ModeloDoWhatsapp $modelo;

    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $variaveis;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    private array $publico;

    #[ORM\Column(length: 12, enumType: SituacaoDaCampanha::class)]
    private SituacaoDaCampanha $situacao;

    #[ORM\Column(type: 'integer')]
    private int $total = 0;

    #[ORM\Column(name: 'agendada_para', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $agendadaPara;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'criada_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $criadaPor;

    #[ORM\Column(name: 'criada_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $criadaEm;

    #[ORM\Column(name: 'iniciada_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $iniciadaEm = null;

    #[ORM\Column(name: 'concluida_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $concluidaEm = null;

    /**
     * @param list<string>         $variaveis
     * @param array<string, mixed> $publico
     */
    private function __construct(Tenant $tenant, ModeloDoWhatsapp $modelo, array $variaveis, array $publico, ?User $criadaPor, \DateTimeImmutable $agora, ?\DateTimeImmutable $agendadaPara)
    {
        if ($modelo->getTenant() !== $tenant) {
            throw new \LogicException('O modelo é de outro escritório.');
        }
        $this->tenant = $tenant;
        $this->tipo = TipoDeCampanha::Envio;
        $this->modelo = $modelo;
        $this->variaveis = $variaveis;
        $this->publico = $publico;
        $this->criadaPor = $criadaPor;
        $this->criadaEm = $agora;
        // A coluna não guarda o fuso: a hora vai no fuso do sistema, para voltar do banco no mesmo instante.
        $this->agendadaPara = $agendadaPara?->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $this->situacao = null === $agendadaPara ? SituacaoDaCampanha::Enviando : SituacaoDaCampanha::Agendada;
        $this->iniciadaEm = null === $agendadaPara ? $agora : null;
    }

    /**
     * @param list<string>         $variaveis
     * @param array<string, mixed> $publico
     */
    public static function nova(Tenant $tenant, ModeloDoWhatsapp $modelo, array $variaveis, array $publico, ?User $criadaPor, \DateTimeImmutable $agora, ?\DateTimeImmutable $agendadaPara = null): self
    {
        return new self($tenant, $modelo, $variaveis, $publico, $criadaPor, $agora, $agendadaPara);
    }

    public function definirTotal(int $total): void
    {
        $this->total = $total;
    }

    /** A agendada chegou na hora: passa a enviar. Devolve se mudou. */
    public function iniciar(\DateTimeImmutable $agora): bool
    {
        if (SituacaoDaCampanha::Agendada !== $this->situacao) {
            return false;
        }
        $this->situacao = SituacaoDaCampanha::Enviando;
        $this->iniciadaEm = $agora;

        return true;
    }

    public function pausar(): bool
    {
        return $this->mudar(SituacaoDaCampanha::Enviando, SituacaoDaCampanha::Pausada);
    }

    public function retomar(): bool
    {
        return $this->mudar(SituacaoDaCampanha::Pausada, SituacaoDaCampanha::Enviando);
    }

    /** Cancela o que não saiu; o que já saiu fica registrado. Devolve se mudou. */
    public function cancelar(\DateTimeImmutable $agora): bool
    {
        if ($this->situacao->encerrada()) {
            return false;
        }
        $this->situacao = SituacaoDaCampanha::Cancelada;
        $this->concluidaEm = $agora;

        return true;
    }

    public function concluir(\DateTimeImmutable $agora): bool
    {
        if (!$this->mudar(SituacaoDaCampanha::Enviando, SituacaoDaCampanha::Concluida)) {
            return false;
        }
        $this->concluidaEm = $agora;

        return true;
    }

    /**
     * Os valores das variáveis para um contato: `{nome}` vira o nome dele.
     *
     * @return list<string>
     */
    public function valoresPara(ContatoDoWhatsapp $contato): array
    {
        return self::comNome($this->variaveis, $contato->getNomeParaMostrar());
    }

    /**
     * Troca `{nome}` pelo nome em cada valor (a prévia e o envio de teste usam o mesmo caminho).
     *
     * @param list<string> $variaveis
     *
     * @return list<string>
     */
    public static function comNome(array $variaveis, string $nome): array
    {
        return array_map(static fn (string $valor): string => str_replace(self::NOME_DO_CONTATO, $nome, $valor), $variaveis);
    }

    private function mudar(SituacaoDaCampanha $de, SituacaoDaCampanha $para): bool
    {
        if ($de !== $this->situacao) {
            return false;
        }
        $this->situacao = $para;

        return true;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getTipo(): TipoDeCampanha
    {
        return $this->tipo;
    }

    public function getModelo(): ?ModeloDoWhatsapp
    {
        return $this->modelo;
    }

    /** @return list<string> */
    public function getVariaveis(): array
    {
        return $this->variaveis;
    }

    /** @return array<string, mixed> */
    public function getPublico(): array
    {
        return $this->publico;
    }

    public function getSituacao(): SituacaoDaCampanha
    {
        return $this->situacao;
    }

    public function getTotal(): int
    {
        return $this->total;
    }

    public function getAgendadaPara(): ?\DateTimeImmutable
    {
        return $this->agendadaPara;
    }

    public function getCriadaPor(): ?User
    {
        return $this->criadaPor;
    }

    public function getCriadaEm(): \DateTimeImmutable
    {
        return $this->criadaEm;
    }

    public function getIniciadaEm(): ?\DateTimeImmutable
    {
        return $this->iniciadaEm;
    }

    public function getConcluidaEm(): ?\DateTimeImmutable
    {
        return $this->concluidaEm;
    }
}
