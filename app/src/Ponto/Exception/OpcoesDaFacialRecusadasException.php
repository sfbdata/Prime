<?php

declare(strict_types=1);

namespace App\Ponto\Exception;

/**
 * "Guardar fotos por" fora das opções do desenho (M19.1): 422, e nada muda. A mensagem aparece embaixo do campo.
 */
final class OpcoesDaFacialRecusadasException extends RecusaDoPonto
{
    public const RECUSA_MESES_DA_FOTO = 'Escolha 6, 12 ou 24 meses.';

    public const CHAVE_DA_RECUSA = [
        self::RECUSA_MESES_DA_FOTO => 'ponto_servidor.recusa.opcoes_facial.meses_da_foto',
    ];

    public static function mesesDaFoto(): self
    {
        return new self(self::RECUSA_MESES_DA_FOTO);
    }
}
