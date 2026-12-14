<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/**
 * Uma linha da Central de Notificações (spec master-med 4 regra 13; desenho 21, V.notif): o aviso, para quem vai (hoje só
 * "Todas as contas"), a data de criação e a situação. Tudo o que o Master digitou (escape normal do Twig); nada vem do Med.
 */
final readonly class AvisoDoPainel
{
    public function __construct(
        public int $id,
        public string $titulo,
        /** O texto inteiro, com as quebras de linha, que a linha mostra no `title`. */
        public string $texto,
        public \DateTimeImmutable $criadoEm,
        /** O Med confirmou a publicação: "Enviada". */
        public bool $enviado,
        /** O estado do pedido do Master (sem nunca decifrar a ordem). */
        public PedidoDaContaDoPainel $pedido,
    ) {
    }
}
