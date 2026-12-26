<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * O WhatsApp não está ao alcance desta pessoa neste escritório para a IA (PR 2.7 e 2.8): a chave `whatsapp` do Master
 * está desligada, o escritório não foi liberado, falta `modules.whatsapp.view` ou o acesso vem só do papel de Master
 * (B5). A mensagem não diz qual das travas faltou.
 */
final class WhatsappForaDoAlcance extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('O WhatsApp não está disponível para você neste escritório.');
    }
}
