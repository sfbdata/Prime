<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional;

use App\Shared\Command\ConferirSegredosCommand;
use App\Shared\Service\ConferenteDeSegredos;
use App\Shared\Service\SegredosDoWhatsappNoAmbiente;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:conferir-segredos` (auditoria 4.11): a conta é do ConferenteDeSegredos (teste unitário); aqui só a borda.
 */
#[CoversClass(ConferirSegredosCommand::class)]
final class ConferirSegredosCommandTest extends KernelTestCase
{
    #[TestDox('sem o modelo para comparar, falha com mensagem clara')]
    public function testSemModeloFalha(): void
    {
        $tester = $this->tester();
        $codigo = $tester->execute(['--modelo' => sys_get_temp_dir() . '/nao-existe-' . bin2hex(random_bytes(6))]);

        self::assertSame(Command::FAILURE, $codigo);
        self::assertStringContainsString('.env.prod.example', $tester->getDisplay());
    }

    #[TestDox('com o APP_SECRET do ambiente igual ao do modelo (lido da entrada padrão), falha sem mostrar o valor')]
    public function testSegredoIgualAoModeloFalhaSemMostrarOValor(): void
    {
        $segredo = (string) static::getContainer()->getParameter('kernel.secret');
        self::assertNotSame('', $segredo);

        $tester = $this->tester();
        $tester->setInputs(["APP_SECRET={$segredo}"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        self::assertSame(Command::FAILURE, $codigo);
        self::assertStringContainsString('APP_SECRET', $tester->getDisplay());
        self::assertFalse(str_contains($tester->getDisplay(), $segredo), 'O valor do segredo não pode aparecer na saída.');
    }

    #[TestDox('com o segredo da Assinatura e a chave da selfie do ambiente iguais aos do modelo, falha sem mostrar os valores')]
    public function testAssinaturaIgualAoModeloFalhaSemMostrarOsValores(): void
    {
        self::bootKernel();
        $segredo = (string) static::getContainer()->getParameter('assinatura.segredo');
        $chave = (string) static::getContainer()->getParameter('assinatura.selfie_chave');
        self::assertNotSame('', $segredo);
        self::assertNotSame('', $chave);

        $tester = $this->tester();
        $tester->setInputs(["ASSINATURA_SEGREDO={$segredo}\nASSINATURA_SELFIE_CHAVE={$chave}"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        self::assertSame(Command::FAILURE, $codigo);
        self::assertStringContainsString('ASSINATURA_SEGREDO', $tester->getDisplay());
        self::assertStringContainsString('ASSINATURA_SELFIE_CHAVE', $tester->getDisplay());
        self::assertFalse(str_contains($tester->getDisplay(), $segredo), 'O valor do segredo não pode aparecer na saída.');
        self::assertFalse(str_contains($tester->getDisplay(), $chave), 'O valor da chave não pode aparecer na saída.');
    }

    #[TestDox('com o segredo do selo da Assinatura do ambiente igual ao do modelo, falha sem mostrar o valor')]
    public function testSeloIgualAoModeloFalhaSemMostrarOValor(): void
    {
        self::bootKernel();
        $selo = (string) static::getContainer()->getParameter('assinatura.selo_segredo');
        self::assertGreaterThanOrEqual(32, \strlen($selo), 'o .env.test tem o segredo do selo');

        $tester = $this->tester();
        $tester->setInputs(["ASSINATURA_SELO_SEGREDO={$selo}"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        self::assertSame(Command::FAILURE, $codigo);
        self::assertStringContainsString('ASSINATURA_SELO_SEGREDO', $tester->getDisplay());
        self::assertFalse(str_contains($tester->getDisplay(), $selo), 'O valor do segredo não pode aparecer na saída.');
    }

    #[TestDox('confere o token do validador de PDF do ambiente: vazio (o .env.test) é aviso que aponta o runbook; igual ao modelo é recusado; nunca mostra o valor')]
    public function testValidadorConfereOTokenDoAmbienteSemMostrarOValor(): void
    {
        // O .env.test deixa o token vazio; no contêiner de dev ele pode chegar pelo .env da raiz (runbook, seção Dev).
        $token = (string) ($_SERVER['ASSINATURA_VALIDADOR_TOKEN'] ?? '');

        $tester = $this->tester();
        $tester->setInputs(["ASSINATURA_VALIDADOR_TOKEN={$token}"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        $saida = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        if (trim($token) === '') {
            self::assertStringContainsString('ASSINATURA_VALIDADOR_TOKEN não está definido', $saida);
            self::assertStringContainsString('assinatura-validador-em-producao.md', $saida);

            return;
        }
        self::assertSame(Command::FAILURE, $codigo);
        self::assertStringContainsString('ASSINATURA_VALIDADOR_TOKEN', $saida);
        self::assertFalse(str_contains($tester->getDisplay(), trim($token)), 'O valor do token não pode aparecer na saída.');
    }

    #[TestDox('token do validador vazio com os outros segredos bons: só aviso, sai com sucesso (não derruba o go-live-check.sh)')]
    public function testTokenVazioDoValidadorEhAvisoENaoFalha(): void
    {
        $tester = new CommandTester($this->comandoComSegredosBons(''));
        $tester->setInputs(["APP_ENV=prod\n"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        self::assertSame(Command::SUCCESS, $codigo, $tester->getDisplay());
        $saida = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('[WARNING]', $saida);
        self::assertStringContainsString('ASSINATURA_VALIDADOR_TOKEN não está definido', $saida);
        self::assertStringContainsString('assinatura-validador-em-producao.md', $saida);
        self::assertStringContainsString('[OK]', $saida);
    }

    #[TestDox('token do validador bom com os outros segredos bons: sucesso sem aviso')]
    public function testTokenBomDoValidadorSemAviso(): void
    {
        $token = bin2hex(random_bytes(32));
        $tester = new CommandTester($this->comandoComSegredosBons($token));
        $tester->setInputs(["APP_ENV=prod\n"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        self::assertSame(Command::SUCCESS, $codigo, $tester->getDisplay());
        self::assertStringNotContainsString('[WARNING]', $tester->getDisplay());
        self::assertFalse(str_contains($tester->getDisplay(), $token), 'O valor do token não pode aparecer na saída.');
    }

    #[TestDox('o comando passa ao conferente todas as chaves que lê: token igual à $nome é recusado pelo nome, sem o valor')]
    #[DataProvider('chaveRepetidaPeloToken')]
    public function testTokenDoValidadorIgualAOutraChaveFalha(string $nome): void
    {
        $segredos = self::segredosBons();
        $tester = new CommandTester($this->comandoComSegredosBons($segredos[$nome], $segredos));
        $tester->setInputs(["APP_ENV=prod\n"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        self::assertSame(Command::FAILURE, $codigo);
        $saida = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('ASSINATURA_VALIDADOR_TOKEN repete o valor de ' . $nome . ':', $saida);
        self::assertFalse(str_contains($tester->getDisplay(), $segredos[$nome]), 'O valor não pode aparecer na saída.');
    }

    #[TestDox('token do serviço facial do Ponto vazio com os outros segredos bons: só aviso que aponta o runbook, sai com sucesso')]
    public function testTokenVazioDoFacialEhAvisoENaoFalha(): void
    {
        $tester = new CommandTester($this->comandoComSegredosBons(bin2hex(random_bytes(32)), null, ''));
        $tester->setInputs(["APP_ENV=prod\n"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        self::assertSame(Command::SUCCESS, $codigo, $tester->getDisplay());
        $saida = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('PONTO_FACIAL_TOKEN não está definido', $saida);
        self::assertStringContainsString('facial-ponto-em-producao.md', $saida);
        self::assertStringNotContainsString('ASSINATURA_VALIDADOR_TOKEN não está definido', $saida);
    }

    #[TestDox('token do serviço facial igual ao do validador de PDF: recusado pelo nome, sem o valor')]
    public function testTokenDoFacialIgualAoDoValidadorFalha(): void
    {
        $token = bin2hex(random_bytes(32));
        $tester = new CommandTester($this->comandoComSegredosBons($token, null, $token));
        $tester->setInputs(["APP_ENV=prod\n"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        self::assertSame(Command::FAILURE, $codigo);
        $saida = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('PONTO_FACIAL_TOKEN repete o valor de ASSINATURA_VALIDADOR_TOKEN:', $saida);
        self::assertFalse(str_contains($tester->getDisplay(), $token), 'O valor do token não pode aparecer na saída.');
    }

    #[TestDox('token do serviço facial igual ao do modelo: recusado pelo nome, sem o valor')]
    public function testTokenDoFacialIgualAoModeloFalha(): void
    {
        $token = bin2hex(random_bytes(32));
        $tester = new CommandTester($this->comandoComSegredosBons(bin2hex(random_bytes(32)), null, $token));
        $tester->setInputs(["PONTO_FACIAL_TOKEN={$token}\n"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        self::assertSame(Command::FAILURE, $codigo);
        self::assertStringContainsString('PONTO_FACIAL_TOKEN', $tester->getDisplay());
        self::assertFalse(str_contains($tester->getDisplay(), $token), 'O valor do token não pode aparecer na saída.');
    }

    #[TestDox('chave do template facial vazia com os outros segredos bons: só aviso que aponta o runbook, sai com sucesso')]
    public function testChaveVaziaDoFacialEhAvisoENaoFalha(): void
    {
        $tester = new CommandTester($this->comandoComSegredosBons(bin2hex(random_bytes(32)), null, null, ''));
        $tester->setInputs(["APP_ENV=prod\n"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        self::assertSame(Command::SUCCESS, $codigo, $tester->getDisplay());
        $saida = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('PONTO_FACIAL_CHAVE não está definida', $saida);
        self::assertStringContainsString('facial-ponto-em-producao.md', $saida);
        self::assertStringNotContainsString('PONTO_FACIAL_TOKEN não está definido', $saida);
    }

    #[TestDox('chave do template facial fora do formato, igual ao token do facial ou à chave da selfie: recusada pelo nome, sem o valor')]
    public function testChaveDoFacialRecusada(): void
    {
        $segredos = self::segredosBons();
        $token = bin2hex(random_bytes(32));
        $casos = [
            'PONTO_FACIAL_CHAVE fora do formato' => [bin2hex(random_bytes(16)), $token],
            'PONTO_FACIAL_CHAVE repete o valor de PONTO_FACIAL_TOKEN:' => [$token, $token],
            'PONTO_FACIAL_CHAVE repete o valor de ASSINATURA_SELFIE_CHAVE:' => [$segredos['ASSINATURA_SELFIE_CHAVE'], $token],
        ];
        foreach ($casos as $mensagem => [$chave, $tokenDoFacial]) {
            $tester = new CommandTester($this->comandoComSegredosBons(bin2hex(random_bytes(32)), $segredos, $tokenDoFacial, $chave));
            $tester->setInputs(["APP_ENV=prod\n"]);
            $codigo = $tester->execute(['--modelo' => '-']);

            self::assertSame(Command::FAILURE, $codigo, $mensagem);
            self::assertStringContainsString($mensagem, (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
            self::assertFalse(str_contains($tester->getDisplay(), $chave), 'O valor da chave não pode aparecer na saída.');
        }
    }

    #[TestDox('chave do WhatsApp vazia com os outros segredos bons: só aviso, sai com sucesso')]
    public function testChaveDoWhatsappVaziaEhAviso(): void
    {
        $tester = new CommandTester($this->comandoComSegredosBons(bin2hex(random_bytes(32)), null, null, null, ''));
        $tester->setInputs(["APP_ENV=prod\n"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        self::assertSame(Command::SUCCESS, $codigo, $tester->getDisplay());
        $saida = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('[WARNING]', $saida);
        self::assertStringContainsString('WHATSAPP_CRYPTO_KEY não está definida', $saida);
    }

    #[TestDox('chave do WhatsApp fora do formato ou repetindo a chave da selfie: falha pelo nome, sem mostrar o valor')]
    public function testChaveDoWhatsappRecusada(): void
    {
        $curta = bin2hex(random_bytes(31));
        $tester = new CommandTester($this->comandoComSegredosBons(bin2hex(random_bytes(32)), null, null, null, $curta));
        $tester->setInputs(["APP_ENV=prod\n"]);
        self::assertSame(Command::FAILURE, $tester->execute(['--modelo' => '-']));
        self::assertStringContainsString('WHATSAPP_CRYPTO_KEY fora do formato', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertFalse(str_contains($tester->getDisplay(), $curta), 'O valor da chave não pode aparecer na saída.');

        $segredos = self::segredosBons();
        $tester = new CommandTester($this->comandoComSegredosBons(bin2hex(random_bytes(32)), $segredos, null, null, $segredos['ASSINATURA_SELFIE_CHAVE']));
        $tester->setInputs(["APP_ENV=prod\n"]);
        self::assertSame(Command::FAILURE, $tester->execute(['--modelo' => '-']));
        self::assertStringContainsString('WHATSAPP_CRYPTO_KEY repete o valor de ASSINATURA_SELFIE_CHAVE', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    #[TestDox('PONTO_HMAC_SECRET curto no ambiente falha o comando sem mostrar o valor; senha do banco igual à do modelo também')]
    public function testAmbienteComSegredoCurtoEPlaceholderFalhaSemMostrarOValor(): void
    {
        $segredos = self::segredosBons();
        $comando = new ConferirSegredosCommand(
            new ConferenteDeSegredos(),
            $segredos['APP_SECRET'],
            $segredos['SYNC_CRYPTO_KEY'],
            $segredos['CONTRIBUA_CRYPTO_KEY'],
            $segredos['ASSINATURA_SEGREDO'],
            $segredos['ASSINATURA_SELFIE_CHAVE'],
            $segredos['ASSINATURA_SELO_SEGREDO'],
            '',
            bin2hex(random_bytes(32)),
            bin2hex(random_bytes(32)),
            sys_get_temp_dir() . '/nao-usado-' . bin2hex(random_bytes(6)),
            [
                'POSTGRES_PASSWORD' => 'troque_para_senha_forte',
                'DATABASE_URL' => 'pgsql://symfony:troque_para_senha_forte@db:5432/saas',
                'PONTO_HMAC_SECRET' => 'curto-demais',
            ],
        );
        $tester = new CommandTester($comando);
        $tester->setInputs(["POSTGRES_PASSWORD=troque_para_senha_forte\nDATABASE_URL=pgsql://symfony:troque_para_senha_forte@db:5432/saas\n"]);
        $codigo = $tester->execute(['--modelo' => '-']);

        self::assertSame(Command::FAILURE, $codigo);
        $saida = $tester->getDisplay();
        self::assertStringContainsString('POSTGRES_PASSWORD', $saida);
        self::assertStringContainsString('PONTO_HMAC_SECRET com menos de 32', $saida);
        self::assertFalse(str_contains($saida, 'curto-demais'), 'O valor do segredo não pode aparecer na saída.');
        self::assertFalse(str_contains($saida, 'troque_para_senha_forte'), 'A senha não pode aparecer na saída.');
    }

    /** @return iterable<string, array{string}> */
    public static function chaveRepetidaPeloToken(): iterable
    {
        foreach (['APP_SECRET', 'SYNC_CRYPTO_KEY', 'CONTRIBUA_CRYPTO_KEY', 'ASSINATURA_SEGREDO', 'ASSINATURA_SELFIE_CHAVE', 'ASSINATURA_SELO_SEGREDO'] as $nome) {
            yield $nome => [$nome];
        }
    }

    /**
     * Segredos que passam em todas as regras, distintos entre si. As chaves de cifra em base64 sem "=" no meio passam
     * também no formato do token Bearer, então o teste chega à comparação.
     *
     * @return array<string, string>
     */
    private static function segredosBons(): array
    {
        return [
            'APP_SECRET' => bin2hex(random_bytes(32)),
            'SYNC_CRYPTO_KEY' => base64_encode(random_bytes(32)),
            'CONTRIBUA_CRYPTO_KEY' => base64_encode(random_bytes(32)),
            'ASSINATURA_SEGREDO' => bin2hex(random_bytes(32)),
            'ASSINATURA_SELFIE_CHAVE' => bin2hex(random_bytes(32)),
            'ASSINATURA_SELO_SEGREDO' => bin2hex(random_bytes(32)),
        ];
    }

    /**
     * @param array<string, string>|null $segredos
     * @param string|null                $tokenDoFacial nulo = um token bom e próprio (sem aviso do facial)
     * @param string|null                $chaveDoFacial nulo = uma chave boa e própria do template facial (sem aviso)
     * @param string|null                $chaveDoWhatsapp nulo = uma chave boa e própria do WhatsApp (sem aviso)
     */
    #[TestDox('WhatsApp: o comando lê as quatro da Meta; App Secret fora do formato falha sem mostrar o valor; tudo vazio é só aviso')]
    public function testWhatsappConferidoPeloComando(): void
    {
        $segredos = self::segredosBons();
        $segredoRuim = 'segredo-da-meta-fora-do-formato';
        $comando = new ConferirSegredosCommand(
            new ConferenteDeSegredos(),
            $segredos['APP_SECRET'],
            $segredos['SYNC_CRYPTO_KEY'],
            $segredos['CONTRIBUA_CRYPTO_KEY'],
            $segredos['ASSINATURA_SEGREDO'],
            $segredos['ASSINATURA_SELFIE_CHAVE'],
            $segredos['ASSINATURA_SELO_SEGREDO'],
            bin2hex(random_bytes(32)),
            bin2hex(random_bytes(32)),
            bin2hex(random_bytes(32)),
            sys_get_temp_dir() . '/nao-usado-' . bin2hex(random_bytes(6)),
            ['WHATSAPP_CRYPTO_KEY' => bin2hex(random_bytes(32))],
            new SegredosDoWhatsappNoAmbiente(bin2hex(random_bytes(32)), '1234567890123456', $segredoRuim, '9876543210987654', bin2hex(random_bytes(32))),
        );
        $tester = new CommandTester($comando);
        $tester->setInputs(["APP_ENV=prod\n"]);

        self::assertSame(Command::FAILURE, $tester->execute(['--modelo' => '-']));
        self::assertStringContainsString('META_APP_SECRET fora do formato', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertFalse(str_contains($tester->getDisplay(), $segredoRuim), 'O valor do segredo não pode aparecer na saída.');

        $desligado = new CommandTester($this->comandoComSegredosBons(bin2hex(random_bytes(32)), null, null, null, ''));
        $desligado->setInputs(["APP_ENV=prod\n"]);
        self::assertSame(Command::SUCCESS, $desligado->execute(['--modelo' => '-']));
        self::assertStringContainsString('fica desligado neste servidor', (string) preg_replace('/\s+/', ' ', $desligado->getDisplay()));
    }

    private function comandoComSegredosBons(string $tokenDoValidador, ?array $segredos = null, ?string $tokenDoFacial = null, ?string $chaveDoFacial = null, ?string $chaveDoWhatsapp = null): ConferirSegredosCommand
    {
        $segredos ??= self::segredosBons();
        $chaveDoWhatsapp ??= bin2hex(random_bytes(32));

        return new ConferirSegredosCommand(
            new ConferenteDeSegredos(),
            $segredos['APP_SECRET'],
            $segredos['SYNC_CRYPTO_KEY'],
            $segredos['CONTRIBUA_CRYPTO_KEY'],
            $segredos['ASSINATURA_SEGREDO'],
            $segredos['ASSINATURA_SELFIE_CHAVE'],
            $segredos['ASSINATURA_SELO_SEGREDO'],
            $tokenDoValidador,
            $tokenDoFacial ?? bin2hex(random_bytes(32)),
            $chaveDoFacial ?? bin2hex(random_bytes(32)),
            sys_get_temp_dir() . '/nao-usado-' . bin2hex(random_bytes(6)),
            // A chave do WhatsApp vem do ambiente, como a senha do banco; vazia, fica de fora (como no servidor sem ela).
            $chaveDoWhatsapp === '' ? [] : ['WHATSAPP_CRYPTO_KEY' => $chaveDoWhatsapp],
            // As quatro da Meta (spec whatsapp-api-oficial-1812, §3.3) configuradas e próprias: sem o aviso de desligado.
            // $chaveDoWhatsapp === '' desliga as cinco variáveis (o estado de quem ainda não usa o WhatsApp).
            $chaveDoWhatsapp === '' ? new SegredosDoWhatsappNoAmbiente() : new SegredosDoWhatsappNoAmbiente(
                $chaveDoWhatsapp,
                '1234567890123456',
                bin2hex(random_bytes(16)),
                '9876543210987654',
                bin2hex(random_bytes(32)),
            ),
        );
    }

    private function tester(): CommandTester
    {
        self::bootKernel();

        return new CommandTester((new Application(self::$kernel))->find('app:conferir-segredos'));
    }
}
