<?php

declare(strict_types=1);

namespace App\Ponto\Exception;

/**
 * A chave "Assinatura da folha com selfie e localização" da aba Jornada não gravou (spec ponto-folha-code128-e-selfie,
 * M16.1, §5): o Master não liberou a função, ou a pessoa não tem versão da jornada valendo hoje nem agendada para guardar
 * a escolha.
 * O controller devolve com 422, no idioma da requisição (chave em {@see RecusaDoPonto}).
 */
final class AssinaturaComSelfieRecusadaException extends RecusaDoPonto
{
    public const RECUSA_NAO_LIBERADA = 'A assinatura da folha com selfie e localização não está liberada no sistema.';
    public const RECUSA_SEM_JORNADA = 'Para escolher só para esta pessoa, salve antes a jornada personalizada dela. Até lá, vale a escolha do escritório.';

    public const CHAVE_DA_RECUSA = [
        self::RECUSA_NAO_LIBERADA => 'ponto_servidor.recusa.assinatura_com_selfie.nao_liberada',
        self::RECUSA_SEM_JORNADA => 'ponto_servidor.recusa.assinatura_com_selfie.sem_jornada',
    ];
}
