<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/**
 * O estado do último pedido de suspender, reativar ou excluir da conta, para a linha da aba Contas (spec master-med 7.3).
 * Nunca traz o conteúdo cifrado da ordem: só o estado e, na recusa, o motivo já traduzido.
 */
final readonly class PedidoDaContaDoPainel
{
    public const NENHUM = 'nenhum';
    public const AGUARDANDO = 'aguardando';
    public const RECUSADO = 'recusado';
    public const SEM_RESPOSTA = 'sem_resposta';

    public function __construct(
        public string $estado = self::NENHUM,
        public ?string $motivo = null,
    ) {
    }

    /** Há ordem aberta: as ações de ordem da conta ficam desligadas. */
    public function aguardando(): bool
    {
        return $this->estado === self::AGUARDANDO;
    }
}
