<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Service\FuncoesDoPonto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A configuração do Ponto do escritório (E7): os padrões que as etapas seguintes leem (P70, P73, P74) e o mapa de
 * chaves, em que chave ausente vale ligada (P96).
 */
#[CoversClass(ConfiguracaoDoPonto::class)]
#[Group('ponto')]
final class ConfiguracaoDoPontoTest extends TestCase
{
    #[TestDox('Nasce com os padrões: 150 m, 120 h, 6 meses, trabalho externo ligado e nenhuma chave')]
    public function testPadroes(): void
    {
        $tenant = new Tenant();
        $configuracao = new ConfiguracaoDoPonto($tenant);

        self::assertSame([150, 120, 6, true], [
            ConfiguracaoDoPonto::RAIO_PADRAO_METROS,
            ConfiguracaoDoPonto::BANCO_LIMITE_HORAS_PADRAO,
            ConfiguracaoDoPonto::BANCO_PRAZO_MESES_PADRAO,
            ConfiguracaoDoPonto::PERMITE_TRABALHO_EXTERNO_PADRAO,
        ]);
        self::assertSame(150, $configuracao->getRaioPadraoMetros());
        self::assertSame(120, $configuracao->getBancoLimiteHoras());
        self::assertSame(6, $configuracao->getBancoPrazoMeses());
        self::assertTrue($configuracao->permiteTrabalhoExterno());
        self::assertSame([], $configuracao->getChaves());
        self::assertSame($tenant, $configuracao->getTenant());
        self::assertNull($configuracao->getAtualizadoPor());
        self::assertTrue($configuracao->estaLigada('ponto-geo'), 'chave ausente vale ligada');
    }

    #[TestDox('definir grava a chave e carimba quem e quando, sem mexer nas outras')]
    public function testDefinir(): void
    {
        $configuracao = new ConfiguracaoDoPonto(new Tenant());
        $quem = new User();
        $quando = new \DateTimeImmutable('2026-11-09 10:30:00');

        $configuracao->definir('ponto-geo', false, $quem, $quando);

        self::assertFalse($configuracao->estaLigada('ponto-geo'));
        self::assertTrue($configuracao->estaLigada('ponto-facial'));
        self::assertSame(['ponto-geo' => false], $configuracao->getChaves());
        self::assertSame($quem, $configuracao->getAtualizadoPor());
        self::assertSame($quando, $configuracao->getAtualizadoEm());

        $configuracao->definir('ponto-geo', true, $quem, $quando);
        self::assertSame(['ponto-geo' => true], $configuracao->getChaves());
    }

    #[TestDox('M19.1: as opções da facial nascem opcional, sem foto e 12 meses; obrigatória e foto nascem desligadas mesmo sem registro')]
    public function testOpcoesDaFacialPadrao(): void
    {
        $configuracao = new ConfiguracaoDoPonto(new Tenant());

        self::assertSame([false, false, 12], [$configuracao->facialObrigatoria(), $configuracao->guardaFotoFacial(), $configuracao->mesesDaFotoFacial()]);
        self::assertFalse(ConfiguracaoDoPonto::padraoDa('ponto-facial-obrigatoria'));
        self::assertFalse(ConfiguracaoDoPonto::padraoDa('ponto-facial-foto'));
        self::assertTrue(ConfiguracaoDoPonto::padraoDa('ponto-facial'), 'a chave Escritório da facial nasce ligada (o Master decide o Global)');
        self::assertFalse($configuracao->estaLigada('ponto-facial-obrigatoria'));
    }

    #[TestDox('M19.1: definirOpcoesDaFacial grava as três chaves com quem e quando; meses fora de 6, 12 ou 24 são recusados sem gravar')]
    public function testDefinirOpcoesDaFacial(): void
    {
        $configuracao = new ConfiguracaoDoPonto(new Tenant());
        $quem = new User();
        $quando = new \DateTimeImmutable('2026-12-01 10:00:00');

        $configuracao->definirOpcoesDaFacial(true, true, 24, $quem, $quando);

        self::assertSame(['ponto-facial-obrigatoria' => true, 'ponto-facial-foto' => true, 'ponto-facial-foto-meses' => 24], $configuracao->getChaves());
        self::assertSame([true, true, 24], [$configuracao->facialObrigatoria(), $configuracao->guardaFotoFacial(), $configuracao->mesesDaFotoFacial()]);
        self::assertSame([$quem, $quando], [$configuracao->getAtualizadoPor(), $configuracao->getAtualizadoEm()]);
        self::assertFalse($configuracao->estaLigada('ponto-facial-foto-meses'), 'o inteiro dos meses guardado não é chave de ligar');

        foreach ([0, 7, 36] as $meses) {
            try {
                $configuracao->definirOpcoesDaFacial(false, false, $meses, $quem, $quando);
                self::fail('aceitou ' . $meses . ' meses');
            } catch (\InvalidArgumentException) {
                self::assertSame(24, $configuracao->mesesDaFotoFacial(), 'nada mudou');
                self::assertTrue($configuracao->facialObrigatoria());
            }
        }
    }

    /**
     * Guarda contra merge: a M16.1 (assinatura com selfie) e a M19.1 (facial) editaram a mesma constante em frentes
     * diferentes. Um merge futuro não pode apagar nenhuma das três sem aviso.
     */
    #[TestDox('NASCEM_DESLIGADAS guarda ASSINATURA_COM_SELFIE, FACIAL_OBRIGATORIA e FACIAL_FOTO, e as três valem desligadas sem registro')]
    public function testNascemDesligadasGuardaAsTresChaves(): void
    {
        foreach ([FuncoesDoPonto::ASSINATURA_COM_SELFIE, ConfiguracaoDoPonto::FACIAL_OBRIGATORIA, ConfiguracaoDoPonto::FACIAL_FOTO] as $chave) {
            self::assertContains($chave, ConfiguracaoDoPonto::NASCEM_DESLIGADAS, $chave . ' sumiu de NASCEM_DESLIGADAS');
            self::assertFalse(ConfiguracaoDoPonto::padraoDa($chave), $chave . ' deve nascer desligada');
            self::assertFalse((new ConfiguracaoDoPonto(new Tenant()))->estaLigada($chave));
        }
    }
}
