<?php

declare(strict_types=1);

namespace App\Metricas\UseCase;

use App\Legal\Repository\ConsentimentoCookiesRepository;
use App\Metricas\Enum\TipoDeMetrica;
use App\Metricas\Repository\MetricaDiaRepository;
use Psr\Clock\ClockInterface;

/**
 * Dados da seção "Métricas e cookies" do Painel do Master (desenho 05 Perfis 1.2 VS 03.11.26, `metr`). Só leitura: a série
 * por dia (acessos e erros, com os dias sem contagem em zero), as somas de telas, conversões e origens do período e os
 * totais do consentimento (todos os registros). Quem dispara: GET /master/dados/metricas (ROLE_SUPER_ADMIN no controller).
 * As contas de porcentagem e os textos ficam com a tela.
 */
final class ConsultarMetricasUseCase
{
    public const PERIODOS_EM_DIAS = [7, 14, 30, 90];
    public const PERIODO_PADRAO_EM_DIAS = 14;
    private const FUSO = 'America/Sao_Paulo';

    public function __construct(
        private readonly MetricaDiaRepository $metricas,
        private readonly ConsentimentoCookiesRepository $consentimentos,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{dias: int, de: string, ate: string, serie: list<array{dia: string, acessos: int, erros: int}>, telas: list<array{chave: string, total: int}>, conversoes: list<array{chave: string, total: int}>, origens: list<array{chave: string, total: int}>, consentimento: array<string, int>}
     */
    public function executar(int $dias): array
    {
        $periodo = \in_array($dias, self::PERIODOS_EM_DIAS, true) ? $dias : self::PERIODO_PADRAO_EM_DIAS;
        $agora = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone(self::FUSO));
        $ate = new \DateTimeImmutable($agora->format('Y-m-d'));
        $de = $ate->modify('-' . ($periodo - 1) . ' days');

        return [
            'dias' => $periodo,
            'de' => $de->format('Y-m-d'),
            'ate' => $ate->format('Y-m-d'),
            'serie' => $this->serie($de, $ate, $periodo),
            'telas' => $this->metricas->somasPorChave(TipoDeMetrica::Tela, $de, $ate),
            'conversoes' => $this->metricas->somasPorChave(TipoDeMetrica::Conversao, $de, $ate),
            'origens' => $this->metricas->somasPorChave(TipoDeMetrica::Origem, $de, $ate),
            'consentimento' => $this->consentimentos->totais(),
        ];
    }

    /** @return list<array{dia: string, acessos: int, erros: int}> */
    private function serie(\DateTimeImmutable $de, \DateTimeImmutable $ate, int $periodo): array
    {
        $porDia = [];
        for ($i = 0; $i < $periodo; ++$i) {
            $porDia[$de->modify("+{$i} days")->format('Y-m-d')] = ['dia' => $de->modify("+{$i} days")->format('Y-m-d'), 'acessos' => 0, 'erros' => 0];
        }
        foreach ($this->metricas->totaisPorDia($de, $ate, [TipoDeMetrica::Acesso, TipoDeMetrica::Erro]) as $linha) {
            if (!isset($porDia[$linha['dia']])) {
                continue;
            }
            $campo = $linha['tipo'] === TipoDeMetrica::Acesso->value ? 'acessos' : 'erros';
            $porDia[$linha['dia']][$campo] = $linha['total'];
        }

        return array_values($porDia);
    }
}
