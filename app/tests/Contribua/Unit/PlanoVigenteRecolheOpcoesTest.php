<?php

declare(strict_types=1);

namespace App\Tests\Contribua\Unit;

use App\Contribua\Entity\AssinaturaDeEspaco;
use App\Contribua\Entity\ConfiguracaoDePagamento;
use App\Contribua\Entity\EspacoDoEscritorio;
use App\Contribua\Entity\Plano;
use App\Contribua\Enum\OrigemDaLiberacao;
use App\Contribua\Gateway\SituacaoDaAssinatura;
use App\Contribua\Gateway\SituacaoNoGateway;
use App\Contribua\Repository\AssinaturaDeEspacoRepository;
use App\Contribua\Repository\ConfiguracaoDePagamentoRepository;
use App\Contribua\Repository\EspacoDoEscritorioRepository;
use App\Contribua\Repository\PlanoRepository;
use App\Contribua\Service\PlanoVigenteDoEscritorio;
use App\Entity\Tenant\Tenant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Versão 136: quando o escritório passa a um plano pago, as opções de compra recolhem (Fechada); a volta ao Free não mexe.
 */
#[CoversClass(PlanoVigenteDoEscritorio::class)]
#[CoversClass(EspacoDoEscritorio::class)]
final class PlanoVigenteRecolheOpcoesTest extends TestCase
{
    private Plano $free;
    private Plano $essencial;
    private Plano $profissional;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->free = $this->plano('free', 10, 0, 1, 1);
        $this->essencial = $this->plano('essencial', 20, 1990, 2, 2);
        $this->profissional = $this->plano('profissional', 50, 3990, 3, 3);
        $this->escritorio = (new Tenant())->setName('Escritório 7');
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($this->escritorio, 7);
    }

    #[TestDox('Muda para plano pago: as opções recolhem (Fechada) no instante da mudança, e os 97% não reabrem')]
    public function testPlanoPagoRecolhe(): void
    {
        $espaco = new EspacoDoEscritorio($this->escritorio, $this->free);
        $espaco->liberarOpcoes(OrigemDaLiberacao::Master, new \DateTimeImmutable('2026-12-01 09:00:00'));
        $agora = new \DateTimeImmutable('2026-12-02 10:00:00');

        $plano = $this->servico($espaco, [$this->ativa($this->essencial, 1, $agora)])->atualizar(7, $agora);

        self::assertSame($this->essencial, $plano);
        self::assertSame(OrigemDaLiberacao::Fechada, $espaco->getOpcoesLiberadasPor());
        self::assertEquals($agora, $espaco->getOpcoesLiberadasEm());
    }

    #[TestDox('Mesmo plano com multiplicador diferente também recolhe')]
    public function testMultiplicadorDiferenteRecolhe(): void
    {
        $espaco = new EspacoDoEscritorio($this->escritorio, $this->essencial);
        $espaco->liberarOpcoes(OrigemDaLiberacao::Master, new \DateTimeImmutable('2026-12-02 09:00:00'));
        $agora = new \DateTimeImmutable('2026-12-02 10:00:00');

        $this->servico($espaco, [$this->ativa($this->essencial, 2, $agora)])->atualizar(7, $agora);

        self::assertSame(2, $espaco->getMultiplicador());
        self::assertSame(OrigemDaLiberacao::Fechada, $espaco->getOpcoesLiberadasPor());
    }

    #[TestDox('Sem mudança de plano nem de multiplicador, a liberação do Master continua como está')]
    public function testSemMudancaNaoRecolhe(): void
    {
        $espaco = new EspacoDoEscritorio($this->escritorio, $this->profissional);
        $espaco->liberarOpcoes(OrigemDaLiberacao::Master, new \DateTimeImmutable('2026-12-02 09:00:00'));
        $agora = new \DateTimeImmutable('2026-12-02 10:00:00');

        $this->servico($espaco, [$this->ativa($this->profissional, 1, $agora)])->atualizar(7, $agora);

        self::assertSame(OrigemDaLiberacao::Master, $espaco->getOpcoesLiberadasPor());
    }

    #[TestDox('Volta ao Free (assinatura vencida) não recolhe nem mexe na liberação')]
    public function testVoltaAoFreeNaoRecolhe(): void
    {
        $espaco = new EspacoDoEscritorio($this->escritorio, $this->essencial);
        $espaco->liberarOpcoes(OrigemDaLiberacao::Master, new \DateTimeImmutable('2026-12-02 09:00:00'));
        $agora = new \DateTimeImmutable('2026-12-02 10:00:00');

        $plano = $this->servico($espaco, [])->atualizar(7, $agora);

        self::assertSame($this->free, $plano);
        self::assertSame($this->free, $espaco->getPlano());
        self::assertSame(OrigemDaLiberacao::Master, $espaco->getOpcoesLiberadasPor());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 09:00:00'), $espaco->getOpcoesLiberadasEm());
    }

    #[TestDox('Primeira compra de quem nunca teve linha de espaço: a linha nasce no plano pago já com as opções recolhidas')]
    public function testSemLinhaQueCompraNasceRecolhido(): void
    {
        $agora = new \DateTimeImmutable('2026-12-02 10:00:00');
        $nova = new EspacoDoEscritorio($this->escritorio, $this->essencial);
        $repositorioDeAssinaturas = $this->createStub(AssinaturaDeEspacoRepository::class);
        $repositorioDeAssinaturas->method('doTenant')->willReturn([$this->ativa($this->essencial, 1, $agora)]);
        $espacos = $this->createStub(EspacoDoEscritorioRepository::class);
        $espacos->method('doTenant')->willReturn(null);
        $espacos->method('doTenantOuNovo')->willReturn($nova);
        $planos = $this->createStub(PlanoRepository::class);
        $planos->method('free')->willReturn($this->free);
        $configuracao = $this->createStub(ConfiguracaoDePagamentoRepository::class);
        $configuracao->method('atual')->willReturn(new ConfiguracaoDePagamento());

        (new PlanoVigenteDoEscritorio($repositorioDeAssinaturas, $espacos, $planos, $configuracao))->atualizar(7, $agora);

        self::assertSame(OrigemDaLiberacao::Fechada, $nova->getOpcoesLiberadasPor());
        self::assertEquals($agora, $nova->getOpcoesLiberadasEm());
    }

    /** @param list<AssinaturaDeEspaco> $assinaturas */
    private function servico(EspacoDoEscritorio $espaco, array $assinaturas): PlanoVigenteDoEscritorio
    {
        $repositorioDeAssinaturas = $this->createStub(AssinaturaDeEspacoRepository::class);
        $repositorioDeAssinaturas->method('doTenant')->willReturn($assinaturas);
        $espacos = $this->createStub(EspacoDoEscritorioRepository::class);
        $espacos->method('doTenant')->willReturn($espaco);
        $planos = $this->createStub(PlanoRepository::class);
        $planos->method('free')->willReturn($this->free);
        $configuracao = $this->createStub(ConfiguracaoDePagamentoRepository::class);
        $configuracao->method('atual')->willReturn(new ConfiguracaoDePagamento());

        return new PlanoVigenteDoEscritorio($repositorioDeAssinaturas, $espacos, $planos, $configuracao);
    }

    private function ativa(Plano $plano, int $multiplicador, \DateTimeImmutable $agora): AssinaturaDeEspaco
    {
        $assinatura = new AssinaturaDeEspaco($this->escritorio, $plano, 'falso', $plano->getPrecoCentavos() * $multiplicador, null, $multiplicador);
        $assinatura->aplicar(new SituacaoNoGateway('sub_1', SituacaoDaAssinatura::Ativa, $agora->modify('+30 days')));

        return $assinatura;
    }

    private function plano(string $codigo, int $gb, int $centavos, int $ordem, int $id): Plano
    {
        $plano = new Plano($codigo, ucfirst($codigo), $gb, $centavos, ucfirst($codigo), $ordem);
        (new \ReflectionProperty(Plano::class, 'id'))->setValue($plano, $id);

        return $plano;
    }
}
