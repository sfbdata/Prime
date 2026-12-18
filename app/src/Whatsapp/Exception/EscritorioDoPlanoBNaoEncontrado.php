<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/** O Master pediu o plano B de um escritório que não existe, está suspenso ou foi excluído. Vira 404. */
final class EscritorioDoPlanoBNaoEncontrado extends \RuntimeException
{
    public const CHAVE = 'whatsapp.conexao.recusa.escritorio_nao_encontrado';

    public function __construct()
    {
        parent::__construct(self::CHAVE);
    }
}
