<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/**
 * Ordem do Master fora da lista fechada da API 2 (spec master-med 7.3): tipo desconhecido, conta onde não cabe ou
 * faltando, chave a mais ou a menos em `dados`, valor de tipo ou tamanho errado, ou `dados` acima do teto. Nada é
 * gravado nem enviado. Carrega o código do erro e o NOME do campo, nunca o valor.
 */
final class OrdemInvalida extends \DomainException
{
    public const TIPO_DESCONHECIDO = 'tipo_desconhecido';
    public const CONTA_OBRIGATORIA = 'conta_obrigatoria';
    public const CONTA_PROIBIDA = 'conta_proibida';
    public const CAMPO_DESCONHECIDO = 'campo_desconhecido';
    public const CAMPO_AUSENTE = 'campo_ausente';
    public const VALOR_INVALIDO = 'valor_invalido';
    public const DADOS_GRANDES = 'dados_grandes';

    public function __construct(public readonly string $codigo, public readonly string $campo)
    {
        parent::__construct('Ordem do Med inválida: ' . $codigo);
    }

    /** O nome do campo só quando tem cara de nome de campo (letras, dígitos e `_`, até 40); senão `ilegivel`. */
    public function campoSeguro(): string
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/D', $this->campo) === 1 ? $this->campo : 'ilegivel';
    }
}
