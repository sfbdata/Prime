<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/**
 * As pautas como a etapa 1 do assistente as envia (desenho 18: "1ª pauta", "Outras pautas da mesma assembleia" e
 * "Descrição"). `novas`: os nomes digitados nas linhas sem pauta gravada (em branco é ignorado); `titulos`: o nome de cada
 * pauta já gravada, pelo id; `remover`: ids tirados pela lixeira. `descricao` é só da 1ª pauta (as
 * outras copiam as regras, nunca a descrição); nula = o formulário não tinha o campo (não muda nada).
 */
final readonly class PautasDaEtapa1Input
{
    /**
     * @param list<string>       $novas
     * @param array<int, string> $titulos
     * @param list<int>          $remover
     */
    public function __construct(
        public array $novas = [],
        public array $titulos = [],
        public array $remover = [],
        public ?string $descricao = null,
    ) {
    }

    /** @return list<string> os nomes preenchidos, sem espaços nas pontas */
    public function novasPreenchidas(): array
    {
        return array_values(array_filter(array_map('trim', $this->novas), static fn (string $nome): bool => '' !== $nome));
    }
}
