<?php

declare(strict_types=1);

namespace App\Ponto\Service;

/**
 * A rede de onde um pedido veio, embaralhada (spec `ponto-sem-gps-rede-do-escritorio.md` §3.1): o que o Ponto guarda
 * para reconhecer a rede de uma sede sem guardar o IP de ninguém.
 *
 * Só IP público tem rede (N1): o IP privado (o do nginx, se o proxy confiável estiver mal configurado) não ensina nem
 * valida nada. IPv4 inteiro, IPv6 pelo prefixo /64 (N2). O valor é `HMAC-SHA256(chave, "<escritório>|<rede>")` (N3): o
 * id do escritório entra na conta, para a mesma rede não ligar um escritório ao outro (N4). Sem o segredo do Ponto, não
 * há rede (N5).
 */
final class RedeDoPedido
{
    public function __construct(private readonly ChavesDoHmacDoPonto $chaves)
    {
    }

    /** A rede embaralhada (64 caracteres hexadecimais), ou nulo quando o pedido não tem rede que valha. */
    public function embaralhada(?string $ip, int $escritorioId): ?string
    {
        $rede = self::redePublica($ip);
        $versao = $this->chaves->versaoAtual();
        $chave = $versao === null ? null : $this->chaves->chave(ChavesDoHmacDoPonto::FINALIDADE_REDE, $versao);
        if ($rede === null || $chave === null) {
            return null;
        }

        return hash_hmac('sha256', $escritorioId . '|' . $rede, $chave);
    }

    /** N1 e N2: o IPv4 público inteiro, o prefixo /64 do IPv6 público, ou nulo para qualquer outro valor. */
    public static function redePublica(?string $ip): ?string
    {
        $ip = $ip === null ? '' : trim($ip);
        // O filtro devolve o próprio IP quando ele é válido e de alcance global; qualquer outra resposta é recusa.
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== $ip) {
            return null;
        }
        $bytes = (string) inet_pton($ip);   // o IP já foi validado acima

        return strlen($bytes) === 4 ? (string) inet_ntop($bytes) : bin2hex(substr($bytes, 0, 8)) . '/64';
    }
}
