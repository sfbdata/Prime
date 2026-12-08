<?php

declare(strict_types=1);

namespace App\Ponto\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\Enum\ResultadoDaConferenciaDeLocal;
use App\Ponto\Model\LeituraDoGps;
use App\Ponto\Repository\ConferenciaDeLocalRepository;
use App\Ponto\Service\PosicaoNaCerca;
use App\Shared\Contract\TenantAware;
use Doctrine\ORM\Mapping as ORM;

/**
 * A conferência do local de uma batida aceita pela rede do escritório (spec `ponto-sem-gps-rede-do-escritorio.md`
 * §5.1): a leitura do GPS que chegou depois da batida, em até {@see self::PRAZO_EM_MINUTOS} minutos, e onde ela caiu
 * na cerca. Uma por batida, no máximo (F1). A batida nunca muda: a conferência fica ao lado dela.
 *
 * Só leitura depois de gravada, como a {@see RedeDaSede} (F2): sem setter. Quem grava é o
 * {@see ConferenciaDeLocalRepository}, por DBAL, na transação do evento da trilha (V7). Sai com o escritório, na purga,
 * antes de `registro_ponto` (F3).
 */
#[ORM\Entity(repositoryClass: ConferenciaDeLocalRepository::class, readOnly: true)]
#[ORM\Table(name: 'ponto_conferencia_de_local')]
#[ORM\UniqueConstraint(name: 'uniq_ponto_conferencia_de_local_batida', columns: ['registro_ponto_id'])]
class ConferenciaDeLocal implements TenantAware
{
    /** O prazo da conferência, contado da hora da batida (V3): 10 minutos exatos ainda valem. */
    public const PRAZO_EM_MINUTOS = 10;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    private function __construct(
        #[ORM\ManyToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
        private Tenant $tenant,
        #[ORM\ManyToOne(targetEntity: RegistroPonto::class)]
        #[ORM\JoinColumn(name: 'registro_ponto_id', nullable: false)]
        private RegistroPonto $registroPonto,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: false)]
        private User $user,
        #[ORM\Column(length: 20, enumType: ResultadoDaConferenciaDeLocal::class)]
        private ResultadoDaConferenciaDeLocal $resultado,
        #[ORM\Column(type: 'decimal', precision: 10, scale: 8)]
        private string $latitude,
        #[ORM\Column(type: 'decimal', precision: 11, scale: 8)]
        private string $longitude,
        #[ORM\Column(name: 'precisao_gps', type: 'decimal', precision: 10, scale: 2)]
        private string $precisaoGps,
        #[ORM\Column(name: 'distancia_metros', nullable: true)]
        private ?int $distanciaMetros,
        #[ORM\ManyToOne(targetEntity: Sede::class)]
        #[ORM\JoinColumn(name: 'sede_id', nullable: true, onDelete: 'SET NULL')]
        private ?Sede $sede,
        #[ORM\Column(name: 'lida_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $lidaEm,
    ) {
    }

    /**
     * A conferência da leitura que a cerca decidiu (V6): dentro de alguma sede, `conferido`, com a sede aceita; fora com
     * certeza, `divergente`, com a sede mais próxima (nenhuma, sem sede válida). A leitura incerta não tem conferência.
     */
    public static function daLeitura(RegistroPonto $batida, LeituraDoGps $leitura, PosicaoNaCerca $posicao, \DateTimeImmutable $lidaEm): self
    {
        $resultado = match ($posicao->situacao) {
            PosicaoNaCerca::DENTRO => ResultadoDaConferenciaDeLocal::Conferido,
            PosicaoNaCerca::FORA   => ResultadoDaConferenciaDeLocal::Divergente,
            default                => throw new \LogicException('A leitura incerta não grava a conferência do local.'),
        };
        $tenant = $batida->getTenant() ?? throw new \LogicException('A batida conferida precisa do escritório.');
        $user = $batida->getUser() ?? throw new \LogicException('A batida conferida precisa da pessoa.');
        $distancia = $posicao->distancia === null ? null : (int) round($posicao->distancia);

        return new self($tenant, $batida, $user, $resultado, self::decimal($leitura->latitude, 8), self::decimal($leitura->longitude, 8), self::decimal($leitura->precisao, 2), $distancia, $posicao->sede, $lidaEm);
    }

    /** V3: a hora do servidor até {@see self::PRAZO_EM_MINUTOS} minutos depois da hora da batida (a borda entra). */
    public static function dentroDoPrazo(\DateTimeInterface $horaDaBatida, \DateTimeImmutable $agora): bool
    {
        $limite = \DateTimeImmutable::createFromInterface($horaDaBatida)->add(new \DateInterval(sprintf('PT%dM', self::PRAZO_EM_MINUTOS)));

        return $agora <= $limite;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getRegistroPonto(): RegistroPonto
    {
        return $this->registroPonto;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getResultado(): ResultadoDaConferenciaDeLocal
    {
        return $this->resultado;
    }

    public function getLatitude(): string
    {
        return $this->latitude;
    }

    public function getLongitude(): string
    {
        return $this->longitude;
    }

    public function getPrecisaoGps(): string
    {
        return $this->precisaoGps;
    }

    /** Em metros, arredondada, até a sede gravada; nula sem sede válida no escritório. */
    public function getDistanciaMetros(): ?int
    {
        return $this->distanciaMetros;
    }

    public function getSede(): ?Sede
    {
        return $this->sede;
    }

    public function getLidaEm(): \DateTimeImmutable
    {
        return $this->lidaEm;
    }

    private static function decimal(float $valor, int $casas): string
    {
        return number_format($valor, $casas, '.', '');
    }
}
