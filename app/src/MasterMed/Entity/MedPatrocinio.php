<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\Entity\Auth\User;
use App\MasterMed\Enum\SeloDoPatrocinio;
use App\MasterMed\Repository\MedPatrocinioRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use App\Shared\Contract\Auditavel;
use Doctrine\ORM\Mapping as ORM;

/**
 * Um patrocínio do espaço do Med (spec master-med 4 regra 17; desenho 21, V.pub): quem patrocina, o segmento, a peça, o
 * período, o alcance (todas as contas ou só algumas UFs) e o valor mensal. Quem cadastra é o Master do BlueJus ou o Master
 * Med; nasce DESLIGADO e cadastrar não manda ordem. O `id` é o que vai ao Med em `patrocinio.publicar`.
 *
 * `noAr` é o que o Med CONFIRMOU: só muda quando a ordem que o liga ou desliga é a última pedida sobre ele e o Med a
 * confirma ({@see confirmarNoAr()}); resposta atrasada de ordem antiga não muda nada. `ultimaOrdem` liga o patrocínio ao
 * último pedido do Master sobre ele (a ordem não diz de que patrocínio é, porque os dados dela são cifrados).
 *
 * As datas são datas de calendário (sem hora): a comparação é pelo texto `AAAA-MM-DD`, sem depender de fuso.
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório. Auditável (o cadastro roda no escopo de plataforma).
 */
#[SemIsolamentoDeTenant('Cadastro global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedPatrocinioRepository::class)]
#[ORM\Table(name: 'med_patrocinio')]
#[ORM\Index(name: 'idx_med_patrocinio_ultima_ordem', columns: ['ultima_ordem_id'])]
class MedPatrocinio implements Auditavel
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'no_ar', type: 'boolean', options: ['default' => false])]
    private bool $noAr = false;

    #[ORM\ManyToOne(targetEntity: MedOrdem::class)]
    #[ORM\JoinColumn(name: 'ultima_ordem_id', nullable: true, onDelete: 'SET NULL')]
    private ?MedOrdem $ultimaOrdem = null;

    /** @param list<string>|null $ufs nulo = todas as contas */
    public function __construct(
        #[ORM\Column(name: 'patrocinador', type: 'string', length: 80)]
        private string $patrocinador,
        #[ORM\Column(name: 'segmento', type: 'string', length: 60)]
        private string $segmento,
        #[ORM\Column(name: 'peca', type: 'string', length: 160)]
        private string $peca,
        #[ORM\Column(name: 'inicio', type: 'date_immutable')]
        private \DateTimeImmutable $inicio,
        #[ORM\Column(name: 'fim', type: 'date_immutable', nullable: true)]
        private ?\DateTimeImmutable $fim,
        #[ORM\Column(name: 'ufs', type: 'json', nullable: true)]
        private ?array $ufs,
        #[ORM\Column(name: 'valor_mensal_centavos', type: 'bigint')]
        private int $valorMensalCentavos,
        #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $criadoEm,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'criado_por_id', nullable: true, onDelete: 'SET NULL')]
        private ?User $criadoPor,
        #[ORM\Column(name: 'criado_por_nome', type: 'string', length: 120)]
        private string $criadoPorNome,
        #[ORM\Column(name: 'atualizado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $atualizadoEm,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPatrocinador(): string
    {
        return $this->patrocinador;
    }

    public function getSegmento(): string
    {
        return $this->segmento;
    }

    public function getPeca(): string
    {
        return $this->peca;
    }

    public function getInicio(): \DateTimeImmutable
    {
        return $this->inicio;
    }

    public function getFim(): ?\DateTimeImmutable
    {
        return $this->fim;
    }

    /** @return list<string>|null nulo = todas as contas */
    public function getUfs(): ?array
    {
        return $this->ufs;
    }

    public function getValorMensalCentavos(): int
    {
        return $this->valorMensalCentavos;
    }

    /** O Med confirmou que está no ar. */
    public function isNoAr(): bool
    {
        return $this->noAr;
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

    public function getAtualizadoEm(): \DateTimeImmutable
    {
        return $this->atualizadoEm;
    }

    /** Guarda o último pedido do Master sobre este patrocínio (na mesma gravação da ordem). */
    public function ligarAOrdem(MedOrdem $ordem, \DateTimeImmutable $agora): void
    {
        $this->ultimaOrdem = $ordem;
        $this->atualizadoEm = $agora;
    }

    /**
     * O Med confirmou a ordem `patrocinio.publicar` (liga) ou `patrocinio.pausar` (desliga). Só vale quando ela é a
     * ÚLTIMA ordem pedida sobre este patrocínio: a resposta atrasada de uma ordem antiga não muda o estado atual.
     * Devolve verdadeiro quando a ordem era a última (mudou ou já estava assim).
     */
    public function confirmarNoAr(MedOrdem $ordem, bool $noAr, \DateTimeImmutable $agora): bool
    {
        if ($this->ultimaOrdem === null || ($this->ultimaOrdem !== $ordem && $this->ultimaOrdem->getId() !== $ordem->getId())) {
            return false;
        }
        if ($this->noAr !== $noAr) {
            $this->noAr = $noAr;
            $this->atualizadoEm = $agora;
        }

        return true;
    }

    /** A data de fim já passou (o fim é inclusive: no próprio dia do fim ainda não encerrou). */
    public function encerradoEm(\DateTimeImmutable $hoje): bool
    {
        return $this->fim !== null && $this->fim->format('Y-m-d') < $hoje->format('Y-m-d');
    }

    public function seloEm(\DateTimeImmutable $hoje): SeloDoPatrocinio
    {
        return match (true) {
            $this->encerradoEm($hoje) => SeloDoPatrocinio::Encerrado,
            $this->noAr && $this->inicio->format('Y-m-d') <= $hoje->format('Y-m-d') => SeloDoPatrocinio::NoAr,
            default => SeloDoPatrocinio::Programado,
        };
    }

    /**
     * O período toca o mês (do dia 1 ao último dia): começa até o último dia dele e não terminou antes do dia 1. Sem fim,
     * não termina.
     */
    public function tocaOMes(\DateTimeImmutable $mes): bool
    {
        $primeiro = $mes->modify('first day of this month')->format('Y-m-d');
        $ultimo = $mes->modify('last day of this month')->format('Y-m-d');

        return $this->inicio->format('Y-m-d') <= $ultimo && ($this->fim === null || $this->fim->format('Y-m-d') >= $primeiro);
    }

    /** Está no ar e o fim cai de hoje até daqui a `$dias` dias, os dois inclusive (alerta A5). Sem fim, não. */
    public function encerraEmAte(\DateTimeImmutable $hoje, int $dias): bool
    {
        if (!$this->noAr || $this->fim === null) {
            return false;
        }
        $fim = $this->fim->format('Y-m-d');

        return $fim >= $hoje->format('Y-m-d') && $fim <= $hoje->modify('+' . $dias . ' days')->format('Y-m-d');
    }
}
