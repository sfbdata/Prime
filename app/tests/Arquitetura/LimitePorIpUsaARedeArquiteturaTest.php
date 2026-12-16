<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A chave de limite por IP é a `RedeDoCliente` (IPv6 pelo /64), nunca o `getClientIp()` cru: com o endereço inteiro,
 * quem tem IPv6 ganha um limite novo a cada troca de endereço.
 *
 * A trava olha todo arquivo de src/ que usa o RateLimiter e conta os `getClientIp()` e `REMOTE_ADDR` dele, porque a
 * chave também é montada em variável ou em método ao lado do `create()`. Quem usa o IP inteiro para auditoria ou
 * evidência no mesmo arquivo está na lista, com a quantidade. Não alcança o IP que um arquivo sem limitador passa
 * adiante para um serviço que limita: ali, a chave é `RedeDoCliente::chave($ip)`.
 */
#[CoversNothing]
final class LimitePorIpUsaARedeArquiteturaTest extends TestCase
{
    /** O IP inteiro que NÃO é chave de limite: auditoria, aceite, evidência. Aumentou? Confira que não é de um limite. */
    private const IP_INTEIRO_PERMITIDO = [
        'src/Auth/Controller/CadastroController.php' => 2,              // aceite dos termos e reenvio
        'src/Auth/Controller/CadastroPeloFacebookController.php' => 1,  // aceite dos termos
        'src/Auth/Controller/CadastroPeloGoogleController.php' => 1,    // aceite dos termos
        'src/Auth/Controller/ContatoDoSiteController.php' => 1,         // registro da mensagem
        'src/Auth/Controller/ConviteController.php' => 2,               // aceite dos termos
        'src/Auth/Controller/RecuperacaoSenhaController.php' => 1,      // registro do pedido; o teto diário compara pela rede no repositório
        'src/Auth/Controller/SuporteEntradaController.php' => 1,        // registro da mensagem
        'src/MasterMed/Controller/ApiDeFatosDoMedController.php' => 2,  // registro de segurança
        'src/Ponto/Controller/PontoController.php' => 2,                // rede da sede (RedeDoPedido já usa o /64)
        'src/Security/LimitadorDeTentativasDeLogin.php' => 1,           // a cópia do pedido, já com a RedeDoCliente
        'src/TrabalhoExterno/Controller/ConviteController.php' => 1,    // aceite dos termos
    ];

    #[TestDox('nenhum arquivo com limitador usa o IP inteiro além do que a lista permite')]
    public function testLimitadorNaoUsaOIpCru(): void
    {
        $achados = [];
        foreach ($this->arquivos() as $arquivo => $codigo) {
            $n = self::usosDoIpInteiro($codigo);
            if ($n > 0) {
                $achados[$arquivo] = $n;
            }
        }
        ksort($achados);
        $permitidos = self::IP_INTEIRO_PERMITIDO;
        ksort($permitidos);

        self::assertSame($permitidos, $achados, 'Chave de limite por IP: use RedeDoCliente::chaveDoPedido($request), não getClientIp().');
    }

    #[TestDox('nenhum create() recebe o IP inteiro direto, nem nos arquivos da lista')]
    public function testCreateNaoRecebeOIpCru(): void
    {
        $achados = array_keys(array_filter($this->arquivos(), self::createComIpCru(...)));

        self::assertSame([], $achados, 'Chave de limite por IP: use RedeDoCliente::chaveDoPedido($request), não getClientIp().');
    }

    #[TestDox('o DefaultLoginRateLimiter, que usa o IP inteiro por dentro, só aparece no limitador do login')]
    public function testLimitadorPadraoDoSymfonySoNoLogin(): void
    {
        $achados = array_keys(array_filter($this->arquivos(), static fn (string $c): bool => str_contains($c, 'new DefaultLoginRateLimiter')));

        self::assertSame(['src/Security/LimitadorDeTentativasDeLogin.php'], $achados);
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function exemplos(): iterable
    {
        $uso = '<?php use Symfony\Component\RateLimiter\RateLimiterFactoryInterface; ';
        yield 'direto no create' => [$uso . '$this->xLimiter->create($request->getClientIp())->consume();', 1, true];
        yield 'com prefixo e conversão' => [$uso . "\$x->create('ip-' . (string) \$request->getClientIp())->consume();", 1, true];
        yield 'em várias linhas' => [$uso . "\$x->create(\n    \$request\n        ->getClientIp()\n)->consume();", 1, true];
        yield 'numa variável antes' => [$uso . '$ip = $request->getClientIp(); $x->create($ip)->consume();', 1, false];
        yield 'pelo REMOTE_ADDR' => [$uso . "\$ip = \$request->server->get('REMOTE_ADDR'); \$x->create(\$ip);", 1, false];
        yield 'pela rede' => [$uso . '$x->create(RedeDoCliente::chaveDoPedido($request))->consume();', 0, false];
        yield 'só no comentário' => [$uso . '/* getClientIp() */ $x->create($id); // getClientIp()', 0, false];
        yield 'sem limitador' => ['<?php $log->ip($request->getClientIp());', 0, false];
    }

    #[DataProvider('exemplos')]
    #[TestDox('a própria trava reconhece: $_dataName')]
    public function testATravaReconhece(string $codigo, int $usos, bool $noCreate): void
    {
        $limpo = self::semComentarios($codigo);

        self::assertSame($usos, self::usaLimitador($limpo) ? self::usosDoIpInteiro($limpo) : 0);
        self::assertSame($noCreate, self::createComIpCru($limpo));
    }

    private static function usaLimitador(string $codigo): bool
    {
        // Pega também o `Component\HttpFoundation\RateLimiter` e o `Security\Http\RateLimiter`.
        return str_contains($codigo, 'RateLimiter');
    }

    private static function usosDoIpInteiro(string $codigo): int
    {
        return (int) preg_match_all('/\bgetClientIps?\s*\(|REMOTE_ADDR/', $codigo);
    }

    private static function createComIpCru(string $codigo): bool
    {
        // Os parênteses do create() são casados por recursão: o IP pode vir dentro de conversão ou concatenação.
        return preg_match_all('/->create(\((?:[^()]++|(?1))*\))/', $codigo, $chamadas) > 0
            && array_filter($chamadas[1], static fn (string $argumentos): bool => preg_match('/\bgetClientIps?\s*\(/', $argumentos) === 1) !== [];
    }

    /** @return array<string, string> caminho relativo => código sem comentários, dos arquivos que usam o RateLimiter */
    private function arquivos(): array
    {
        $raiz = \dirname(__DIR__, 2);
        $arquivos = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz . '/src', \FilesystemIterator::SKIP_DOTS)) as $arquivo) {
            if (!$arquivo instanceof \SplFileInfo || $arquivo->getExtension() !== 'php') {
                continue;
            }
            $codigo = (string) file_get_contents($arquivo->getPathname());
            if (self::usaLimitador($codigo)) {
                $arquivos[substr($arquivo->getPathname(), \strlen($raiz) + 1)] = self::semComentarios($codigo);
            }
        }
        self::assertGreaterThan(30, \count($arquivos), 'a varredura tem de achar os limitadores');

        return $arquivos;
    }

    private static function semComentarios(string $codigo): string
    {
        $limpo = '';
        foreach (\PhpToken::tokenize($codigo) as $token) {
            $limpo .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text;
        }

        return $limpo;
    }
}
