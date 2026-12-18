<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Tests\Whatsapp\Apoio\AvisoDaContaDaMeta;
use App\Tests\Whatsapp\Apoio\AvisoDaMeta;
use App\Whatsapp\Webhook\LeitorDosAvisosDaConta;
use App\Whatsapp\Webhook\MudancaDeLimite;
use App\Whatsapp\Webhook\MudancaNaConta;
use App\Whatsapp\Webhook\MudancaNoModelo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Os avisos da conta, com os corpos de exemplo da Meta (spec whatsapp-api-oficial-1812, PR 4.1). */
#[CoversClass(LeitorDosAvisosDaConta::class)]
final class LeitorDosAvisosDaContaTest extends TestCase
{
    /** @return iterable<string, array{string, ?int}> */
    public static function limites(): iterable
    {
        yield 'número sem teto (TIER_UNLIMITED)' => [AvisoDaContaDaMeta::limiteDoNumero('W1'), -1];
        yield 'número em 2.000 (TIER_2K)' => [AvisoDaContaDaMeta::limiteDoNumero('W1', 'TIER_2K'), 2000];
        yield 'número sem nível definido' => [AvisoDaContaDaMeta::limiteDoNumero('W1', 'TIER_NOT_SET'), null];
        yield 'portfólio em inteiro' => [AvisoDaContaDaMeta::limiteDoPortfolio('W1', 2000), 2000];
        yield 'portfólio em nível' => [AvisoDaContaDaMeta::limiteDoPortfolio('W1', 'TIER_10K'), 10000];
        yield 'portfólio com número absurdo' => [AvisoDaContaDaMeta::limiteDoPortfolio('W1', 99_000_000_000), null];
    }

    #[TestDox('Limite de envio: $_dataName')]
    #[DataProvider('limites')]
    public function testLimite(string $corpo, ?int $esperado): void
    {
        $mudancas = (new LeitorDosAvisosDaConta())->ler($corpo);

        self::assertCount(1, $mudancas);
        self::assertInstanceOf(MudancaDeLimite::class, $mudancas[0]);
        self::assertSame('W1', $mudancas[0]->wabaId);
        self::assertSame($esperado, $mudancas[0]->limite);
    }

    #[TestDox('Conta travada, reativada, apagada, restringida e com violação')]
    public function testConta(): void
    {
        $leitor = new LeitorDosAvisosDaConta();

        $travada = $leitor->ler(AvisoDaContaDaMeta::contaTravada('W1'))[0];
        self::assertInstanceOf(MudancaNaConta::class, $travada);
        self::assertSame(['DISABLED_UPDATE', 'DISABLE'], [$travada->evento, $travada->estadoDoBanimento]);
        self::assertEquals(new \DateTimeImmutable('@' . AvisoDaContaDaMeta::HORA), $travada->avisoEm, 'a hora do aviso vem do entry.time');

        $reativada = $leitor->ler(AvisoDaContaDaMeta::contaTravada('W1', 'REINSTATE'))[0];
        self::assertInstanceOf(MudancaNaConta::class, $reativada);
        self::assertSame('REINSTATE', $reativada->estadoDoBanimento);

        $emLista = $leitor->ler(AvisoDaContaDaMeta::corpo('W1', 'account_update', ['event' => 'DISABLED_UPDATE', 'ban_info' => ['waba_ban_state' => ['DISABLE']]]))[0];
        self::assertInstanceOf(MudancaNaConta::class, $emLista);
        self::assertSame('DISABLE', $emLista->estadoDoBanimento);

        $apagada = $leitor->ler(AvisoDaContaDaMeta::contaApagada('W1'))[0];
        self::assertInstanceOf(MudancaNaConta::class, $apagada);
        self::assertSame('ACCOUNT_DELETED', $apagada->evento);

        $restringida = $leitor->ler(AvisoDaContaDaMeta::contaRestringida('W1'))[0];
        self::assertInstanceOf(MudancaNaConta::class, $restringida);
        self::assertSame(['RESTRICTED_BIZ_INITIATED_MESSAGING', 'RESTRICTED_ADD_PHONE_NUMBER_ACTION'], $restringida->restricoes);

        $violacao = $leitor->ler(AvisoDaContaDaMeta::violacao('W1'))[0];
        self::assertInstanceOf(MudancaNaConta::class, $violacao);
        self::assertSame('ADULT', $violacao->violacao);
    }

    #[TestDox('Modelo: situação com motivo, qualidade com a anterior e categoria nova')]
    public function testModelos(): void
    {
        $leitor = new LeitorDosAvisosDaConta();

        $recusado = $leitor->ler(AvisoDaContaDaMeta::modeloRecusado('W1'))[0];
        self::assertInstanceOf(MudancaNoModelo::class, $recusado);
        self::assertSame([MudancaNoModelo::SITUACAO, 'REJECTED', 'INVALID_FORMAT', 'abandoned_cart', 'en', '1689556908129835'], [$recusado->campo, $recusado->valor, $recusado->detalhe, $recusado->nome, $recusado->idioma, $recusado->idDoModelo]);

        $qualidade = $leitor->ler(AvisoDaContaDaMeta::qualidadeDoModelo('W1'))[0];
        self::assertInstanceOf(MudancaNoModelo::class, $qualidade);
        self::assertSame([MudancaNoModelo::QUALIDADE, 'YELLOW', 'GREEN'], [$qualidade->campo, $qualidade->valor, $qualidade->detalhe]);

        $categoria = $leitor->ler(AvisoDaContaDaMeta::categoriaDoModelo('W1'))[0];
        self::assertInstanceOf(MudancaNoModelo::class, $categoria);
        self::assertSame([MudancaNoModelo::CATEGORIA, 'MARKETING', 'UTILITY'], [$categoria->campo, $categoria->valor, $categoria->detalhe]);
    }

    #[TestDox('A impressão do aviso é a mesma no reenvio e muda com o conteúdo')]
    public function testImpressaoDoAviso(): void
    {
        $leitor = new LeitorDosAvisosDaConta();

        $um = $leitor->ler(AvisoDaContaDaMeta::contaTravada('W1'))[0];
        $deNovo = $leitor->ler(AvisoDaContaDaMeta::contaTravada('W1'))[0];
        $outro = $leitor->ler(AvisoDaContaDaMeta::contaTravada('W1', 'REINSTATE'))[0];

        self::assertSame($um->idDoAviso, $deNovo->idDoAviso);
        self::assertNotSame($um->idDoAviso, $outro->idDoAviso);
    }

    #[TestDox('Mensagens, campo desconhecido, outro objeto e corpo quebrado não viram mudança da conta')]
    public function testIgnorados(): void
    {
        $leitor = new LeitorDosAvisosDaConta();

        self::assertSame([], $leitor->ler(AvisoDaMeta::corpo([AvisoDaMeta::entrada('W1', 'PN1', [AvisoDaMeta::texto('wamid.1', '5561999998888', 'oi')])])));
        self::assertSame([], $leitor->ler(AvisoDaContaDaMeta::corpo('W1', 'phone_number_name_update', ['decision' => 'APPROVED'])));
        self::assertSame([], $leitor->ler('{"object":"page","entry":[]}'));
        self::assertSame([], $leitor->ler('{quebrado'));
        self::assertSame([], $leitor->ler(AvisoDaContaDaMeta::corpo('W1', 'account_update', ['ban_info' => []])));
    }
}
