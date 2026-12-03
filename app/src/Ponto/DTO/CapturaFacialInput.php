<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/**
 * A captura da câmera para o cadastro facial (M19.1): os quadros JPEG (bytes, sem base64) e o lado do desafio que o
 * SERVIDOR sorteou e consumiu da sessão. A pessoa e o escritório são os da sessão. Os quadros não são guardados,
 * nem em log.
 */
final class CapturaFacialInput
{
    /** @param list<string> $quadrosJpeg */
    public function __construct(
        public readonly User $pessoa,
        public readonly Tenant $escritorio,
        public readonly string $lado,
        #[\SensitiveParameter] public readonly array $quadrosJpeg,
    ) {
    }
}
