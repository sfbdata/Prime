<?php

declare(strict_types=1);

namespace App\Integracao\Service;

use App\Integracao\Entity\TipoDeDocumentoDoFinblue;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Service\CatalogoDeDocumentos;
use App\Pasta\Service\SugestorDeDocumentos;

/**
 * Qual dos dois documentos do FinBlue um arquivo PARECE ser, pelo nome, com as expressões do catálogo da pasta
 * ({@see CatalogoDeDocumentos::TIPOS}: honorários e identidade). É um palpite: serve só para a tela perguntar "Enviar ao
 * FinBlue?" (D1), nunca para enviar.
 *
 * O nome é o que a tela mostra e o que vai para o FinBlue (o do arquivo; o título, só se ele faltar). As expressões foram
 * escritas para texto com espaços, então `RG_cliente` e `contrato-de-honorarios` são lidos também com espaço no lugar
 * de `_`, `-` e `.`. Se o nome parece os dois, vale o contrato.
 */
final class ReconhecedorDeDocumentoDoFinblue
{
    private function __construct()
    {
    }

    /** Nulo também quando o documento já tem a categoria exata: aí não há o que perguntar. */
    public static function tipoPeloNome(PastaDocumento $documento): ?TipoDeDocumentoDoFinblue
    {
        if (TipoDeDocumentoDoFinblue::daCategoria($documento->getCategoria()) !== null) {
            return null;
        }
        $nome = trim($documento->getNomeOriginal()) !== '' ? $documento->getNomeOriginal() : $documento->getTitulo();
        $normalizado = SugestorDeDocumentos::normalizar($nome);
        $comEspacos = strtr($normalizado, '_-.', '   ');
        foreach (TipoDeDocumentoDoFinblue::cases() as $tipo) {
            $padrao = self::padrao($tipo);
            if (preg_match($padrao, $normalizado) === 1 || preg_match($padrao, $comEspacos) === 1) {
                return $tipo;
            }
        }

        return null;
    }

    private static function padrao(TipoDeDocumentoDoFinblue $tipo): string
    {
        return match ($tipo) {
            TipoDeDocumentoDoFinblue::ContratoDeHonorarios => CatalogoDeDocumentos::TIPOS['honorarios'][1],
            TipoDeDocumentoDoFinblue::Identificacao => CatalogoDeDocumentos::TIPOS['identidade'][1],
        };
    }
}
