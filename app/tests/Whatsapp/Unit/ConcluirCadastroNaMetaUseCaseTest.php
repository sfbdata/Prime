<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Tests\Whatsapp\Support\LogEmMemoria;
use App\Tests\Whatsapp\Support\MontagemDaConexao;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\MetaNaoConcluiuOPedido;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Exception\WhatsappNaoConfiguradoNoServidor;
use App\Whatsapp\Meta\DadosDoNumero;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\Service\PassosDaConexaoNaMeta;
use App\Whatsapp\UseCase\ConcluirCadastroNaMetaUseCase;
use Doctrine\DBAL\Driver\PDO\Exception as ExcecaoDoPdo;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConcluirCadastroNaMetaUseCase::class)]
#[CoversClass(PassosDaConexaoNaMeta::class)]
final class ConcluirCadastroNaMetaUseCaseTest extends TestCase
{
    use MontagemDaConexao;

    private ClienteDaMetaFalso $meta;
    private LogEmMemoria $log;
    private ConexaoWhatsappRepository&MockObject $conexoes;

    protected function setUp(): void
    {
        $this->meta = new ClienteDaMetaFalso();
        $this->log = new LogEmMemoria();
        $this->conexoes = $this->createMock(ConexaoWhatsappRepository::class);
    }

    #[TestDox('caminho feliz: troca o código, lê o número, assina, registra com o PIN e grava o token cifrado, Conectada')]
    public function testConclui(): void
    {
        $tenant = self::escritorio();
        $conexao = self::conexaoConectando($tenant);
        $this->conexoes->method('doEscritorio')->willReturn($conexao);
        $this->conexoes->expects(self::once())->method('salvar')->with($conexao, true);

        $saida = $this->useCase()->executar(self::pessoa(), $tenant, 'codigo-da-meta', '2002', '1001', '123456');

        self::assertSame(['trocarCodigoPorToken', 'lerNumero', 'assinarWebhooks', 'registrarNumero'], array_column($this->meta->chamadas, 0));
        self::assertSame(SituacaoDaConexao::Conectada, $conexao->getSituacao());
        self::assertSame('+5561900000000', $conexao->getNumeroE164());
        self::assertSame('1001', $conexao->getPhoneNumberId());
        self::assertSame('2002', $conexao->getWabaId());
        self::assertSame(CofreDoWhatsapp::VERSAO, $conexao->getVersaoDaChave());
        self::assertNotNull($conexao->getTokenCifrado());
        self::assertStringNotContainsString('token-falso-de-teste', (string) $conexao->getTokenCifrado());
        self::assertSame('token-falso-de-teste', self::cofre()->decifrar((string) $conexao->getTokenCifrado(), 7, '1001'));
        self::assertSame('conectada', $saida->situacao);
        self::assertStringNotContainsString('token-falso-de-teste', (string) json_encode($saida->paraOEscritorio()));
    }

    #[TestDox('colaborador: 403 antes de qualquer chamada à Meta')]
    public function testColaborador(): void
    {
        $this->conexoes->expects(self::never())->method('salvar');

        $this->expectException(SoOPrimarioConfiguraOWhatsapp::class);
        try {
            $this->useCase(primario: false)->executar(self::pessoa(), self::escritorio(), 'codigo', '2002', '1001', '123456');
        } finally {
            self::assertSame([], $this->meta->chamadas);
        }
    }

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function pedidosInvalidos(): iterable
    {
        yield 'PIN com 5 dígitos' => ['codigo', '2002', '1001', '12345', 'whatsapp.conexao.recusa.pin_invalido'];
        yield 'PIN com 7 dígitos' => ['codigo', '2002', '1001', '1234567', 'whatsapp.conexao.recusa.pin_invalido'];
        yield 'PIN com letras' => ['codigo', '2002', '1001', '12a456', 'whatsapp.conexao.recusa.pin_invalido'];
        yield 'PIN vazio' => ['codigo', '2002', '1001', '', 'whatsapp.conexao.recusa.pin_invalido'];
        yield 'sem código' => ['  ', '2002', '1001', '123456', 'whatsapp.conexao.recusa.codigo_invalido'];
        yield 'waba com letras' => ['codigo', '20x2', '1001', '123456', 'whatsapp.conexao.recusa.identificadores_invalidos'];
        yield 'número vazio' => ['codigo', '2002', '', '123456', 'whatsapp.conexao.recusa.identificadores_invalidos'];
    }

    #[DataProvider('pedidosInvalidos')]
    #[TestDox('pedido inválido ($_dataName): 422 sem chamar a Meta nem gravar')]
    public function testPedidoInvalido(string $codigo, string $wabaId, string $phoneNumberId, string $pin, string $chave): void
    {
        $this->conexoes->method('doEscritorio')->willReturn(self::conexaoConectando(self::escritorio()));
        $this->conexoes->expects(self::never())->method('salvar');

        try {
            $this->useCase()->executar(self::pessoa(), self::escritorio(), $codigo, $wabaId, $phoneNumberId, $pin);
            self::fail('deveria recusar');
        } catch (PedidoDaConexaoInvalido $e) {
            self::assertSame($chave, $e->getMessage());
        }
        self::assertSame([], $this->meta->chamadas);
    }

    /** @return iterable<string, array{\Closure(\App\Entity\Tenant\Tenant): ?ConexaoWhatsapp}> */
    public static function semAceite(): iterable
    {
        yield 'sem conexão' => [static fn ($t): ?ConexaoWhatsapp => null];
        yield 'já conectada' => [static fn ($t): ConexaoWhatsapp => self::conexaoConectada($t)];
    }

    /** @param \Closure(\App\Entity\Tenant\Tenant): ?ConexaoWhatsapp $conexao */
    #[DataProvider('semAceite')]
    #[TestDox('conexão fora de Conectando com aceite ($_dataName): 409 sem chamar a Meta')]
    public function testSemAceite(\Closure $conexao): void
    {
        $tenant = self::escritorio();
        $this->conexoes->method('doEscritorio')->willReturn($conexao($tenant));

        $this->expectException(ConexaoNaoPermiteAAcao::class);
        $this->expectExceptionMessage('whatsapp.conexao.recusa.sem_aceite');
        try {
            $this->useCase()->executar(self::pessoa(), $tenant, 'codigo', '2002', '1001', '123456');
        } finally {
            self::assertSame([], $this->meta->chamadas);
        }
    }

    #[TestDox('phone_number_id de outro escritório: 409 antes de qualquer chamada à Meta')]
    public function testNumeroDeOutroEscritorio(): void
    {
        $tenant = self::escritorio();
        $this->conexoes->method('doEscritorio')->willReturn(self::conexaoConectando($tenant));
        $this->conexoes->method('phoneNumberIdEmUsoPorOutroEscritorio')->with('1001', $tenant)->willReturn(true);
        $this->conexoes->expects(self::never())->method('salvar');

        $this->expectException(ConexaoNaoPermiteAAcao::class);
        $this->expectExceptionMessage('whatsapp.conexao.recusa.numero_de_outro_escritorio');
        try {
            $this->useCase()->executar(self::pessoa(), $tenant, 'codigo', '2002', '1001', '123456');
        } finally {
            self::assertSame([], $this->meta->chamadas);
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function corridasNoIndice(): iterable
    {
        yield 'número' => ['uq_whatsapp_conexao_phone_number_id', 'Key (phone_number_id)=(1001) already exists.', 'whatsapp.conexao.recusa.numero_de_outro_escritorio'];
        yield 'conta' => ['uq_whatsapp_conexao_waba_id', 'Key (waba_id)=(2002) already exists.', 'whatsapp.conexao.recusa.conta_de_outro_escritorio'];
    }

    #[DataProvider('corridasNoIndice')]
    #[TestDox('corrida com outro escritório na gravação: o índice único recusa e a mensagem diz se foi o número ou a conta')]
    public function testCorridaNoIndiceUnico(string $indice, string $detalhe, string $chave): void
    {
        $tenant = self::escritorio();
        $this->conexoes->method('doEscritorio')->willReturn(self::conexaoConectando($tenant));
        $violacao = new UniqueConstraintViolationException(
            ExcecaoDoPdo::new(new \PDOException('SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "' . $indice . '" DETAIL:  ' . $detalhe)),
            null,
        );
        $this->conexoes->method('salvar')->willThrowException($violacao);

        $this->expectException(ConexaoNaoPermiteAAcao::class);
        $this->expectExceptionMessage($chave);
        $this->useCase()->executar(self::pessoa(), $tenant, 'codigo', '2002', '1001', '123456');
    }

    #[TestDox('sem a WHATSAPP_CRYPTO_KEY: 503 antes de chamar a Meta (o token não teria onde ficar)')]
    public function testSemChaveDeCifra(): void
    {
        $tenant = self::escritorio();
        $this->conexoes->method('doEscritorio')->willReturn(self::conexaoConectando($tenant));

        $this->expectException(WhatsappNaoConfiguradoNoServidor::class);
        try {
            (new ConcluirCadastroNaMetaUseCase($this->guarda(true), $this->conexoes, $this->meta, self::passos($this->meta, $this->conexoes, $this->log, new CofreDoWhatsapp(null))))
                ->executar(self::pessoa(), $tenant, 'codigo', '2002', '1001', '123456');
        } finally {
            self::assertSame([], $this->meta->chamadas);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function passosDaMeta(): iterable
    {
        foreach (['trocarCodigoPorToken', 'lerNumero', 'assinarWebhooks', 'registrarNumero'] as $passo) {
            yield $passo => [$passo];
        }
    }

    #[DataProvider('passosDaMeta')]
    #[TestDox('Meta falha em $passo: nada do token é gravado, a conexão segue Conectando e o log leva só o passo e o código')]
    public function testFalhaDaMetaEmCadaPasso(string $passo): void
    {
        $tenant = self::escritorio();
        $conexao = self::conexaoConectando($tenant);
        $this->conexoes->method('doEscritorio')->willReturn($conexao);
        $this->conexoes->expects(self::never())->method('salvar');
        $this->meta->falhaEm[$passo] = new FalhaNaMeta(100, 'mensagem crua da Meta com token-falso-de-teste', 400);

        try {
            $this->useCase()->executar(self::pessoa(), $tenant, 'codigo', '2002', '1001', '123456');
            self::fail('deveria falhar');
        } catch (MetaNaoConcluiuOPedido $e) {
            self::assertSame(100, $e->codigoDaMeta);
            self::assertSame($passo, $e->passo);
            self::assertSame(MetaNaoConcluiuOPedido::CHAVE, $e->getMessage());
            self::assertNull($e->getPrevious(), 'a falha crua da Meta não segue adiante');
        }
        self::assertNull($conexao->getTokenCifrado());
        self::assertSame(SituacaoDaConexao::Conectando, $conexao->getSituacao());
        self::assertSame(['passo' => $passo, 'codigo' => 100, 'status' => 400], $this->log->registros[0]['contexto']);
        self::assertStringNotContainsString('token-falso-de-teste', $this->log->tudoComoTexto());
        self::assertStringNotContainsString('123456', $this->log->tudoComoTexto());
    }

    #[TestDox('a Meta devolve um número sem dígitos suficientes: para antes de assinar e registrar, nada gravado')]
    public function testNumeroInutilizavel(): void
    {
        $tenant = self::escritorio();
        $conexao = self::conexaoConectando($tenant);
        $this->conexoes->method('doEscritorio')->willReturn($conexao);
        $this->conexoes->expects(self::never())->method('salvar');
        $this->meta->numero = new DadosDoNumero('sem número', null, null, false);

        $this->expectException(MetaNaoConcluiuOPedido::class);
        try {
            $this->useCase()->executar(self::pessoa(), $tenant, 'codigo', '2002', '1001', '123456');
        } finally {
            self::assertNull($conexao->getTokenCifrado());
            self::assertSame(['trocarCodigoPorToken', 'lerNumero'], array_column($this->meta->chamadas, 0));
        }
    }

    private function useCase(bool $primario = true): ConcluirCadastroNaMetaUseCase
    {
        return new ConcluirCadastroNaMetaUseCase($this->guarda($primario), $this->conexoes, $this->meta, self::passos($this->meta, $this->conexoes, $this->log));
    }
}
