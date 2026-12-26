<?php

declare(strict_types=1);

namespace App\Shared\Validacao;

use Symfony\Component\Validator\Constraint;

/**
 * O tipo do arquivo enviado está na lista, conferido pelo conteúdo.
 *
 * Substitui o `mimeTypes` do `Assert\File`, que confia só no finfo: ele lê como `application/octet-stream` o .docx com
 * `docProps/` antes de `word/` e o PDF com bytes antes do `%PDF-`, e o arquivo legítimo era recusado. Aqui o tipo sai
 * de {@see \App\Shared\Service\ConferenteDeTipoDeArquivo}, que só aceita o genérico quando o conteúdo prova a
 * extensão do nome. Tamanho e upload com erro continuam com o `Assert\File`: use os dois, nesta ordem, num
 * `Assert\Sequentially`.
 */
final class TipoDeArquivoConferido extends Constraint
{
    /**
     * @param list<string> $tipos tipos aceitos, como no `mimeTypes` do `Assert\File` (sem curinga)
     */
    public function __construct(
        public array $tipos,
        public string $mensagem,
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct(null, $groups, $payload);
    }
}
