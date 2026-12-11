<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\DTO\PedidoAssinadoDoMed;
use App\MasterMed\Exception\AssinaturaDoMedRecusada;
use App\MasterMed\Service\AssinaturaDoMed;
use App\MasterMed\Service\ChavesDaApiDeFatos;
use App\MasterMed\Service\VerificacaoDaAssinaturaDoMed;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A conferência da assinatura da API 1 (spec master-med 7.0), com o vetor da spec e o relógio parado no instante dele:
 * cada motivo de recusa sai com o seu código (que só vai para o registro de segurança).
 */
#[CoversClass(VerificacaoDaAssinaturaDoMed::class)]
#[CoversClass(ChavesDaApiDeFatos::class)]
#[CoversClass(AssinaturaDoMedRecusada::class)]
final class VerificacaoDaAssinaturaDoMedTest extends TestCase
{
    private const SEGREDO = 'segredo-de-teste-nao-usar-em-producao'; // segredo:permitido (vetor de teste público da spec 7.0)
    private const ASSINATURA = '72548a4420582526091eadfe6bea76f9460e5f433448df2776a26da970788216';
    private const MENSAGEM = '0b7c2e9a-1f3d-4c5e-8a6b-9d0e1f2a3b4c';
    private const CORPO = '{"versao":1,"id":"0b7c2e9a-1f3d-4c5e-8a6b-9d0e1f2a3b4c","tipo":"usuario.criado","aconteceuEm":"2026-12-08T11:59:58Z","dados":{"id":34,"conta":12,"nome":"Ana Exemplo","papel":"secretaria","situacao":"ativo"}}';

    #[TestDox('o vetor da spec passa e devolve a chave med-1')]
    public function testVetorPassa(): void
    {
        self::assertSame('med-1', $this->verificacao('2026-12-08 12:00:00')->verificar($this->pedido()));
    }

    #[TestDox('o par 2 também vale, ao mesmo tempo que o 1')]
    public function testParDois(): void
    {
        $chaves = new ChavesDaApiDeFatos('med-1', 'outro', 'med-2', self::SEGREDO);
        $verificacao = new VerificacaoDaAssinaturaDoMed($chaves, new AssinaturaDoMed(), new MockClock('2026-12-08 12:00:00', 'UTC'));

        self::assertSame('med-2', $verificacao->verificar($this->pedido(['chave' => 'med-2'])));
    }

    #[TestDox('par com segredo vazio não vale: a chave é desconhecida')]
    public function testParIncompletoNaoVale(): void
    {
        self::assertNull((new ChavesDaApiDeFatos('med-1', '', 'med-2', null))->segredoDa('med-1'));
        self::assertNull((new ChavesDaApiDeFatos(null, null, null, null))->segredoDa(''));
    }

    /** @return array<string, array{0: array<string, string|null>, 1: string, 2?: string}> */
    public static function recusas(): array
    {
        return [
            'sem chave' => [['chave' => null], AssinaturaDoMedRecusada::CHAVE_AUSENTE],
            'chave fora do formato' => [['chave' => 'Med 1'], AssinaturaDoMedRecusada::CABECALHO_INVALIDO],
            'sem instante' => [['instante' => null], AssinaturaDoMedRecusada::CABECALHO_INVALIDO],
            'instante com fração' => [['instante' => '2026-12-08T12:00:00.000Z'], AssinaturaDoMedRecusada::CABECALHO_INVALIDO],
            'mensagem em maiúsculas' => [['mensagem' => strtoupper(self::MENSAGEM)], AssinaturaDoMedRecusada::CABECALHO_INVALIDO],
            'mensagem que não é UUID v4' => [['mensagem' => '0b7c2e9a-1f3d-1c5e-8a6b-9d0e1f2a3b4c'], AssinaturaDoMedRecusada::CABECALHO_INVALIDO],
            'assinatura curta' => [['assinatura' => 'abc'], AssinaturaDoMedRecusada::CABECALHO_INVALIDO],
            'chave desconhecida' => [['chave' => 'med-9'], AssinaturaDoMedRecusada::CHAVE_DESCONHECIDA],
            '6 minutos atrás' => [[], AssinaturaDoMedRecusada::FORA_DA_JANELA, '2026-12-08 12:06:00'],
            '6 minutos à frente' => [[], AssinaturaDoMedRecusada::FORA_DA_JANELA, '2026-12-08 11:54:00'],
            'assinatura errada' => [['assinatura' => str_repeat('0', 64)], AssinaturaDoMedRecusada::ASSINATURA_ERRADA],
            'caminho com consulta' => [['caminho' => '/api/med/v1/fatos?x=1'], AssinaturaDoMedRecusada::ASSINATURA_ERRADA],
        ];
    }

    /** @param array<string, string|null> $mudanca */
    #[DataProvider('recusas')]
    #[TestDox('$_dataName: recusa com $motivo')]
    public function testRecusa(array $mudanca, string $motivo, string $agora = '2026-12-08 12:00:00'): void
    {
        try {
            $this->verificacao($agora)->verificar($this->pedido($mudanca));
            self::fail('Devia recusar.');
        } catch (AssinaturaDoMedRecusada $recusa) {
            self::assertSame($motivo, $recusa->motivo);
        }
    }

    #[TestDox('5 minutos exatos ainda estão na janela')]
    public function testBordaDaJanela(): void
    {
        self::assertSame('med-1', $this->verificacao('2026-12-08 12:05:00')->verificar($this->pedido()));
        self::assertSame('med-1', $this->verificacao('2026-12-08 11:55:00')->verificar($this->pedido()));
    }

    private function verificacao(string $agora): VerificacaoDaAssinaturaDoMed
    {
        return new VerificacaoDaAssinaturaDoMed(
            new ChavesDaApiDeFatos('med-1', self::SEGREDO, null, null),
            new AssinaturaDoMed(),
            new MockClock($agora, 'UTC'),
        );
    }

    /** @param array<string, string|null> $mudanca */
    private function pedido(array $mudanca = []): PedidoAssinadoDoMed
    {
        $campos = array_merge([
            'chave' => 'med-1',
            'instante' => '2026-12-08T12:00:00Z',
            'mensagem' => self::MENSAGEM,
            'assinatura' => self::ASSINATURA,
            'caminho' => '/api/med/v1/fatos',
        ], $mudanca);

        return new PedidoAssinadoDoMed($campos['chave'], $campos['instante'], $campos['mensagem'], $campos['assinatura'], 'POST', (string) $campos['caminho'], self::CORPO);
    }
}
