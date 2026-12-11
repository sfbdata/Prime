<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\MasterMed\Enum\EstadoDaIntegracao;
use App\MasterMed\Enum\SentidoDaIntegracao;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Estado da ligação com o Med (seção 7): uma linha por chave e sentido. Guarda só o identificador da chave, nunca o segredo nem o endereço do Med.
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedIntegracaoRepository::class)]
#[ORM\Table(name: 'med_integracao')]
#[ORM\UniqueConstraint(name: 'uniq_med_integracao_chave_sentido', columns: ['id_da_chave', 'sentido'])]
class MedIntegracao
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(name: 'id_da_chave', type: 'string', length: 40)]
        private string $idDaChave,
        #[ORM\Column(name: 'sentido', type: 'string', length: 10, enumType: SentidoDaIntegracao::class)]
        private SentidoDaIntegracao $sentido,
        #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $criadoEm,
        #[ORM\Column(name: 'atualizado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $atualizadoEm,
        #[ORM\Column(name: 'estado', type: 'string', length: 15, enumType: EstadoDaIntegracao::class, options: ['default' => 'sem_conexao'])]
        private EstadoDaIntegracao $estado = EstadoDaIntegracao::SemConexao,
        #[ORM\Column(name: 'ultimo_fato_em', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $ultimoFatoEm = null,
        #[ORM\Column(name: 'ultima_ordem_entregue_em', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $ultimaOrdemEntregueEm = null,
        #[ORM\Column(name: 'ultima_conferencia_em', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $ultimaConferenciaEm = null,
        #[ORM\Column(name: 'correcoes_da_ultima_conferencia', type: 'integer', nullable: true)]
        private ?int $correcoesDaUltimaConferencia = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIdDaChave(): string
    {
        return $this->idDaChave;
    }

    public function getSentido(): SentidoDaIntegracao
    {
        return $this->sentido;
    }

    public function getCriadoEm(): \DateTimeImmutable
    {
        return $this->criadoEm;
    }

    public function getAtualizadoEm(): \DateTimeImmutable
    {
        return $this->atualizadoEm;
    }

    public function getEstado(): EstadoDaIntegracao
    {
        return $this->estado;
    }

    public function getUltimoFatoEm(): ?\DateTimeImmutable
    {
        return $this->ultimoFatoEm;
    }

    public function getUltimaOrdemEntregueEm(): ?\DateTimeImmutable
    {
        return $this->ultimaOrdemEntregueEm;
    }

    public function getUltimaConferenciaEm(): ?\DateTimeImmutable
    {
        return $this->ultimaConferenciaEm;
    }

    public function getCorrecoesDaUltimaConferencia(): ?int
    {
        return $this->correcoesDaUltimaConferencia;
    }

    /** Um fato aceito por esta chave: a ligação está viva. */
    public function registrarFatoRecebido(\DateTimeImmutable $agora): void
    {
        $this->ultimoFatoEm = $agora;
        $this->estado = EstadoDaIntegracao::Ativa;
        $this->atualizadoEm = $agora;
    }

    /** O Med respondeu 200 a uma ordem mandada com esta chave (API 2): a ligação está viva. */
    public function registrarOrdemEntregue(\DateTimeImmutable $agora): void
    {
        $this->ultimaOrdemEntregueEm = $agora;
        $this->estado = EstadoDaIntegracao::Ativa;
        $this->atualizadoEm = $agora;
    }

    /** Uma conferência diária boa com esta chave (API 2): quando foi e quantas correções fez. A ligação está viva. */
    public function registrarConferencia(\DateTimeImmutable $agora, int $correcoes): void
    {
        $this->ultimaConferenciaEm = $agora;
        $this->correcoesDaUltimaConferencia = $correcoes;
        $this->estado = EstadoDaIntegracao::Ativa;
        $this->atualizadoEm = $agora;
    }
}
