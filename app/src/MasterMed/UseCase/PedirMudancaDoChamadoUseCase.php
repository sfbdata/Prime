<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\DTO\OrdemPedidaOutput;
use App\MasterMed\DTO\PedidoDeMudancaDoChamadoInput;
use App\MasterMed\DTO\PedidoDeOrdemInput;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Enum\AcaoSobreOChamado;
use App\MasterMed\Exception\MudancaDoChamadoRecusada;
use App\MasterMed\Repository\MedChamadoRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\LeitorDoOrcamentoDoChamado;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * O Master lança ou revisa o orçamento de um chamado, ou o conclui, na aba Chamados e orçamentos, e o BlueJus PEDE ao
 * Med (spec master-med 4 regra 11 e 7.3: `chamado.orcar` e `chamado.concluir`). O espelho não muda aqui: só o fato do
 * Med ou a conferência diária mudam o chamado. Concluir NÃO aprova o orçamento: aprovar é do médico.
 *
 * Quem dispara: o Master do BlueJus ou o Master Med, pelo POST da tela. Objetivo: uma ordem no Med, sem duplicar.
 * Pré-condições: o Med está conectado; o chamado existe e é de conta viva; a ação cabe nele
 * ({@see AcaoSobreOChamado::cabeEm()}); concluir veio confirmado na janela; no orçamento, horas maiores que 0 e até 1.000
 * e valor da hora maior que 0 e até R$ 100.000,00 ({@see LeitorDoOrcamentoDoChamado}); nenhum pedido anterior ainda
 * segura o chamado ({@see \App\MasterMed\Entity\MedOrdem::seguraOChamado()}).
 * Fluxo principal: pega a trava do chamado, lê o chamado e o último pedido já dentro dela e entrega o pedido (com a
 * conta do chamado) ao {@see PedirOrdemAoMedUseCase}, que grava a ordem pendente e a liga ao chamado no mesmo flush,
 * e tenta mandar na hora.
 * Fluxos alternativos: qualquer pré-condição falsa é {@see MudancaDoChamadoRecusada} e nada é gravado. Dois cliques ao
 * mesmo tempo: o segundo não pega a trava (ou a pega depois e vê o pedido aberto) e é recusado como `pedido_aberto`.
 * Pós-condições: uma ordem aberta ligada ao chamado; a linha mostra "Pedido enviado, aguardando o Med".
 */
final class PedirMudancaDoChamadoUseCase
{
    public const TRAVA = 'master-med-chamado-';

    /** Folga sobre o envio na hora (teto de 15 s do envio); a trava é solta no fim. */
    public const VIDA_DA_TRAVA = 60.0;

    public function __construct(
        private readonly ConexaoComOMed $conexao,
        private readonly MedChamadoRepository $chamados,
        private readonly LeitorDoOrcamentoDoChamado $leitorDoOrcamento,
        private readonly PedirOrdemAoMedUseCase $pedirOrdem,
        #[Autowire(service: 'lock.med_ordens.factory')]
        private readonly LockFactory $travas,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(PedidoDeMudancaDoChamadoInput $input): OrdemPedidaOutput
    {
        $this->exigirMedConectado();
        if ($input->acao === AcaoSobreOChamado::Concluir && !$input->confirmada) {
            throw new MudancaDoChamadoRecusada(MudancaDoChamadoRecusada::CONCLUIR_SEM_CONFIRMACAO);
        }
        $trava = $this->travas->createLock(self::TRAVA . $input->idNoMed, self::VIDA_DA_TRAVA);
        if (!$trava->acquire(false)) {
            throw new MudancaDoChamadoRecusada(MudancaDoChamadoRecusada::PEDIDO_ABERTO);
        }
        try {
            $chamado = $this->chamadoQueAceita($input);
            $this->exigirSemPedidoAberto($chamado);

            return $this->pedirOrdem->executar(new PedidoDeOrdemInput(
                $input->acao->tipoDaOrdem(),
                $chamado->getConta()->getIdNoMed(),
                $this->dados($input),
                $input->pedidaPor,
                $chamado,
            ));
        } finally {
            $trava->release();
        }
    }

    private function exigirMedConectado(): void
    {
        if (!$this->conexao->configurada()) {
            throw new MudancaDoChamadoRecusada(MudancaDoChamadoRecusada::MED_NAO_CONECTADO);
        }
    }

    private function chamadoQueAceita(PedidoDeMudancaDoChamadoInput $input): MedChamado
    {
        $chamado = $this->chamados->porIdNoMed($input->idNoMed);
        if ($chamado === null || !\in_array($chamado->getConta()->getSituacao()->value, MedContaRepository::SITUACOES_VIVAS, true)) {
            throw new MudancaDoChamadoRecusada(MudancaDoChamadoRecusada::CHAMADO_DESCONHECIDO);
        }
        if (!$input->acao->cabeEm($chamado)) {
            throw new MudancaDoChamadoRecusada(MudancaDoChamadoRecusada::SITUACAO_NAO_PERMITE);
        }

        return $chamado;
    }

    private function exigirSemPedidoAberto(MedChamado $chamado): void
    {
        $ultima = $chamado->getUltimaOrdem();
        if ($ultima !== null && $ultima->seguraOChamado($chamado, \DateTimeImmutable::createFromInterface($this->relogio->now()))) {
            throw new MudancaDoChamadoRecusada(MudancaDoChamadoRecusada::PEDIDO_ABERTO);
        }
    }

    /**
     * Os `dados` da ordem. O orçamento só é lido depois de o chamado aceitar a ação: horas e valor da hora ruins nunca
     * chegam a gravar nada.
     *
     * @return array<string, int>
     */
    private function dados(PedidoDeMudancaDoChamadoInput $input): array
    {
        if ($input->acao === AcaoSobreOChamado::Concluir) {
            return ['chamado' => $input->idNoMed];
        }
        $orcamento = $this->leitorDoOrcamento->ler($input->horas, $input->valorDaHora);

        return ['chamado' => $input->idNoMed] + $orcamento;
    }
}
