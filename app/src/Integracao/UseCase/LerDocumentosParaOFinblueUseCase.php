<?php

declare(strict_types=1);

namespace App\Integracao\UseCase;

use App\Integracao\DTO\CursorDasPastas;
use App\Integracao\DTO\DocumentoParaOFinblue;
use App\Integracao\DTO\PedidoDePastasInput;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Exception\EscritorioForaDoArException;
use App\Integracao\Repository\DocumentosParaOFinblueRepository;
use App\Integracao\Service\ContaDoEscritorioNoAr;
use App\Integracao\Service\InstanteDaApi;
use Psr\Clock\ClockInterface;

/**
 * O FinBlue busca os documentos novos, alterados ou removidos da pasta (`GET /api/finblue/documentos`). Os parâmetros e
 * o cursor são os da leitura das pastas. O escritório é o do token; as chaves ligadas na tela dizem o que pode sair.
 *
 * Não mexe no "Última consulta do FinBlue" da tela, que conta pastas. `consultado_em` é a hora real desta consulta,
 * tirada antes de ler: o FinBlue decide por ela o que ainda é recente.
 */
final class LerDocumentosParaOFinblueUseCase
{
    public function __construct(
        private readonly DocumentosParaOFinblueRepository $documentos,
        private readonly ClockInterface $relogio,
        private readonly ContaDoEscritorioNoAr $contaNoAr,
    ) {
    }

    /**
     * @return array{escritorio: array{nome: string}, consultado_em: string, configuracao: array{modo: string}, documentos: list<array<string, int|string|null>>, proximo: ?string}
     *
     * @throws EscritorioForaDoArException
     */
    public function executar(IntegracaoFinblue $integracao, PedidoDePastasInput $pedido): array
    {
        $tenant = $integracao->getTenant();
        $this->contaNoAr->exigir($tenant);
        $agora = $this->relogio->now();
        $lidos = $this->documentos->pagina($tenant, $integracao->tiposDeDocumentoLigados(), $pedido->desde, $pedido->cursor, $pedido->limite + 1);
        $pagina = array_slice($lidos, 0, $pedido->limite);
        $ultimo = $pagina === [] ? null : $pagina[array_key_last($pagina)];

        return [
            'escritorio' => ['nome' => (string) $tenant->getName()],
            'consultado_em' => InstanteDaApi::escrever($agora),
            'configuracao' => ['modo' => $integracao->getModoDosDocumentos()->value],
            'documentos' => array_map(static fn (DocumentoParaOFinblue $d): array => $d->paraResposta(), $pagina),
            'proximo' => count($lidos) > $pedido->limite && $ultimo !== null
                ? (new CursorDasPastas($ultimo->alteradoEm, $ultimo->id))->codificar()
                : null,
        ];
    }
}
