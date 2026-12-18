<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

/**
 * O perfil do WhatsApp Business do número, como a Meta o devolve agora (decisão A20: a foto mora só na Meta, sem coluna
 * nem arquivo nosso). A URL da foto expira: nunca vai para log, cache nem banco.
 */
final readonly class PerfilComercial
{
    /** A URL da foto, só se for https; qualquer outra coisa vira null. */
    public ?string $fotoUrl;

    public function __construct(?string $fotoUrl)
    {
        $this->fotoUrl = self::https($fotoUrl);
    }

    private static function https(?string $url): ?string
    {
        if (null === $url || preg_match('/\s/', $url) === 1 || filter_var($url, \FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return strtolower((string) parse_url($url, \PHP_URL_SCHEME)) === 'https' && (string) parse_url($url, \PHP_URL_HOST) !== '' ? $url : null;
    }
}
