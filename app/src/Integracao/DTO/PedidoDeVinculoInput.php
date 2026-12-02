<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

use App\Integracao\Exception\PedidoDeVinculoInvalidoException;

/**
 * O corpo de `POST /api/finblue/vincular` (contrato §4.1, item 1):
 * `{"codigo": "ABCD-2345", "organizacao": {"id": "<id no FinBlue>", "nome": "<nome>"}}`.
 * Sem `codigo` (texto) ou sem `organizacao.id` (texto ou número, até 100 caracteres): `pedido_invalido`. O formato do
 * código é conferido depois, e o erro dele é `codigo_invalido`. O nome é opcional e fica com até 255 caracteres.
 */
final class PedidoDeVinculoInput
{
    private const MAX_CORPO = 4096;

    private function __construct(
        public readonly string $codigo,
        public readonly string $organizacaoId,
        public readonly string $organizacaoNome,
    ) {
    }

    /** @throws PedidoDeVinculoInvalidoException */
    public static function deCorpo(string $corpo): self
    {
        $dados = strlen($corpo) <= self::MAX_CORPO ? json_decode($corpo, true) : null;
        $organizacao = is_array($dados) ? ($dados['organizacao'] ?? null) : null;
        if (!is_array($dados) || !is_string($dados['codigo'] ?? null) || !is_array($organizacao)) {
            throw new PedidoDeVinculoInvalidoException();
        }
        $id = self::idDaOrganizacao($organizacao['id'] ?? null);
        $nome = $organizacao['nome'] ?? '';

        return new self($dados['codigo'], $id, mb_substr(trim(is_string($nome) ? $nome : ''), 0, 255));
    }

    private static function idDaOrganizacao(mixed $id): string
    {
        $texto = is_int($id) || is_string($id) ? trim((string) $id) : '';
        if ($texto === '' || mb_strlen($texto) > 100) {
            throw new PedidoDeVinculoInvalidoException();
        }

        return $texto;
    }
}
