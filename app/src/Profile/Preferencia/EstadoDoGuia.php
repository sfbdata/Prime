<?php

declare(strict_types=1);

namespace App\Profile\Preferencia;

/**
 * Estado do acesso guiado (M11.1): `nao` = "Não quero ver mais", `fim` = concluiu, `fonte` = tamanho do texto (0, 1, 2).
 */
final class EstadoDoGuia
{
    /** @return array{nao: bool, fim: bool, fonte: int} */
    public static function padrao(): array
    {
        return ['nao' => false, 'fim' => false, 'fonte' => 0];
    }

    /**
     * Leitura tolerante: campo ausente ou de tipo errado vale o padrão.
     *
     * @return array{nao: bool, fim: bool, fonte: int}
     */
    public static function normalizar(mixed $valor): array
    {
        $estado = self::padrao();
        if (!is_array($valor)) {
            return $estado;
        }
        if (is_bool($valor['nao'] ?? null)) {
            $estado['nao'] = $valor['nao'];
        }
        if (is_bool($valor['fim'] ?? null)) {
            $estado['fim'] = $valor['fim'];
        }
        if (is_int($valor['fonte'] ?? null) && $valor['fonte'] >= 0 && $valor['fonte'] <= 2) {
            $estado['fonte'] = $valor['fonte'];
        }

        return $estado;
    }

    /**
     * Validação estrita do patch parcial.
     *
     * @return array<string, bool|int>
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
                'nao', 'fim' => is_bool($valor),
                'fonte' => is_int($valor) && $valor >= 0 && $valor <= 2,
                default => false,
            };
            if (!$ok) {
                throw new \InvalidArgumentException('campo');
            }
        }

        return $patch;
    }
}
