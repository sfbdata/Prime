<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/**
 * O cadastro do patrocínio não pode seguir (spec master-med 4, regra 17): algum campo da janela "Novo patrocínio" está fora
 * do que se aceita. Nada é gravado.
 */
final class CadastroDePatrocinioRecusado extends \DomainException
{
    public const PATROCINADOR_INVALIDO = 'patrocinador_invalido';
    public const SEGMENTO_INVALIDO = 'segmento_invalido';
    public const PECA_INVALIDA = 'peca_invalida';
    public const VALOR_INVALIDO = 'valor_invalido';
    public const INICIO_INVALIDO = 'inicio_invalido';
    public const FIM_INVALIDO = 'fim_invalido';
    public const FIM_ANTES_DO_INICIO = 'fim_antes_do_inicio';
    public const FIM_NO_PASSADO = 'fim_no_passado';
    public const UFS_INVALIDAS = 'ufs_invalidas';

    public function __construct(public readonly string $codigo)
    {
        parent::__construct('Cadastro de patrocínio recusado: ' . $codigo);
    }
}
