<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/** A etiqueta ou a resposta rápida não existe no escritório: a rota responde 404, sem dizer se existe em outro. */
final class ItemNaoEncontradoNoWhatsapp extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('whatsapp.recusa.nao_encontrado');
    }
}
