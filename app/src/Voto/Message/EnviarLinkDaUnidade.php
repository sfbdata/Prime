<?php

declare(strict_types=1);

namespace App\Voto\Message;

/**
 * Pede o envio do link de votação a UMA unidade, no "Enviar links por e-mail" (uma mensagem por unidade). Vai para a
 * fila `comercial`, a dos e-mails. Leva só ids, vindos do dispatch do UseCase (nunca de fora): o escritório da linha é
 * conferido no worker. Nada de nome, e-mail, link nem token da unidade: o link sai da semente que a unidade tem na hora.
 */
final class EnviarLinkDaUnidade
{
    public function __construct(
        public readonly int $unidadeId,
        public readonly int $tenantId,
        public readonly int $assembleiaId,
        /** Quem clicou em "Enviar links por e-mail" (para o histórico). */
        public readonly ?int $solicitanteId = null,
    ) {
    }
}
