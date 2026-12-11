<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

/**
 * A assinatura HMAC-SHA256 trocada entre o BlueJus e o Med (spec master-med, seção 7.0), igual nos dois sentidos.
 * Peça pura, sem ambiente nem relógio: quem chama traz o segredo. A API 1 (o BlueJus recebe) confere; a API 2 (o
 * BlueJus manda ordens, P3) assina com a mesma peça.
 *
 * Texto assinado: cinco linhas unidas por "\n", sem "\n" no fim: o instante, o identificador da mensagem, o método em
 * maiúsculas, o caminho com a consulta exatamente como pedido e o SHA-256 do corpo cru em hexadecimal minúsculo.
 */
final class AssinaturaDoMed
{
    public function textoAssinado(string $instante, string $mensagem, string $metodo, string $caminhoComConsulta, string $corpo): string
    {
        return implode("\n", [$instante, $mensagem, strtoupper($metodo), $caminhoComConsulta, hash('sha256', $corpo)]);
    }

    /** O HMAC-SHA256 do texto assinado, em hexadecimal minúsculo. */
    public function assinar(
        string $instante,
        string $mensagem,
        string $metodo,
        string $caminhoComConsulta,
        string $corpo,
        #[\SensitiveParameter]
        string $segredo,
    ): string {
        return hash_hmac('sha256', $this->textoAssinado($instante, $mensagem, $metodo, $caminhoComConsulta, $corpo), $segredo);
    }

    /** Compara em tempo constante a assinatura recebida com a esperada. */
    public function confere(
        string $assinaturaRecebida,
        string $instante,
        string $mensagem,
        string $metodo,
        string $caminhoComConsulta,
        string $corpo,
        #[\SensitiveParameter]
        string $segredo,
    ): bool {
        return hash_equals($this->assinar($instante, $mensagem, $metodo, $caminhoComConsulta, $corpo, $segredo), $assinaturaRecebida);
    }
}
