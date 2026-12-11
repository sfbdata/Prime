<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\MasterMed\Enum\ResultadoDoFato;
use App\MasterMed\Repository\MedFatoRecebidoRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Recibo de cada mensagem recebida do Med (seção 5): anti-repetição e trilha. Não guarda o corpo nem o valor de campo recusado, só metadados e o SHA-256 do corpo. Retenção de 90 dias.
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedFatoRecebidoRepository::class)]
#[ORM\Table(name: 'med_fato_recebido')]
#[ORM\UniqueConstraint(name: 'uniq_med_fato_recebido_id_da_mensagem', columns: ['id_da_mensagem'])]
#[ORM\Index(name: 'idx_med_fato_recebido_recebido_em', columns: ['recebido_em'])]
#[ORM\Index(name: 'idx_med_fato_recebido_resultado_recebido_em', columns: ['resultado', 'recebido_em'])]
#[ORM\Index(name: 'idx_med_fato_recebido_conta_recebido_em', columns: ['conta_id', 'recebido_em'])]
class MedFatoRecebido
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(name: 'id_da_mensagem', type: 'string', length: 36, options: ['fixed' => true])]
        private string $idDaMensagem,
        #[ORM\Column(name: 'id_da_chave', type: 'string', length: 40)]
        private string $idDaChave,
        #[ORM\Column(name: 'tipo', type: 'string', length: 40)]
        private string $tipo,
        #[ORM\Column(name: 'recebido_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $recebidoEm,
        #[ORM\Column(name: 'resultado', type: 'string', length: 15, enumType: ResultadoDoFato::class)]
        private ResultadoDoFato $resultado,
        #[ORM\Column(name: 'hash_do_corpo', type: 'string', length: 64, options: ['fixed' => true])]
        private string $hashDoCorpo,
        #[ORM\Column(name: 'versao', type: 'smallint', options: ['default' => '1'])]
        private int $versao = 1,
        #[ORM\Column(name: 'aconteceu_em', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $aconteceuEm = null,
        #[ORM\Column(name: 'motivo', type: 'string', length: 60, nullable: true)]
        private ?string $motivo = null,
        #[ORM\ManyToOne(targetEntity: MedConta::class)]
        #[ORM\JoinColumn(name: 'conta_id', nullable: true, onDelete: 'SET NULL')]
        private ?MedConta $conta = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIdDaMensagem(): string
    {
        return $this->idDaMensagem;
    }

    public function getIdDaChave(): string
    {
        return $this->idDaChave;
    }

    public function getTipo(): string
    {
        return $this->tipo;
    }

    public function getRecebidoEm(): \DateTimeImmutable
    {
        return $this->recebidoEm;
    }

    public function getResultado(): ResultadoDoFato
    {
        return $this->resultado;
    }

    public function getHashDoCorpo(): string
    {
        return $this->hashDoCorpo;
    }

    public function getVersao(): int
    {
        return $this->versao;
    }

    public function getAconteceuEm(): ?\DateTimeImmutable
    {
        return $this->aconteceuEm;
    }

    public function getMotivo(): ?string
    {
        return $this->motivo;
    }

    public function getConta(): ?MedConta
    {
        return $this->conta;
    }
}
