<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Twig;

use App\Shared\Twig\JsonNoScriptExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[CoversClass(JsonNoScriptExtension::class)]
final class JsonNoScriptExtensionTest extends TestCase
{
    private function renderizar(string $modelo, array $contexto = []): string
    {
        $twig = new Environment(new ArrayLoader(['t' => $modelo]), ['autoescape' => 'html']);
        $twig->addExtension(new JsonNoScriptExtension());

        return $twig->render('t', $contexto);
    }

    #[TestDox('o valor volta o mesmo para o JavaScript (decodifica igual) e nenhum caractere perigoso sai literal')]
    public function testMesmoValorSemCaracteresDePerigoso(): void
    {
        $perigoso = "</script><!--<script>&'\"x";
        $saida = $this->renderizar('{{ v|json_no_script }}', ['v' => $perigoso]);

        self::assertSame($perigoso, json_decode($saida, true));
        foreach (['<', '>', '&', "'"] as $c) {
            self::assertStringNotContainsString($c, $saida);
        }
    }

    #[TestDox('texto, número, booleano, nulo e lista saem como JSON válido')]
    public function testTiposComuns(): void
    {
        self::assertSame('"/pasta/1"', str_replace('\/', '/', $this->renderizar('{{ v|json_no_script }}', ['v' => '/pasta/1'])));
        self::assertSame('12', $this->renderizar('{{ v|json_no_script }}', ['v' => 12]));
        self::assertSame('null', $this->renderizar('{{ v|json_no_script }}', ['v' => null]));
        self::assertSame(['a', 'b'], json_decode($this->renderizar('{{ v|json_no_script }}', ['v' => ['a', 'b']]), true));
    }
}
