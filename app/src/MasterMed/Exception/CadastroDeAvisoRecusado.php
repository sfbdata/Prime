<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/**
 * O cadastro do aviso não pode seguir (spec master-med 4, regra 13): algum campo da janela "Novo aviso" está fora do que se
 * aceita, o Med não está conectado ou o mesmo aviso acabou de ser pedido. Nada é gravado.
 */
final class CadastroDeAvisoRecusado extends \DomainException
{
    public const TITULO_INVALIDO = 'titulo_invalido';
    public const TEXTO_INVALIDO = 'texto_invalido';
    public const EXPIRA_INVALIDA = 'expira_invalida';
    public const EXPIRA_ATE_HOJE = 'expira_ate_hoje';
    public const MED_NAO_CONECTADO = 'med_nao_conectado';
    public const REPETIDO = 'repetido';

    public function __construct(public readonly string $codigo)
    {
        parent::__construct('Cadastro de aviso recusado: ' . $codigo);
    }
}
