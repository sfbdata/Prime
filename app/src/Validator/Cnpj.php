<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * CNPJ com dígito verificador (numérico ou alfanumérico, conta em {@see \App\Shared\Service\DigitoVerificador}).
 * Vazio passa (o "obrigatório" é de outra regra). `inicial`: o valor que o registro já tinha; se o texto não mudou
 * (só os dígitos), não valida, para um cadastro antigo com número errado não travar a edição dos outros campos.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
class Cnpj extends Constraint
{
    public string $message = 'O CNPJ "{{ value }}" é inválido.';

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
