<?php

namespace App\Validator;

use App\Shared\Service\DigitoVerificador;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

class CnpjValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof Cnpj) {
            throw new UnexpectedTypeException($constraint, Cnpj::class);
        }

        if ($value === null || $value === '') {
            return;
        }

        $texto = (string) $value;
        if ($constraint->inicial !== null && self::semMascara($constraint->inicial) === self::semMascara($texto)) {
            return;
        }

        if (!DigitoVerificador::cnpjValido($texto)) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ value }}', $texto)
                ->addViolation();
        }
    }

    private static function semMascara(string $valor): string
    {
        return strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $valor));
    }
}
