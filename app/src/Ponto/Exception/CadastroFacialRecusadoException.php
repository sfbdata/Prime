<?php

declare(strict_types=1);

namespace App\Ponto\Exception;

/**
 * O cadastro facial da própria pessoa não pode mudar (M19.1): sem o módulo do ponto no escritório (403), com a facial
 * desligada (pelo Master ou pelo escritório), sem a autorização antes do template, ou com o cofre sem chave (422). A
 * mensagem é escrita para quem está na tela; nada muda.
 */
final class CadastroFacialRecusadoException extends RecusaDoPonto
{
    /** Sem o módulo do ponto no escritório da sessão: 403. */
    public const SEM_MODULO = 'sem_modulo';

    /** A facial não vale no escritório (Master ou escritório desligado): 422. */
    public const DESLIGADA = 'desligada';

    /** O template só entra depois da autorização: 422. */
    public const SEM_AUTORIZACAO = 'sem_autorizacao';

    /** O cofre do template sem a `PONTO_FACIAL_CHAVE`: 422. */
    public const INDISPONIVEL = 'indisponivel';

    public const RECUSA_SEM_MODULO = 'Você não tem acesso ao ponto neste escritório.';
    public const RECUSA_DESLIGADA = 'O reconhecimento facial não está ativo neste escritório.';
    public const RECUSA_SEM_AUTORIZACAO = 'Autorize o uso do reconhecimento facial antes do cadastro.';
    public const RECUSA_INDISPONIVEL = 'O reconhecimento facial está indisponível no momento. Registre o ponto pelo sistema.';

    public const CHAVE_DA_RECUSA = [
        self::RECUSA_SEM_MODULO => 'ponto_servidor.recusa.facial.sem_modulo',
        self::RECUSA_DESLIGADA => 'ponto_servidor.recusa.facial.desligada',
        self::RECUSA_SEM_AUTORIZACAO => 'ponto_servidor.recusa.facial.sem_autorizacao',
        self::RECUSA_INDISPONIVEL => 'ponto_servidor.recusa.facial.indisponivel',
    ];

    private function __construct(public readonly string $motivo, string $recusa)
    {
        parent::__construct($recusa);
    }

    public static function semModulo(): self
    {
        return new self(self::SEM_MODULO, self::RECUSA_SEM_MODULO);
    }

    public static function desligada(): self
    {
        return new self(self::DESLIGADA, self::RECUSA_DESLIGADA);
    }

    public static function semAutorizacao(): self
    {
        return new self(self::SEM_AUTORIZACAO, self::RECUSA_SEM_AUTORIZACAO);
    }

    public static function indisponivel(): self
    {
        return new self(self::INDISPONIVEL, self::RECUSA_INDISPONIVEL);
    }
}
