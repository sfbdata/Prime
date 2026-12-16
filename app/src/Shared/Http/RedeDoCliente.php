<?php

declare(strict_types=1);

namespace App\Shared\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * A rede de quem pede, para ser a chave dos limites por IP (e só deles). IPv4 vale inteiro. IPv6 vale pelo prefixo /64:
 * o provedor entrega a rede /64 inteira a um cliente, que troca de endereço dentro dela quando quiser e, com a chave
 * no endereço completo, ganharia um limite novo a cada troca. IPv4 escrito em IPv6 (`::ffff:203.0.113.9`) vale como o
 * próprio IPv4; sem isso, todos eles cairiam na mesma rede `::/64`.
 *
 * Auditoria, aceite de termos e evidência de assinatura guardam o IP inteiro: continuam no `getClientIp()`.
 * `LimitePorIpUsaARedeArquiteturaTest` recusa limite novo com o `getClientIp()` na chave.
 */
final class RedeDoCliente
{
    private const PREFIXO_DO_IPV4_MAPEADO = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    public static function chaveDoPedido(Request $request): string
    {
        return self::chave($request->getClientIp());
    }

    /** IPv4 e qualquer texto que não seja um IP voltam como vieram; nulo ou vazio viram `sem-ip`. */
    public static function chave(?string $ip): string
    {
        if ($ip === null || $ip === '') {
            return 'sem-ip';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }
        $bytes = (string) inet_pton($ip);   // o IP já foi validado acima
        if (str_starts_with($bytes, self::PREFIXO_DO_IPV4_MAPEADO)) {
            return (string) inet_ntop(substr($bytes, 12));
        }

        return (string) inet_ntop(substr($bytes, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
