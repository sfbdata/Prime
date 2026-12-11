<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\MasterMed\Enum\SecaoDaConferencia;
use App\MasterMed\Enum\TipoDaCorrecao;
use App\MasterMed\Repository\MedCorrecaoDaConferenciaRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * O que diferia numa conferência diária (seção 9): qual registro e qual campo, sem o valor antigo nem o novo (seria dado pessoal). Apagada junto com a conferência.
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedCorrecaoDaConferenciaRepository::class)]
#[ORM\Table(name: 'med_correcao_da_conferencia')]
#[ORM\Index(name: 'idx_med_correcao_conferencia', columns: ['conferencia_id'])]
#[ORM\Index(name: 'idx_med_correcao_secao_id_no_med', columns: ['secao', 'id_no_med'])]
class MedCorrecaoDaConferencia
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MedConferenciaDiaria::class)]
        #[ORM\JoinColumn(name: 'conferencia_id', nullable: false, onDelete: 'CASCADE')]
        private MedConferenciaDiaria $conferencia,
        #[ORM\Column(name: 'secao', type: 'string', length: 15, enumType: SecaoDaConferencia::class)]
        private SecaoDaConferencia $secao,
        #[ORM\Column(name: 'id_no_med', type: 'integer')]
        private int $idNoMed,
        #[ORM\Column(name: 'tipo_da_correcao', type: 'string', length: 15, enumType: TipoDaCorrecao::class)]
        private TipoDaCorrecao $tipoDaCorrecao,
        #[ORM\Column(name: 'corrigida_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $corrigidaEm,
        #[ORM\Column(name: 'conta_id_no_med', type: 'integer', nullable: true)]
        private ?int $contaIdNoMed = null,
        #[ORM\Column(name: 'campo', type: 'string', length: 40, nullable: true)]
        private ?string $campo = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getConferencia(): MedConferenciaDiaria
    {
        return $this->conferencia;
    }

    public function getSecao(): SecaoDaConferencia
    {
        return $this->secao;
    }

    public function getIdNoMed(): int
    {
        return $this->idNoMed;
    }

    public function getTipoDaCorrecao(): TipoDaCorrecao
    {
        return $this->tipoDaCorrecao;
    }

    public function getCorrigidaEm(): \DateTimeImmutable
    {
        return $this->corrigidaEm;
    }

    public function getContaIdNoMed(): ?int
    {
        return $this->contaIdNoMed;
    }

    public function getCampo(): ?string
    {
        return $this->campo;
    }
}
