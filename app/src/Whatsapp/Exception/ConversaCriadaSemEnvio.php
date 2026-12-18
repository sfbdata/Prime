<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * A conversa nova foi criada, mas o primeiro modelo não saiu (a guarda de envio ou a validação do modelo recusou). A
 * conversa fica, com a pessoa como responsável, e a tela a abre para tentar de novo. A mensagem é a da recusa; o
 * motivo original está em `getPrevious()`.
 */
final class ConversaCriadaSemEnvio extends \RuntimeException
{
    public function __construct(public readonly int $conversaId, EnvioRecusado|PedidoRecusadoNoWhatsapp $recusa)
    {
        parent::__construct($recusa->getMessage(), 0, $recusa);
    }
}
