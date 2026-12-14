<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\Painel\AlertaDoPainel;
use App\MasterMed\DTO\Painel\PatrociniosDoPainel;
use App\MasterMed\DTO\Painel\PatrocinioDoPainel;
use App\MasterMed\DTO\Painel\PedidoDaContaDoPainel;
use App\MasterMed\Entity\MedPatrocinio;
use App\MasterMed\Enum\AcaoSobreOPatrocinio;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Repository\MedPatrocinioRepository;

/**
 * Monta, só para leitura, a aba Patrocínio e publicidade, a receita do mês corrente (indicador I8, Financeiro e rodapé) e
 * o alerta A5 da Visão geral (spec master-med 4 regras 5 e 17; 6). Uma consulta, sem N+1: o patrocínio já traz o último
 * pedido do Master.
 *
 * Receita do mês corrente = soma do valor mensal dos patrocínios NO AR (o que o Med confirmou) cujo período toca o mês
 * corrente; a mesma conta alimenta os três lugares. A5: no ar com fim de hoje até hoje mais 15 dias, os dois inclusive.
 */
final class MontadorDosPatrociniosDoPainel
{
    /** Quantos dias antes do fim o alerta A5 avisa (D3 da spec). */
    public const DIAS_DO_ALERTA = 15;

    public function __construct(
        private readonly MedPatrocinioRepository $patrocinios,
        private readonly TradutorDosMotivosDaOrdem $motivosDaOrdem,
    ) {
    }

    /**
     * `$mesCorrente` é o mês que o painel já calcula (dia 1, meia-noite, fuso do sistema), o mesmo do custo e dos ajustes.
     */
    public function montar(\DateTimeImmutable $agora, \DateTimeImmutable $mesCorrente): PatrociniosDoPainel
    {
        $agora = InstanteDoMed::noFusoDoSistema($agora);
        $hoje = $agora->setTime(0, 0);
        $todos = $this->patrocinios->todos();

        $receita = 0;
        $alertas = [];
        $linhas = [];
        foreach ($todos as $patrocinio) {
            $linhas[] = $this->linha($patrocinio, $hoje, $agora);
            if ($patrocinio->isNoAr() && $patrocinio->tocaOMes($mesCorrente)) {
                $receita += $patrocinio->getValorMensalCentavos();
            }
            if ($patrocinio->encerraEmAte($hoje, self::DIAS_DO_ALERTA)) {
                $alertas[] = new AlertaDoPainel(AlertaDoPainel::TIPO_PATROCINIO, 'bi-badge-ad', 'pub', null, patrocinador: $patrocinio->getPatrocinador(), fim: $patrocinio->getFim());
            }
        }

        return new PatrociniosDoPainel($linhas, $receita, $alertas);
    }

    private function linha(MedPatrocinio $patrocinio, \DateTimeImmutable $hoje, \DateTimeImmutable $agora): PatrocinioDoPainel
    {
        $selo = $patrocinio->seloEm($hoje);
        $acao = $patrocinio->isNoAr() ? AcaoSobreOPatrocinio::Pausar : AcaoSobreOPatrocinio::Publicar;

        return new PatrocinioDoPainel(
            id: (int) $patrocinio->getId(),
            patrocinador: $patrocinio->getPatrocinador(),
            segmento: $patrocinio->getSegmento(),
            peca: $patrocinio->getPeca(),
            inicio: $patrocinio->getInicio(),
            fim: $patrocinio->getFim(),
            ufs: $patrocinio->getUfs(),
            valorMensalEmCentavos: $patrocinio->getValorMensalCentavos(),
            selo: $selo->value,
            classeDoSelo: $selo->classe(),
            noAr: $patrocinio->isNoAr(),
            acaoCabe: $acao->cabeEm($patrocinio, $hoje),
            pedido: $this->pedido($patrocinio, $hoje, $agora),
            busca: mb_strtolower(implode(' ', [$patrocinio->getPatrocinador(), $patrocinio->getSegmento(), $patrocinio->getPeca()])),
        );
    }

    /**
     * O estado do último pedido do Master sobre o patrocínio: enquanto ele segura o patrocínio
     * ({@see \App\MasterMed\Entity\MedOrdem::seguraOPatrocinio()}) é "aguardando"; recusado e sem resposta (expirou) aparecem
     * até o próximo pedido ou até a ação já não caber; confirmado não mostra nada (o selo já mudou).
     */
    private function pedido(MedPatrocinio $patrocinio, \DateTimeImmutable $hoje, \DateTimeImmutable $agora): PedidoDaContaDoPainel
    {
        $ordem = $patrocinio->getUltimaOrdem();
        if ($ordem === null) {
            return new PedidoDaContaDoPainel();
        }
        if ($ordem->seguraOPatrocinio($agora)) {
            return new PedidoDaContaDoPainel(PedidoDaContaDoPainel::AGUARDANDO);
        }
        $acao = AcaoSobreOPatrocinio::doTipoDaOrdem($ordem->getTipo());
        if ($acao === null || !$acao->cabeEm($patrocinio, $hoje)) {
            return new PedidoDaContaDoPainel();
        }

        return match ($ordem->getEstado()) {
            EstadoDaOrdem::Recusada => new PedidoDaContaDoPainel(PedidoDaContaDoPainel::RECUSADO, $this->motivosDaOrdem->traduzir($ordem->getMotivoDaRecusa(), false, true)),
            EstadoDaOrdem::Confirmada => new PedidoDaContaDoPainel(),
            default => new PedidoDaContaDoPainel(PedidoDaContaDoPainel::SEM_RESPOSTA),
        };
    }
}
