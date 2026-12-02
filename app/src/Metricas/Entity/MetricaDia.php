<?php

declare(strict_types=1);

namespace App\Metricas\Entity;

use App\Metricas\Enum\TipoDeMetrica;
use App\Metricas\Repository\MetricaDiaRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Contagem agregada por dia (acessos, telas, erros, conversões e origem das visitas). GLOBAL, sem tenant, de propósito:
 * é número da PLATAFORMA e não guarda pessoa, IP, navegador nem escritório (spec metricas-e-consentimento-login-v137 §2).
 *
 * A soma é feita por SQL no repositório (INSERT ... ON CONFLICT DO UPDATE); a entidade existe para o mapeamento e a leitura.
 */
#[ORM\Entity(repositoryClass: MetricaDiaRepository::class)]
#[SemIsolamentoDeTenant('Contagem agregada da plataforma por dia (acessos, telas, conversões, origem), sem escritório nem pessoa; só o Master lê, somando todos')]
#[ORM\Table(name: 'metrica_dia')]
#[ORM\UniqueConstraint(name: 'uniq_metrica_dia_dia_tipo_chave', columns: ['dia', 'tipo', 'chave'])]
class MetricaDia
{
    public const CHAVE_MAXIMA = 60;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(type: 'date_immutable')]
        private \DateTimeImmutable $dia,
        #[ORM\Column(length: 10, enumType: TipoDeMetrica::class)]
        private TipoDeMetrica $tipo,
        #[ORM\Column(length: self::CHAVE_MAXIMA, options: ['default' => ''])]
        private string $chave = '',
        #[ORM\Column(type: 'integer')]
        private int $total = 0,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDia(): \DateTimeImmutable
    {
        return $this->dia;
    }

    public function getTipo(): TipoDeMetrica
    {
        return $this->tipo;
    }

    public function getChave(): string
    {
        return $this->chave;
    }

    public function getTotal(): int
    {
        return $this->total;
    }
}
