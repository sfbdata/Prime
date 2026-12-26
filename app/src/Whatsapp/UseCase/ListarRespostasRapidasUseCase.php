<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\RespostaRapidaOutput;
use App\Whatsapp\Entity\RespostaRapidaDoWhatsapp;
use App\Whatsapp\Repository\RespostaRapidaDoWhatsappRepository;

/** As respostas rápidas do escritório (B9: todos usam), para o modal e a lista do atalho `/` na caixa de texto. */
final readonly class ListarRespostasRapidasUseCase
{
    public function __construct(private RespostaRapidaDoWhatsappRepository $respostas)
    {
    }

    /** @return list<RespostaRapidaOutput> */
    public function executar(Tenant $tenant): array
    {
        return array_map(
            static fn (RespostaRapidaDoWhatsapp $r): RespostaRapidaOutput => RespostaRapidaOutput::daResposta($r),
            $this->respostas->doEscritorioEmOrdem($tenant),
        );
    }
}
