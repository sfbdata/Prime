<?php

declare(strict_types=1);

namespace App\Pasta\DTO;

/**
 * De quais pastas a pessoa pode ver os arquivos, além do cadeado e do acesso restrito (que a consulta aplica sozinha).
 * Vai para dentro do SQL: assim a página, a ordem e o total já contam só o que ela vê.
 */
final readonly class AlcanceDosArquivos
{
    /**
     * @param list<int>|null $somentePastas   o perfil não vê pastas: só estas, liberadas uma a uma ou compartilhadas
     *                                        (null = todas as do escritório)
     * @param list<int>      $semDocumentos   pastas com a aba Documentos oculta para a pessoa
     * @param list<int>      $semFinanceiro   pastas com a aba Financeiro oculta: o contrato de honorários não aparece
     */
    public function __construct(
        public ?array $somentePastas = null,
        public array $semDocumentos = [],
        public array $semFinanceiro = [],
    ) {
    }
}
