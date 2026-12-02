<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * O aviso de cookies (desenho 10 Login v137) monta todo texto pelo catálogo `cookies.js`. Chave faltando aparece na
 * tela como o próprio nome da chave: aqui cada chave que o cookies.js pede tem texto em pt_BR e em en.
 */
final class CatalogoDoAvisoDeCookiesArquiteturaTest extends TestCase
{
    private const JS = __DIR__ . '/../../public/js/cookies.js';
    private const CATALOGO = __DIR__ . '/../../translations/cookies/messages+intl-icu.%s.yaml';

    /** @return iterable<string, array{string}> */
    public static function idiomas(): iterable
    {
        yield 'pt_BR' => ['pt_BR'];
        yield 'en' => ['en'];
    }

    #[DataProvider('idiomas')]
    #[TestDox('toda chave usada pelo cookies.js tem texto no catálogo $idioma')]
    public function testChavesDoJsNoCatalogo(string $idioma): void
    {
        $textos = $this->achatar(Yaml::parseFile(sprintf(self::CATALOGO, $idioma))['cookies']['js'] ?? []);
        $faltando = array_values(array_diff($this->chavesDoJs(), array_keys($textos)));

        self::assertSame([], $faltando, 'chaves sem texto em ' . $idioma);
    }

    #[TestDox('as 4 categorias da política aparecem na janela, essenciais primeiro')]
    public function testCategoriasDaPolitica(): void
    {
        self::assertSame(['necessarios', 'funcionalidade', 'desempenho', 'publicidade'], array_keys($this->categorias()));
    }

    /** @return list<string> */
    private function chavesDoJs(): array
    {
        $js = (string) file_get_contents(self::JS);
        preg_match_all("/\\bt\\('([a-z_]+)'/", $js, $m);
        $chaves = $m[1];
        foreach ($this->categorias() as $categoria => $itens) {
            $chaves[] = 'categoria.' . $categoria . '.nome';
            $chaves[] = 'categoria.' . $categoria . '.funcao';
            foreach ($itens as $item) {
                foreach (['nome', 'funcao', 'tipo', 'prazo'] as $campo) {
                    $chaves[] = 'catalogo.' . $item . '.' . $campo;
                }
            }
        }

        return array_values(array_unique($chaves));
    }

    /** @return array<string, list<string>> */
    private function categorias(): array
    {
        $js = (string) file_get_contents(self::JS);
        self::assertSame(1, preg_match('/const CATEGORIAS = \[(.*?)\n  \];/s', $js, $bloco), 'bloco CATEGORIAS no cookies.js');
        preg_match_all("/\\['([a-z_]+)', \\[([^\\]]*)\\]\\]/", $bloco[1], $linhas, PREG_SET_ORDER);
        $categorias = [];
        foreach ($linhas as $linha) {
            preg_match_all("/'([a-z_]+)'/", $linha[2], $itens);
            $categorias[$linha[1]] = $itens[1];
        }

        return $categorias;
    }

    /**
     * @param array<string, mixed> $arvore
     *
     * @return array<string, string>
     */
    private function achatar(array $arvore, string $prefixo = ''): array
    {
        $plano = [];
        foreach ($arvore as $chave => $valor) {
            if (\is_array($valor)) {
                $plano += $this->achatar($valor, $prefixo . $chave . '.');
            } else {
                $plano[$prefixo . $chave] = (string) $valor;
            }
        }

        return $plano;
    }
}
