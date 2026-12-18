<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Importacao\PlanoDaImportacao;

/**
 * O que a importação da planilha gravou: contatos criados (`importados`), os que já existiam no escritório pelo
 * telefone, as linhas inválidas (até 50, com o número e o motivo; `totalDeInvalidos` conta todas), os consentimentos
 * registrados, os que tinham pedido para sair e continuam fora, e as linhas com etiqueta (ainda não usada, PR 2.3).
 */
final readonly class ResultadoDaImportacao
{
    /** @param list<array{linha: int, motivo: string}> $invalidos */
    public function __construct(
        public int $importados,
        public int $jaExistiam,
        public array $invalidos,
        public int $totalDeInvalidos,
        public int $consentimentosRegistrados,
        public int $descadastrosMantidos,
        public int $etiquetasNaoUsadas,
    ) {
    }

    public static function doPlano(PlanoDaImportacao $plano): self
    {
        return new self(
            $plano->novos(),
            $plano->jaExistiam(),
            $plano->invalidosListados(),
            \count($plano->invalidos),
            $plano->consentimentos(),
            $plano->descadastrosMantidos(),
            $plano->etiquetas,
        );
    }
}
