<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Exception\TemplateFacialIlegivelException;
use App\Ponto\Facial\CofreDoTemplateFacial;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A cifra do template facial (M19.1): ida e volta em float32, e o template que não abre para outra pessoa, outro
 * escritório, outra chave ou um byte trocado. Sem a chave, o cofre se diz não configurado e recusa cifrar.
 */
#[CoversClass(CofreDoTemplateFacial::class)]
#[Group('ponto')]
final class CofreDoTemplateFacialTest extends TestCase
{
    private const CHAVE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    #[TestDox('Ida e volta: o vetor de 128 números volta igual (float32), com o cabeçalho BJFACIAL e a versão 1')]
    public function testIdaEVolta(): void
    {
        $cofre = new CofreDoTemplateFacial(self::CHAVE);
        $vetor = self::vetor();

        $cifrado = $cofre->cifrar($vetor, self::escritorio(1), self::pessoa(10));

        self::assertSame("BJFACIAL\x01", substr($cifrado, 0, 9));
        self::assertSame(9 + 24 + 512 + 16, \strlen($cifrado));
        self::assertStringNotContainsString(pack('g*', ...$vetor), $cifrado, 'o vetor não aparece em claro');
        $decifrado = $cofre->decifrar($cifrado, self::escritorio(1), self::pessoa(10));
        self::assertCount(128, $decifrado);
        foreach ($vetor as $i => $numero) {
            self::assertEqualsWithDelta($numero, $decifrado[$i], 1e-6);
        }
        self::assertNotSame($cifrado, $cofre->cifrar($vetor, self::escritorio(1), self::pessoa(10)), 'nonce novo a cada cifra');
    }

    #[TestDox('O template copiado para outra pessoa, outro escritório, aberto com outra chave ou com um byte trocado não abre')]
    public function testNaoAbreForaDoDono(): void
    {
        $cofre = new CofreDoTemplateFacial(self::CHAVE);
        $cifrado = $cofre->cifrar(self::vetor(), self::escritorio(1), self::pessoa(10));
        $trocado = $cifrado;
        $trocado[40] = $trocado[40] === 'a' ? 'b' : 'a';

        $casos = [
            'outra pessoa' => fn () => $cofre->decifrar($cifrado, self::escritorio(1), self::pessoa(11)),
            'outro escritório' => fn () => $cofre->decifrar($cifrado, self::escritorio(2), self::pessoa(10)),
            'outra chave' => fn () => (new CofreDoTemplateFacial(str_repeat('f', 64)))->decifrar($cifrado, self::escritorio(1), self::pessoa(10)),
            'byte trocado' => fn () => $cofre->decifrar($trocado, self::escritorio(1), self::pessoa(10)),
            'outra versão' => fn () => $cofre->decifrar("BJFACIAL\x02" . substr($cifrado, 9), self::escritorio(1), self::pessoa(10)),
            'curto demais' => fn () => $cofre->decifrar('BJFACIAL', self::escritorio(1), self::pessoa(10)),
        ];
        foreach ($casos as $nome => $abrir) {
            try {
                $abrir();
                self::fail('abriu: ' . $nome);
            } catch (TemplateFacialIlegivelException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[TestDox('Sem chave, com outro tamanho, com caractere fora do hexadecimal ou com quebra de linha no fim: não configurado e não cifra')]
    public function testSemChave(): void
    {
        foreach (['', substr(self::CHAVE, 0, 63), str_repeat('g', 64), self::CHAVE . "\n"] as $chave) {
            $cofre = new CofreDoTemplateFacial($chave);
            self::assertFalse($cofre->configurado());
            try {
                $cofre->cifrar(self::vetor(), self::escritorio(1), self::pessoa(10));
                self::fail('cifrou sem a chave');
            } catch (\LogicException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertTrue((new CofreDoTemplateFacial(strtoupper(self::CHAVE)))->configurado());
    }

    #[TestDox('Vetor sem 128 números finitos, ou escritório e pessoa sem id: recusa')]
    public function testVetorInvalido(): void
    {
        $cofre = new CofreDoTemplateFacial(self::CHAVE);
        $casos = [
            'curto' => [array_fill(0, 127, 0.1), \InvalidArgumentException::class],
            'com texto' => [array_merge(array_fill(0, 127, 0.1), ['x']), \InvalidArgumentException::class],
            'infinito' => [array_merge(array_fill(0, 127, 0.1), [INF]), \InvalidArgumentException::class],
            'não lista' => [array_combine(range(1, 128), array_fill(0, 128, 0.1)), \InvalidArgumentException::class],
        ];
        foreach ($casos as $nome => [$vetor, $excecao]) {
            try {
                $cofre->cifrar($vetor, self::escritorio(1), self::pessoa(10));
                self::fail('cifrou o vetor ' . $nome);
            } catch (\InvalidArgumentException $e) {
                self::assertInstanceOf($excecao, $e);
            }
        }

        $this->expectException(\LogicException::class);
        $cofre->cifrar(self::vetor(), new Tenant(), self::pessoa(10));
    }

    /** @return list<float> */
    private static function vetor(): array
    {
        return array_map(static fn (int $i): float => sin($i) / 3, range(0, 127));
    }

    private static function escritorio(int $id): Tenant
    {
        $tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($tenant, $id);

        return $tenant;
    }

    private static function pessoa(int $id): User
    {
        $pessoa = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($pessoa, $id);

        return $pessoa;
    }
}
