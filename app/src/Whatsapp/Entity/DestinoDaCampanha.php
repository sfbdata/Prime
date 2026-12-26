<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Tenant\Tenant;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Enum\MotivoForaDoEnvio;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDoDestino;
use App\Whatsapp\Repository\DestinoDaCampanhaRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Um contato numa campanha (spec §4.6): na fila, enviado (com a mensagem que saiu) ou fora, com o motivo. O
 * `tenant_id` é sempre o da campanha (gravado no construtor), para o filtro do escritório e a purga alcançarem a linha.
 *
 * `posicao` é a ordem na fila (1, 2, 3...), que dá o "Enviando i de N" e o intervalo crescente entre os envios.
 */
#[ORM\Entity(repositoryClass: DestinoDaCampanhaRepository::class)]
#[ORM\Table(name: 'whatsapp_campanha_destino')]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_campanha_destino', columns: ['campanha_id', 'contato_id'])]
#[ORM\Index(name: 'idx_whatsapp_campanha_destino_situacao', columns: ['campanha_id', 'situacao'])]
class DestinoDaCampanha implements TenantAware
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
    private Tenant $tenant;

    #[ORM\ManyToOne(targetEntity: CampanhaDoWhatsapp::class)]
    #[ORM\JoinColumn(name: 'campanha_id', nullable: false, onDelete: 'CASCADE')]
    private CampanhaDoWhatsapp $campanha;

    #[ORM\ManyToOne(targetEntity: ContatoDoWhatsapp::class)]
    #[ORM\JoinColumn(name: 'contato_id', nullable: false, onDelete: 'CASCADE')]
    private ContatoDoWhatsapp $contato;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $posicao;

    #[ORM\Column(length: 10, enumType: SituacaoDoDestino::class)]
    private SituacaoDoDestino $situacao;

    #[ORM\Column(name: 'motivo_fora', length: 20, nullable: true, enumType: MotivoForaDoEnvio::class)]
    private ?MotivoForaDoEnvio $motivoFora;

    #[ORM\ManyToOne(targetEntity: MensagemDoWhatsapp::class)]
    #[ORM\JoinColumn(name: 'mensagem_id', nullable: true, onDelete: 'SET NULL')]
    private ?MensagemDoWhatsapp $mensagem = null;

    #[ORM\Column(name: 'atualizado_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $atualizadoEm;

    private function __construct(CampanhaDoWhatsapp $campanha, ContatoDoWhatsapp $contato, ?int $posicao, ?MotivoForaDoEnvio $motivo, \DateTimeImmutable $agora)
    {
        if ($contato->getTenant() !== $campanha->getTenant()) {
            throw new \LogicException('O contato é de outro escritório.');
        }
        $this->tenant = $campanha->getTenant();
        $this->campanha = $campanha;
        $this->contato = $contato;
        $this->posicao = $posicao;
        $this->motivoFora = $motivo;
        $this->situacao = null === $motivo ? SituacaoDoDestino::NaFila : SituacaoDoDestino::Fora;
        $this->atualizadoEm = $agora;
    }

    public static function naFila(CampanhaDoWhatsapp $campanha, ContatoDoWhatsapp $contato, int $posicao, \DateTimeImmutable $agora): self
    {
        return new self($campanha, $contato, $posicao, null, $agora);
    }

    public static function fora(CampanhaDoWhatsapp $campanha, ContatoDoWhatsapp $contato, MotivoForaDoEnvio $motivo, \DateTimeImmutable $agora): self
    {
        return new self($campanha, $contato, null, $motivo, $agora);
    }

    /** Saiu da lista depois de entrar na fila (bloqueado ou descadastrado no meio do caminho). */
    public function tirarDaLista(MotivoForaDoEnvio $motivo, \DateTimeImmutable $agora): void
    {
        if (SituacaoDoDestino::NaFila !== $this->situacao) {
            return;
        }
        $this->situacao = SituacaoDoDestino::Fora;
        $this->motivoFora = $motivo;
        $this->atualizadoEm = $agora;
    }

    /** A mensagem foi gravada e passou pela Meta: enviada, ou falha com o erro na mensagem. */
    public function registrarEnvio(MensagemDoWhatsapp $mensagem, \DateTimeImmutable $agora): void
    {
        $this->mensagem = $mensagem;
        $this->situacao = SituacaoDaMensagem::Falha === $mensagem->getSituacao() ? SituacaoDoDestino::Falha : SituacaoDoDestino::Enviada;
        $this->atualizadoEm = $agora;
    }

    public function estaNaFila(): bool
    {
        return SituacaoDoDestino::NaFila === $this->situacao;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getCampanha(): CampanhaDoWhatsapp
    {
        return $this->campanha;
    }

    public function getContato(): ContatoDoWhatsapp
    {
        return $this->contato;
    }

    public function getPosicao(): ?int
    {
        return $this->posicao;
    }

    public function getSituacao(): SituacaoDoDestino
    {
        return $this->situacao;
    }

    public function getMotivoFora(): ?MotivoForaDoEnvio
    {
        return $this->motivoFora;
    }

    public function getMensagem(): ?MensagemDoWhatsapp
    {
        return $this->mensagem;
    }

    public function getAtualizadoEm(): \DateTimeImmutable
    {
        return $this->atualizadoEm;
    }
}
