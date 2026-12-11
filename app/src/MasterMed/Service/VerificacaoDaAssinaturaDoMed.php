<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\PedidoAssinadoDoMed;
use App\MasterMed\Exception\AssinaturaDoMedRecusada;
use Psr\Clock\ClockInterface;

/**
 * Confere a assinatura de um pedido do Med à API 1 (spec master-med 7.0): os quatro cabeçalhos no formato, a chave
 * conhecida, o instante dentro de mais ou menos 5 minutos do relógio daqui e o HMAC certo. Devolve o identificador da
 * chave; qualquer falha lança {@see AssinaturaDoMedRecusada} com o motivo, que só vai para o registro de segurança.
 */
final class VerificacaoDaAssinaturaDoMed
{
    /** Janela de tempo, em segundos, para mais e para menos. */
    public const JANELA = 300;

    public const PADRAO_DA_CHAVE = '/^[a-z0-9_-]{1,40}$/D';

    public const PADRAO_DA_MENSAGEM = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    /** Só para igualar o custo da chave desconhecida; nunca confere com nada que o Med envie. */
    private const SEGREDO_FICTICIO = 'chave-desconhecida';

    private const PADRAO_DA_ASSINATURA = '/^[0-9a-f]{64}$/D';

    public function __construct(
        private readonly ChavesDaApiDeFatos $chaves,
        private readonly AssinaturaDoMed $assinatura,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** O identificador da chave que assinou o pedido. */
    public function verificar(PedidoAssinadoDoMed $pedido): string
    {
        $chave = $this->exigirCabecalhos($pedido);
        $segredo = $this->chaves->segredoDa($chave);
        // Chave desconhecida também calcula um HMAC, para o tempo de resposta não dizer se a chave existe.
        $assinaturaCerta = $this->assinaturaConfere($pedido, $segredo ?? self::SEGREDO_FICTICIO);
        if ($segredo === null) {
            throw new AssinaturaDoMedRecusada(AssinaturaDoMedRecusada::CHAVE_DESCONHECIDA);
        }
        $this->exigirDentroDaJanela((string) $pedido->instante);
        if (!$assinaturaCerta) {
            throw new AssinaturaDoMedRecusada(AssinaturaDoMedRecusada::ASSINATURA_ERRADA);
        }

        return $chave;
    }

    /** Os quatro cabeçalhos presentes e no formato; devolve a chave. */
    private function exigirCabecalhos(PedidoAssinadoDoMed $pedido): string
    {
        if ($pedido->chave === null || $pedido->chave === '') {
            throw new AssinaturaDoMedRecusada(AssinaturaDoMedRecusada::CHAVE_AUSENTE);
        }
        $formatosCertos = preg_match(self::PADRAO_DA_CHAVE, $pedido->chave) === 1
            && InstanteDoMed::instante((string) $pedido->instante) !== null
            && preg_match(self::PADRAO_DA_MENSAGEM, (string) $pedido->mensagem) === 1
            && preg_match(self::PADRAO_DA_ASSINATURA, (string) $pedido->assinatura) === 1;
        if (!$formatosCertos) {
            throw new AssinaturaDoMedRecusada(AssinaturaDoMedRecusada::CABECALHO_INVALIDO);
        }

        return $pedido->chave;
    }

    private function exigirDentroDaJanela(string $instante): void
    {
        $enviadoEm = InstanteDoMed::instante($instante);
        $diferenca = abs($this->relogio->now()->getTimestamp() - ($enviadoEm?->getTimestamp() ?? 0));
        if ($enviadoEm === null || $diferenca > self::JANELA) {
            throw new AssinaturaDoMedRecusada(AssinaturaDoMedRecusada::FORA_DA_JANELA);
        }
    }

    private function assinaturaConfere(PedidoAssinadoDoMed $pedido, #[\SensitiveParameter] string $segredo): bool
    {
        return $this->assinatura->confere(
            (string) $pedido->assinatura,
            (string) $pedido->instante,
            (string) $pedido->mensagem,
            $pedido->metodo,
            $pedido->caminhoComConsulta,
            $pedido->corpo,
            $segredo,
        );
    }
}
