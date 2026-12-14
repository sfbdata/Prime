<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\MasterMed\Entity\MedConta;

/**
 * O que a aplicação de um fato no espelho deixou para o recibo: a conta envolvida (quando achada) e o motivo de não
 * ter aplicado tudo (`mais_velho`, `conta_desconhecida`, `sem_espelho`...), nulo quando aplicou.
 */
final class AplicacaoDoFato
{
    public const MAIS_VELHO = 'mais_velho';
    public const CONTA_DESCONHECIDA = 'conta_desconhecida';
    public const SEM_ESPELHO = 'sem_espelho';
    public const ORDEM_DESCONHECIDA = 'ordem_desconhecida';
    public const ORDEM_ENCERRADA = 'ordem_encerrada';
    public const CONTA_DIVERGENTE = 'conta_divergente';
    public const CHAMADO_DESCONHECIDO = 'chamado_desconhecido';

    public function __construct(
        public readonly ?MedConta $conta,
        public readonly ?string $motivo = null,
    ) {
    }

    public static function aplicado(?MedConta $conta): self
    {
        return new self($conta);
    }

    public static function naoAplicado(?MedConta $conta, string $motivo): self
    {
        return new self($conta, $motivo);
    }
}
