<?php

declare(strict_types=1);

namespace App\Tests\Contribua\Unit;

use App\Contribua\Entity\AssinaturaDeEspaco;
use App\Contribua\Entity\ConfiguracaoDePagamento;
use App\Contribua\Entity\EspacoDoEscritorio;
use App\Contribua\Entity\Plano;
use App\Contribua\Enum\FormaDePagamentoDoEspaco;
use App\Contribua\Gateway\AutorizacaoDoPix;
use App\Contribua\Gateway\SituacaoDaAssinatura;
use App\Contribua\Gateway\SituacaoNoGateway;
use App\Contribua\Service\AtualizacaoDaAssinatura;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(AssinaturaDeEspaco::class)]
#[CoversClass(ConfiguracaoDePagamento::class)]
#[CoversClass(AtualizacaoDaAssinatura::class)]
final class AssinaturaDeEspacoTest extends TestCase
{
    #[TestDox('Nasce aguardando e não dá espaço nenhum')]
    public function testNasceAguardando(): void
    {
        $a = $this->assinatura();

        self::assertSame(SituacaoDaAssinatura::Aguardando, $a->getSituacao());
        self::assertFalse($a->vigenteEm(new \DateTimeImmutable(), 7));
    }

    #[TestDox('Pago no gateway vira Ativa e vale até o fim do período pago mais a carência')]
    public function testAtivaComCarencia(): void
    {
        $a = $this->assinatura();
        $ate = new \DateTimeImmutable('2026-11-19 10:00');

        self::assertTrue($a->aplicar($this->noGateway(SituacaoDaAssinatura::Ativa, $ate)));
        self::assertTrue($a->vigenteEm($ate->modify('+7 days'), 7));
        self::assertFalse($a->vigenteEm($ate->modify('+8 days'), 7));
    }

    #[TestDox('Cancelada vale só até o fim do período pago, sem carência')]
    public function testCanceladaSemCarencia(): void
    {
        $a = $this->assinatura();
        $ate = new \DateTimeImmutable('2026-11-19 10:00');
        $a->aplicar($this->noGateway(SituacaoDaAssinatura::Ativa, $ate));
        $a->cancelar();

        self::assertTrue($a->vigenteEm($ate, 7));
        self::assertFalse($a->vigenteEm($ate->modify('+1 day'), 7));
        self::assertNotNull($a->getCanceladaEm());
    }

    #[TestDox('O gateway dizendo "aguardando" não desfaz a confirmação manual do Master')]
    public function testAguardandoNaoDesfazConfirmacao(): void
    {
        $a = $this->assinatura();
        $a->confirmarManualmente(new User(), new \DateTimeImmutable('2026-10-19'));

        self::assertFalse($a->aplicar($this->noGateway(SituacaoDaAssinatura::Aguardando, null)));
        self::assertSame(SituacaoDaAssinatura::Ativa, $a->getSituacao());
        self::assertEquals(new \DateTimeImmutable('2026-11-19'), $a->getPagaAte());
    }

    #[TestDox('O período pago nunca recua; inadimplência volta a Ativa quando o pagamento chega')]
    public function testPeriodoNaoRecua(): void
    {
        $a = $this->assinatura();
        $a->aplicar($this->noGateway(SituacaoDaAssinatura::Ativa, new \DateTimeImmutable('2026-12-19')));
        $a->aplicar($this->noGateway(SituacaoDaAssinatura::Inadimplente, new \DateTimeImmutable('2026-11-19')));

        self::assertEquals(new \DateTimeImmutable('2026-12-19'), $a->getPagaAte());
        self::assertNotNull($a->getInadimplenteDesde());

        $a->aplicar($this->noGateway(SituacaoDaAssinatura::Ativa, new \DateTimeImmutable('2027-01-19')));
        self::assertNull($a->getInadimplenteDesde());
    }

    #[TestDox('Cancelada é final: uma reconsulta atrasada dizendo "ativa" não a ressuscita')]
    public function testCanceladaNaoVolta(): void
    {
        $a = $this->assinatura();
        $a->aplicar($this->noGateway(SituacaoDaAssinatura::Ativa, new \DateTimeImmutable('+1 month')));
        $a->cancelar();

        self::assertFalse($a->aplicar($this->noGateway(SituacaoDaAssinatura::Ativa, new \DateTimeImmutable('+2 months'))));
        self::assertSame(SituacaoDaAssinatura::Cancelada, $a->getSituacao());
    }

    #[TestDox('Só confirma à mão o que está aguardando')]
    public function testConfirmarSoAguardando(): void
    {
        $a = $this->assinatura();
        $a->aplicar($this->noGateway(SituacaoDaAssinatura::Ativa, new \DateTimeImmutable('+1 month')));

        $this->expectException(\DomainException::class);
        $a->confirmarManualmente(new User(), new \DateTimeImmutable());
    }

    #[TestDox('Um pedido não troca de assinatura no gateway')]
    public function testNaoTrocaDeAssinatura(): void
    {
        $a = $this->assinatura();
        $a->vincularNoGateway('sub_1', 'cus_1');
        $a->vincularNoGateway('sub_1', null);
        self::assertSame('cus_1', $a->getIdDoCliente());

        $this->expectException(\DomainException::class);
        $a->vincularNoGateway('sub_2', null);
    }

    /** @return iterable<string, array{?string, ?int}> */
    public static function referencias(): iterable
    {
        yield 'pedido completo' => ['BJ000007-essencial-42', 7];
        yield 'só o escritório (Asaas)' => ['BJ000123', 123];
        yield 'sem prefixo' => ['000007-essencial', null];
        yield 'conta zero' => ['BJ000000', null];
        yield 'nula' => [null, null];
        yield 'lixo depois do número' => ['BJ7x', null];
    }

    #[DataProvider('referencias')]
    #[TestDox('O escritório sai da referência BJ<conta>')]
    public function testTenantDaReferencia(?string $referencia, ?int $esperado): void
    {
        self::assertSame($esperado, AtualizacaoDaAssinatura::tenantDaReferencia($referencia));
    }

    #[TestDox('Configuração: carência de 0 a 60 dias e link só https')]
    public function testConfiguracaoValida(): void
    {
        $c = new ConfiguracaoDePagamento();
        self::assertSame(7, $c->getDiasDeCarencia());
        self::assertNull($c->getGateway());

        $c->configurar('asaas', null, ['essencial' => 'https://pague.exemplo/x'], 10);
        self::assertSame('https://pague.exemplo/x', $c->linkDoPacote('essencial'));

        $this->expectException(\DomainException::class);
        $c->configurar('asaas', null, ['essencial' => 'http://inseguro.exemplo'], 10);
    }

    #[TestDox('Configuração: carência fora da faixa é recusada')]
    public function testCarenciaForaDaFaixa(): void
    {
        $this->expectException(\DomainException::class);
        (new ConfiguracaoDePagamento())->configurar(null, null, [], 61);
    }

    #[TestDox('VS 03.11.26: o multiplicador multiplica o GB do plano; o padrão é 1 e só valem 1, 2, 4, 8 e 16')]
    public function testMultiplicador(): void
    {
        $plano = new Plano('avancado', 'Avançado', 100, 6990, 'Para quem precisa de muito', 15, 15);
        self::assertSame(1, $this->assinatura()->getMultiplicador());
        self::assertSame(20, $this->assinatura()->gigabytes());
        self::assertSame(400, (new AssinaturaDeEspaco(new Tenant(), $plano, 'falso', 6990 * 4, null, 4))->gigabytes());

        $this->expectException(\DomainException::class);
        new AssinaturaDeEspaco(new Tenant(), $plano, 'falso', 6990 * 3, null, 3);
    }

    #[TestDox('Dobra automática: ampliar sobe o multiplicador e o valor na proporção do contratado, sem limite de vezes; nunca reduz')]
    public function testAmpliarPara(): void
    {
        $plano = new Plano('avancado', 'Avançado', 100, 6990, 'Para quem precisa de muito', 15, 15);
        $assinatura = new AssinaturaDeEspaco(new Tenant(), $plano, 'falso', 6000, null, 2);
        self::assertSame(12000, $assinatura->valorCom(4), 'o preço de uma vez é o do pedido (3000), não o do catálogo hoje');

        $assinatura->ampliarPara(4);
        self::assertSame(4, $assinatura->getMultiplicador());
        self::assertSame(12000, $assinatura->getValorCentavos());
        self::assertSame(400, $assinatura->gigabytes());
        self::assertTrue(AssinaturaDeEspaco::multiplicadorValido(1024), 'sem limite de vezes');
        self::assertFalse(AssinaturaDeEspaco::multiplicadorValido(6));
        self::assertFalse(AssinaturaDeEspaco::multiplicadorValido(0));
        self::assertTrue($assinatura->cabeNoRegistro(4096));
        self::assertFalse($assinatura->cabeNoRegistro(2 ** 20), 'só o valor que a coluna guarda limita');

        $this->expectException(\DomainException::class);
        $assinatura->ampliarPara(2);
    }

    #[TestDox('VS 03.11.26: o espaço guarda o multiplicador da assinatura e a chave da ampliação automática')]
    public function testEspacoComMultiplicadorEChave(): void
    {
        $espaco = new EspacoDoEscritorio(new Tenant(), new Plano('free', 'Free', 10, 0, 'Grátis', 1, 1));
        self::assertSame(1, $espaco->getMultiplicador());
        self::assertTrue($espaco->isAmpliacaoAutomatica(), 'L2-M1: o espaço novo nasce com a ampliação automática ligada');

        $espaco->mudarDePlano(new Plano('avancado', 'Avançado', 100, 6990, 'Para quem precisa de muito', 15, 15), 2);
        self::assertSame(200, $espaco->cotaDoPlanoEmGb());
        $espaco->definirAmpliacaoAutomatica(false);
        self::assertFalse($espaco->isAmpliacaoAutomatica());
        $espaco->mudarDePlano(new Plano('free', 'Free', 10, 0, 'Grátis', 1, 1));
        self::assertSame(1, $espaco->getMultiplicador(), 'voltar ao Free zera o multiplicador');
    }

    #[TestDox('Nasce no cartão por padrão; a do Pix guarda a autorização que o gateway informa, sem mudar a situação')]
    public function testFormaDePagamentoEAutorizacaoDoPix(): void
    {
        $cartao = $this->assinatura();
        self::assertSame(FormaDePagamentoDoEspaco::Cartao, $cartao->getFormaDePagamento());
        $cartao->aplicar(new SituacaoNoGateway('sub_1', SituacaoDaAssinatura::Aguardando, null, autorizacaoPix: AutorizacaoDoPix::Ativa));
        self::assertNull($cartao->getAutorizacaoPix(), 'cartão não tem autorização de Pix');

        $plano = new Plano('essencial', 'Essencial', 20, 1990, 'Para o escritório que cresce', 2, 8);
        $pix = new AssinaturaDeEspaco(new Tenant(), $plano, 'falso', 1990, null, 1, FormaDePagamentoDoEspaco::Pix);
        self::assertTrue($pix->porPix());

        self::assertFalse($pix->aplicar(new SituacaoNoGateway('sub_1', SituacaoDaAssinatura::Aguardando, null, autorizacaoPix: AutorizacaoDoPix::Criada)));
        self::assertSame(AutorizacaoDoPix::Criada, $pix->getAutorizacaoPix());

        $pix->aplicar(new SituacaoNoGateway('sub_1', SituacaoDaAssinatura::Ativa, new \DateTimeImmutable('+1 month'), autorizacaoPix: AutorizacaoDoPix::Ativa));
        self::assertSame(AutorizacaoDoPix::Ativa, $pix->getAutorizacaoPix());

        $pix->aplicar(new SituacaoNoGateway('sub_1', SituacaoDaAssinatura::Ativa, null));
        self::assertSame(AutorizacaoDoPix::Ativa, $pix->getAutorizacaoPix(), 'sem informação do gateway, fica a última conhecida');

        $pix->aplicar(new SituacaoNoGateway('sub_1', SituacaoDaAssinatura::Ativa, null, autorizacaoPix: AutorizacaoDoPix::Cancelada));
        self::assertSame(SituacaoDaAssinatura::Ativa, $pix->getSituacao(), 'cancelar o débito automático no banco não cancela a assinatura');
        self::assertSame(AutorizacaoDoPix::Cancelada, $pix->getAutorizacaoPix());
    }

    private function assinatura(): AssinaturaDeEspaco
    {
        return new AssinaturaDeEspaco(new Tenant(), new Plano('essencial', 'Essencial', 20, 1990, 'Para o escritório que cresce', 2, 8), 'falso', 1990, null);
    }

    private function noGateway(SituacaoDaAssinatura $situacao, ?\DateTimeImmutable $pagaAte): SituacaoNoGateway
    {
        return new SituacaoNoGateway('sub_1', $situacao, $pagaAte);
    }
}
