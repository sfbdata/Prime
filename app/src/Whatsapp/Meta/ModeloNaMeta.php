<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

/**
 * Um modelo como a Meta o devolve na lista (`GET /{waba_id}/message_templates`), já lido: o corpo é o texto do
 * componente `BODY`, e os componentes vão inteiros para a prévia e o envio.
 */
final readonly class ModeloNaMeta
{
    /** @param array<mixed> $componentes */
    public function __construct(
        public string $metaId,
        public string $nome,
        public string $idioma,
        public string $categoria,
        public string $situacao,
        public ?string $qualidade,
        public string $corpo,
        public array $componentes,
        public ?string $motivoDaRejeicao,
    ) {
    }
}
