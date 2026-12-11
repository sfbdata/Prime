<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Service\ConexaoComOMed;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** A ligação com a API do Med: configurada só com endereço seguro, chave e segredo; sem os espaços das pontas. */
#[CoversClass(ConexaoComOMed::class)]
final class ConexaoComOMedTest extends TestCase
{
    #[TestDox('Os três preenchidos: configurada, endereço sem a barra do fim')]
    public function testConfigurada(): void
    {
        $conexao = new ConexaoComOMed(" https://med.exemplo/ \n", ' chave-1 ', "segredo\n");

        self::assertTrue($conexao->configurada());
        self::assertSame(['https://med.exemplo', 'chave-1', 'segredo'], [$conexao->url(), $conexao->idDaChave(), $conexao->segredo()]);
    }

    #[TestDox('Qualquer um vazio, nulo ou só com espaços: não configurada')]
    public function testNaoConfigurada(): void
    {
        self::assertFalse((new ConexaoComOMed('', 'c', 's'))->configurada());
        self::assertFalse((new ConexaoComOMed('https://med.exemplo', null, 's'))->configurada());
        self::assertFalse((new ConexaoComOMed('https://med.exemplo', 'c', " \t"))->configurada());
        self::assertFalse((new ConexaoComOMed(null, null, null))->configurada());
    }

    #[TestDox('Endereço: só https com host; http só no localhost e no 127.0.0.1 do dev')]
    public function testSoHttps(): void
    {
        $aceitos = ['https://med.bluejus.com.br', 'https://med.exemplo:8443/', 'http://localhost:8080', 'http://127.0.0.1', 'HTTPS://Med.Exemplo'];
        $recusados = ['http://med.bluejus.com.br', 'http://localhost.evil.com', 'http://127.0.0.2', 'ftp://med.exemplo', 'med.exemplo', 'https://', '//med.exemplo', 'https://usuario:senha@med.exemplo'];
        foreach ($aceitos as $url) {
            self::assertTrue((new ConexaoComOMed($url, 'c', 's'))->configurada(), $url);
        }
        foreach ($recusados as $url) {
            self::assertFalse((new ConexaoComOMed($url, 'c', 's'))->configurada(), $url);
        }
    }
}
