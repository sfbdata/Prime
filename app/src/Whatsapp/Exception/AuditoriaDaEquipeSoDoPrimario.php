<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/** O colaborador pediu a auditoria da equipe; só o primário a vê (spec §5): 403. */
final class AuditoriaDaEquipeSoDoPrimario extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('whatsapp.auditoria.erro.so_primario');
    }
}
