<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\MasterMed\Enum\RecompensaDoMed;
use App\MasterMed\Repository\MedRecompensaConcedidaRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use App\Shared\Contract\Auditavel;
use Doctrine\ORM\Mapping as ORM;

/**
 * Uma recompensa de indicação concedida a uma conta (spec master-med 4 regra 12): cada recompensa é concedida UMA vez por
 * conta (índice único conta e recompensa). A concessão é automática e a conta não a perde se a indicação sumir depois.
 *
 * `ultimaOrdem` liga a concessão à ordem `recompensa.conceder` mais recente; `pedidos` conta quantas ordens já saíram
 * (a ordem expirada sem resposta é pedida de novo, no máximo {@see RecompensaDoMed::MAXIMO_DE_PEDIDOS}); `confirmadaEm` é
 * quando o Med confirmou. Ordem RECUSADA não se repete: a concessão fica "aguardando o Med".
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório. Auditável (a tarefa grava no escopo de plataforma).
 */
#[SemIsolamentoDeTenant('Concessão global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedRecompensaConcedidaRepository::class)]
#[ORM\Table(name: 'med_recompensa_concedida')]
#[ORM\UniqueConstraint(name: 'uniq_med_recompensa_concedida_conta_recompensa', columns: ['conta_id', 'recompensa'])]
class MedRecompensaConcedida implements Auditavel
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: MedOrdem::class)]
    #[ORM\JoinColumn(name: 'ultima_ordem_id', nullable: true, onDelete: 'SET NULL')]
    private ?MedOrdem $ultimaOrdem = null;

    #[ORM\Column(name: 'pedidos', type: 'smallint', options: ['default' => 0])]
    private int $pedidos = 0;

    #[ORM\Column(name: 'confirmada_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $confirmadaEm = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MedConta::class)]
        #[ORM\JoinColumn(name: 'conta_id', nullable: false, onDelete: 'CASCADE')]
        private MedConta $conta,
        #[ORM\Column(name: 'recompensa', type: 'string', length: 40, enumType: RecompensaDoMed::class)]
        private RecompensaDoMed $recompensa,
        #[ORM\Column(name: 'concedida_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $concedidaEm,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getConta(): MedConta
    {
        return $this->conta;
    }

    public function getRecompensa(): RecompensaDoMed
    {
        return $this->recompensa;
    }

    public function getConcedidaEm(): \DateTimeImmutable
    {
        return $this->concedidaEm;
    }

    public function getUltimaOrdem(): ?MedOrdem
    {
        return $this->ultimaOrdem;
    }

    public function getPedidos(): int
    {
        return $this->pedidos;
    }

    public function getConfirmadaEm(): ?\DateTimeImmutable
    {
        return $this->confirmadaEm;
    }

    public function foiConfirmada(): bool
    {
        return $this->confirmadaEm !== null;
    }

    /** Uma ordem saiu (a primeira ou o novo pedido da que expirou sem resposta): guarda-a como a última e conta o pedido. */
    public function registrarPedido(MedOrdem $ordem): void
    {
        $this->ultimaOrdem = $ordem;
        $this->pedidos = min($this->pedidos + 1, 32767);
    }

    /**
     * O Med confirmou a ordem. Só vale quando ela é a última pedida desta concessão (resposta atrasada de ordem antiga não
     * muda nada). Devolve verdadeiro quando era a última.
     */
    public function confirmar(MedOrdem $ordem, \DateTimeImmutable $agora): bool
    {
        if ($this->ultimaOrdem === null || ($this->ultimaOrdem !== $ordem && $this->ultimaOrdem->getId() !== $ordem->getId())) {
            return false;
        }
        $this->confirmadaEm ??= $agora;

        return true;
    }
}
