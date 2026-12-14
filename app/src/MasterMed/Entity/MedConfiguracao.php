<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\Entity\Auth\User;
use App\MasterMed\Enum\ModeloDeFabrica;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Repository\MedConfiguracaoRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use App\Shared\Contract\Auditavel;
use Doctrine\ORM\Mapping as ORM;

/**
 * As configurações globais do Med (spec master-med 4, regra 8; desenho 21, V.config). É um HISTÓRICO: cada salvamento é
 * uma linha nova e a vigente é a última por (`salvaEm`, `id`). Assim a trilha tem quem e quando, sem outra tabela.
 * A linha nunca é alterada depois de gravada. Auditável (o salvamento roda no escopo de plataforma).
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Configuração global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedConfiguracaoRepository::class)]
#[ORM\Table(name: 'med_configuracao')]
#[ORM\Index(name: 'idx_med_configuracao_salva_em', columns: ['salva_em'])]
class MedConfiguracao implements Auditavel
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(name: 'dominio', type: 'string', length: 253)]
        private string $dominio,
        #[ORM\Column(name: 'modelo', type: 'string', length: 20, enumType: ModeloDeFabrica::class)]
        private ModeloDeFabrica $modelo,
        #[ORM\Column(name: 'armazenamento_padrao', type: 'bigint')]
        private int $armazenamentoPadrao,
        #[ORM\Column(name: 'usuarios_por_conta', type: 'smallint')]
        private int $usuariosPorConta,
        #[ORM\Column(name: 'agenda_padrao', type: 'string', length: 10, enumType: SituacaoDaAgenda::class)]
        private SituacaoDaAgenda $agendaPadrao,
        #[ORM\Column(name: 'exige_questionario', type: 'boolean')]
        private bool $exigeQuestionario,
        #[ORM\Column(name: 'exige_conferencia_de_crm', type: 'boolean')]
        private bool $exigeConferenciaDeCrm,
        #[ORM\Column(name: 'salva_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $salvaEm,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'salva_por_id', nullable: true, onDelete: 'SET NULL')]
        private ?User $salvaPor,
        #[ORM\Column(name: 'salva_por_nome', type: 'string', length: 120)]
        private string $salvaPorNome,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDominio(): string
    {
        return $this->dominio;
    }

    public function getModelo(): ModeloDeFabrica
    {
        return $this->modelo;
    }

    public function getArmazenamentoPadrao(): int
    {
        return $this->armazenamentoPadrao;
    }

    public function getUsuariosPorConta(): int
    {
        return $this->usuariosPorConta;
    }

    public function getAgendaPadrao(): SituacaoDaAgenda
    {
        return $this->agendaPadrao;
    }

    public function exigeQuestionario(): bool
    {
        return $this->exigeQuestionario;
    }

    public function exigeConferenciaDeCrm(): bool
    {
        return $this->exigeConferenciaDeCrm;
    }

    public function getSalvaEm(): \DateTimeImmutable
    {
        return $this->salvaEm;
    }

    public function getSalvaPor(): ?User
    {
        return $this->salvaPor;
    }

    public function getSalvaPorNome(): string
    {
        return $this->salvaPorNome;
    }
}
