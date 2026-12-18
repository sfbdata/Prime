<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/** A ação é só do usuário primário do escritório (spec whatsapp-api-oficial-1812, §5; B8 para os modelos). */
final class SomenteOPrimario extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Só o usuário primário do escritório pode fazer isto.');
    }
}
