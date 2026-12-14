<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\DTO\OrdemPedidaOutput;
use App\MasterMed\DTO\PedidoDeMudancaDaContaInput;
use App\MasterMed\DTO\PedidoDeOrdemInput;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Enum\AcaoSobreAConta;
use App\MasterMed\Exception\MudancaDaContaRecusada;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedOrdemRepository;
use App\MasterMed\Service\AplicadorDosFatosDoMed;
use App\MasterMed\Service\ConexaoComOMed;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * O Master clica em suspender, reativar ou excluir uma conta na aba Contas e o BlueJus PEDE ao Med (spec master-med 2,
 * D4 e D6; 4, regra 2; 7.3). O espelho não muda aqui: só a confirmação do Med muda a conta.
 *
 * Quem dispara: o Master do BlueJus ou o Master Med, pelo POST da tela. Objetivo: uma ordem no Med, sem duplicar.
 * Pré-condições: o Med está conectado ({@see ConexaoComOMed::configurada()}); a conta é viva no espelho e a ação cabe na
 * situação dela ({@see AcaoSobreAConta::cabeEm()}); excluir veio confirmado na janela; nenhum pedido
 * anterior ainda segura a conta ({@see \App\MasterMed\Entity\MedOrdem::seguraAConta()}).
 * Fluxo principal: pega a trava da conta, lê a conta e o último pedido já dentro dela e entrega o pedido ao
 * {@see PedirOrdemAoMedUseCase}, que grava a ordem pendente (auditada, sem escritório) e tenta mandar na hora.
 * Fluxos alternativos: qualquer pré-condição falsa é {@see MudancaDaContaRecusada} e nada é gravado. Dois cliques ao
 * mesmo tempo: o segundo não pega a trava (ou a pega depois e vê o pedido aberto) e é recusado como `pedido_aberto`.
 * Pós-condições: uma ordem aberta para a conta; a linha mostra "Pedido enviado, aguardando o Med".
 */
final class PedirMudancaDaContaDoMedUseCase
{
    public const TRAVA = 'master-med-conta-';

    /** Folga sobre o envio na hora (teto de 15 s do envio); a trava é solta no fim. */
    public const VIDA_DA_TRAVA = 60.0;

    public function __construct(
        private readonly ConexaoComOMed $conexao,
        private readonly MedContaRepository $contas,
        private readonly MedOrdemRepository $ordens,
        private readonly PedirOrdemAoMedUseCase $pedirOrdem,
        #[Autowire(service: 'lock.med_ordens.factory')]
        private readonly LockFactory $travas,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(PedidoDeMudancaDaContaInput $input): OrdemPedidaOutput
    {
        $this->exigirMedConectado();
        $this->exigirConfirmacaoParaSuspenderOuExcluir($input);
        $trava = $this->travas->createLock(self::TRAVA . $input->idNoMed, self::VIDA_DA_TRAVA);
        if (!$trava->acquire(false)) {
            throw new MudancaDaContaRecusada(MudancaDaContaRecusada::PEDIDO_ABERTO);
        }
        try {
            $this->exigirSemPedidoAberto($this->contaQueAceita($input));

            return $this->pedirOrdem->executar(new PedidoDeOrdemInput(
                $input->acao->tipoDaOrdem(),
                $input->idNoMed,
                $input->acao->dados(),
                $input->pedidaPor,
            ));
        } finally {
            $trava->release();
        }
    }

    private function exigirMedConectado(): void
    {
        if (!$this->conexao->configurada()) {
            throw new MudancaDaContaRecusada(MudancaDaContaRecusada::MED_NAO_CONECTADO);
        }
    }

    private function exigirConfirmacaoParaSuspenderOuExcluir(PedidoDeMudancaDaContaInput $input): void
    {
        if ($input->confirmada) {
            return;
        }
        // Reativar segue com um clique; suspender e excluir só pedem depois da janela de confirmação (decisão de 14/12).
        match ($input->acao) {
            AcaoSobreAConta::Excluir => throw new MudancaDaContaRecusada(MudancaDaContaRecusada::EXCLUIR_SEM_CONFIRMACAO),
            AcaoSobreAConta::Suspender => throw new MudancaDaContaRecusada(MudancaDaContaRecusada::SUSPENDER_SEM_CONFIRMACAO),
            default => null,
        };
    }

    private function contaQueAceita(PedidoDeMudancaDaContaInput $input): MedConta
    {
        $conta = $this->contas->porIdNoMed(AplicadorDosFatosDoMed::PRODUTO, $input->idNoMed)
            ?? throw new MudancaDaContaRecusada(MudancaDaContaRecusada::CONTA_DESCONHECIDA);
        if (!$input->acao->cabeEm($conta->getSituacao())) {
            throw new MudancaDaContaRecusada(MudancaDaContaRecusada::SITUACAO_NAO_PERMITE);
        }

        return $conta;
    }

    private function exigirSemPedidoAberto(MedConta $conta): void
    {
        if ($this->ordens->ultimaDeContaDaTela($conta)?->seguraAConta(\DateTimeImmutable::createFromInterface($this->relogio->now())) === true) {
            throw new MudancaDaContaRecusada(MudancaDaContaRecusada::PEDIDO_ABERTO);
        }
    }
}
