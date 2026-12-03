<?php

declare(strict_types=1);

namespace App\Ponto\Facial;

/**
 * A leitura dos quadros da câmera que chegam no pedido (M19.1): a mesma regra para o cadastro
 * (`POST /ponto/facial/cadastrar`) e para a conferência na batida (`POST /ponto/batida`, campo `facial`).
 *
 * De 6 a 12 quadros, base64 válido, JPEG (começa em FF D8 FF) e de até 60 KB cada. Qualquer desvio recusa o conjunto
 * inteiro (null): o serviço facial confere de novo, mas o PHP não repassa lixo.
 *
 * O BlueJus não guarda os quadros, nem em log (a exceção é a foto da batida, cifrada, se o escritório a ligar). O corpo
 * grande do pedido pode passar por um arquivo temporário do servidor (nginx e PHP), apagado no fim do pedido.
 *
 * A consulta de pose (`POST /ponto/facial/pose`) manda um quadro só, com a mesma regra ({@see self::umQuadro()}).
 */
final class QuadrosDaCaptura
{
    private function __construct()
    {
    }

    /** @return list<string>|null os bytes de cada quadro, na ordem da captura */
    public static function doPedido(mixed $bruto): ?array
    {
        if (!\is_array($bruto) || !array_is_list($bruto) || \count($bruto) < MotorFacial::QUADROS_MINIMOS || \count($bruto) > MotorFacial::QUADROS_MAXIMOS) {
            return null;
        }
        $quadros = [];
        foreach ($bruto as $quadro) {
            $bytes = self::umQuadro($quadro);
            if ($bytes === null) {
                return null;
            }
            $quadros[] = $bytes;
        }

        return $quadros;
    }

    /** Os bytes de um quadro: base64 válido, JPEG e de até 60 KB; senão, null. */
    public static function umQuadro(mixed $quadro): ?string
    {
        // O base64 de 60 KB tem até 80 KB de texto; acima disso nem decodifica.
        if (!\is_string($quadro) || $quadro === '' || \strlen($quadro) > (int) ceil(MotorFacial::QUADRO_MAXIMO * 4 / 3) + 4) {
            return null;
        }
        $bytes = base64_decode($quadro, true);

        return $bytes === false || \strlen($bytes) > MotorFacial::QUADRO_MAXIMO || !str_starts_with($bytes, "\xFF\xD8\xFF") ? null : $bytes;
    }
}
