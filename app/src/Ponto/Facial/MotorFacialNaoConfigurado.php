<?php

declare(strict_types=1);

namespace App\Ponto\Facial;

/**
 * Sem `PONTO_FACIAL_URL` ou sem `PONTO_FACIAL_TOKEN` (vazios = não configurado): a facial some da tela e a batida segue
 * pelo sistema. Nenhum pedido sai.
 */
final class MotorFacialNaoConfigurado implements MotorFacial
{
    public function configurado(): bool
    {
        return false;
    }

    public function analisar(string $lado, array $quadrosJpeg): ResultadoFacial
    {
        return ResultadoFacial::indisponivel();
    }

    public function pose(string $lado, string $quadroJpeg): PoseDoRosto
    {
        return new PoseDoRosto(ResultadoFacial::MOTIVO_INDISPONIVEL);
    }
}
