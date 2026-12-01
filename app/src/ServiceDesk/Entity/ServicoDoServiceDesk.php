<?php

declare(strict_types=1);

namespace App\ServiceDesk\Entity;

use App\ServiceDesk\Enum\CobradoPor;
use App\ServiceDesk\Repository\ServicoDoServiceDeskRepository;
use App\Shared\Contract\Auditavel;
use Doctrine\ORM\Mapping as ORM;

/**
 * Um serviço que o Service Desk pode vender ("Hora técnica", "Treinamento da equipe"...) com o valor e a unidade de
 * cobrança (desenho 05 Perfis 1.2 VS 03.11.26, cartão "Serviços e valores"). Catálogo GLOBAL, sem tenant: o Master
 * define e vale para todos os escritórios, como o {@see PrecoDoAtendimento}. `ofertado` liga e desliga a oferta sem
 * perder o valor. Nenhuma cobrança nasce daqui: é só o catálogo.
 */
#[ORM\Entity(repositoryClass: ServicoDoServiceDeskRepository::class)]
#[ORM\Table(name: 'service_desk_servico')]
class ServicoDoServiceDesk implements Auditavel
{
    public const NOME_MAXIMO = 120;

    /** R$ 100.000,00: acima disso é engano de digitação. */
    public const VALOR_MAXIMO_CENTAVOS = 10_000_000;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $alteradoEm;

    public function __construct(
        #[ORM\Column(length: self::NOME_MAXIMO)]
        private string $nome,
        #[ORM\Column(type: 'integer')]
        private int $valorCentavos,
        #[ORM\Column(length: 10, enumType: CobradoPor::class)]
        private CobradoPor $cobradoPor,
        #[ORM\Column(type: 'boolean')]
        private bool $ofertado,
        #[ORM\Column(type: 'integer')]
        private int $ordem,
        ?\DateTimeImmutable $em = null,
    ) {
        $this->nome = self::nomeValido($nome);
        self::exigirValorValido($valorCentavos);
        $this->alteradoEm = $em ?? new \DateTimeImmutable();
    }

    /** Nome em branco mantém o anterior (como o desenho). */
    public function renomear(string $nome, ?\DateTimeImmutable $em = null): void
    {
        if ('' === trim($nome)) {
            return;
        }
        $this->nome = self::nomeValido($nome);
        $this->tocar($em);
    }

    public function alterarValor(int $valorCentavos, ?\DateTimeImmutable $em = null): void
    {
        self::exigirValorValido($valorCentavos);
        $this->valorCentavos = $valorCentavos;
        $this->tocar($em);
    }

    public function alterarCobradoPor(CobradoPor $cobradoPor, ?\DateTimeImmutable $em = null): void
    {
        $this->cobradoPor = $cobradoPor;
        $this->tocar($em);
    }

    public function definirOfertado(bool $ofertado, ?\DateTimeImmutable $em = null): void
    {
        $this->ofertado = $ofertado;
        $this->tocar($em);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNome(): string
    {
        return $this->nome;
    }

    public function getValorCentavos(): int
    {
        return $this->valorCentavos;
    }

    public function getCobradoPor(): CobradoPor
    {
        return $this->cobradoPor;
    }

    public function isOfertado(): bool
    {
        return $this->ofertado;
    }

    public function getOrdem(): int
    {
        return $this->ordem;
    }

    public function getAlteradoEm(): \DateTimeImmutable
    {
        return $this->alteradoEm;
    }

    private function tocar(?\DateTimeImmutable $em): void
    {
        $this->alteradoEm = $em ?? new \DateTimeImmutable();
    }

    private static function nomeValido(string $nome): string
    {
        $nome = trim($nome);
        if ('' === $nome) {
            throw new \DomainException('O serviço precisa de um nome.');
        }
        if (mb_strlen($nome) > self::NOME_MAXIMO) {
            throw new \DomainException('O nome do serviço tem no máximo ' . self::NOME_MAXIMO . ' caracteres.');
        }

        return $nome;
    }

    private static function exigirValorValido(int $valorCentavos): void
    {
        if ($valorCentavos < 0 || $valorCentavos > self::VALOR_MAXIMO_CENTAVOS) {
            throw new \DomainException('Informe um valor entre R$ 0,00 e R$ 100.000,00.');
        }
    }
}
