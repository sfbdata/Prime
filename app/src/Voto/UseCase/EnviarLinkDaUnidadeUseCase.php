<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Message\EnviarLinkDaUnidade;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use App\Voto\Service\LinkDaUnidadeMailer;
use App\Voto\Service\TransacaoDoVoto;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Manda o link a UMA unidade, no worker, pela mensagem {@see EnviarLinkDaUnidade} ("Enviar links por e-mail": a
 * requisição só enfileira). O worker não tem usuário nem filtro de escritório: a unidade é lida pelo id E pelo escritório
 * da mensagem.
 *
 * Passos, todos dentro de uma transação que TRAVA a linha da unidade (`FOR UPDATE`):
 *  1. confere de novo: unidade existe no escritório e na assembleia da mensagem, assembleia publicada, unidade apta, com
 *     e-mail, sem a marca "Corrigir" no e-mail e ainda sem o link atual enviado. Qualquer "não": sai sem enviar;
 *  2. envia com a semente ATUAL (se houve "Gerar novo link" no meio, vai o novo);
 *  3. e-mail aceito pelo servidor: grava `link_enviado_em` e o histórico, e confirma.
 *
 * Como não repete nem erra a marca: duas entregas ou dois cliques esperam na trava e a segunda vê a unidade já enviada;
 * "Gerar novo link" espera o envio acabar (e depois zera a marca), ou passa antes e o envio já lê a semente nova. Nenhuma
 * unidade fica marcada sem o e-mail ter sido aceito.
 *
 * Falha do servidor de e-mail: desfaz, grava `falhou` e relança (a fila tenta de novo pela política do transporte). Endereço
 * fora da RFC: grava `recusado` e NÃO relança (não adianta tentar de novo). Nos dois casos a unidade segue pendente.
 *
 * RISCO QUE SOBRA: se o worker morrer depois de o servidor aceitar o e-mail e antes do commit, a unidade continua sem a
 * marca e a mensagem volta à fila depois do prazo da entrega: o e-mail sai uma segunda vez (preferimos repetir a perder).
 *
 * SIGILO: não lê participação nem voto. Nada de nome, e-mail, link nem token em log, histórico ou mensagem de erro.
 */
final class EnviarLinkDaUnidadeUseCase
{
    public function __construct(
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly LinkDaUnidadeMailer $mailer,
        private readonly HistoricoDoEnvioDeLinks $historico,
        private readonly TransacaoDoVoto $transacao,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(EnviarLinkDaUnidade $mensagem): void
    {
        try {
            $this->transacao->executar(fn () => $this->enviarComATrava($mensagem));
        } catch (\Throwable $falha) {
            $this->aoFalhar($falha, $mensagem);
        }
    }

    private function enviarComATrava(EnviarLinkDaUnidade $mensagem): void
    {
        $unidade = $this->unidades->buscarParaEnvioTravada($mensagem->unidadeId, $mensagem->tenantId);
        if (!$this->devePassar($unidade, $mensagem)) {
            $this->registrarSaida($mensagem, $unidade);

            return;
        }
        $this->mailer->enviar($unidade);
        $unidade->registrarEnvioDoLink($this->relogio->now());
        $this->gravarHistorico($mensagem, HistoricoDoEnvioDeLinks::ENVIADO);
    }

    /** Confere de novo na hora de mandar. Devolve false para o "não é mais o caso" (a unidade pode nem existir). */
    private function devePassar(?UnidadeDaAssembleia $unidade, EnviarLinkDaUnidade $mensagem): bool
    {
        if (null === $unidade || (int) $unidade->getAssembleia()->getId() !== $mensagem->assembleiaId) {
            return false;
        }
        $email = trim((string) $unidade->getEmail());

        return EstadoDaAssembleia::Publicada === $unidade->getAssembleia()->getEstado()
            && $unidade->isApta()
            && '' !== $email
            && !isset($unidade->getMarcaCorrigir()['email'])
            && null === $unidade->getLinkEnviadoEm();
    }

    /**
     * A unidade já recebeu (outra entrega ou o Reenviar): nada a gravar. Fora isso (sumiu, mudou de caso), a linha
     * `ignorada` fecha a conta do andamento da tela.
     */
    private function registrarSaida(EnviarLinkDaUnidade $mensagem, ?UnidadeDaAssembleia $unidade): void
    {
        if (null !== $unidade && null !== $unidade->getLinkEnviadoEm() && (int) $unidade->getAssembleia()->getId() === $mensagem->assembleiaId) {
            return;
        }
        $this->gravarHistorico($mensagem, HistoricoDoEnvioDeLinks::IGNORADA);
    }

    private function aoFalhar(\Throwable $falha, EnviarLinkDaUnidade $mensagem): void
    {
        // Endereço fora da RFC (Mime\Address no `->to()`): recusado, não volta à fila.
        $recusado = $falha instanceof \InvalidArgumentException;
        // Solta o que a tentativa deixou pendente na memória (a unidade já com a marca, por exemplo): só o histórico é gravado.
        $this->em->clear();
        $this->gravarHistorico($mensagem, $recusado ? HistoricoDoEnvioDeLinks::RECUSADO : HistoricoDoEnvioDeLinks::FALHOU);
        $this->em->flush();
        if ($recusado) {
            return;
        }

        // Relança sem a mensagem original (o transporte pode citar o endereço) e sem `previous`: o log da fila fica sem dado pessoal.
        throw new \RuntimeException('Falha ao enviar o link da unidade ' . $mensagem->unidadeId . ' (' . $falha::class . ').');
    }

    private function gravarHistorico(EnviarLinkDaUnidade $mensagem, string $resultado): void
    {
        $this->historico->registrarPorId(
            $mensagem->tenantId,
            $mensagem->assembleiaId,
            $mensagem->unidadeId,
            HistoricoDoEnvioDeLinks::MODO_TODOS,
            $resultado,
            $mensagem->solicitanteId,
            $this->historico->emailDe($mensagem->solicitanteId),
        );
    }
}
