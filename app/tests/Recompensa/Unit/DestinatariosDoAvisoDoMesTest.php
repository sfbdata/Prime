<?php

declare(strict_types=1);

namespace App\Tests\Recompensa\Unit;

use App\Indicacao\Repository\IndicacaoRepository;
use App\Recompensa\DTO\IndicadorDeRecompensaOutput;
use App\Recompensa\Enum\TipoDeAvisoDeRecompensa;
use App\Recompensa\Repository\LancamentoDeRecompensaRepository;
use App\Recompensa\Service\DestinatariosDoAvisoDoMes;
use App\Tests\Recompensa\Support\PainelDeRecompensasDeTeste as P;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(DestinatariosDoAvisoDoMes::class)]
final class DestinatariosDoAvisoDoMesTest extends TestCase
{
    /**
     * @param list<array<string, mixed>>                                                              $contas
     * @param array<int, list<array{tipo: string, valorCentavos: int, criadoEm: \DateTimeImmutable}>> $lancamentos
     * @param list<array{user_id: int, nome: string, email: string, escritorio: ?string, envios: int}> $indicadores
     *
     * @return list<int> os ids dos destinatários
     */
    private function destinatarios(TipoDeAvisoDeRecompensa $tipo, string $agora, array $indicadores, array $contas = [], array $lancamentos = []): array
    {
        $relogio = new MockClock($agora);
        $painel = P::criar(fn (string $classe): object => $this->createStub($classe), $relogio, $indicadores, $contas, $lancamentos);
        $indicacoes = $this->createStub(IndicacaoRepository::class);
        $indicacoes->method('contasParaRecompensas')->willReturn($contas);
        $repo = $this->createStub(LancamentoDeRecompensaRepository::class);
        $repo->method('porIndicador')->willReturn($lancamentos);

        $lista = (new DestinatariosDoAvisoDoMes($painel, $indicacoes, $repo, $relogio))->de($tipo);

        $ids = array_map(static fn (IndicadorDeRecompensaOutput $i): int => $i->userId, $lista);
        sort($ids); // o painel ordena por saldo; aqui só importa quem entra

        return $ids;
    }

    /** @return list<array{user_id: int, nome: string, email: string, escritorio: ?string, envios: int}> */
    private function quatroIndicadores(): array
    {
        return [P::indicador(1, 'Ana', 'ana@exemplo.com'), P::indicador(2, 'Bia', 'bia@exemplo.com'), P::indicador(3, 'Cris', 'cris@exemplo.com'), P::indicador(4, 'Duda', 'duda@exemplo.com')];
    }

    #[TestDox('aumentou: conta criada no mês ou crédito positivo no mês; sem indicação: só quem não teve conta no mês')]
    public function testRegrasDoMes(): void
    {
        $contas = [P::conta(1, '2026-12-03 10:00:00'), P::conta(2, '2026-11-30 23:59:59'), P::conta(4, '2026-10-01 10:00:00')];
        $lancamentos = [
            3 => [['tipo' => 'bonus', 'valorCentavos' => 500, 'criadoEm' => new \DateTimeImmutable('2026-12-02 09:00:00')]],
            4 => [['tipo' => 'bonus', 'valorCentavos' => -300, 'criadoEm' => new \DateTimeImmutable('2026-12-04 09:00:00')], ['tipo' => 'pago', 'valorCentavos' => 100, 'criadoEm' => new \DateTimeImmutable('2026-12-05 09:00:00')]],
        ];
        $agora = '2026-12-15 12:00:00 America/Sao_Paulo';

        // Ana (conta no mês) e Cris (crédito no mês); Bia (conta só no mês passado) e Duda (estorno e pagamento não contam) ficam de fora.
        self::assertSame([1, 3], $this->destinatarios(TipoDeAvisoDeRecompensa::Aumentou, $agora, $this->quatroIndicadores(), $contas, $lancamentos));
        // Sem indicação: quem não teve conta no mês, mesmo que tenha crédito (Cris).
        self::assertSame([2, 3, 4], $this->destinatarios(TipoDeAvisoDeRecompensa::SemIndicacao, $agora, $this->quatroIndicadores(), $contas, $lancamentos));
    }

    #[TestDox('o mês é o de São Paulo: às 23h de 30/11 em SP ainda é novembro, mesmo já sendo dezembro em UTC')]
    public function testMesEmSaoPaulo(): void
    {
        $contas = [P::conta(1, '2026-10-31 23:00:00'), P::conta(2, '2026-11-15 08:00:00')];
        $indicadores = [P::indicador(1, 'Ana', 'ana@exemplo.com'), P::indicador(2, 'Bia', 'bia@exemplo.com')];

        // 02:00 UTC de 1/12 são 23:00 de 30/11 em São Paulo: o mês é novembro, e só a conta de 15/11 conta.
        self::assertSame([2], $this->destinatarios(TipoDeAvisoDeRecompensa::Aumentou, '2026-12-01 02:00:00 UTC', $indicadores, $contas));
        // 04:00 UTC são 01:00 de 1/12 em São Paulo: já é dezembro e nenhuma das duas está nele.
        self::assertSame([], $this->destinatarios(TipoDeAvisoDeRecompensa::Aumentou, '2026-12-01 04:00:00 UTC', $indicadores, $contas));
    }

    #[TestDox('indicador sem e-mail nunca recebe, em nenhum dos dois avisos')]
    public function testSemEmail(): void
    {
        $indicadores = [P::indicador(1, 'Ana', ''), P::indicador(2, 'Bia', '   '), P::indicador(3, 'Cris', 'cris@exemplo.com')];
        $contas = [P::conta(1, '2026-12-03 10:00:00')];

        self::assertSame([], $this->destinatarios(TipoDeAvisoDeRecompensa::Aumentou, '2026-12-15 12:00:00', $indicadores, $contas));
        self::assertSame([3], $this->destinatarios(TipoDeAvisoDeRecompensa::SemIndicacao, '2026-12-15 12:00:00', $indicadores, $contas));
    }

    #[TestDox('sem nenhum indicador a lista é vazia (a tela mostra o vazio do desenho)')]
    public function testVazio(): void
    {
        self::assertSame([], $this->destinatarios(TipoDeAvisoDeRecompensa::Aumentou, '2026-12-15 12:00:00', []));
        self::assertSame([], $this->destinatarios(TipoDeAvisoDeRecompensa::SemIndicacao, '2026-12-15 12:00:00', []));
    }
}
