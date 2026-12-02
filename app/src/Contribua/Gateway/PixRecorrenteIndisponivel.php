<?php

declare(strict_types=1);

namespace App\Contribua\Gateway;

/**
 * O gateway não criou a assinatura como Pix recorrente (no Asaas, a conta sem Pix Automático liberado transforma o
 * Pix em boleto). O adaptador tenta desfazer o que criou; a tela oferece o cartão.
 */
final class PixRecorrenteIndisponivel extends \DomainException
{
    public const MENSAGEM = 'O Pix recorrente está indisponível no momento. Use o cartão.';

    public function __construct(
        string $detalhe = '',
        /**
         * A assinatura que o gateway criou fora do Pix e NÃO conseguiu apagar: continua cobrando lá. Quem chama registra e
         * avisa o Master para cancelar no gateway. Null quando já foi apagada.
         */
        public readonly ?string $assinaturaNaoApagada = null,
    ) {
        parent::__construct(self::MENSAGEM . ($detalhe === '' ? '' : ' (' . $detalhe . ')'));
    }
}
