<?php

declare(strict_types=1);

namespace App\Shared\Validacao;

use App\Shared\Service\ConferenteDeTipoDeArquivo;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class TipoDeArquivoConferidoValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof TipoDeArquivoConferido) {
            throw new UnexpectedTypeException($constraint, TipoDeArquivoConferido::class);
        }

        // Caminho em texto, como o Assert\File aceita; o que não existe o Assert\File já recusou.
        if (\is_string($value) && $value !== '') {
            try {
                $value = new File($value);
            } catch (FileNotFoundException) {
                return;
            }
        }

        // Vazio e upload que falhou ficam com o Assert\File, que já explica o erro.
        if (!$value instanceof File || ($value instanceof UploadedFile && !$value->isValid())) {
            return;
        }

        $nome = $value instanceof UploadedFile ? $value->getClientOriginalName() : $value->getFilename();
        // O conferente recebe o MIME do finfo como veio (ele compara `application/CDFV2` com maiúsculas).
        $mimeDoFinfo = $value->getMimeType() ?? '';
        $provado = strtolower(ConferenteDeTipoDeArquivo::tipoDoArquivo($value->getPathname(), $mimeDoFinfo, $nome));
        $doFinfo = strtolower($mimeDoFinfo);

        // O que o finfo já aceitava continua valendo (ex.: o .pptx que o finfo lê como application/zip, numa lista
        // que tem zip e não tem pptx); o provado pelo conteúdo só soma.
        if (!\in_array($provado, $constraint->tipos, true) && !\in_array($doFinfo, $constraint->tipos, true)) {
            $this->context->buildViolation($constraint->mensagem)->addViolation();
        }
    }
}
