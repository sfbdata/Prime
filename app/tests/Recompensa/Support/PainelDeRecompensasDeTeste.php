<?php

declare(strict_types=1);

namespace App\Tests\Recompensa\Support;

use App\Indicacao\Repository\IndicacaoRepository;
use App\Recompensa\Entity\ProgramaDeRecompensa;
use App\Recompensa\Repository\CondicaoDeRecompensaRepository;
use App\Recompensa\Repository\DadosDeRecebimentoDeRecompensaRepository;
use App\Recompensa\Repository\LancamentoDeRecompensaRepository;
use App\Recompensa\Repository\ProgramaDeRecompensaRepository;
use App\Recompensa\UseCase\ConsultarPainelDeRecompensasUseCase;
use Psr\Clock\ClockInterface;

/**
 * O painel de recompensas REAL (o UseCase é final), alimentado por repositórios de mentira com as linhas que o teste passa.
 * Os testes dos avisos do mês e do extrato por e-mail usam isto no lugar do painel. `$stub` é `fn (string $classe) => $this->createStub($classe)`
 * do teste (o createStub é protegido).
 */
final class PainelDeRecompensasDeTeste
{
    /**
     * @param list<array{user_id: int, nome: string, email: string, escritorio: ?string, envios: int}>                           $indicadores
     * @param list<array<string, mixed>>                                                                                           $contas       linhas de contasParaRecompensas
     * @param array<int, list<array{tipo: string, valorCentavos: int, criadoEm: \DateTimeImmutable}>>                              $lancamentos
     */
    public static function criar(\Closure $stub, ClockInterface $relogio, array $indicadores, array $contas = [], array $lancamentos = []): ConsultarPainelDeRecompensasUseCase
    {
        $indicacoes = $stub(IndicacaoRepository::class);
        $indicacoes->method('indicadoresParaRecompensas')->willReturnCallback(static fn (?int $id = null): array => array_values(array_filter($indicadores, static fn (array $i): bool => $id === null || $i['user_id'] === $id)));
        $indicacoes->method('contasParaRecompensas')->willReturnCallback(static fn (?int $id = null): array => array_values(array_filter($contas, static fn (array $c): bool => $id === null || $c['indicador_id'] === $id)));
        $programas = $stub(ProgramaDeRecompensaRepository::class);
        $programas->method('buscarUnico')->willReturn(new ProgramaDeRecompensa());
        $condicoes = $stub(CondicaoDeRecompensaRepository::class);
        $condicoes->method('todasPorIndicador')->willReturn([]);
        $condicoes->method('buscarDoIndicador')->willReturn(null);
        $repoLancamentos = $stub(LancamentoDeRecompensaRepository::class);
        $repoLancamentos->method('porIndicador')->willReturnCallback(static fn (?int $id = null): array => $id === null ? $lancamentos : array_intersect_key($lancamentos, [$id => true]));
        $recebimentos = $stub(DadosDeRecebimentoDeRecompensaRepository::class);
        $recebimentos->method('todosPorIndicador')->willReturn([]);

        return new ConsultarPainelDeRecompensasUseCase($indicacoes, $programas, $condicoes, $repoLancamentos, $recebimentos, $relogio);
    }

    /** Uma conta criada por indicação, no formato de contasParaRecompensas. @return array<string, mixed> */
    public static function conta(int $indicador, string $criadaEm): array
    {
        static $proxima = 5000;

        return [
            'indicador_id' => $indicador, 'conta_id' => ++$proxima, 'conta_criada_em' => $criadaEm, 'tem_pasta' => true, 'aprovada' => false,
            'primeira_pasta_em' => null, 'aprovada_em' => null,
            'escritorios_conta' => [], 'escritorios_indicador' => [], 'cnpjs_conta' => [], 'cnpjs_indicador' => [],
            'dominio_conta' => 'indicado.com.br', 'dominio_indicador' => 'indicador.com.br',
        ];
    }

    /** @return array{user_id: int, nome: string, email: string, escritorio: ?string, envios: int} */
    public static function indicador(int $id, string $nome, string $email): array
    {
        return ['user_id' => $id, 'nome' => $nome, 'email' => $email, 'escritorio' => null, 'envios' => 1];
    }
}
