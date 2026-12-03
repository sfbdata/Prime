<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * CPF com dígito verificador (conta em {@see \App\Shared\Service\DigitoVerificador}). Vazio passa. `inicial`: o valor
 * que o registro já tinha; se o texto não mudou (só os dígitos), não valida, para um cadastro antigo com número errado
 * não travar a edição dos outros campos.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class Cpf extends Constraint
{
    public string $message = 'CPF inválido. Confira os números.';

    public function __construct(
        public ?string $inicial = null,
        ?string $message = null,
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct(null, $groups, $payload);
        $this->message = $message ?? $this->message;
    }
}
