<?php

declare(strict_types=1);

namespace App\Tenant\DTO;

/**
 * O que a tela Colaboradores (desenho 20 VS 30.11.26, pedido M8.1) mostra além da lista dos ativos: os contadores
 * EM HOME OFFICE e SEM PONTO ELETRÔNICO (entre os ativos) e a seção "Desligados".
 */
final class ResumoDosColaboradoresOutput
{
    /** @param list<ColaboradorDesligadoOutput> $desligados */
    public function __construct(
        public readonly int $emHomeOffice,
        public readonly int $semPonto,
        public readonly array $desligados,
    ) {
    }
}
