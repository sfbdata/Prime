<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\MasterMed\Enum\EstadoDaConferencia;
use App\MasterMed\Repository\MedConferenciaDiariaRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Uma execução da conferência diária com o Med (seção 8). Falha do Med não apaga nada: fica `falhou` com o motivo curto. Retenção de 180 dias.
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedConferenciaDiariaRepository::class)]
#[ORM\Table(name: 'med_conferencia_diaria')]
#[ORM\UniqueConstraint(name: 'uniq_med_conferencia_diaria_dia_iniciada_em', columns: ['dia', 'iniciada_em'])]
#[ORM\Index(name: 'idx_med_conferencia_diaria_estado_dia', columns: ['estado', 'dia'])]
class MedConferenciaDiaria
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(name: 'dia', type: 'date_immutable')]
        private \DateTimeImmutable $dia,
        #[ORM\Column(name: 'iniciada_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $iniciadaEm,
        #[ORM\Column(name: 'terminada_em', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $terminadaEm = null,
        #[ORM\Column(name: 'estado', type: 'string', length: 15, enumType: EstadoDaConferencia::class, options: ['default' => 'rodando'])]
        private EstadoDaConferencia $estado = EstadoDaConferencia::Rodando,
        #[ORM\Column(name: 'motivo', type: 'string', length: 60, nullable: true)]
        private ?string $motivo = null,
        #[ORM\Column(name: 'secoes_lidas', type: 'smallint', options: ['default' => '0'])]
        private int $secoesLidas = 0,
        #[ORM\Column(name: 'itens_lidos', type: 'integer', options: ['default' => '0'])]
        private int $itensLidos = 0,
        #[ORM\Column(name: 'correcoes', type: 'integer', options: ['default' => '0'])]
        private int $correcoes = 0,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDia(): \DateTimeImmutable
    {
        return $this->dia;
    }

    public function getIniciadaEm(): \DateTimeImmutable
    {
        return $this->iniciadaEm;
    }

    public function getTerminadaEm(): ?\DateTimeImmutable
    {
        return $this->terminadaEm;
    }

    public function getEstado(): EstadoDaConferencia
    {
        return $this->estado;
    }

    public function getMotivo(): ?string
    {
        return $this->motivo;
    }

    public function getSecoesLidas(): int
    {
        return $this->secoesLidas;
    }

    public function getItensLidos(): int
    {
        return $this->itensLidos;
    }

    public function getCorrecoes(): int
    {
        return $this->correcoes;
    }

    /** O retrato foi lido inteiro e aplicado: a conferência do dia é boa (a "última conferência boa" do painel). */
    public function terminarBoa(\DateTimeImmutable $agora, int $secoesLidas, int $itensLidos, int $correcoes): void
    {
        $this->encerrar(EstadoDaConferencia::Boa, null, $agora);
        $this->secoesLidas = $secoesLidas;
        $this->itensLidos = $itensLidos;
        $this->correcoes = $correcoes;
    }

    /** O Med respondeu fora do contrato: nada foi aplicado. O motivo é um código curto, nunca um valor. */
    public function abandonar(string $motivo, \DateTimeImmutable $agora): void
    {
        $this->encerrar(EstadoDaConferencia::Abandonada, $motivo, $agora);
    }

    /** O Med não respondeu ou respondeu com erro: nada foi aplicado e o espelho fica como estava. */
    public function falhar(string $motivo, \DateTimeImmutable $agora): void
    {
        $this->encerrar(EstadoDaConferencia::Falhou, $motivo, $agora);
    }

    private function encerrar(EstadoDaConferencia $estado, ?string $motivo, \DateTimeImmutable $agora): void
    {
        if ($this->estado !== EstadoDaConferencia::Rodando) {
            throw new \DomainException('Só a conferência que está rodando pode ser encerrada.');
        }
        $this->estado = $estado;
        $this->motivo = $motivo === null ? null : mb_substr($motivo, 0, 60);
        $this->terminadaEm = $agora;
    }
}
