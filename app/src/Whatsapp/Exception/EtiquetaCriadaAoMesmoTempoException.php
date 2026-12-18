<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * Duas pessoas criaram a mesma etiqueta ao mesmo tempo ("+ Criar etiqueta" em duas telas, ou o duplo clique): as duas
 * viram que o nome não existia e o índice único `uniq_whatsapp_etiqueta_nome` recusou a segunda. A transação foi
 * desfeita e o EntityManager fechou; a tela mostra o aviso e, ao abrir de novo as etiquetas, a que ganhou já aparece.
 * Vira 409, como o aceite simultâneo do PR 2.1 ({@see ConexaoDoWhatsappEmAndamentoException}).
 */
final class EtiquetaCriadaAoMesmoTempoException extends \RuntimeException
{
    public function __construct(?\Throwable $anterior = null)
    {
        parent::__construct('whatsapp.recusa.etiqueta_em_andamento', 0, $anterior);
    }
}
