<?php

declare(strict_types=1);

namespace App\Backup\Http;

use App\Backup\DTO\ZipNoDeposito;
use App\Shared\DepositoDeBackup\DepositoDeBackup;
use App\Shared\DepositoDeBackup\FalhaNoDeposito;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Entrega o ZIP que está no depósito remoto, passando pelo servidor em blocos (spec backup-e-exportacao-de-dados, seção
 * 9): nunca link do R2, nunca o arquivo inteiro na memória nem cópia no disco.
 *
 * Faz para o depósito o que a `BinaryFileResponse` faz para o disco: tamanho declarado, um intervalo (`Range`, 206 ou
 * 416) e `If-Range` pelo ETag, para o navegador retomar um download de gigabytes que caiu no meio.
 */
final class EntregaDoDeposito
{
    public function __construct(
        private readonly DepositoDeBackup $deposito,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function resposta(ZipNoDeposito $zip, string $nomeParaDownload, Request $requisicao): Response
    {
        $etag      = '"' . $zip->sha256 . '"';
        $intervalo = $this->intervaloPedido($requisicao, $zip->tamanhoBytes, $etag);
        if ($intervalo !== null && $intervalo[0] >= $zip->tamanhoBytes) {
            return new Response('', Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE, ['Content-Range' => 'bytes */' . $zip->tamanhoBytes]);
        }

        [$inicio, $fim] = $intervalo ?? [0, $zip->tamanhoBytes - 1];
        $resposta       = new StreamedResponse(fn () => $this->transmitir($zip->chave, $inicio, $fim), $intervalo === null ? Response::HTTP_OK : Response::HTTP_PARTIAL_CONTENT, [
            'Content-Type'   => 'application/zip',
            'Content-Length' => (string) ($fim - $inicio + 1),
            'Accept-Ranges'  => 'bytes',
            'ETag'           => $etag,
        ]);
        $resposta->headers->set('Content-Disposition', $resposta->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $nomeParaDownload));
        if ($intervalo !== null) {
            $resposta->headers->set('Content-Range', sprintf('bytes %d-%d/%d', $inicio, $fim, $zip->tamanhoBytes));
        }

        return $resposta;
    }

    /**
     * O intervalo pedido, já cortado no último byte, ou null para o arquivo inteiro. Pedido malformado ou de vários
     * intervalos é ignorado, como manda o HTTP; `If-Range` de outro arquivo também.
     *
     * @return array{int, int}|null
     */
    private function intervaloPedido(Request $requisicao, int $tamanho, string $etag): ?array
    {
        $seIgual = $requisicao->headers->get('If-Range');
        if (($seIgual !== null && $seIgual !== $etag)
            || preg_match('/\Abytes=(\d{0,15})-(\d{0,15})\z/', (string) $requisicao->headers->get('Range'), $limites) !== 1) {
            return null;
        }

        [, $de, $ate] = $limites;
        if ($de === '') {
            // "Os últimos N bytes". Zero bytes não existe: cai no 416.
            return $ate === '' ? null : [(int) $ate === 0 ? $tamanho : max(0, $tamanho - (int) $ate), $tamanho - 1];
        }
        if ($ate !== '' && (int) $ate < (int) $de) {
            return null;
        }

        return [(int) $de, $ate === '' ? $tamanho - 1 : min((int) $ate, $tamanho - 1)];
    }

    /**
     * Roda depois dos cabeçalhos. Se o depósito cair no meio, a transmissão para: a resposta fica menor que o
     * `Content-Length`, e o navegador sabe que o download não terminou. Lançar aqui escreveria a página de erro no ZIP.
     */
    private function transmitir(string $chave, int $inicio, int $fim): void
    {
        try {
            foreach ($this->deposito->ler($chave, $inicio, $fim) as $bloco) {
                echo $bloco;
                flush();
            }
        } catch (FalhaNoDeposito $e) {
            $this->logger->error('Download de backup interrompido no depósito: {erro}', ['erro' => $e->getMessage()]);
        }
    }
}
