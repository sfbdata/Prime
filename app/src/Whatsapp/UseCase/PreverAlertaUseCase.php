<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ModeloDeAlerta;
use App\Whatsapp\Exception\AlertaRecusado;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TextoDoAlerta;

/** A "Prévia" da aba Alerta (F121): o texto com as variáveis trocadas pelo cliente de exemplo. Só do primário (§5). */
final readonly class PreverAlertaUseCase
{
    public function __construct(private PrimarioDoWhatsapp $primario)
    {
    }

    public function executar(User $usuario, Tenant $tenant, string $texto): string
    {
        if (!$this->primario->ehPrimario($usuario, $tenant)) {
            throw AlertaRecusado::soPrimario();
        }
        if (mb_strlen($texto) > ModeloDeAlerta::TEXTO_MAXIMO) {
            throw AlertaRecusado::textoLongo();
        }

        return TextoDoAlerta::previa($texto);
    }
}
