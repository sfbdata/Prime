<?php

declare(strict_types=1);

namespace App\Profile\Preferencia;

/**
 * Cores e contraste (Configurações, desenho bj-config.js): `cor` = intensidade das cores (`padrao`, `viva`, `forte`),
 * `dalt` = modo para daltonismo (`nao`, `vv` vermelho e verde, `aa` azul e amarelo). Vale só para a pessoa, em todas
 * as telas: o base põe `data-bj-cor`/`data-bj-dalt` no `<html>` e o CSS aplica o filtro (css/cores-e-contraste.css).
 */
final class CoresEContraste
{
    public const CORES = ['padrao', 'viva', 'forte'];
    public const DALTONISMO = ['nao', 'vv', 'aa'];

    /** @return array{cor: string, dalt: string} */
    public static function padrao(): array
    {
        return ['cor' => 'padrao', 'dalt' => 'nao'];
    }

    /**
     * Leitura tolerante: campo ausente ou fora da lista vale o padrão.
     *
     * @return array{cor: string, dalt: string}
     */
    public static function normalizar(mixed $valor): array
    {
        $estado = self::padrao();
        if (!is_array($valor)) {
            return $estado;
        }
        if (in_array($valor['cor'] ?? null, self::CORES, true)) {
            $estado['cor'] = $valor['cor'];
        }
        if (in_array($valor['dalt'] ?? null, self::DALTONISMO, true)) {
            $estado['dalt'] = $valor['dalt'];
        }

        return $estado;
    }

    /**
     * Validação estrita do patch parcial `{cor?, dalt?}`.
     *
     * @return array<string, string>
     *
     * @throws \InvalidArgumentException
     */
    public static function exigirPatchValido(mixed $patch): array
    {
        if (!is_array($patch) || (array_is_list($patch) && $patch !== [])) {
            throw new \InvalidArgumentException('patch');
        }
        foreach ($patch as $campo => $valor) {
            $ok = match ($campo) {
                'cor' => in_array($valor, self::CORES, true),
                'dalt' => in_array($valor, self::DALTONISMO, true),
                default => false,
            };
            if (!$ok) {
                throw new \InvalidArgumentException('campo');
            }
        }

        return $patch;
    }
}
