<?php

declare(strict_types=1);

namespace App\ServiceDesk\UseCase;

use App\ServiceDesk\DTO\AlterarServicoDoServiceDeskInput;
use App\ServiceDesk\Entity\ServicoDoServiceDesk;
use App\ServiceDesk\Exception\ServicoDoServiceDeskNaoEncontrado;
use App\ServiceDesk\Exception\ServicoDoServiceDeskRecusado;
use App\ServiceDesk\Repository\ServicoDoServiceDeskRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Psr\Clock\ClockInterface;

/**
 * Muda nome, valor, unidade de cobrança e/ou oferta de um serviço. Só o que veio no pedido muda; nome em branco
 * mantém o anterior (como o desenho). Confere tudo ANTES de tocar na entidade: pedido recusado não grava nada pela
 * metade. Auditado no escopo de plataforma.
 */
final class AlterarServicoDoServiceDeskUseCase
{
    public function __construct(
        private readonly ServicoDoServiceDeskRepository $servicos,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly ClockInterface $relogio,
    ) {
    }

    /**
     * @throws ServicoDoServiceDeskNaoEncontrado
     * @throws ServicoDoServiceDeskRecusado nome longo demais ou valor fora da faixa
     */
    public function executar(AlterarServicoDoServiceDeskInput $input): ServicoDoServiceDesk
    {
        $servico = $this->servicos->buscar($input->id) ?? throw new ServicoDoServiceDeskNaoEncontrado();
        $nome = null === $input->nome ? null : trim($input->nome);
        if (null !== $nome && mb_strlen($nome) > ServicoDoServiceDesk::NOME_MAXIMO) {
            throw new ServicoDoServiceDeskRecusado('nome_longo');
        }
        if (null !== $input->valorCentavos && ($input->valorCentavos < 0 || $input->valorCentavos > ServicoDoServiceDesk::VALOR_MAXIMO_CENTAVOS)) {
            throw new ServicoDoServiceDeskRecusado('valor_invalido');
        }

        $agora = $this->relogio->now();
        $this->escopoDePlataforma->executar(function () use ($servico, $input, $nome, $agora): void {
            null !== $nome && $servico->renomear($nome, $agora);
            null !== $input->valorCentavos && $servico->alterarValor($input->valorCentavos, $agora);
            null !== $input->cobradoPor && $servico->alterarCobradoPor($input->cobradoPor, $agora);
            null !== $input->ofertado && $servico->definirOfertado($input->ofertado, $agora);
            $this->servicos->salvar($servico, flush: true);
        });

        return $servico;
    }
}
