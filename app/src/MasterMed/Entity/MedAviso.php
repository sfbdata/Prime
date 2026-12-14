<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\Entity\Auth\User;
use App\MasterMed\Repository\MedAvisoRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use App\Shared\Contract\Auditavel;
use Doctrine\ORM\Mapping as ORM;

/**
 * Um aviso da Central de Notificações (spec master-med 4 regra 13; desenho 21, V.notif): o texto que aparece dentro do
 * painel do médico, para todas as contas. Quem cria é o Master do BlueJus ou o Master Med; criar já PEDE ao Med
 * (`aviso.publicar`, sem conta). O aviso publicado não pode ser retirado: o Med não tem ordem para isso.
 *
 * `publicadoEm` é o instante em que o Med CONFIRMOU: só muda quando a ordem que o publica é a última pedida sobre ele e o
 * Med a confirma ({@see confirmarPublicado()}). `ultimaOrdem` liga o aviso ao pedido do Master (a ordem não diz de que
 * aviso é, porque os dados dela são cifrados). O alvo da spec não é coluna: hoje só existe "Todas as contas".
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório. Auditável (o cadastro roda no escopo de plataforma).
 */
#[SemIsolamentoDeTenant('Cadastro global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedAvisoRepository::class)]
#[ORM\Table(name: 'med_aviso')]
#[ORM\Index(name: 'idx_med_aviso_ultima_ordem', columns: ['ultima_ordem_id'])]
class MedAviso implements Auditavel
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'publicado_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $publicadoEm = null;

    #[ORM\ManyToOne(targetEntity: MedOrdem::class)]
    #[ORM\JoinColumn(name: 'ultima_ordem_id', nullable: true, onDelete: 'SET NULL')]
    private ?MedOrdem $ultimaOrdem = null;

    public function __construct(
        #[ORM\Column(name: 'titulo', type: 'string', length: 80)]
        private string $titulo,
        #[ORM\Column(name: 'texto', type: 'string', length: 500)]
        private string $texto,
        #[ORM\Column(name: 'expira_em', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $expiraEm,
        #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $criadoEm,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'criado_por_id', nullable: true, onDelete: 'SET NULL')]
        private ?User $criadoPor,
        #[ORM\Column(name: 'criado_por_nome', type: 'string', length: 120)]
        private string $criadoPorNome,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitulo(): string
    {
        return $this->titulo;
    }

    public function getTexto(): string
    {
        return $this->texto;
    }

    /** O fim da vida do aviso no painel do médico (fim do dia escolhido, no fuso do sistema); nulo = sem prazo. */
    public function getExpiraEm(): ?\DateTimeImmutable
    {
        return $this->expiraEm;
    }

    public function getPublicadoEm(): ?\DateTimeImmutable
    {
        return $this->publicadoEm;
    }

    /** O Med confirmou a publicação. */
    public function foiPublicado(): bool
    {
        return $this->publicadoEm !== null;
    }

    public function getUltimaOrdem(): ?MedOrdem
    {
        return $this->ultimaOrdem;
    }

    public function getCriadoEm(): \DateTimeImmutable
    {
        return $this->criadoEm;
    }

    public function getCriadoPor(): ?User
    {
        return $this->criadoPor;
    }

    public function getCriadoPorNome(): string
    {
        return $this->criadoPorNome;
    }

    /** Guarda o pedido do Master sobre este aviso (na mesma gravação da ordem). */
    public function ligarAOrdem(MedOrdem $ordem): void
    {
        $this->ultimaOrdem = $ordem;
    }

    /**
     * O Med confirmou a ordem `aviso.publicar`. Só vale quando ela é a ordem que o aviso guarda: a confirmação de outra ordem
     * não o publica. Já publicado, o primeiro instante fica. Devolve verdadeiro quando a ordem era a do aviso.
     */
    public function confirmarPublicado(MedOrdem $ordem, \DateTimeImmutable $quando): bool
    {
        if ($this->ultimaOrdem === null || ($this->ultimaOrdem !== $ordem && $this->ultimaOrdem->getId() !== $ordem->getId())) {
            return false;
        }
        $this->publicadoEm ??= $quando;

        return true;
    }
}
