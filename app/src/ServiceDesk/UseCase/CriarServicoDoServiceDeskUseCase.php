<?php

declare(strict_types=1);

namespace App\ServiceDesk\UseCase;

use App\ServiceDesk\Entity\ServicoDoServiceDesk;
use App\ServiceDesk\Enum\CobradoPor;
use App\ServiceDesk\Repository\ServicoDoServiceDeskRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Psr\Clock\ClockInterface;

/**
 * "Novo serviço" do cartão "Serviços e valores": nasce no fim da lista, com valor zero, cobrado por serviço fechado e
 * FORA da oferta (o Master dá o nome e o valor e só então oferece). Auditado no escopo de plataforma.
 */
final class CriarServicoDoServiceDeskUseCase
{
    public const NOME_INICIAL = 'Novo serviço';

    public function __construct(
        private readonly ServicoDoServiceDeskRepository $servicos,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(): ServicoDoServiceDesk
    {
        return $this->escopoDePlataforma->executar(function (): ServicoDoServiceDesk {
            $servico = new ServicoDoServiceDesk(self::NOME_INICIAL, 0, CobradoPor::Servico, false, $this->servicos->proximaOrdem(), $this->relogio->now());
            $this->servicos->salvar($servico, flush: true);

            return $servico;
        });
    }
}
