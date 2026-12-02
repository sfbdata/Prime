<?php

declare(strict_types=1);

namespace App\Integracao\UseCase;

use App\Integracao\DTO\CursorDasPastas;
use App\Integracao\DTO\PastaParaOFinblue;
use App\Integracao\DTO\PedidoDePastasInput;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Exception\EscritorioForaDoArException;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Repository\PastasParaOFinblueRepository;
use App\Integracao\Service\ContaDoEscritorioNoAr;
use App\Integracao\Service\InstanteDaApi;
use Psr\Clock\ClockInterface;

/**
 * O FinBlue busca as pastas abertas ou alteradas (`GET /api/finblue/pastas`, contrato §4.1, item 2). O escritório é o
 * do token (a integração já autenticada); não há outro filtro de escritório. Uma página de até `limite` pastas, na
 * ordem `alterada_em` e `id`; `proximo` é o cursor da última pasta entregue, ou nulo na última página.
 *
 * Registra a consulta na integração (o "Última consulta do FinBlue" do modal): a primeira página de uma busca (sem
 * cursor) recomeça a contagem de pastas e as seguintes somam. Esses dois campos ficam fora da auditoria.
 */
final class LerPastasParaOFinblueUseCase
{
    public function __construct(
        private readonly PastasParaOFinblueRepository $pastas,
        private readonly IntegracaoFinblueRepository $integracoes,
        private readonly ClockInterface $relogio,
        private readonly ContaDoEscritorioNoAr $contaNoAr,
    ) {
    }

    /**
     * Conta do escritório fora do ar (suspensa, excluída ou suspensa a pedido): 403, sem pasta e sem registrar consulta.
     *
     * @return array{escritorio: array{nome: string}, consultado_em: string, pastas: list<array<string, mixed>>, proximo: ?string}
     *
     * @throws EscritorioForaDoArException
     */
    public function executar(IntegracaoFinblue $integracao, PedidoDePastasInput $pedido): array
    {
        $this->contaNoAr->exigir($integracao->getTenant());
        $agora = $this->relogio->now();
        $lidas = $this->pastas->pagina($integracao->getTenant(), $pedido->desde, $pedido->cursor, $pedido->limite + 1);
        $pagina = array_slice($lidas, 0, $pedido->limite);
        $ultima = $pagina === [] ? null : $pagina[array_key_last($pagina)];
        $proximo = count($lidas) > $pedido->limite && $ultima !== null
            ? (new CursorDasPastas(PastaParaOFinblue::alteradaEm($ultima), (int) $ultima->getId()))->codificar()
            : null;

        $integracao->registrarConsulta(count($pagina), $pedido->cursor !== null, $agora);
        $this->integracoes->salvar($integracao, flush: true);

        return [
            'escritorio' => ['nome' => (string) $integracao->getTenant()->getName()],
            'consultado_em' => InstanteDaApi::escrever($agora),
            'pastas' => array_map(PastaParaOFinblue::paraResposta(...), $pagina),
            'proximo' => $proximo,
        ];
    }
}
