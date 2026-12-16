<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

use App\Integracao\Entity\ModoDosDocumentosFinblue;

/**
 * O que a pessoa escolheu em "Documentos da pasta enviados ao FinBlue": as duas chaves e o modo. Vem do corpo JSON da
 * tela; `modo` fora de `referencia`/`copia` e chave que não seja booleana não viram DTO (o controller responde 422).
 */
final class DocumentosDaPastaFinblueInput
{
    public function __construct(
        public readonly bool $contrato,
        public readonly bool $identificacao,
        public readonly ModoDosDocumentosFinblue $modo,
    ) {
    }

    /** @param array<mixed> $corpo */
    public static function doCorpo(array $corpo): ?self
    {
        $contrato = $corpo['contrato'] ?? null;
        $identificacao = $corpo['identificacao'] ?? null;
        $modo = is_string($corpo['modo'] ?? null) ? ModoDosDocumentosFinblue::tryFrom($corpo['modo']) : null;
        if (!is_bool($contrato) || !is_bool($identificacao) || $modo === null) {
            return null;
        }

        return new self($contrato, $identificacao, $modo);
    }
}
