<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\Entity\Auth\User;

/**
 * O que o Master mandou no formulário das Configurações globais, ainda em texto (o UseCase confere cada valor contra a
 * lista fechada). Domínio vazio mantém o vigente (desenho 21, L695-703).
 */
final class SalvarConfiguracaoInput
{
    public function __construct(
        public readonly string $dominio,
        public readonly string $modelo,
        public readonly string $armazenamentoEmGb,
        public readonly string $usuariosPorConta,
        public readonly string $agenda,
        public readonly ?bool $exigeQuestionario,
        public readonly ?bool $exigeConferenciaDeCrm,
        public readonly User $salvaPor,
    ) {
    }
}
