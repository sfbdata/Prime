<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\Entity\Auth\User;
use App\MasterMed\Enum\TipoDaInscricao;
use App\MasterMed\Repository\MedInscricaoRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use App\Shared\Contract\Auditavel;
use Doctrine\ORM\Mapping as ORM;

/**
 * CRM e RQE do médico, para a revisão de CRM (seção 3). Tabela nova, distinta da InscricaoOab (que é de escritório). Nasce vazia até o Med mandar o fato. Auditável desde o P5b: a conferência do Master (`conferir`) é ato dele e cai no `audit_log` sem escritório (spec master-med 9, "CRM conferido"). A auditoria é da entidade inteira: a inscrição que o Med incluir ou mudar no espelho também deixa linha.
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedInscricaoRepository::class)]
#[ORM\Table(name: 'med_inscricao')]
#[ORM\UniqueConstraint(name: 'uniq_med_inscricao_conta_uf_numero_tipo', columns: ['conta_id', 'uf', 'numero', 'tipo'])]
#[ORM\Index(name: 'idx_med_inscricao_conselho_conferida', columns: ['situacao_no_conselho', 'conferida_em'])]
#[ORM\Index(name: 'idx_med_inscricao_uf_numero', columns: ['uf', 'numero'])]
#[ORM\Index(name: 'idx_med_inscricao_conferida_por', columns: ['conferida_por_id'])]
class MedInscricao implements Auditavel
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MedConta::class)]
        #[ORM\JoinColumn(name: 'conta_id', nullable: false, onDelete: 'CASCADE')]
        private MedConta $conta,
        #[ORM\Column(name: 'uf', type: 'string', length: 2, options: ['fixed' => true])]
        private string $uf,
        #[ORM\Column(name: 'numero', type: 'string', length: 20)]
        private string $numero,
        #[ORM\Column(name: 'tipo', type: 'string', length: 15, enumType: TipoDaInscricao::class)]
        private TipoDaInscricao $tipo,
        #[ORM\Column(name: 'instante_do_ultimo_fato', type: 'datetime_immutable')]
        private \DateTimeImmutable $instanteDoUltimoFato,
        #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $criadoEm,
        #[ORM\Column(name: 'atualizado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $atualizadoEm,
        #[ORM\Column(name: 'id_no_med', type: 'integer', nullable: true)]
        private ?int $idNoMed = null,
        #[ORM\Column(name: 'situacao_no_conselho', type: 'string', length: 20, nullable: true)]
        private ?string $situacaoNoConselho = null,
        #[ORM\Column(name: 'rqe', type: 'string', length: 20, nullable: true)]
        private ?string $rqe = null,
        #[ORM\Column(name: 'especialidade', type: 'string', length: 120, nullable: true)]
        private ?string $especialidade = null,
        #[ORM\Column(name: 'conferida_em', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $conferidaEm = null,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'conferida_por_id', nullable: true, onDelete: 'SET NULL')]
        private ?User $conferidaPor = null,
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

    public function getUf(): string
    {
        return $this->uf;
    }

    public function getNumero(): string
    {
        return $this->numero;
    }

    public function getTipo(): TipoDaInscricao
    {
        return $this->tipo;
    }

    public function getInstanteDoUltimoFato(): \DateTimeImmutable
    {
        return $this->instanteDoUltimoFato;
    }

    public function getCriadoEm(): \DateTimeImmutable
    {
        return $this->criadoEm;
    }

    public function getAtualizadoEm(): \DateTimeImmutable
    {
        return $this->atualizadoEm;
    }

    public function getIdNoMed(): ?int
    {
        return $this->idNoMed;
    }

    public function getSituacaoNoConselho(): ?string
    {
        return $this->situacaoNoConselho;
    }

    public function getRqe(): ?string
    {
        return $this->rqe;
    }

    public function getEspecialidade(): ?string
    {
        return $this->especialidade;
    }

    public function getConferidaEm(): ?\DateTimeImmutable
    {
        return $this->conferidaEm;
    }

    public function getConferidaPor(): ?User
    {
        return $this->conferidaPor;
    }

    /**
     * O Master marcou a inscrição como conferida (spec master-med 4, regra 16). Só grava no BlueJus: o Med ainda não tem
     * tipo de ordem para isto. Devolve falso, sem mudar nada, quando já estava conferida.
     */
    public function conferir(User $por, \DateTimeImmutable $agora): bool
    {
        if ($this->conferidaEm !== null) {
            return false;
        }
        $this->conferidaEm = $agora;
        $this->conferidaPor = $por;

        return true;
    }
}
