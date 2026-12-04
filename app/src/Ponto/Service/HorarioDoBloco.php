<?php

declare(strict_types=1);

namespace App\Ponto\Service;

/**
 * O formato dos horários (entrada, repouso, retorno e saída) dos blocos de jornada que a tela envia: hora e minuto
 * ("08:00"; "8:00" também vale) ou vazio. Só o formato: a conta da carga do bloco continua no controller.
 */
final class HorarioDoBloco
{
    private const CAMPOS = ['entrada', 'repouso', 'retorno', 'saida'];

    /** @param array<string, mixed> $bloco */
    public static function formatoValido(array $bloco): bool
    {
        foreach (self::CAMPOS as $campo) {
            $horario = $bloco[$campo] ?? '';
            if (!is_string($horario) || preg_match('/^(([01]?\d|2[0-3]):[0-5]\d)?$/D', $horario) !== 1) {
                return false;
            }
        }

        return true;
    }
}
