<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Importacao\PlanoDaImportacao;

/**
 * O que a importação da planilha vai fazer, antes de gravar (o passo de conferência do desenho 22).
 *
 * `invalidos` traz até 50 linhas (número e motivo); `totalDeInvalidos` conta todas. `consentimentos` é quantos
 * contatos vão ganhar o registro de consentimento; `descadastrosMantidos` é quantos vieram com "sim" mas tinham pedido
 * para sair, e continuam fora. A coluna Etiqueta ainda não é usada (PR 2.3): `etiquetasNaoUsadas` conta as linhas que a
 * trouxeram.
 */
final readonly class PreviaDaImportacao
{
    /** @param list<array{linha: int, motivo: string}> $invalidos */
    public function __construct(
        public int $novos,
        public int $jaExistiam,
        public array $invalidos,
        public int $totalDeInvalidos,
        public int $consentimentos,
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
