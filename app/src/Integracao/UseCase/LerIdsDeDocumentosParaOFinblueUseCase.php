<?php

declare(strict_types=1);

namespace App\Integracao\UseCase;

use App\Integracao\DTO\PedidoDeIdsDeDocumentosInput;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Exception\EscritorioForaDoArException;
use App\Integracao\Repository\DocumentosParaOFinblueRepository;
use App\Integracao\Service\ContaDoEscritorioNoAr;
use App\Integracao\Service\InstanteDaApi;
use Psr\Clock\ClockInterface;

/**
 * O FinBlue confere o que ainda está disponível (`GET /api/finblue/documentos/disponiveis`), a cada rodada. É pela
 * ausência do id que ele percebe o cadeado, o segredo, a chave desligada, a troca de categoria ou a lixeira, sem o
 * BlueJus dizer qual foi. Chaves desligadas: lista vazia, nunca erro.
 */
final class LerIdsDeDocumentosParaOFinblueUseCase
{
    public function __construct(
        private readonly DocumentosParaOFinblueRepository $documentos,
        private readonly ClockInterface $relogio,
        private readonly ContaDoEscritorioNoAr $contaNoAr,
    ) {
    }

    /**
     * @return array{escritorio: array{nome: string}, consultado_em: string, configuracao: array{modo: string}, ids: list<int>, proximo: ?string}
     *
     * @throws EscritorioForaDoArException
     */
    public function executar(IntegracaoFinblue $integracao, PedidoDeIdsDeDocumentosInput $pedido): array
    {
        $tenant = $integracao->getTenant();
        $this->contaNoAr->exigir($tenant);
        $agora = $this->relogio->now();
        $lidos = $this->documentos->idsDisponiveis($tenant, $integracao->tiposDeDocumentoLigados(), $pedido->depoisDoId, $pedido->limite + 1);
        $ids = array_slice($lidos, 0, $pedido->limite);

        return [
            'escritorio' => ['nome' => (string) $tenant->getName()],
            'consultado_em' => InstanteDaApi::escrever($agora),
            'configuracao' => ['modo' => $integracao->getModoDosDocumentos()->value],
            'ids' => $ids,
            'proximo' => count($lidos) > $pedido->limite ? PedidoDeIdsDeDocumentosInput::cursorDepoisDe($ids[array_key_last($ids)]) : null,
        ];
    }
}
