<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Exception\TokenIlegivel;
use App\Whatsapp\Exception\WhatsappSemChave;
use App\Whatsapp\Service\CofreDoWhatsapp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CofreDoWhatsapp::class)]
#[CoversClass(TokenIlegivel::class)]
final class CofreDoWhatsappTest extends TestCase
{
    private const TOKEN = 'token-de-teste-sem-valor';

    private function cofre(string $par = 'ab'): CofreDoWhatsapp
    {
        return new CofreDoWhatsapp(str_repeat($par, 32));
    }

    public function testCifraEDecifra(): void
    {
        $blob = $this->cofre()->cifrar(self::TOKEN, 7, '1001');

        self::assertStringNotContainsString(self::TOKEN, (string) base64_decode($blob, true));
        self::assertSame(self::TOKEN, $this->cofre()->decifrar($blob, 7, '1001'));
        self::assertNotSame($blob, $this->cofre()->cifrar(self::TOKEN, 7, '1001'), 'nonce novo a cada cifra');
    }

    /** @return iterable<string, array{int, string}> */
    public static function outrosDonos(): iterable
    {
        yield 'outro escritório' => [8, '1001'];
        yield 'outro número' => [7, '1002'];
    }

    #[DataProvider('outrosDonos')]
    public function testOutroDonoNaoAbre(int $escritorio, string $phoneNumberId): void
    {
        $blob = $this->cofre()->cifrar(self::TOKEN, 7, '1001');

        $this->expectException(TokenIlegivel::class);
        $this->cofre()->decifrar($blob, $escritorio, $phoneNumberId);
    }

    /** @return iterable<string, array{\Closure(string): string}> */
    public static function adulterados(): iterable
    {
        yield 'byte trocado' => [static fn (string $b): string => substr($b, 0, -1) . \chr(\ord($b[-1]) ^ 1)];
        yield 'outra versão da chave' => [static fn (string $b): string => substr($b, 0, 4) . \chr(2) . substr($b, 5)];
        yield 'curto demais' => [static fn (string $b): string => substr($b, 0, 20)];
    }

    #[DataProvider('adulterados')]
    public function testAdulteradoNaoAbre(\Closure $adulterar): void
    {
        $bruto = (string) base64_decode($this->cofre()->cifrar(self::TOKEN, 7, '1001'), true);

        $this->expectException(TokenIlegivel::class);
        $this->cofre()->decifrar(base64_encode($adulterar($bruto)), 7, '1001');
    }

    public function testOutraChaveNaoAbre(): void
    {
        $blob = $this->cofre()->cifrar(self::TOKEN, 7, '1001');

        $this->expectException(TokenIlegivel::class);
        $this->cofre('cd')->decifrar($blob, 7, '1001');
    }

    public function testSemChaveNaoCifra(): void
    {
        self::assertFalse((new CofreDoWhatsapp(null))->configurado());
        self::assertFalse((new CofreDoWhatsapp('curta'))->configurado());

        $this->expectException(WhatsappSemChave::class);
        (new CofreDoWhatsapp(null))->cifrar(self::TOKEN, 7, '1001');
    }

    public function testAcessoDaConexao(): void
    {
        $conexao = new ConexaoWhatsapp($this->escritorio(7), OrigemDaConexao::CadastroMeta, null, null);
        $conexao->concluir('+5561900000000', '1001', '2002', $this->cofre()->cifrar(self::TOKEN, 7, '1001'), CofreDoWhatsapp::VERSAO, null);

        $acesso = $this->cofre()->acessoDe($conexao);

        self::assertSame(['1001', '2002', self::TOKEN], [$acesso->phoneNumberId, $acesso->wabaId, $acesso->token]);
        self::assertStringNotContainsString(self::TOKEN, print_r($acesso, true));
    }

    public function testConexaoSemNumeroNaoTemAcesso(): void
    {
        $this->expectException(TokenIlegivel::class);
        $this->cofre()->acessoDe(new ConexaoWhatsapp($this->escritorio(7), OrigemDaConexao::CadastroMeta, null, null));
    }

    private function escritorio(int $id): Tenant
    {
        $tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($tenant, $id);

        return $tenant;
    }
}
