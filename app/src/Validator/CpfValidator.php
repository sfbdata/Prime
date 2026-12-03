<?php

declare(strict_types=1);

namespace App\Validator;

use App\Shared\Service\DigitoVerificador;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class CpfValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof Cpf) {
            throw new UnexpectedTypeException($constraint, Cpf::class);
        }

        if ($value === null || $value === '') {
            return;
        }

        $texto = (string) $value;
        if ($constraint->inicial !== null && DigitoVerificador::digitos($constraint->inicial) === DigitoVerificador::digitos($texto)) {
            return;
        }

        if (!DigitoVerificador::cpfValido($texto)) {
            $this->context->buildViolation($constraint->message)->addViolation();
        }
    }
}
