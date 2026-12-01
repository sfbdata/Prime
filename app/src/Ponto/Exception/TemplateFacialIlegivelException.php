<?php

declare(strict_types=1);

namespace App\Ponto\Exception;

/**
 * O template facial guardado não abre (M19.1): cabeçalho, versão, dono (escritório e pessoa), byte ou chave que não
 * conferem. A mensagem não traz nada do template.
 */
final class TemplateFacialIlegivelException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('O template facial não abre com esta chave, este escritório e esta pessoa.');
    }
}
