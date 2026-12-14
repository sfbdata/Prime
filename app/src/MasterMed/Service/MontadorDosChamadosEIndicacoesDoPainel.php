<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\Painel\AlertaDoPainel;
use App\MasterMed\DTO\Painel\ChamadoDoPainel;
use App\MasterMed\DTO\Painel\IndicacaoDoPainel;
use App\MasterMed\DTO\Painel\PedidoDaContaDoPainel;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Entity\MedIndicacao;
use App\MasterMed\Enum\AcaoSobreOChamado;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\SituacaoDoChamado;
use App\MasterMed\Repository\MedChamadoRepository;
use App\MasterMed\Repository\MedIndicacaoRepository;

/**
 * Monta, só para leitura, o que as abas Chamados e orçamentos e Indicações do Med mostram, o alerta A4 da Visão geral e
 * os ajustes aprovados do mês do Financeiro (spec master-med 4 regras 5, 10 e 11; 6). Universo: conta "viva" (ativa,
 * em teste ou suspensa). Uma consulta por assunto, sem N+1: o chamado já traz a conta e o último pedido do Master.
 *
 * O assunto do chamado e o nome do indicado são os únicos textos que chegam do Med; vão para a tela com o escape
 * normal do Twig e nunca para log nem para a trilha de auditoria.
 */
final class MontadorDosChamadosEIndicacoesDoPainel
{
    /** O que a janela do orçamento mostra quando o chamado ainda não tem orçamento. */
    public const HORAS_SUGERIDAS = '4';
    public const VALOR_DA_HORA_SUGERIDO = '180,00';

    public function __construct(
        private readonly MedChamadoRepository $chamados,
        private readonly MedIndicacaoRepository $indicacoes,
        private readonly TradutorDosMotivosDaOrdem $motivosDaOrdem,
    ) {
    }

    /**
     * Os chamados não concluídos de conta viva, do mais novo para o mais antigo.
     *
     * @return list<ChamadoDoPainel>
     */
    public function chamados(\DateTimeImmutable $agora): array
    {
        return array_map(fn (MedChamado $chamado): ChamadoDoPainel => $this->linhaDoChamado($chamado, $agora), $this->chamados->naoConcluidosDeContasVivas());
    }

    /**
     * Um A4 por chamado aguardando orçamento ou com orçamento enviado, na ordem da lista.
     *
     * @param list<ChamadoDoPainel> $chamados
     *
     * @return list<AlertaDoPainel>
     */
    public function alertasDosChamados(array $chamados): array
    {
        $alertas = [];
        foreach ($chamados as $chamado) {
            if (SituacaoDoChamado::from($chamado->situacao)->pedeAtencaoDoMaster()) {
                $alertas[] = new AlertaDoPainel(AlertaDoPainel::TIPO_CHAMADO, 'bi-headset', 'sd', $chamado->nomeDoMedico, assunto: $chamado->assunto, situacao: $chamado->situacao);
            }
        }

        return $alertas;
    }

    /** @return list<IndicacaoDoPainel> */
    public function indicacoes(): array
    {
        return array_map(
            static fn (MedIndicacao $i): IndicacaoDoPainel => new IndicacaoDoPainel($i->getConta()->getNomeDoMedico(), $i->getNomeDoIndicado(), $i->getData(), $i->getSituacao()->value),
            $this->indicacoes->deContasVivas(),
        );
    }

    /**
     * Os orçamentos aceitos no mês corrente (fuso do sistema), concluídos ou não, por conta viva.
     *
     * @return array<int, float> id interno da conta => centavos
     */
    public function ajustesDoMesPorConta(\DateTimeImmutable $mesCorrente): array
    {
        return $this->chamados->ajustesAprovadosPorContaViva($mesCorrente, $mesCorrente->modify('+1 month'));
    }

    private function linhaDoChamado(MedChamado $chamado, \DateTimeImmutable $agora): ChamadoDoPainel
    {
        $nome = $chamado->getConta()->getNomeDoMedico();
        $minutos = $chamado->getMinutos();
        $temOrcamento = $chamado->temOrcamento();

        return new ChamadoDoPainel(
            idNoMed: $chamado->getIdNoMed(),
            assunto: $chamado->getAssunto(),
            nomeDoMedico: $nome,
            tipo: $chamado->getTipo()->value,
            abertoEm: $chamado->getAbertoEm(),
            situacao: $chamado->getSituacao()->value,
            horas: $temOrcamento ? round((float) $minutos / 60, 2) : null,
            valorDaHoraCentavos: $temOrcamento ? $chamado->getValorDaHoraCentavos() : null,
            valorEmCentavos: $chamado->valorDoOrcamentoEmCentavos(),
            podeOrcar: AcaoSobreOChamado::Orcar->cabeEm($chamado),
            horasNaJanela: $temOrcamento ? self::numeroNaJanela(round((float) $minutos / 60, 2)) : self::HORAS_SUGERIDAS,
            valorNaJanela: $temOrcamento ? number_format((float) $chamado->getValorDaHoraCentavos() / 100, 2, ',', '') : self::VALOR_DA_HORA_SUGERIDO,
            pedido: $this->pedidoDoChamado($chamado, $agora),
            busca: mb_strtolower(implode(' ', array_filter([$chamado->getAssunto(), $nome], static fn (?string $p): bool => $p !== null && $p !== ''))),
        );
    }

    /** 6.0 vira "6" e 6.5 vira "6,5": a vírgula do pt_BR, sem zero à direita. */
    private static function numeroNaJanela(float $horas): string
    {
        return rtrim(rtrim(number_format($horas, 2, ',', ''), '0'), ',');
    }

    /**
     * O estado do último pedido do Master sobre o chamado, pela mesma regra da conta: enquanto ele segura o chamado
     * ({@see \App\MasterMed\Entity\MedOrdem::seguraOChamado()}) é "aguardando"; recusado e sem resposta (expirou) aparecem
     * até o próximo pedido ou até a ação já não caber no chamado; confirmado e já no espelho não mostra nada.
     */
    private function pedidoDoChamado(MedChamado $chamado, \DateTimeImmutable $agora): PedidoDaContaDoPainel
    {
        $ordem = $chamado->getUltimaOrdem();
        if ($ordem === null) {
            return new PedidoDaContaDoPainel();
        }
        if ($ordem->seguraOChamado($chamado, $agora)) {
            return new PedidoDaContaDoPainel(PedidoDaContaDoPainel::AGUARDANDO);
        }
        $acao = AcaoSobreOChamado::doTipoDaOrdem($ordem->getTipo());
        if ($acao === null || !$acao->cabeEm($chamado)) {
            return new PedidoDaContaDoPainel();
        }

        return match ($ordem->getEstado()) {
            EstadoDaOrdem::Recusada => new PedidoDaContaDoPainel(PedidoDaContaDoPainel::RECUSADO, $this->motivosDaOrdem->traduzir($ordem->getMotivoDaRecusa(), true)),
            EstadoDaOrdem::Confirmada => new PedidoDaContaDoPainel(),
            default => new PedidoDaContaDoPainel(PedidoDaContaDoPainel::SEM_RESPOSTA),
        };
    }
}
