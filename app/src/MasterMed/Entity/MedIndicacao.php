<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\MasterMed\DTO\RetratoDaIndicacao;
use App\MasterMed\Enum\SituacaoDaIndicacao;
use App\MasterMed\Repository\MedIndicacaoRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Espelho de uma indicação de médico por médico no Med (spec master-med 4 regra 10 e 8). A conta é quem indicou. O
 * ÚNICO texto que entra é o nome do indicado (até 120 caracteres); nunca o e-mail do convite. O prêmio não é guardado:
 * sai da situação (conta criada rende o destaque na vitrine).
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedIndicacaoRepository::class)]
#[ORM\Table(name: 'med_indicacao')]
#[ORM\UniqueConstraint(name: 'uniq_med_indicacao_id_no_med', columns: ['id_no_med'])]
#[ORM\Index(name: 'idx_med_indicacao_conta', columns: ['conta_id'])]
class MedIndicacao
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MedConta::class)]
        #[ORM\JoinColumn(name: 'conta_id', nullable: false, onDelete: 'CASCADE')]
        private MedConta $conta,
        #[ORM\Column(name: 'id_no_med', type: 'integer')]
        private int $idNoMed,
        #[ORM\Column(name: 'nome_do_indicado', type: 'string', length: 120)]
        private string $nomeDoIndicado,
        #[ORM\Column(name: 'data', type: 'date_immutable')]
        private \DateTimeImmutable $data,
        #[ORM\Column(name: 'situacao', type: 'string', length: 20, enumType: SituacaoDaIndicacao::class)]
        private SituacaoDaIndicacao $situacao,
        #[ORM\Column(name: 'instante_do_ultimo_fato', type: 'datetime_immutable')]
        private \DateTimeImmutable $instanteDoUltimoFato,
        #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $criadoEm,
        #[ORM\Column(name: 'atualizado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $atualizadoEm,
    ) {
    }

    public static function doRetrato(MedConta $conta, RetratoDaIndicacao $retrato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): self
    {
        return new self($conta, $retrato->idNoMed, $retrato->nomeDoIndicado, $retrato->data, $retrato->situacao, $instanteDoFato, $agora, $agora);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getConta(): MedConta
    {
        return $this->conta;
    }

    public function getIdNoMed(): int
    {
        return $this->idNoMed;
    }

    public function getNomeDoIndicado(): string
    {
        return $this->nomeDoIndicado;
    }

    public function getData(): \DateTimeImmutable
    {
        return $this->data;
    }

    public function getSituacao(): SituacaoDaIndicacao
    {
        return $this->situacao;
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

    /** Troca a indicação pelo retrato do fato. Fato mais velho que o último aplicado é descartado e devolve falso. */
    public function aplicarRetrato(RetratoDaIndicacao $retrato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): bool
    {
        if ($instanteDoFato < $this->instanteDoUltimoFato) {
            return false;
        }
        $this->nomeDoIndicado = $retrato->nomeDoIndicado;
        $this->data = $retrato->data;
        $this->situacao = $retrato->situacao;
        $this->instanteDoUltimoFato = $instanteDoFato;
        $this->atualizadoEm = $agora;

        return true;
    }
}
