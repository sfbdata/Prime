<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * Dois aceites ao mesmo tempo no mesmo escritório (duplo envio, ou dois primários juntos): os dois viram que não havia
 * conexão e o índice único de `whatsapp_conexao.tenant_id` recusou o segundo. A transação foi desfeita e o
 * EntityManager fechou; quem chama manda a pessoa recarregar a tela, que mostra a conexão que ganhou. Vira 409.
 */
final class ConexaoDoWhatsappEmAndamentoException extends \RuntimeException
{
    public function __construct(?\Throwable $anterior = null)
    {
        parent::__construct('whatsapp.recusa.em_andamento', 0, $anterior);
    }
}
