<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\MasterMed\Enum\OrigemDaVisita;
use App\MasterMed\Repository\MedSiteDoDiaRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Visitas e contatos do site da conta num dia, por origem (spec master-med 4 regra 14 e 8). Só números agregados:
 * nada do visitante (sem IP, navegador, termo pesquisado ou página). Disponibilidade, tempo e erros não existem aqui
 * porque o Med ainda não os mede.
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedSiteDoDiaRepository::class)]
#[ORM\Table(name: 'med_site_do_dia')]
#[ORM\UniqueConstraint(name: 'uniq_med_site_do_dia_conta_dia_origem', columns: ['conta_id', 'dia', 'origem'])]
#[ORM\Index(name: 'idx_med_site_do_dia_dia', columns: ['dia'])]
class MedSiteDoDia
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MedConta::class)]
        #[ORM\JoinColumn(name: 'conta_id', nullable: false, onDelete: 'CASCADE')]
        private MedConta $conta,
        #[ORM\Column(name: 'dia', type: 'date_immutable')]
        private \DateTimeImmutable $dia,
        #[ORM\Column(name: 'origem', type: 'string', length: 10, enumType: OrigemDaVisita::class)]
        private OrigemDaVisita $origem,
        #[ORM\Column(name: 'instante_do_ultimo_fato', type: 'datetime_immutable')]
        private \DateTimeImmutable $instanteDoUltimoFato,
        #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $criadoEm,
        #[ORM\Column(name: 'atualizado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $atualizadoEm,
        #[ORM\Column(name: 'visitas', type: 'integer', options: ['default' => '0'])]
        private int $visitas = 0,
        #[ORM\Column(name: 'contatos', type: 'integer', options: ['default' => '0'])]
        private int $contatos = 0,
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

    public function getDia(): \DateTimeImmutable
    {
        return $this->dia;
    }

    public function getOrigem(): OrigemDaVisita
    {
        return $this->origem;
    }

    public function getInstanteDoUltimoFato(): \DateTimeImmutable
    {
        return $this->instanteDoUltimoFato;
    }

    public function getVisitas(): int
    {
        return $this->visitas;
    }

    public function getContatos(): int
    {
        return $this->contatos;
    }

    /** Troca os números pelo retrato do fato. Fato mais velho que o último aplicado é descartado e devolve falso. */
    public function aplicarRetrato(int $visitas, int $contatos, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): bool
    {
        if ($instanteDoFato < $this->instanteDoUltimoFato) {
            return false;
        }
        $this->visitas = $visitas;
        $this->contatos = $contatos;
        $this->instanteDoUltimoFato = $instanteDoFato;
        $this->atualizadoEm = $agora;

        return true;
    }
}
