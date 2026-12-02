<?php

declare(strict_types=1);

namespace App\Contribua\Entity;

use App\Contribua\Repository\ConfiguracaoDoEspacoRepository;
use App\Shared\Contract\Auditavel;
use Doctrine\ORM\Mapping as ORM;

/**
 * Configuração global do espaço: as quatro faixas do desenho 05 e a chave do bloqueio.
 *
 * Linha única (id fixo 1, criada pela migration). Faixas em % de uso:
 * Atenção 70 · Alerta 90 · Crítico 95 · Bloqueio 100. O aviso do desenho 08 (`bj-plano.js`,
 * "a partir de 90%") é a faixa Alerta; o bloqueio de envio começa na faixa Bloqueio (100 = no
 * próprio limite; o Master pode antecipá-lo, como o desenho 05 permite).
 *
 * `bloqueioAtivo` é convenção, sem desenho: nasce DESLIGADO para que o deploy não pause os envios
 * de quem já passa da franquia hoje. O Master liga quando quiser.
 *
 * Compra de espaço (desenho 05, Financeiro > Pagamentos e atalhos, versão 136): `liberacaoAutomatica` aprova o pedido
 * de mais espaço na hora, sem passar pelo Master (nasce LIGADA por decisão do dono, 02/12/2026, desvio do desenho, que
 * nasce desligado; desligada, o Master analisa cada pedido), e
 * `horasDeExibicao` diz por quanto tempo as opções de compra ficam visíveis depois da liberação (padrão 24 h).
 */
#[ORM\Entity(repositoryClass: ConfiguracaoDoEspacoRepository::class)]
#[ORM\Table(name: 'contribua_configuracao')]
#[ORM\HasLifecycleCallbacks]
class ConfiguracaoDoEspaco implements Auditavel
{
    public const ID_UNICO = 1;

    public const HORAS_PADRAO = 24;

    public const HORAS_MAXIMO = 720;

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id = self::ID_UNICO;

    #[ORM\Column(type: 'smallint', options: ['default' => 70])]
    private int $faixaAtencao = 70;

    #[ORM\Column(type: 'smallint', options: ['default' => 90])]
    private int $faixaAlerta = 90;

    #[ORM\Column(type: 'smallint', options: ['default' => 95])]
    private int $faixaCritico = 95;

    #[ORM\Column(type: 'smallint', options: ['default' => 100])]
    private int $faixaBloqueio = 100;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $bloqueioAtivo = false;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $liberacaoAutomatica = true;

    #[ORM\Column(type: 'smallint', options: ['default' => 24])]
    private int $horasDeExibicao = self::HORAS_PADRAO;

    /**
     * "Pix recorrente" da caixa Compra de espaço (desenho 05 v136, Financeiro > Pagamentos e atalhos): com ela ligada, o
     * checkout oferece o Pix Automático acima do cartão. Nasce ligada, como no desenho (decisão do Samuel, 02/12/2026).
     */
    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $pixRecorrente = true;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $atualizadoEm = null;

    #[ORM\PreUpdate]
    public function aoAtualizar(): void
    {
        $this->atualizadoEm = new \DateTimeImmutable();
    }

    /** Faixas em ordem estrita e dentro de 1..100: senão uma faixa engoliria a seguinte. */
    public function definirFaixas(int $atencao, int $alerta, int $critico, int $bloqueio): void
    {
        if (!(0 < $atencao && $atencao < $alerta && $alerta < $critico && $critico < $bloqueio && $bloqueio <= 100)) {
            throw new \DomainException('As faixas precisam crescer em ordem, de 1% a 100%.');
        }

        [$this->faixaAtencao, $this->faixaAlerta, $this->faixaCritico, $this->faixaBloqueio]
            = [$atencao, $alerta, $critico, $bloqueio];
    }

    /** Liberação automática dos pedidos de espaço e as horas de exibição das opções (1 a 720, até 30 dias). */
    public function definirCompraDeEspaco(bool $liberacaoAutomatica, int $horasDeExibicao): void
    {
        if ($horasDeExibicao < 1 || $horasDeExibicao > self::HORAS_MAXIMO) {
            throw new \DomainException(sprintf('Informe de 1 a %d horas de exibição.', self::HORAS_MAXIMO));
        }

        $this->liberacaoAutomatica = $liberacaoAutomatica;
        $this->horasDeExibicao = $horasDeExibicao;
    }

    public function definirPixRecorrente(bool $ligado): void
    {
        $this->pixRecorrente = $ligado;
    }

    public function isPixRecorrente(): bool
    {
        return $this->pixRecorrente;
    }

    public function isLiberacaoAutomatica(): bool
    {
        return $this->liberacaoAutomatica;
    }

    public function getHorasDeExibicao(): int
    {
        return $this->horasDeExibicao;
    }

    public function ligarBloqueio(bool $ligado): void
    {
        $this->bloqueioAtivo = $ligado;
    }

    public function getFaixaAtencao(): int
    {
        return $this->faixaAtencao;
    }

    public function getFaixaAlerta(): int
    {
        return $this->faixaAlerta;
    }

    public function getFaixaCritico(): int
    {
        return $this->faixaCritico;
    }

    public function getFaixaBloqueio(): int
    {
        return $this->faixaBloqueio;
    }

    public function isBloqueioAtivo(): bool
    {
        return $this->bloqueioAtivo;
    }
}
