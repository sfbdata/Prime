<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\MasterMed\Enum\PapelDoUsuario;
use App\MasterMed\Enum\SituacaoDoUsuario;
use App\MasterMed\Repository\MedUsuarioRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Espelho de quem acessa cada conta do Med (seção 2). O mesmo usuário do Med pode estar em duas contas, por isso a chave é (conta, id_no_med). Nunca guarda e-mail.
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedUsuarioRepository::class)]
#[ORM\Table(name: 'med_usuario')]
#[ORM\UniqueConstraint(name: 'uniq_med_usuario_conta_id_no_med', columns: ['conta_id', 'id_no_med'])]
#[ORM\Index(name: 'idx_med_usuario_conta_situacao', columns: ['conta_id', 'situacao'])]
#[ORM\Index(name: 'idx_med_usuario_nome', columns: ['nome'])]
class MedUsuario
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
        #[ORM\Column(name: 'nome', type: 'string', length: 160)]
        private string $nome,
        #[ORM\Column(name: 'papel', type: 'string', length: 20, enumType: PapelDoUsuario::class)]
        private PapelDoUsuario $papel,
        #[ORM\Column(name: 'situacao', type: 'string', length: 20, enumType: SituacaoDoUsuario::class)]
        private SituacaoDoUsuario $situacao,
        #[ORM\Column(name: 'instante_do_ultimo_fato', type: 'datetime_immutable')]
        private \DateTimeImmutable $instanteDoUltimoFato,
        #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $criadoEm,
        #[ORM\Column(name: 'atualizado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $atualizadoEm,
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

    public function getIdNoMed(): int
    {
        return $this->idNoMed;
    }

    public function getNome(): string
    {
        return $this->nome;
    }

    public function getPapel(): PapelDoUsuario
    {
        return $this->papel;
    }

    public function getSituacao(): SituacaoDoUsuario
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

    /**
     * Troca o usuário pelo retrato do fato (spec master-med 7.1). Fato mais velho que o último aplicado é descartado e
     * devolve falso. `usuario.removido` também passa por aqui: a linha fica, com a situação removido.
     */
    public function aplicarRetrato(
        string $nome,
        PapelDoUsuario $papel,
        SituacaoDoUsuario $situacao,
        \DateTimeImmutable $instanteDoFato,
        \DateTimeImmutable $agora,
    ): bool {
        if ($instanteDoFato < $this->instanteDoUltimoFato) {
            return false;
        }
        $this->nome = $nome;
        $this->papel = $papel;
        $this->situacao = $situacao;
        $this->instanteDoUltimoFato = $instanteDoFato;
        $this->atualizadoEm = $agora;

        return true;
    }
}
