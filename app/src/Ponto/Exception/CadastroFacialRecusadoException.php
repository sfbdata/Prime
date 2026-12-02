<?php

declare(strict_types=1);

namespace App\Ponto\Exception;

/**
 * O cadastro facial da própria pessoa não pode mudar (M19.1): sem o módulo do ponto no escritório (403); com a facial
 * desligada (pelo Master ou pelo escritório), sem a autorização antes do template, com o template já gravado ou sem as
 * falhas que o "Registrar sem facial" pede (422); com o cofre sem chave, o motor sem configuração ou fora do ar (503).
 * A mensagem é escrita para quem está na tela; nada muda.
 */
final class CadastroFacialRecusadoException extends RecusaDoPonto
{
    /** Sem o módulo do ponto no escritório da sessão: 403. */
    public const SEM_MODULO = 'sem_modulo';

    /** A facial não vale no escritório (Master ou escritório desligado): 422. */
    public const DESLIGADA = 'desligada';

    /** O template só entra depois da autorização: 422. */
    public const SEM_AUTORIZACAO = 'sem_autorizacao';

    /** O cofre do template sem a `PONTO_FACIAL_CHAVE`, o motor sem configuração ou fora do ar: 503. */
    public const INDISPONIVEL = 'indisponivel';

    /** A captura pela câmera só cria o template de quem ainda não tem um: 422. */
    public const JA_CADASTRADO = 'ja_cadastrado';

    /** "Registrar sem facial" só depois das falhas seguidas que a tela exige: 422. */
    public const SEM_FALHAS = 'sem_falhas';

    public const RECUSA_SEM_MODULO = 'Você não tem acesso ao ponto neste escritório.';
    public const RECUSA_DESLIGADA = 'O reconhecimento facial não está ativo neste escritório.';
    public const RECUSA_SEM_AUTORIZACAO = 'Autorize o uso do reconhecimento facial antes do cadastro.';
    public const RECUSA_INDISPONIVEL = 'O reconhecimento facial está indisponível no momento. Registre o ponto pelo sistema.';

    public const RECUSA_JA_CADASTRADO = 'Você já tem o cadastro facial.';
    public const RECUSA_SEM_FALHAS = 'O registro sem facial só vale depois de falhas seguidas na conferência.';

    public const CHAVE_DA_RECUSA = [
        self::RECUSA_SEM_MODULO => 'ponto_servidor.recusa.facial.sem_modulo',
        self::RECUSA_DESLIGADA => 'ponto_servidor.recusa.facial.desligada',
        self::RECUSA_SEM_AUTORIZACAO => 'ponto_servidor.recusa.facial.sem_autorizacao',
        self::RECUSA_INDISPONIVEL => 'ponto_servidor.recusa.facial.indisponivel',
        self::RECUSA_JA_CADASTRADO => 'ponto_servidor.recusa.facial.ja_cadastrado',
        self::RECUSA_SEM_FALHAS => 'ponto_servidor.recusa.facial.sem_falhas',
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

    public static function jaCadastrado(): self
    {
        return new self(self::JA_CADASTRADO, self::RECUSA_JA_CADASTRADO);
    }

    public static function semFalhas(): self
    {
        return new self(self::SEM_FALHAS, self::RECUSA_SEM_FALHAS);
    }
}
