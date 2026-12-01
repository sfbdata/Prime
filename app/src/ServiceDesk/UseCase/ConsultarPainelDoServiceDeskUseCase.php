<?php

declare(strict_types=1);

namespace App\ServiceDesk\UseCase;

use App\Master\Repository\ConfiguracaoGlobalRepository;
use App\ServiceDesk\DTO\PainelDoServiceDeskOutput;
use App\ServiceDesk\DTO\ServicoDoServiceDeskOutput;
use App\ServiceDesk\Enum\ChaveDaCobranca;
use App\ServiceDesk\Repository\ServicoDoServiceDeskRepository;

/**
 * Monta o estado da aba Service Desk do Financeiro do Master: as cinco chaves (com o padrão onde o Master ainda não
 * gravou: só "cobrar" desligada) e os serviços na ordem da tela. Só leitura; quem chama garante que é Master.
 */
final class ConsultarPainelDoServiceDeskUseCase
{
    public function __construct(
        private readonly ConfiguracaoGlobalRepository $configuracoes,
        private readonly ServicoDoServiceDeskRepository $servicos,
    ) {
    }

    public function executar(): PainelDoServiceDeskOutput
    {
        $linha = $this->configuracoes->buscarUnica();
        $chaves = [];
        foreach (ChaveDaCobranca::cases() as $chave) {
            $chaves[$chave->value] = $linha?->getCobrancaDoServiceDesk($chave->value) ?? $chave->padrao();
        }

        return new PainelDoServiceDeskOutput(
            $chaves,
            array_map(ServicoDoServiceDeskOutput::daEntidade(...), $this->servicos->listar()),
        );
    }
}
