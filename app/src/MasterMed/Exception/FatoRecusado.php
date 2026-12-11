<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/**
 * Fato do Med fora do contrato (spec master-med 8): a mensagem inteira é recusada com 422. Carrega o código do erro e
 * o NOME do campo, nunca o valor.
 */
final class FatoRecusado extends \RuntimeException
{
    public const CORPO_INVALIDO = 'corpo_invalido';
    public const VERSAO_INVALIDA = 'versao_invalida';
    public const TIPO_DESCONHECIDO = 'tipo_desconhecido';
    public const CAMPO_PROIBIDO = 'campo_proibido';
    public const CAMPO_DESCONHECIDO = 'campo_desconhecido';
    public const CAMPO_AUSENTE = 'campo_ausente';
    public const VALOR_INVALIDO = 'valor_invalido';

    public function __construct(public readonly string $codigo, public readonly string $campo)
    {
        parent::__construct('Fato do Med recusado: ' . $codigo);
    }

    /**
     * O nome do campo para o recibo, o registro e a resposta: só quando tem cara de nome de campo (letras, dígitos e
     * `_`, até 40); senão `ilegivel`. Uma chave inventada nunca leva um valor para fora.
     */
    public function campoSeguro(): string
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/D', $this->campo) === 1 ? $this->campo : 'ilegivel';
    }
}
