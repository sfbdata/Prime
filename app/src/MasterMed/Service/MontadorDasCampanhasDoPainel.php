<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\Comercial\Campanha\PublicosDaCampanha;
use App\Comercial\Entity\CampanhaDeEmail;
use App\Comercial\Repository\RelatorioDeCampanhasRepository;
use App\Comercial\Service\RastreioDaLeitura;
use App\MasterMed\DTO\Painel\CampanhaDoPainel;

/**
 * Monta, só para leitura, a aba Comercial e e-mails do Master Med (spec master-med 9, PR 9c; desenho 21, V.com). As
 * campanhas são as da Central de envios do /master aberta com `central=med` (a tabela é a do Comercial, sem nada novo): as
 * 100 mais novas, sem os testes e sem as que o Master removeu do Relatório. Duas consultas, sem N+1: a lista e as
 * métricas de todas de uma vez.
 *
 * A abertura é lidos sobre enviados, arredondada, pela mesma conta das métricas do Relatório; fica de fora (nula) quando
 * não há abertura, a leitura não é rastreada ou ninguém recebeu.
 */
final class MontadorDasCampanhasDoPainel
{
    public const LIMITE = 100;

    public function __construct(
        private readonly RelatorioDeCampanhasRepository $relatorio,
        private readonly RastreioDaLeitura $rastreio,
    ) {
    }

    /** @return list<CampanhaDoPainel> */
    public function campanhas(int $masterId): array
    {
        $linhas = $this->relatorio->doMed($masterId, self::LIMITE);
        if ($linhas === []) {
            return [];
        }
        $metricas = $this->relatorio->metricas(array_map(static fn (array $l): int => $l['id'], $linhas));

        return array_map(function (array $l) use ($metricas): CampanhaDoPainel {
            $enviados = $metricas[$l['id']]['enviados'] ?? 0;

            return new CampanhaDoPainel(
                nome: trim($l['nome']) !== '' ? $l['nome'] : $l['assunto'],
                publico: $l['publico'],
                publicoConhecido: \array_key_exists($l['publico'], PublicosDaCampanha::ROTULOS),
                envio: new \DateTimeImmutable($l['agendada_para'] ?? $l['criada_em']),
                enviados: $enviados,
                abertura: $this->abertura($l['rastrear_leitura'], $metricas[$l['id']]['lidos'] ?? 0, $enviados),
                situacao: self::situacao($l['estado']),
            );
        }, $linhas);
    }

    private function abertura(bool $escolhaDaCampanha, int $lidos, int $enviados): ?int
    {
        if (!$this->rastreio->efetivo($escolhaDaCampanha) || $enviados <= 0) {
            return null;
        }
        $abertura = max(0, min(100, (int) round($lidos / $enviados * 100)));

        return $abertura > 0 ? $abertura : null;
    }

    private static function situacao(string $estado): string
    {
        return match ($estado) {
            CampanhaDeEmail::ENVIADA => CampanhaDoPainel::ENVIADA,
            CampanhaDeEmail::ENVIANDO => CampanhaDoPainel::ENVIANDO,
            CampanhaDeEmail::CANCELADA => CampanhaDoPainel::CANCELADA,
            default => CampanhaDoPainel::PROGRAMADA,
        };
    }
}
