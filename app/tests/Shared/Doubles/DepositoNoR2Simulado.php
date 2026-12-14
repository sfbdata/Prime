<?php

declare(strict_types=1);

namespace App\Tests\Shared\Doubles;

use App\Shared\EspelhoRemoto\R2\ClienteR2;
use App\Shared\EspelhoRemoto\R2\DepositoDeBackupR2;

/** O depósito de backups de verdade falando com um {@see S3Simulado}: o teste vê as chaves e as requisições. */
final class DepositoNoR2Simulado
{
    public static function com(S3Simulado $s3, int $tamanhoDoBloco = 4): DepositoDeBackupR2
    {
        return new DepositoDeBackupR2(
            new PausaSemEspera(),
            $s3->endpoint,
            $s3->bucket,
            $s3->chaveDeAcesso,
            'segredo-de-teste',
            cliente: ClienteR2::criar($s3->endpoint, $s3->chaveDeAcesso, 'segredo-de-teste', $s3->cliente()),
            tamanhoDoBloco: $tamanhoDoBloco,
        );
    }

    /** Sem as variáveis: o ZIP fica no disco. */
    public static function desligado(): DepositoDeBackupR2
    {
        return new DepositoDeBackupR2(new PausaSemEspera());
    }
}
