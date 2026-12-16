<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Enum\MotivoDaFalhaDoEnvio;
use App\Voto\Message\EnviarLinkDaUnidade;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use App\Voto\Service\LinkDaUnidadeMailer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Manda o link a UMA unidade, no worker, pela mensagem {@see EnviarLinkDaUnidade} ("Enviar links por e-mail": a
 * requisição só enfileira). O worker não tem usuário nem filtro de escritório: a unidade é lida pelo id E pelo escritório
 * da mensagem.
 *
 * Passos, SEM transação nem trava de linha (o servidor de e-mail pode demorar, e um voto da mesma unidade não pode esperar):
 *  1. confere: unidade existe no escritório e na assembleia da mensagem, assembleia publicada, unidade apta, com e-mail,
 *     sem a marca "Corrigir" no e-mail e ainda sem o link atual enviado. Qualquer "não": grava `ignorada` e sai;
 *  2. envia com a semente ATUAL, lida no passo 1 (se houve "Gerar novo link" antes, vai o novo);
 *  3. e-mail aceito: UPDATE condicional `link_enviado_em = agora WHERE ... semente e e-mail = os usados AND link_enviado_em IS NULL`.
 *     Zero linhas = houve link novo, e-mail corrigido (ou outro envio) no meio: a unidade NÃO é marcada e o histórico diz `ignorada`.
 *
 * Toda mensagem tratada deixa uma linha final no histórico (enviado, ignorada, recusado) ou volta à fila (falhou): o
 * andamento da tela nunca fica preso por entrega repetida ("já enviada" grava `ignorada`).
 *
 * Falha do servidor de e-mail (ou qualquer erro): grava `falhou` e relança (a fila tenta de novo pela política do
 * transporte). Só endereço fora da RFC ({@see RfcComplianceException}) vira `recusado` e não relança. Nos dois casos a
 * unidade segue pendente.
 *
 * RISCOS QUE SOBRAM (sem trava, por decisão do Coordenador):
 *  - worker morto depois de o servidor aceitar o e-mail e antes do UPDATE: a mensagem volta à fila e o e-mail sai de novo;
 *  - duas entregas AO MESMO TEMPO da mesma mensagem (só com mais de um worker ou entrega depois do prazo) podem mandar duas
 *    vezes; o UPDATE condicional garante só uma marca;
 *  - link novo durante o envio: o link antigo já saiu (e morreu na hora), a unidade continua pendente e entra no próximo
 *    "Enviar links por e-mail";
 *  - e-mail corrigido com a mensagem ainda na fila: o link sai para o endereço novo (o pedido de envio já tinha sido feito).
 *
 * SIGILO: não lê participação nem voto. Nada de nome, e-mail, link nem token em log, histórico ou mensagem de erro.
 */
final class EnviarLinkDaUnidadeUseCase
{
    public function __construct(
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly LinkDaUnidadeMailer $mailer,
        private readonly HistoricoDoEnvioDeLinks $historico,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(EnviarLinkDaUnidade $mensagem): void
    {
        try {
            $this->enviar($mensagem);
        } catch (\Throwable $falha) {
            $this->aoFalhar($falha, $mensagem);
        }
    }

    private function enviar(EnviarLinkDaUnidade $mensagem): void
    {
        $unidade = $this->unidades->buscarParaEnvio($mensagem->unidadeId, $mensagem->tenantId);
        if (!$this->devePassar($unidade, $mensagem)) {
            $this->gravarHistorico($mensagem, HistoricoDoEnvioDeLinks::IGNORADA);
            $this->em->flush();

            return;
        }
        $semente = $unidade->getSemente();
        $email = $unidade->getEmail();
        $this->mailer->enviar($unidade);
        $marcou = $this->unidades->marcarEnvioDoLink($mensagem->unidadeId, $mensagem->tenantId, $semente, $email, $this->relogio->now(), soSeNaoEnviada: true);
        $this->gravarHistorico($mensagem, $marcou ? HistoricoDoEnvioDeLinks::ENVIADO : HistoricoDoEnvioDeLinks::IGNORADA);
        $this->em->flush();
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

    private function aoFalhar(\Throwable $falha, EnviarLinkDaUnidade $mensagem): void
    {
        $recusado = $falha instanceof RfcComplianceException;
        // Solta o que a tentativa deixou na memória: só o histórico é gravado.
        $this->em->clear();
        $this->gravarHistorico($mensagem, $recusado ? HistoricoDoEnvioDeLinks::RECUSADO : HistoricoDoEnvioDeLinks::FALHOU, MotivoDaFalhaDoEnvio::de($falha));
        $this->em->flush();
        if ($recusado) {
            return;
        }

        // Relança sem a mensagem original (o transporte pode citar o endereço) e sem `previous`: o log da fila fica sem dado pessoal.
        throw new \RuntimeException('Falha ao enviar o link da unidade ' . $mensagem->unidadeId . ' (' . $falha::class . ').');
    }

    private function gravarHistorico(EnviarLinkDaUnidade $mensagem, string $resultado, ?MotivoDaFalhaDoEnvio $motivo = null): void
    {
        $this->historico->registrarPorId(
            $mensagem->tenantId,
            $mensagem->assembleiaId,
            $mensagem->unidadeId,
            HistoricoDoEnvioDeLinks::MODO_TODOS,
            $resultado,
            $mensagem->solicitanteId,
            $this->historico->emailDe($mensagem->solicitanteId),
            $motivo,
        );
    }
}
