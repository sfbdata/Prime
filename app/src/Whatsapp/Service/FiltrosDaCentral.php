<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

/**
 * As regras dos chips e dos KPIs da central num lugar só (desenho 22, `passa` L1075 e `kpis` L1244), com as regras
 * novas de "Em atendimento" e "Aguardando" (A15, decisão do Coordenador em 18/12): Em atendimento é a conversa aberta
 * com responsável; Aguardando é a aberta, com responsável e com a última mensagem nossa. O `central.js` repete as mesmas
 * regras sobre a lista que recebeu; quem mudar uma muda a outra.
 *
 * O item é o da {@see ApresentacaoDaCentral::item()}.
 */
final class FiltrosDaCentral
{
    public const CHIPS = ['todas', 'nlidas', 'minhas', 'sem', 'atend', 'aguard', 'fim'];
    public const KPIS = ['abertas', 'naoresp', 'sem', 'minhas'];

    /** @param array<string, mixed> $item */
    public static function passa(string $chave, array $item): bool
    {
        $aberta = true !== $item['finalizada'];
        $comResponsavel = null !== $item['responsavel'] && $aberta;

        return match ($chave) {
            'todas' => true,
            'nlidas' => $item['naoLidas'] > 0,
            'minhas' => true === $item['ehMinha'] && $aberta,
            'sem' => null === $item['responsavel'] && $aberta,
            'atend' => $comResponsavel,
            'aguard' => $comResponsavel && 'cli' !== $item['ultimaDe'],
            'fim' => !$aberta,
            'abertas' => $aberta,
            'naoresp' => $aberta && 'cli' === $item['ultimaDe'],
            'semnome' => true === $item['semNome'],
            default => throw new \InvalidArgumentException(\sprintf('Filtro desconhecido: %s.', $chave)),
        };
    }

    /**
     * Quantos itens passam em cada chave.
     *
     * @param list<array<string, mixed>> $itens
     * @param list<string>               $chaves
     *
     * @return array<string, int>
     */
    public static function contar(array $itens, array $chaves): array
    {
        $contagem = [];
        foreach ($chaves as $chave) {
            $contagem[$chave] = \count(array_filter($itens, static fn (array $item): bool => self::passa($chave, $item)));
        }

        return $contagem;
    }
}
