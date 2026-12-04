<?php

declare(strict_types=1);

namespace App\Shared\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `|json_no_script`: valor para dentro de um `<script>` (ou de um literal JS). Faz o `json_encode` com
 * JSON_HEX_TAG, JSON_HEX_AMP, JSON_HEX_APOS e JSON_HEX_QUOT: nenhum `<`, `>`, `&`, `'` nem `"` do dado sai literal,
 * então `</script>` e `<!--<script>` no valor não fecham nem desviam o bloco. O JavaScript lê o mesmo valor.
 * Use no lugar de `|json_encode|raw` (o filtro já devolve o texto como seguro).
 */
final class JsonNoScriptExtension extends AbstractExtension
{
    private const FLAGS = \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_INVALID_UTF8_SUBSTITUTE;

    public function getFilters(): array
    {
        return [new TwigFilter('json_no_script', self::codificar(...), ['is_safe' => ['html']])];
    }

    public static function codificar(mixed $valor): string
    {
        $json = json_encode($valor, self::FLAGS);

        return $json === false ? 'null' : $json;
    }
}
