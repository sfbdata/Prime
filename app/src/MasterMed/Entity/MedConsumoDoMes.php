<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\MasterMed\Repository\MedConsumoDoMesRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Consumo agregado da conta no mês (seção 4): só números, nunca por tipo de documento, dia ou diagnóstico. Retenção de 36 meses.
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedConsumoDoMesRepository::class)]
#[ORM\Table(name: 'med_consumo_do_mes')]
#[ORM\UniqueConstraint(name: 'uniq_med_consumo_do_mes_conta_mes', columns: ['conta_id', 'mes'])]
#[ORM\Index(name: 'idx_med_consumo_do_mes_mes', columns: ['mes'])]
class MedConsumoDoMes
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MedConta::class)]
        #[ORM\JoinColumn(name: 'conta_id', nullable: false, onDelete: 'CASCADE')]
        private MedConta $conta,
        #[ORM\Column(name: 'mes', type: 'string', length: 7, options: ['fixed' => true])]
        private string $mes,
        #[ORM\Column(name: 'instante_do_ultimo_fato', type: 'datetime_immutable')]
        private \DateTimeImmutable $instanteDoUltimoFato,
        #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $criadoEm,
        #[ORM\Column(name: 'atualizado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $atualizadoEm,
        #[ORM\Column(name: 'atendimentos', type: 'integer', options: ['default' => '0'])]
        private int $atendimentos = 0,
        #[ORM\Column(name: 'documentos', type: 'integer', options: ['default' => '0'])]
        private int $documentos = 0,
        #[ORM\Column(name: 'armazenamento_usado', type: 'bigint', options: ['default' => '0'])]
        private int $armazenamentoUsado = 0,
        #[ORM\Column(name: 'usuarios', type: 'smallint', options: ['default' => '0'])]
        private int $usuarios = 0,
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

    public function getMes(): string
    {
        return $this->mes;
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

    public function getAtendimentos(): int
    {
        return $this->atendimentos;
    }

    public function getDocumentos(): int
    {
        return $this->documentos;
    }

    public function getArmazenamentoUsado(): int
    {
        return $this->armazenamentoUsado;
    }

    public function getUsuarios(): int
    {
        return $this->usuarios;
    }

    /**
     * Troca os números do mês pelo retrato do fato (spec master-med 7.1). Fato mais velho que o último aplicado é
     * descartado e devolve falso.
     */
    public function aplicarRetrato(
        int $atendimentos,
        int $documentos,
        int $armazenamentoUsado,
        int $usuarios,
        \DateTimeImmutable $instanteDoFato,
        \DateTimeImmutable $agora,
    ): bool {
        if ($instanteDoFato < $this->instanteDoUltimoFato) {
            return false;
        }
        $this->atendimentos = $atendimentos;
        $this->documentos = $documentos;
        $this->armazenamentoUsado = $armazenamentoUsado;
        $this->usuarios = $usuarios;
        $this->instanteDoUltimoFato = $instanteDoFato;
        $this->atualizadoEm = $agora;

        return true;
    }
}
