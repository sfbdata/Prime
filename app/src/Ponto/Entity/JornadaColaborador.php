<?php

namespace App\Ponto\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use App\Shared\Contract\Auditavel;
use App\Shared\Contract\TenantAware;
use Doctrine\ORM\Mapping as ORM;

/**
 * A jornada pessoal de um colaborador NUM escritório (spec `docs/specs/seguranca-b-jornada.md`, regra 1): cada
 * escritório tem a sua, e um escritório nunca altera a do outro. Por cima dela vale a padrão do escritório.
 *
 * Cada linha é uma VERSÃO: vale a partir de `valeAPartirDe` até a véspera da versão seguinte da mesma pessoa no mesmo
 * escritório (spec `docs/specs/ponto-jornada-vigencia.md`). Quem varre dias usa `HistoricoDeJornadas`.
 */
#[ORM\Entity(repositoryClass: \App\Ponto\Repository\JornadaColaboradorRepository::class)]
#[ORM\Table(name: 'jornada_colaborador')]
#[ORM\UniqueConstraint(name: 'uq_jornada_colaborador_vigencia', columns: ['user_id', 'tenant_id', 'vale_a_partir_de'])]
class JornadaColaborador implements Auditavel, TenantAware
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $user = null;

    /** Sem valor só na jornada proposta, que nunca é gravada (`propostaComBlocos`). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Tenant $tenant;

    // Horários em formato HH:mm
    #[ORM\Column(length: 5, nullable: true)]
    private ?string $entrada1 = '09:00';

    #[ORM\Column(length: 5, nullable: true)]
    private ?string $saida1 = '12:00';

    #[ORM\Column(length: 5, nullable: true)]
    private ?string $entrada2 = '13:00';

    #[ORM\Column(length: 5, nullable: true)]
    private ?string $saida2 = '18:00';

    #[ORM\Column]
    private ?int $cargaHorariaDiaria = 480; // em minutos (8h)

    #[ORM\Column]
    private array $diasSemana = [1, 2, 3, 4, 5]; // 1=Segunda, ..., 7=Domingo

    // Sábado: jornada corrida (sem intervalo de almoço)
    #[ORM\Column(length: 5, nullable: true)]
    private ?string $entradaSabado = null;

    #[ORM\Column(length: 5, nullable: true)]
    private ?string $saidaSabado = null;

    #[ORM\Column(nullable: true)]
    private ?int $cargaHorariaSabado = null; // em minutos

    #[ORM\Column]
    private bool $alertaHabilitado = true;

    #[ORM\Column(nullable: true)]
    private ?int $cargaHorariaSemanal = null; // em minutos; null = herda do tenant

    /**
     * @var Collection<int, BlocoJornadaColaborador>
     */
    #[ORM\OneToMany(targetEntity: BlocoJornadaColaborador::class, mappedBy: 'jornadaColaborador', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $blocos;

    /** O dia em que esta versão passa a valer (só a data). A versão mais antiga vale também para os dias anteriores. */
    #[ORM\Column(name: 'vale_a_partir_de', type: 'date_immutable')]
    private \DateTimeImmutable $valeAPartirDe;

    /**
     * Esta versão vale também para os dias anteriores à data dela (spec ponto-jornada-vigencia §10.1). Vem `true` nas
     * jornadas que existiam antes das versões; a versão criada pela tela nasce `false` e vale só da data em diante.
     */
    #[ORM\Column(name: 'cobre_dias_anteriores', options: ['default' => false])]
    private bool $cobreDiasAnteriores = false;

    /**
     * A assinatura da folha com selfie e localização para esta pessoa (spec ponto-folha-code128-e-selfie, M16.1, §3):
     * true ligada, false desligada, null segue o escritório. Versionada como o resto: vale a versão vigente na data da
     * assinatura, e a versão nova copia a da anterior ({@see novaVersao()}, pelo `clone`).
     */
    #[ORM\Column(name: 'assinatura_com_selfie', nullable: true)]
    private ?bool $assinaturaComSelfie = null;

    public function __construct()
    {
        $this->blocos = new ArrayCollection();
        $this->valeAPartirDe = new \DateTimeImmutable('today');
    }

    public function getValeAPartirDe(): \DateTimeImmutable
    {
        return $this->valeAPartirDe;
    }

    public function getAssinaturaComSelfie(): ?bool
    {
        return $this->assinaturaComSelfie;
    }

    /** @param ?bool $assinaturaComSelfie null segue o escritório */
    public function setAssinaturaComSelfie(?bool $assinaturaComSelfie): static
    {
        $this->assinaturaComSelfie = $assinaturaComSelfie;

        return $this;
    }

    public function cobreDiasAnteriores(): bool
    {
        return $this->cobreDiasAnteriores;
    }

    public function setCobreDiasAnteriores(bool $cobre): static
    {
        $this->cobreDiasAnteriores = $cobre;

        return $this;
    }

    public function setValeAPartirDe(\DateTimeInterface $valeAPartirDe): static
    {
        $this->valeAPartirDe = \DateTimeImmutable::createFromInterface($valeAPartirDe)->setTime(0, 0);

        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;
        return $this;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant ?? null;
    }

    public function setTenant(Tenant $tenant): static
    {
        $this->tenant = $tenant;
        return $this;
    }

    public function getEntrada1(): ?string
    {
        return $this->entrada1;
    }

    public function setEntrada1(?string $entrada1): static
    {
        $this->entrada1 = $entrada1;
        return $this;
    }

    public function getSaida1(): ?string
    {
        return $this->saida1;
    }

    public function setSaida1(?string $saida1): static
    {
        $this->saida1 = $saida1;
        return $this;
    }

    public function getEntrada2(): ?string
    {
        return $this->entrada2;
    }

    public function setEntrada2(?string $entrada2): static
    {
        $this->entrada2 = $entrada2;
        return $this;
    }

    public function getSaida2(): ?string
    {
        return $this->saida2;
    }

    public function setSaida2(?string $saida2): static
    {
        $this->saida2 = $saida2;
        return $this;
    }

    public function getCargaHorariaDiaria(): ?int
    {
        return $this->cargaHorariaDiaria;
    }

    public function setCargaHorariaDiaria(int $cargaHorariaDiaria): static
    {
        $this->cargaHorariaDiaria = $cargaHorariaDiaria;
        return $this;
    }

    public function getDiasSemana(): array
    {
        return $this->diasSemana;
    }

    public function setDiasSemana(array $diasSemana): static
    {
        $this->diasSemana = $diasSemana;
        return $this;
    }

    public function getEntradaSabado(): ?string
    {
        return $this->entradaSabado;
    }

    public function setEntradaSabado(?string $entradaSabado): static
    {
        $this->entradaSabado = $entradaSabado;
        return $this;
    }

    public function getSaidaSabado(): ?string
    {
        return $this->saidaSabado;
    }

    public function setSaidaSabado(?string $saidaSabado): static
    {
        $this->saidaSabado = $saidaSabado;
        return $this;
    }

    public function getCargaHorariaSabado(): ?int
    {
        return $this->cargaHorariaSabado;
    }

    public function setCargaHorariaSabado(?int $cargaHorariaSabado): static
    {
        $this->cargaHorariaSabado = $cargaHorariaSabado;
        return $this;
    }

    public function isAlertaHabilitado(): bool
    {
        return $this->alertaHabilitado;
    }

    public function setAlertaHabilitado(bool $alertaHabilitado): static
    {
        $this->alertaHabilitado = $alertaHabilitado;
        return $this;
    }

    public function getCargaHorariaSemanal(): ?int
    {
        return $this->cargaHorariaSemanal;
    }

    public function setCargaHorariaSemanal(?int $cargaHorariaSemanal): static
    {
        $this->cargaHorariaSemanal = $cargaHorariaSemanal;
        return $this;
    }

    /**
     * @return Collection<int, BlocoJornadaColaborador>
     */
    public function getBlocos(): Collection
    {
        return $this->blocos;
    }

    public function addBloco(BlocoJornadaColaborador $bloco): static
    {
        if (!$this->blocos->contains($bloco)) {
            $this->blocos->add($bloco);
            $bloco->setJornadaColaborador($this);
        }
        return $this;
    }

    /**
     * Cópia solta (nunca persistida) com outros blocos e os mesmos campos legados: a jornada proposta que o choque entre
     * escritórios confere antes de gravar (spec seguranca-b-jornada §3.3).
     *
     * @param iterable<BlocoJornadaColaborador> $blocos
     */
    public function propostaComBlocos(iterable $blocos): self
    {
        $proposta = clone $this;
        $proposta->id = null;
        $proposta->blocos = new ArrayCollection();
        foreach ($blocos as $bloco) {
            $proposta->blocos->add($bloco);
        }

        return $proposta;
    }

    /**
     * Uma versão nova desta jornada, valendo a partir da data (spec ponto-jornada-vigencia §10.2): leva os campos
     * legados e o alerta, sem blocos e sem cobrir os dias anteriores. Os blocos são de quem grava.
     */
    public function novaVersao(\DateTimeInterface $valeAPartirDe): self
    {
        $nova = clone $this;
        $nova->id = null;
        $nova->blocos = new ArrayCollection();
        $nova->cobreDiasAnteriores = false;
        $nova->setValeAPartirDe($valeAPartirDe);

        return $nova;
    }

    public function removeBloco(BlocoJornadaColaborador $bloco): static
    {
        $this->blocos->removeElement($bloco);
        return $this;
    }
}
