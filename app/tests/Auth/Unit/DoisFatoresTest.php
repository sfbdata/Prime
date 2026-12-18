<?php

declare(strict_types=1);

namespace App\Tests\Auth\Unit;

use App\Auth\DoisFatores\CodigosDeRecuperacao;
use App\Auth\DoisFatores\PendenciaDaSegundaEtapa;
use App\Auth\DoisFatores\SegredoDoUsuario;
use App\Auth\DoisFatores\Totp;
use App\Auth\Enum\FormaDaSegundaEtapa;
use App\Entity\Auth\User;
use App\Sync\Service\CifradorDeSegredo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Núcleo da verificação em duas etapas (spec duas-etapas, "Testes", unit): os vetores do RFC 6238, a janela de um
 * passo, o anti-reuso, o código curto ou com espaço, o tamanho do segredo, a cifra presa ao usuário e o resumo dos
 * códigos de recuperação com a chave do servidor.
 */
#[CoversClass(Totp::class)]
#[CoversClass(SegredoDoUsuario::class)]
#[CoversClass(CodigosDeRecuperacao::class)]
#[CoversClass(PendenciaDaSegundaEtapa::class)]
#[CoversClass(User::class)]
final class DoisFatoresTest extends TestCase
{
    /** "12345678901234567890" em base32: o segredo dos vetores do RFC 6238 (SHA-1). */
    private const SEGREDO_DO_RFC = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private static function chave(string $byte = "\x07"): string
    {
        return base64_encode(str_repeat($byte, 32));
    }

    private static function usuario(int $id): User
    {
        $usuario = (new User())->setEmail('pessoa' . $id . '@adv.com');
        (new \ReflectionProperty(User::class, 'id'))->setValue($usuario, $id);

        return $usuario;
    }

    #[TestDox('Os cinco vetores SHA-1 do RFC 6238 (os 6 dígitos da direita)')]
    public function testVetoresDoRfc6238(): void
    {
        $totp = new Totp(new MockClock('@59'));

        self::assertSame('287082', $totp->codigoEm(self::SEGREDO_DO_RFC, 59));
        self::assertSame('081804', $totp->codigoEm(self::SEGREDO_DO_RFC, 1111111109));
        self::assertSame('050471', $totp->codigoEm(self::SEGREDO_DO_RFC, 1111111111));
        self::assertSame('005924', $totp->codigoEm(self::SEGREDO_DO_RFC, 1234567890));
        self::assertSame('279037', $totp->codigoEm(self::SEGREDO_DO_RFC, 2000000000));
    }

    #[TestDox('Aceita o passo anterior, o atual e o seguinte; recusa dois passos para trás ou para frente')]
    public function testJanelaDeUmPasso(): void
    {
        $totp = new Totp(new MockClock('@1111111109'));
        $passo = intdiv(1111111109, 30);
        $em = static fn (int $desvio): string => $totp->codigoEm(self::SEGREDO_DO_RFC, 1111111109 + $desvio * 30);

        self::assertSame($passo, $totp->conferir(self::SEGREDO_DO_RFC, $em(0), null));
        self::assertSame($passo - 1, $totp->conferir(self::SEGREDO_DO_RFC, $em(-1), null));
        self::assertSame($passo + 1, $totp->conferir(self::SEGREDO_DO_RFC, $em(1), null));
        self::assertNull($totp->conferir(self::SEGREDO_DO_RFC, $em(-2), null));
        self::assertNull($totp->conferir(self::SEGREDO_DO_RFC, $em(2), null));
    }

    #[TestDox('O mesmo passo, ou um anterior ao último usado, não vale de novo')]
    public function testAntiReuso(): void
    {
        $totp = new Totp(new MockClock('@1111111109'));
        $passo = intdiv(1111111109, 30);
        $agora = $totp->codigoEm(self::SEGREDO_DO_RFC, 1111111109);
        $anterior = $totp->codigoEm(self::SEGREDO_DO_RFC, 1111111109 - 30);

        self::assertNull($totp->conferir(self::SEGREDO_DO_RFC, $agora, $passo));
        self::assertNull($totp->conferir(self::SEGREDO_DO_RFC, $anterior, $passo - 1));
        self::assertSame($passo, $totp->conferir(self::SEGREDO_DO_RFC, $agora, $passo - 1));
    }

    #[TestDox('Código curto não vale; espaço no meio não atrapalha')]
    public function testCodigoCurtoOuComEspaco(): void
    {
        $totp = new Totp(new MockClock('@1111111109'));
        $agora = $totp->codigoEm(self::SEGREDO_DO_RFC, 1111111109);

        self::assertNull($totp->conferir(self::SEGREDO_DO_RFC, '12345', null));
        self::assertNull($totp->conferir(self::SEGREDO_DO_RFC, '', null));
        self::assertSame(intdiv(1111111109, 30), $totp->conferir(self::SEGREDO_DO_RFC, substr($agora, 0, 3) . ' ' . substr($agora, 3), null));
    }

    #[TestDox('Segredo novo: 32 letras base32 (20 bytes), diferente a cada vez; endereço com o emissor BlueJus')]
    public function testSegredoNovoEEndereco(): void
    {
        $totp = new Totp(new MockClock());
        $segredo = $totp->novoSegredo();

        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $segredo);
        self::assertNotSame($segredo, $totp->novoSegredo());
        self::assertSame(
            'otpauth://totp/BlueJus:ana%40adv.com?secret=' . $segredo . '&issuer=BlueJus&algorithm=SHA1&digits=6&period=30',
            $totp->endereco($segredo, 'ana@adv.com'),
        );
    }

    #[TestDox('O segredo cifrado abre só para o mesmo usuário e só com a mesma chave')]
    public function testCifraPresaAoUsuario(): void
    {
        $segredo = new SegredoDoUsuario(new CifradorDeSegredo(self::chave()));
        $ana = self::usuario(1);
        $guardado = $segredo->cifrar($ana, self::SEGREDO_DO_RFC);
        $ana->iniciarDoisFatores($guardado);

        self::assertStringNotContainsString(self::SEGREDO_DO_RFC, $guardado);
        self::assertNotSame($guardado, $segredo->cifrar($ana, self::SEGREDO_DO_RFC), 'Nonce novo a cada vez.');
        self::assertSame(self::SEGREDO_DO_RFC, $segredo->decifrar($ana));

        $bruno = self::usuario(2);
        $bruno->iniciarDoisFatores($guardado);
        try {
            $segredo->decifrar($bruno);
            self::fail('O segredo copiado para outro usuário não pode abrir.');
        } catch (\RuntimeException) {
        }

        $this->expectException(\RuntimeException::class);
        (new SegredoDoUsuario(new CifradorDeSegredo(self::chave("\x08"))))->decifrar($ana);
    }

    #[TestDox('Sem a chave do servidor, nada é cifrado nem resumido (falha fechada)')]
    public function testSemChaveFalhaFechado(): void
    {
        try {
            (new SegredoDoUsuario(new CifradorDeSegredo('')))->cifrar(self::usuario(1), 'X');
            self::fail('Sem chave o segredo não pode ser cifrado.');
        } catch (\RuntimeException) {
        }

        $this->expectException(\RuntimeException::class);
        (new CodigosDeRecuperacao(''))->gerar(self::usuario(1));
    }

    #[TestDox('Códigos de recuperação: 8 no formato XXXX-XXXX; o banco guarda só o resumo, que depende da chave e do usuário')]
    public function testCodigosDeRecuperacao(): void
    {
        $codigos = new CodigosDeRecuperacao(self::chave());
        $ana = self::usuario(1);
        $gerados = $codigos->gerar($ana);

        self::assertCount(8, $gerados['visiveis']);
        self::assertCount(8, array_unique($gerados['resumos']));
        foreach ($gerados['visiveis'] as $i => $visivel) {
            self::assertMatchesRegularExpression('/^[A-Z2-7]{4}-[A-Z2-7]{4}$/', $visivel);
            self::assertSame($gerados['resumos'][$i], $codigos->resumoDe($ana, $visivel));
            self::assertSame($gerados['resumos'][$i], $codigos->resumoDe($ana, ' ' . strtolower(str_replace('-', ' ', $visivel))), 'Caixa, hífen e espaços não importam.');
            self::assertNotContains($visivel, $gerados['resumos']);
            self::assertNotSame(hash('sha256', str_replace('-', '', $visivel)), $gerados['resumos'][$i], 'Resumo sem chave cairia por força bruta.');
        }

        $primeiro = $gerados['visiveis'][0];
        self::assertNotSame($codigos->resumoDe($ana, $primeiro), $codigos->resumoDe(self::usuario(2), $primeiro), 'O resumo leva o id do usuário.');
        self::assertNotSame($codigos->resumoDe($ana, $primeiro), (new CodigosDeRecuperacao(self::chave("\x08")))->resumoDe($ana, $primeiro));
        self::assertNull($codigos->resumoDe($ana, 'ABC-123'));
    }

    #[TestDox('Entidade: a ativação começa pendente, liga com o primeiro código e o código de recuperação vale uma vez')]
    public function testCicloNaEntidade(): void
    {
        $ana = self::usuario(1);
        $ana->iniciarDoisFatores('cifrado');
        self::assertFalse($ana->temDoisFatores(), 'Segredo em curso ainda não liga a verificação.');

        $ana->ativarDoisFatores(100, ['r1', 'r2'], new \DateTimeImmutable('2026-12-11 10:00:00'));
        self::assertTrue($ana->temDoisFatores());
        self::assertSame(100, $ana->getDoisFatoresUltimoPasso());
        self::assertTrue($ana->usarCodigoDeRecuperacao('r1'));
        self::assertFalse($ana->usarCodigoDeRecuperacao('r1'));
        self::assertSame(1, $ana->quantosCodigosDeRecuperacao());

        try {
            $ana->iniciarDoisFatores('outro');
            self::fail('Com a verificação ativa, não recomeça a ativação.');
        } catch (\DomainException) {
        }

        $ana->desligarDoisFatores();
        self::assertFalse($ana->temDoisFatores());
        self::assertNull($ana->getDoisFatoresSegredo());
        self::assertSame(0, $ana->quantosCodigosDeRecuperacao());
    }

    #[TestDox('A pendência da entrada vale 10 minutos')]
    public function testPendenciaVence(): void
    {
        $pendencia = new PendenciaDaSegundaEtapa(1, 1000, true, 'X');

        self::assertFalse($pendencia->vencida(1000 + 600));
        self::assertTrue($pendencia->vencida(1000 + 601));
    }

    #[TestDox('Forma e-mail na entidade: liga sem segredo, desligar volta ao aplicativo e o aplicativo exige o segredo')]
    public function testFormaEmailNaEntidade(): void
    {
        $ana = self::usuario(1);
        self::assertSame(FormaDaSegundaEtapa::Aplicativo, $ana->getFormaDaSegundaEtapa(), 'o padrão de quem já existia');
        $ana->iniciarDoisFatores('cifrado');

        $ana->ativarDoisFatoresPorEmail(['r1'], new \DateTimeImmutable('2026-12-18 10:00:00'));
        self::assertTrue($ana->temDoisFatores(), 'na forma e-mail, ativa sem segredo');
        self::assertNull($ana->getDoisFatoresSegredo(), 'o segredo da ativação em curso pelo aplicativo é descartado');
        self::assertSame(FormaDaSegundaEtapa::Email, $ana->getFormaDaSegundaEtapa());
        self::assertStringContainsString('|duas-etapas:', $ana->getAssinaturaDoManterConectado(), 'a assinatura do cookie muda também');

        try {
            $ana->ativarDoisFatoresPorEmail([], new \DateTimeImmutable());
            self::fail('Com a verificação ativa, não liga de novo.');
        } catch (\DomainException) {
        }

        $ana->desligarDoisFatores();
        self::assertFalse($ana->temDoisFatores());
        self::assertSame(FormaDaSegundaEtapa::Aplicativo, $ana->getFormaDaSegundaEtapa());

        $ana->iniciarDoisFatores('cifrado');
        $ana->ativarDoisFatores(5, [], new \DateTimeImmutable('2026-12-18 10:00:00'));
        self::assertSame(FormaDaSegundaEtapa::Aplicativo, $ana->getFormaDaSegundaEtapa());
    }

    #[TestDox('A pendência guarda a forma e o endereço mascarado; a antiga, sem forma, é do aplicativo')]
    public function testPendenciaGuardaAForma(): void
    {
        $sessao = new Session(new MockArraySessionStorage());
        (new PendenciaDaSegundaEtapa(1, 1000, false, 'X', null, FormaDaSegundaEtapa::Email, 'a•••@adv.com'))->guardar($sessao);

        $lida = PendenciaDaSegundaEtapa::daSessao($sessao);
        self::assertSame(FormaDaSegundaEtapa::Email, $lida?->forma);
        self::assertSame('a•••@adv.com', $lida?->destino);
        self::assertSame(1600, $lida?->validaAte());

        $sessao->set(PendenciaDaSegundaEtapa::SESSAO, ['usuario' => 1, 'desde' => 1000]);
        self::assertSame(FormaDaSegundaEtapa::Aplicativo, PendenciaDaSegundaEtapa::daSessao($sessao)?->forma);
    }
}
