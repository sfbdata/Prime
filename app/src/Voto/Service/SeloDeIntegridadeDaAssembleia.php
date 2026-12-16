<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Voto\DTO\SeloDeIntegridade;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;

/**
 * Selo de integridade da assembleia (spec voto-excluir-historico-0912, seção 4): SHA-256 do JSON canônico com a
 * assembleia (id, código público, hash da lista) e, por pauta da ordem do dia em `id` crescente, se foi cancelada, quando
 * encerrou, quantas participações, os nulos, as opções por `id` (rótulo e totais) e os códigos BJV das participações em
 * ordem alfabética. Pesos como texto com 6 casas (a escala do banco). Pauta retirada fica fora.
 *
 * Serviço puro: recebe a assembleia já carregada (pautas travadas e contadores relidos) e as participações, sem banco.
 * O mesmo dado dá sempre o mesmo selo, em qualquer ordem de chegada das participações. Os códigos BJV entram só no hash;
 * o que vai à trilha (`pautas`) não leva código nem unidade.
 */
final class SeloDeIntegridadeDaAssembleia
{
    private const JSON = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR;

    public function __construct(private readonly ComprovanteDoVoto $comprovante)
    {
    }

    /** @param list<array{unidadeId: int, pautaId: int, registradaEm: \DateTimeImmutable}> $participacoes */
    public function selar(Assembleia $assembleia, array $participacoes): SeloDeIntegridade
    {
        $codigos = $this->codigosPorPauta($participacoes);
        $canonico = [];
        $trilha = [];
        foreach (self::pautasDaOrdemDoDia($assembleia) as $pauta) {
            $id = (int) $pauta->getId();
            $totais = self::totais($pauta, \count($codigos[$id] ?? []));
            $trilha[] = $totais;
            $canonico[] = [
                'id' => $id,
                'cancelada' => $pauta->cancelada(),
                'encerrada_em' => $pauta->getEncerradaEm()?->format(\DATE_ATOM),
                'participacoes' => $totais['participacoes'],
                'nulos' => $totais['nulos'],
                'opcoes' => $totais['opcoes'],
                'codigos' => $codigos[$id] ?? [],
            ];
        }
        $selado = [
            'assembleia' => ['id' => (int) $assembleia->getId(), 'codigo_publico' => $assembleia->getCodigoPublico(), 'hash_da_lista' => $assembleia->getHashDaLista()],
            'pautas' => $canonico,
        ];
        // Só quando houve inclusão depois da abertura: o selo das demais assembleias continua idêntico ao de antes.
        $inclusoes = self::inclusoes($assembleia);
        if ([] !== $inclusoes) {
            $selado['inclusoes'] = $inclusoes;
        }
        $json = json_encode($selado, self::JSON);

        return new SeloDeIntegridade($json, hash('sha256', $json), $trilha);
    }

    /** @return list<array{versao: int, incluida_em: string|null, hash: string|null}> na ordem das versões da lista */
    private static function inclusoes(Assembleia $assembleia): array
    {
        return array_map(static fn (UnidadeDaAssembleia $u): array => [
            'versao' => $u->getVersaoDaLista(),
            'incluida_em' => $u->getIncluidaEm()?->format(\DATE_ATOM),
            'hash' => $u->getInclusaoHash(),
        ], $assembleia->inclusoesDepoisDaAbertura());
    }

    /**
     * Os códigos BJV de cada pauta, em ordem alfabética (a ordem em que as participações chegaram não muda o selo).
     *
     * @param list<array{unidadeId: int, pautaId: int, registradaEm: \DateTimeImmutable}> $participacoes
     *
     * @return array<int, list<string>>
     */
    private function codigosPorPauta(array $participacoes): array
    {
        $codigos = [];
        foreach ($participacoes as $p) {
            $codigos[$p['pautaId']][] = $this->comprovante->codigo($p['unidadeId'], $p['pautaId'], $p['registradaEm']);
        }

        return array_map(static function (array $daPauta): array {
            sort($daPauta, \SORT_STRING);

            return $daPauta;
        }, $codigos);
    }

    /** @return list<PautaDaAssembleia> as não retiradas, por id crescente */
    private static function pautasDaOrdemDoDia(Assembleia $assembleia): array
    {
        $pautas = array_values(array_filter($assembleia->getPautas()->toArray(), static fn (PautaDaAssembleia $p): bool => !$p->retirada()));
        usort($pautas, static fn (PautaDaAssembleia $a, PautaDaAssembleia $b): int => $a->getId() <=> $b->getId());

        return $pautas;
    }

    /** @return array{id: int, participacoes: int, nulos: array{unidades: int, peso: string}, opcoes: list<array{id: int, rotulo: string, unidades: int, peso: string}>} */
    private static function totais(PautaDaAssembleia $pauta, int $participacoes): array
    {
        $opcoes = $pauta->getOpcoes()->toArray();
        usort($opcoes, static fn (OpcaoDaPauta $a, OpcaoDaPauta $b): int => $a->getId() <=> $b->getId());

        return [
            'id' => (int) $pauta->getId(),
            'participacoes' => $participacoes,
            'nulos' => ['unidades' => $pauta->getNulosUnidades(), 'peso' => bcadd($pauta->getNulosPeso(), '0', 6)],
            'opcoes' => array_map(static fn (OpcaoDaPauta $o): array => [
                'id' => (int) $o->getId(),
                'rotulo' => $o->getRotulo(),
                'unidades' => $o->getTotalUnidades(),
                'peso' => bcadd($o->getTotalPeso(), '0', 6),
            ], $opcoes),
        ];
    }
}
