<?php

declare(strict_types=1);

namespace App\Voto\Enum;

use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Por que o e-mail com o link não saiu, em palavras fixas que cabem no histórico. Nunca leva a resposta do servidor: ela
 * pode citar o endereço da pessoa.
 */
enum MotivoDaFalhaDoEnvio: string
{
    /** Endereço fora do padrão ou que o servidor não sabe escrever (acento antes do @): não adianta tentar de novo sem corrigir o e-mail. */
    case EnderecoInvalido = 'endereco_invalido';
    /** O servidor respondeu "não" em definitivo (5xx). */
    case Recusada = 'recusada';
    /** O servidor pediu para esperar (4xx): limite de ritmo, caixa ocupada. */
    case Ocupado = 'ocupado';
    /** Não houve resposta que se entenda: conexão, tempo esgotado ou usuário e senha do sistema recusados. */
    case SemConexao = 'sem_conexao';
    /** Erro nosso antes de falar com o servidor, ou falha antiga gravada sem motivo. */
    case Outro = 'outro';

    public static function de(\Throwable $falha): self
    {
        for ($e = $falha; null !== $e; $e = $e->getPrevious()) {
            if ($e instanceof RfcComplianceException || $e instanceof InvalidArgumentException) {
                return self::EnderecoInvalido;
            }
            if ($e instanceof UnexpectedResponseException && $e->getCode() >= 400 && $e->getCode() < 600) {
                return $e->getCode() >= 500 ? self::Recusada : self::Ocupado;
            }
            if ($e instanceof TransportExceptionInterface) {
                return self::SemConexao;
            }
        }

        return self::Outro;
    }
}
