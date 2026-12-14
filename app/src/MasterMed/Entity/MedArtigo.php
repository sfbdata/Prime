<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\MasterMed\DTO\RetratoDoArtigo;
use App\MasterMed\Enum\ResultadoDaConferenciaDoArtigo;
use App\MasterMed\Enum\SituacaoDoArtigo;
use App\MasterMed\Repository\MedArtigoRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Espelho de um artigo da conta do médico no Med (spec master-med 4 regra 15 e 8). Só metadados: os ÚNICOS textos que
 * entram são o título (até 160 caracteres) e o autor (até 120); o texto do artigo nunca vem para cá. O resultado da
 * conferência e o motivo do bloqueio são códigos curtos, guardados como o Med os manda.
 *
 * O rascunho nunca sai do Med; se vier, é guardado e não aparece na tela ({@see SituacaoDoArtigo::apareceNaTela()}).
 * `ultimaOrdem` liga o artigo ao último pedido do Master sobre ele (a ordem não diz de que artigo é, porque os dados
 * dela são cifrados).
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedArtigoRepository::class)]
#[ORM\Table(name: 'med_artigo')]
#[ORM\UniqueConstraint(name: 'uniq_med_artigo_id_no_med', columns: ['id_no_med'])]
#[ORM\Index(name: 'idx_med_artigo_conta', columns: ['conta_id'])]
class MedArtigo
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: MedOrdem::class)]
    #[ORM\JoinColumn(name: 'ultima_ordem_id', nullable: true, onDelete: 'SET NULL')]
    private ?MedOrdem $ultimaOrdem = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MedConta::class)]
        #[ORM\JoinColumn(name: 'conta_id', nullable: false, onDelete: 'CASCADE')]
        private MedConta $conta,
        #[ORM\Column(name: 'id_no_med', type: 'integer')]
        private int $idNoMed,
        #[ORM\Column(name: 'titulo', type: 'string', length: 160)]
        private string $titulo,
        #[ORM\Column(name: 'autor', type: 'string', length: 120)]
        private string $autor,
        #[ORM\Column(name: 'data', type: 'date_immutable')]
        private \DateTimeImmutable $data,
        #[ORM\Column(name: 'situacao', type: 'string', length: 30, enumType: SituacaoDoArtigo::class)]
        private SituacaoDoArtigo $situacao,
        #[ORM\Column(name: 'instante_do_ultimo_fato', type: 'datetime_immutable')]
        private \DateTimeImmutable $instanteDoUltimoFato,
        #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $criadoEm,
        #[ORM\Column(name: 'atualizado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $atualizadoEm,
        #[ORM\Column(name: 'resultado_da_conferencia', type: 'string', length: 40, nullable: true)]
        private ?string $resultadoDaConferencia = null,
        #[ORM\Column(name: 'motivo', type: 'string', length: 60, nullable: true)]
        private ?string $motivo = null,
    ) {
    }

    /** O artigo novo no espelho, com o retrato do primeiro fato que chegou dele. */
    public static function doRetrato(MedConta $conta, RetratoDoArtigo $retrato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): self
    {
        return new self(
            $conta,
            $retrato->idNoMed,
            $retrato->titulo,
            $retrato->autor,
            $retrato->data,
            $retrato->situacao,
            $instanteDoFato,
            $agora,
            $agora,
            $retrato->resultadoDaConferencia,
            $retrato->motivo,
        );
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

    public function getTitulo(): string
    {
        return $this->titulo;
    }

    public function getAutor(): string
    {
        return $this->autor;
    }

    public function getData(): \DateTimeImmutable
    {
        return $this->data;
    }

    public function getSituacao(): SituacaoDoArtigo
    {
        return $this->situacao;
    }

    public function getResultadoDaConferencia(): ?string
    {
        return $this->resultadoDaConferencia;
    }

    public function getMotivo(): ?string
    {
        return $this->motivo;
    }

    public function getUltimaOrdem(): ?MedOrdem
    {
        return $this->ultimaOrdem;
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

    /** O resultado da conferência, quando é um dos que o Med manda; código desconhecido (ou ausente) devolve nulo. */
    public function resultado(): ?ResultadoDaConferenciaDoArtigo
    {
        return $this->resultadoDaConferencia === null ? null : ResultadoDaConferenciaDoArtigo::tryFrom($this->resultadoDaConferencia);
    }

    /**
     * Troca o artigo pelo retrato do fato (spec master-med 7.1). Fato mais velho que o último aplicado é descartado e
     * devolve falso: um retrato atrasado nunca desfaz o estado mais novo. Igual ou mais novo aplica tudo.
     */
    public function aplicarRetrato(RetratoDoArtigo $retrato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): bool
    {
        if ($instanteDoFato < $this->instanteDoUltimoFato) {
            return false;
        }
        $this->titulo = $retrato->titulo;
        $this->autor = $retrato->autor;
        $this->data = $retrato->data;
        $this->resultadoDaConferencia = $retrato->resultadoDaConferencia;
        $this->motivo = $retrato->motivo;
        $this->situacao = $retrato->situacao;
        $this->instanteDoUltimoFato = $instanteDoFato;
        $this->atualizadoEm = $agora;

        return true;
    }

    /** Guarda o último pedido do Master sobre este artigo (na mesma gravação da ordem). */
    public function ligarAOrdem(MedOrdem $ordem): void
    {
        $this->ultimaOrdem = $ordem;
    }
}
