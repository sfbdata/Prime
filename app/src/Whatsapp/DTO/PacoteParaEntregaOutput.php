<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Shared\Armazenamento\ArquivoGeradoParaEntrega;

/** O ZIP do pacote, montado na área temporária e pronto para a entrega (que o apaga depois de enviar). */
final readonly class PacoteParaEntregaOutput
{
    public function __construct(
        public ArquivoGeradoParaEntrega $arquivo,
        public string $nome,
        public int $arquivos,
    ) {
    }
}
