<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\Entity\Auth\User;
use App\MasterMed\Enum\AcaoSobreAConta;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\ViaDoResultado;
use App\MasterMed\Repository\MedOrdemRepository;
use App\Shared\Contract\Auditavel;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ordem do Master para o Med (seção 6): gravada, enviada assinada, confirmada, recusada ou expirada. O espelho só muda com a confirmação. Auditável. `dados` guarda o JSON da ordem CIFRADO (texto), a cifra entra no P3, quando a coluna for escrita pela primeira vez (App\MasterMed\Service\CofreDasOrdensDoMed).
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedOrdemRepository::class)]
#[ORM\Table(name: 'med_ordem')]
#[ORM\UniqueConstraint(name: 'uniq_med_ordem_id_da_ordem', columns: ['id_da_ordem'])]
#[ORM\Index(name: 'idx_med_ordem_estado_proxima_tentativa', columns: ['estado', 'proxima_tentativa_em'])]
#[ORM\Index(name: 'idx_med_ordem_estado_expira_em', columns: ['estado', 'expira_em'])]
#[ORM\Index(name: 'idx_med_ordem_conta_pedida_em', columns: ['conta_id', 'pedida_em'])]
#[ORM\Index(name: 'idx_med_ordem_tipo_estado', columns: ['tipo', 'estado'])]
#[ORM\Index(name: 'idx_med_ordem_pedida_por', columns: ['pedida_por_id'])]
class MedOrdem implements Auditavel
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(name: 'id_da_ordem', type: 'string', length: 36, options: ['fixed' => true])]
        private string $idDaOrdem,
        #[ORM\Column(name: 'tipo', type: 'string', length: 40)]
        private string $tipo,
        #[ORM\Column(name: 'pedida_por_nome', type: 'string', length: 120)]
        private string $pedidaPorNome,
        #[ORM\Column(name: 'pedida_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $pedidaEm,
        #[ORM\Column(name: 'expira_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $expiraEm,
        #[ORM\ManyToOne(targetEntity: MedConta::class)]
        #[ORM\JoinColumn(name: 'conta_id', nullable: true, onDelete: 'SET NULL')]
        private ?MedConta $conta = null,
        #[ORM\Column(name: 'dados', type: 'text', nullable: true)]
        private ?string $dados = null,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'pedida_por_id', nullable: true, onDelete: 'SET NULL')]
        private ?User $pedidaPor = null,
        #[ORM\Column(name: 'estado', type: 'string', length: 15, enumType: EstadoDaOrdem::class, options: ['default' => 'pendente'])]
        private EstadoDaOrdem $estado = EstadoDaOrdem::Pendente,
        #[ORM\Column(name: 'tentativas', type: 'smallint', options: ['default' => '0'])]
        private int $tentativas = 0,
        #[ORM\Column(name: 'proxima_tentativa_em', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $proximaTentativaEm = null,
        #[ORM\Column(name: 'entregue_em', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $entregueEm = null,
        #[ORM\Column(name: 'respondida_em', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $respondidaEm = null,
        #[ORM\Column(name: 'motivo_da_recusa', type: 'string', length: 60, nullable: true)]
        private ?string $motivoDaRecusa = null,
        #[ORM\Column(name: 'resultado_via', type: 'string', length: 15, enumType: ViaDoResultado::class, nullable: true)]
        private ?ViaDoResultado $resultadoVia = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIdDaOrdem(): string
    {
        return $this->idDaOrdem;
    }

    public function getTipo(): string
    {
        return $this->tipo;
    }

    public function getPedidaPorNome(): string
    {
        return $this->pedidaPorNome;
    }

    public function getPedidaEm(): \DateTimeImmutable
    {
        return $this->pedidaEm;
    }

    public function getExpiraEm(): \DateTimeImmutable
    {
        return $this->expiraEm;
    }

    public function getConta(): ?MedConta
    {
        return $this->conta;
    }

    public function getDados(): ?string
    {
        return $this->dados;
    }

    public function getPedidaPor(): ?User
    {
        return $this->pedidaPor;
    }

    public function getEstado(): EstadoDaOrdem
    {
        return $this->estado;
    }

    public function getTentativas(): int
    {
        return $this->tentativas;
    }

    public function getProximaTentativaEm(): ?\DateTimeImmutable
    {
        return $this->proximaTentativaEm;
    }

    public function getEntregueEm(): ?\DateTimeImmutable
    {
        return $this->entregueEm;
    }

    public function getRespondidaEm(): ?\DateTimeImmutable
    {
        return $this->respondidaEm;
    }

    public function getMotivoDaRecusa(): ?string
    {
        return $this->motivoDaRecusa;
    }

    public function getResultadoVia(): ?ViaDoResultado
    {
        return $this->resultadoVia;
    }

    /**
     * A resposta do Med a esta ordem (spec master-med 7.1): confirmada ou recusada, com o motivo da recusa. Só muda
     * ordem ainda aberta (pendente ou entregue); em estado final não mexe e devolve falso. Exceção: a ordem expirada
     * aceita o resultado que chega pelo fato ou pela conferência, porque o Med é o dono da verdade (o prazo daqui não
     * desfaz o que ele executou). Pela resposta da chamada, só a ordem aberta.
     */
    public function registrarResposta(bool $confirmada, \DateTimeImmutable $respondidaEm, ?string $motivo, ViaDoResultado $via): bool
    {
        if (!$this->estaAberta() && !$this->expiradaAceitaResultadoPela($via)) {
            return false;
        }
        $this->estado = $confirmada ? EstadoDaOrdem::Confirmada : EstadoDaOrdem::Recusada;
        $this->respondidaEm = $respondidaEm;
        $this->motivoDaRecusa = $motivo;
        $this->resultadoVia = $via;

        return true;
    }

    /**
     * O Med recebeu a ordem (resposta 200 da API 2, spec master-med 7.3), mas o resultado ainda não veio: pendente passa
     * a entregue. Em outro estado não mexe e devolve falso.
     */
    public function marcarEntregue(\DateTimeImmutable $agora): bool
    {
        if ($this->estado !== EstadoDaOrdem::Pendente) {
            return false;
        }
        $this->estado = EstadoDaOrdem::Entregue;
        $this->entregueEm = $agora;

        return true;
    }

    /**
     * Uma tentativa de envio falhou (Med fora do ar, 5xx, 429, 401): conta a tentativa e marca quando mandar de novo
     * (spec master-med 7.2(b), intervalo crescente). Só para ordem aberta; devolve falso nas outras.
     */
    public function agendarNovaTentativa(\DateTimeImmutable $proxima): bool
    {
        if (!$this->estaAberta()) {
            return false;
        }
        $this->tentativas = min($this->tentativas + 1, 32767);
        $this->proximaTentativaEm = $proxima;

        return true;
    }

    /** O prazo venceu sem resposta do Med (spec master-med 7.2(b)): a ordem aberta passa a expirada. */
    public function expirar(): bool
    {
        if (!$this->estaAberta()) {
            return false;
        }
        $this->estado = EstadoDaOrdem::Expirada;
        $this->proximaTentativaEm = null;

        return true;
    }

    private function expiradaAceitaResultadoPela(ViaDoResultado $via): bool
    {
        return $this->estado === EstadoDaOrdem::Expirada && $via !== ViaDoResultado::Resposta;
    }

    /** Pendente ou entregue: o Med ainda não respondeu e o prazo não a encerrou. */
    public function estaAberta(): bool
    {
        return \in_array($this->estado, [EstadoDaOrdem::Pendente, EstadoDaOrdem::Entregue], true);
    }

    /**
     * Esta ordem ainda segura a conta (a linha aguarda e um pedido novo é recusado)? Sim enquanto o Med não responde e,
     * depois de confirmada, até a mudança chegar ao espelho: entre a resposta e o fato da conta a situação antiga ainda
     * aparece, e um segundo clique mandaria a mesma ordem. Solta quando a ação já não cabe na conta, quando chega um
     * fato da conta mais novo que a resposta ou quando o prazo da ordem vence (24 h), o que vier primeiro.
     * O instante do fato é do relógio do Med e o da resposta da chamada é do BlueJus: com os relógios diferentes a conta
     * pode soltar um pouco antes ou só pela mudança de situação, e o prazo é o teto.
     */
    public function seguraAConta(\DateTimeImmutable $agora): bool
    {
        if ($this->conta === null || $this->expiraEm <= $agora) {
            return false;
        }
        if ($this->estaAberta()) {
            return true;
        }

        return $this->estado === EstadoDaOrdem::Confirmada
            && $this->conta->getInstanteDoUltimoFato() < $this->respondidaEm
            && AcaoSobreAConta::doTipoDaOrdem($this->tipo)?->cabeEm($this->conta->getSituacao()) === true;
    }

    /**
     * Esta ordem ainda segura o chamado (a linha aguarda e um pedido novo sobre ele é recusado)? A mesma regra da
     * conta ({@see seguraAConta()}): sim enquanto o Med não responde e, depois de confirmada, até chegar um fato do
     * chamado mais novo que a resposta; solta quando o prazo da ordem vence (24 h). O instante do fato é do relógio do
     * Med e o da resposta é do BlueJus, então o prazo é o teto.
     */
    public function seguraOChamado(MedChamado $chamado, \DateTimeImmutable $agora): bool
    {
        if ($this->expiraEm <= $agora) {
            return false;
        }
        if ($this->estaAberta()) {
            return true;
        }

        return $this->estado === EstadoDaOrdem::Confirmada && $chamado->getInstanteDoUltimoFato() < $this->respondidaEm;
    }

    /**
     * Esta ordem ainda segura o artigo (a linha aguarda e um pedido novo sobre ele é recusado)? A mesma regra do chamado
     * ({@see seguraOChamado()}): sim enquanto o Med não responde e, depois de confirmada, até chegar um fato do artigo mais
     * novo que a resposta; solta quando o prazo da ordem vence (24 h). O instante do fato é do relógio do Med e o da resposta
     * é do BlueJus, então o prazo é o teto.
     */
    public function seguraOArtigo(MedArtigo $artigo, \DateTimeImmutable $agora): bool
    {
        if ($this->expiraEm <= $agora) {
            return false;
        }
        if ($this->estaAberta()) {
            return true;
        }

        return $this->estado === EstadoDaOrdem::Confirmada && $artigo->getInstanteDoUltimoFato() < $this->respondidaEm;
    }

    /**
     * Esta ordem ainda segura o patrocínio (a linha aguarda e um pedido novo sobre ele é recusado)? Só enquanto o Med não
     * responde e o prazo da ordem (24 h) não venceu. Diferente do chamado e da conta, a confirmação não prende: o `noAr` muda
     * na própria confirmação ({@see \App\MasterMed\Service\ConfirmadorDaOrdemDoMed}), sem esperar fato do Med.
     */
    public function seguraOPatrocinio(\DateTimeImmutable $agora): bool
    {
        return $this->expiraEm > $agora && $this->estaAberta();
    }
}
