<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\EtiquetaOutput;
use App\Whatsapp\Entity\EtiquetaDoWhatsapp;
use App\Whatsapp\Repository\EtiquetaDoWhatsappRepository;

/** As etiquetas do escritório, em ordem alfabética (modal "Etiquetas da conversa" e filtro da lista). */
final readonly class ListarEtiquetasUseCase
{
    public function __construct(private EtiquetaDoWhatsappRepository $etiquetas)
    {
    }

    /** @return list<EtiquetaOutput> */
    public function executar(Tenant $tenant): array
    {
        return array_map(
            static fn (EtiquetaDoWhatsapp $e): EtiquetaOutput => EtiquetaOutput::daEtiqueta($e),
            $this->etiquetas->doEscritorioEmOrdem($tenant),
        );
    }
}
