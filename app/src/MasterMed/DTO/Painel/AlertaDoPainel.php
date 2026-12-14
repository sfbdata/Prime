<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/** Um item de "Precisa da sua atenção" (spec master-med seção 6). */
final readonly class AlertaDoPainel
{
    public const TIPO_QUESTIONARIO = 'a1';
    public const TIPO_SEM_RQE = 'a2';
    public const TIPO_SITE_RETIDO = 'a3';
    public const TIPO_CHAMADO = 'a4';

    /**
     * @param list<string> $motivos motivos do site já traduzidos (só no A3)
     */
    public function __construct(
        public string $tipo,
        public string $icone,
        /** Aba para onde o clique leva. */
        public string $destino,
        public ?string $nomeDoMedico,
        public ?int $questionario = null,
        public array $motivos = [],
        /** Só no A4: o assunto do chamado (o único texto dele que vem do Med) e a situação (valor de `SituacaoDoChamado`). */
        public ?string $assunto = null,
        public ?string $situacao = null,
    ) {
    }
}
