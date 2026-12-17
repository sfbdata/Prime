<?php

declare(strict_types=1);

namespace App\Calculo\UseCase;

use App\AtualizacaoMonetaria\Enum\SerieIndice;
use App\AtualizacaoMonetaria\Repository\IndiceMonetarioRepository;
use App\AtualizacaoMonetaria\Service\ImportadorDeIndices;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * O selo "Índices até MM/AAAA" do topo da tela: até onde o IPCA gravado vai, se as três séries de sempre
 * (INPC, IPCA e Selic) existem e quando o servidor tentou atualizar pela última vez (o cache de 3 dias do
 * desenho). Mais, para cada opção do campo de índice, a fonte, o último mês e a data da última importação.
 * Índice novo ainda não importado só aparece no detalhe daquela opção; nunca põe o selo em erro.
 */
final class ConsultarStatusDosIndicesUseCase
{
    public const CHAVE_ULTIMA_TENTATIVA = 'calculo_indices_ultima_tentativa';
    private const VALIDADE_SEGUNDOS = 3 * 86400;

    public function __construct(
        private readonly IndiceMonetarioRepository $indices,
        private readonly CacheInterface $cache,
        private readonly ClockInterface $relogio,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /**
     * `estado`: ok (as três séries de sempre existem) ou erro (falta alguma).
     * `detalhes`: opção do campo de índice => {carregado, texto}. O texto diz fonte, último mês e a última
     * importação com sucesso (`importado_em`, não a última tentativa) ou que o índice ainda não foi carregado.
     *
     * @return array{estado: string, texto: string, dica: string, desatualizado: bool, detalhes: array<string, array{carregado: bool, texto: string}>}
     */
    public function executar(): array
    {
        $ultimos = array_map(fn (SerieIndice $s): ?\DateTimeImmutable => $this->indices->ultimaCompetenciaPublicada($s), ImportadorDeIndices::SERIES_ESSENCIAIS);
        $completo = !\in_array(null, $ultimos, true);
        $tentativa = $this->cache->get(self::CHAVE_ULTIMA_TENTATIVA, static fn (): int => 0);
        $agora = $this->relogio->now();
        $ipca = $this->indices->ultimaCompetenciaPublicada(SerieIndice::IPCA);
        $quando = $tentativa > 0 ? (new \DateTimeImmutable('@' . $tentativa))->setTimezone(new \DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i') : null;

        return [
            'estado' => $completo ? 'ok' : 'erro',
            'texto' => $completo && $ipca !== null
                ? $this->tradutor->trans('calculo.indices.ate', ['mes' => $ipca->format('m/Y')])
                : $this->tradutor->trans('calculo.indices.indisponiveis'),
            'dica' => $quando !== null
                ? $this->tradutor->trans('calculo.indices.dica_consulta', ['quando' => $quando])
                : $this->tradutor->trans('calculo.indices.dica'),
            'desatualizado' => !$completo || $tentativa === 0 || $agora->getTimestamp() - $tentativa > self::VALIDADE_SEGUNDOS,
            'detalhes' => $this->detalhes(),
        ];
    }

    /** @return array<string, array{carregado: bool, texto: string}> */
    private function detalhes(): array
    {
        $resumo = $this->indices->resumoPorSerie();
        $opcoes = [
            'oficial' => [[SerieIndice::INPC, SerieIndice::IPCA], 'IBGE', '188 e 433', SerieIndice::IPCA],
            'inpc' => [[SerieIndice::INPC], 'IBGE', '188', SerieIndice::INPC],
            'ipca' => [[SerieIndice::IPCA], 'IBGE', '433', SerieIndice::IPCA],
            'ipca_e' => [[SerieIndice::IPCA_E], 'IBGE', '10764', SerieIndice::IPCA_E],
            'igp_m' => [[SerieIndice::IGP_M], 'FGV', '189', SerieIndice::IGP_M],
            'igp_di' => [[SerieIndice::IGP_DI], 'FGV', '190', SerieIndice::IGP_DI],
            'incc' => [[SerieIndice::INCC], 'FGV', '192', SerieIndice::INCC],
        ];

        $detalhes = [];
        foreach ($opcoes as $opcao => [$series, $orgao, $codigos, $referencia]) {
            $detalhes[$opcao] = $this->detalheDaOpcao($resumo, $series, $orgao, $codigos, $referencia);
        }

        return $detalhes;
    }

    /**
     * @param array<string, array{ultima: \DateTimeImmutable, importadoEm: \DateTimeImmutable}> $resumo
     * @param list<SerieIndice>                                                                 $series
     *
     * @return array{carregado: bool, texto: string}
     */
    private function detalheDaOpcao(array $resumo, array $series, string $orgao, string $codigos, SerieIndice $referencia): array
    {
        $importadoEm = null;
        foreach ($series as $serie) {
            if (!isset($resumo[$serie->value])) {
                return ['carregado' => false, 'texto' => $this->tradutor->trans('calculo.indices.detalhe_nao_carregado', ['indice' => $serie->rotulo()])];
            }
            $quando = $resumo[$serie->value]['importadoEm'];
            $importadoEm = $importadoEm === null || $quando > $importadoEm ? $quando : $importadoEm;
        }

        return ['carregado' => true, 'texto' => $this->tradutor->trans('calculo.indices.detalhe', [
            'fonte' => $this->tradutor->trans('calculo.indices.detalhe_fonte', ['orgao' => $orgao, 'codigos' => $codigos]),
            'ultimo' => $resumo[$referencia->value]['ultima']->format('m/Y'),
            'importado' => $importadoEm?->format('d/m/Y') ?? '',
        ])];
    }
}
