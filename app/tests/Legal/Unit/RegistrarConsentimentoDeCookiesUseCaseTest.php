<?php

declare(strict_types=1);

namespace App\Tests\Legal\Unit;

use App\Entity\Auth\User;
use App\Legal\DTO\RegistrarConsentimentoInput;
use App\Legal\Entity\ConsentimentoCookies;
use App\Legal\Enum\EscolhaDeCookies;
use App\Legal\Repository\ConsentimentoCookiesRepository;
use App\Legal\UseCase\RegistrarConsentimentoDeCookiesUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(RegistrarConsentimentoDeCookiesUseCase::class)]
final class RegistrarConsentimentoDeCookiesUseCaseTest extends TestCase
{
    #[TestDox('grava a escolha de um visitante: sem usuário, versão vigente e a data do relógio')]
    public function testGravaVisitante(): void
    {
        $gravado = null;
        $repo = $this->createMock(ConsentimentoCookiesRepository::class);
        $repo->expects(self::once())->method('salvar')->willReturnCallback(static function (ConsentimentoCookies $c, bool $flush) use (&$gravado): void {
            $gravado = $c;
            self::assertTrue($flush);
        });

        $ok = $this->useCase($repo)->executar(new RegistrarConsentimentoInput('personalizou', true, false, true), null);

        self::assertTrue($ok);
        self::assertInstanceOf(ConsentimentoCookies::class, $gravado);
        self::assertNull($gravado->getUsuario());
        self::assertSame(1, $gravado->getVersao());
        self::assertSame(EscolhaDeCookies::Personalizou, $gravado->getEscolha());
        self::assertTrue($gravado->permiteFuncionalidade());
        self::assertFalse($gravado->permiteDesempenho());
        self::assertTrue($gravado->permitePublicidade());
        self::assertSame('2026-12-02 12:00:00', $gravado->getRegistradoEm()->format('Y-m-d H:i:s'));
    }

    #[TestDox('com usuário logado, guarda o usuário; a versão enviada pelo navegador não conta, vale a vigente')]
    public function testGravaUsuarioEVersao(): void
    {
        $gravado = null;
        $repo = $this->createMock(ConsentimentoCookiesRepository::class);
        $repo->method('salvar')->willReturnCallback(static function (ConsentimentoCookies $c) use (&$gravado): void {
            $gravado = $c;
        });
        $usuario = new User();

        $this->useCase($repo)->executar(new RegistrarConsentimentoInput('aceitou', true, true, true, 2), $usuario);

        self::assertInstanceOf(ConsentimentoCookies::class, $gravado);
        self::assertSame($usuario, $gravado->getUsuario());
        self::assertSame(RegistrarConsentimentoDeCookiesUseCase::VERSAO_VIGENTE, $gravado->getVersao());
    }

    #[TestDox('versão absurda cai na vigente')]
    public function testVersaoInvalida(): void
    {
        $gravado = null;
        $repo = $this->createMock(ConsentimentoCookiesRepository::class);
        $repo->method('salvar')->willReturnCallback(static function (ConsentimentoCookies $c) use (&$gravado): void {
            $gravado = $c;
        });

        $this->useCase($repo)->executar(new RegistrarConsentimentoInput('recusou', false, false, false, 99999), null);

        self::assertInstanceOf(ConsentimentoCookies::class, $gravado);
        self::assertSame(1, $gravado->getVersao());
    }

    /** @return iterable<string, array{RegistrarConsentimentoInput}> */
    public static function descartados(): iterable
    {
        yield 'escolha desconhecida' => [new RegistrarConsentimentoInput('talvez', true, true, true)];
        yield 'escolha ausente' => [new RegistrarConsentimentoInput(null, true, true, true)];
        yield 'categoria que não é booleano' => [new RegistrarConsentimentoInput('aceitou', 'sim', true, true)];
        yield 'categoria como número' => [new RegistrarConsentimentoInput('personalizou', 1, 0, 1)];
        yield 'categoria ausente' => [new RegistrarConsentimentoInput('personalizou', true, null, true)];
        yield 'aceitou sem todas ligadas' => [new RegistrarConsentimentoInput('aceitou', true, false, true)];
        yield 'recusou com categoria ligada' => [new RegistrarConsentimentoInput('recusou', false, true, false)];
    }

    #[DataProvider('descartados')]
    #[TestDox('descarta sem gravar: $entrada->escolha')]
    public function testDescartaLixo(RegistrarConsentimentoInput $entrada): void
    {
        $repo = $this->createMock(ConsentimentoCookiesRepository::class);
        $repo->expects(self::never())->method('salvar');

        self::assertFalse($this->useCase($repo)->executar($entrada, null));
    }

    private function useCase(ConsentimentoCookiesRepository $repo): RegistrarConsentimentoDeCookiesUseCase
    {
        return new RegistrarConsentimentoDeCookiesUseCase($repo, new MockClock(new \DateTimeImmutable('2026-12-02 12:00:00')));
    }
}
