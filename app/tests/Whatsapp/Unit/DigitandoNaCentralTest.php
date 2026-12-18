<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Service\DigitandoNaCentral;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * "{quem} digitando…" dos colegas (desenho 22, F18, F52 e F74): a marca vale alguns segundos, ninguém vê a própria,
 * vale o colega que digitou por último e cada escritório tem as suas.
 */
#[CoversClass(DigitandoNaCentral::class)]
final class DigitandoNaCentralTest extends TestCase
{
    private MockClock $relogio;
    private DigitandoNaCentral $digitando;

    protected function setUp(): void
    {
        $this->relogio = new MockClock('2026-12-18 10:00:00');
        $this->digitando = new DigitandoNaCentral(new ArrayAdapter(), $this->relogio);
    }

    #[TestDox('o colega vê quem digita na conversa; quem digita não vê a si mesmo')]
    public function testColegaVeEQuemDigitaNao(): void
    {
        $escritorio = self::escritorio(1);
        $ana = self::pessoa(10, 'Ana Lima');
        $bruno = self::pessoa(11, 'Bruno Reis');

        $this->digitando->marcar($escritorio, 7, $ana);

        self::assertSame([7 => 'Ana Lima'], $this->digitando->porConversa($escritorio, $bruno));
        self::assertSame([], $this->digitando->porConversa($escritorio, $ana));
    }

    #[TestDox('a marca some depois da validade, sem ninguém apagar')]
    public function testMarcaVence(): void
    {
        $escritorio = self::escritorio(1);
        $this->digitando->marcar($escritorio, 7, self::pessoa(10, 'Ana Lima'));

        $this->relogio->sleep(DigitandoNaCentral::VALIDADE_EM_SEGUNDOS - 1);
        self::assertCount(1, $this->digitando->porConversa($escritorio, self::pessoa(11, 'Bruno Reis')));

        $this->relogio->sleep(1);
        self::assertSame([], $this->digitando->porConversa($escritorio, self::pessoa(11, 'Bruno Reis')));
    }

    #[TestDox('duas pessoas na mesma conversa: aparece quem digitou por último; outra conversa tem a sua marca')]
    public function testUltimaPessoaEOutraConversa(): void
    {
        $escritorio = self::escritorio(1);
        $this->digitando->marcar($escritorio, 7, self::pessoa(10, 'Ana Lima'));
        $this->relogio->sleep(2);
        $this->digitando->marcar($escritorio, 7, self::pessoa(11, 'Bruno Reis'));
        $this->digitando->marcar($escritorio, 8, self::pessoa(10, 'Ana Lima'));

        self::assertSame([7 => 'Bruno Reis', 8 => 'Ana Lima'], $this->digitando->porConversa($escritorio, self::pessoa(12, 'Carla')));
        self::assertSame([7 => 'Ana Lima', 8 => 'Ana Lima'], $this->digitando->porConversa($escritorio, self::pessoa(11, 'Bruno Reis')));
    }

    #[TestDox('a marca de um escritório nunca aparece em outro')]
    public function testOutroEscritorio(): void
    {
        $this->digitando->marcar(self::escritorio(1), 7, self::pessoa(10, 'Ana Lima'));

        self::assertSame([], $this->digitando->porConversa(self::escritorio(2), self::pessoa(11, 'Bruno Reis')));
    }

    private static function escritorio(int $id): Tenant
    {
        $tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($tenant, $id);

        return $tenant;
    }

    private static function pessoa(int $id, string $nome): User
    {
        $usuario = (new User())->setFullName($nome);
        (new \ReflectionProperty(User::class, 'id'))->setValue($usuario, $id);

        return $usuario;
    }
}
