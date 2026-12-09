<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Voto\Exception\CedulaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Service\CorreioDoComprovante;
use App\Voto\Service\MontadorDoComprovante;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Envia sozinho o comprovante de participação ao e-mail cadastrado da unidade, depois do voto (desenho "18 - Voto - VS
 * 09.12.26", bloco 1). Roda no worker, pela mensagem {@see \App\Voto\Message\EnviarComprovanteDoVoto}.
 *
 * Quem: ninguém clica; o voto registrado pede. Passos:
 *  1. participação apagada (simulação reiniciada), assembleia de simulação, unidade sem e-mail ou não apta: sai sem
 *     marcar nada;
 *  2. claim atômico (`comprovante_enviado_em` de NULL para agora): só uma entrega da mensagem envia; quem perdeu sai;
 *  3. monta o comprovante como o reenvio e o PDF ({@see MontadorDoComprovante}) e envia;
 *  4. falha: devolve o claim. Risco aceito do "claim primeiro": se o worker morrer entre o claim e o envio, o claim fica e o
 *     e-mail não sai (o eleitor ainda reenvia pela cédula).
 *     Ainda no passo 4: recusa de negócio (o comprovante deixou de existir) não volta à fila; falha de envio
 *     (SMTP) volta, para a fila tentar de novo.
 *
 * Não consome a cota de reenvios da unidade (3 por hora): essa vale só para o pedido do eleitor.
 *
 * SIGILO: só lê a participação (unidade, pauta e hora). Nunca opções, contadores nem voto nominal.
 */
final class EnviarComprovanteDoVotoUseCase
{
    public function __construct(
        private readonly ParticipacaoNaPautaRepository $participacoes,
        private readonly MontadorDoComprovante $montador,
        private readonly CorreioDoComprovante $correio,
        private readonly ClockInterface $relogio,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function executar(int $participacaoId): void
    {
        // O id vem só do dispatch do próprio voto (nunca de fora); os UPDATEs do claim conferem o tenant da linha.
        $participacao = $this->participacoes->find($participacaoId);
        if (null === $participacao) {
            return;
        }
        $unidade = $participacao->getUnidade();
        $email = trim((string) $unidade->getEmail());
        if ($unidade->getAssembleia()->isSimulacao() || '' === $email || !$unidade->isApta()) {
            return;
        }
        if (!$this->participacoes->reservarEnvioDoComprovante($participacao, $this->relogio->now())) {
            return;
        }

        try {
            $this->correio->enviar($email, $this->montador->montar($unidade, (int) $participacao->getPauta()->getId()));
        } catch (CedulaNaoEncontradaException|OperacaoInvalidaNaAssembleiaException $recusa) {
            $this->participacoes->liberarEnvioDoComprovante($participacao);
            $this->logger->warning('Voto: comprovante automático não montado.', ['participacao' => $participacaoId, 'motivo' => $recusa->getMessage()]);
        } catch (\Throwable $falha) {
            $this->logger->warning('Voto: envio automático do comprovante falhou; a fila tenta de novo.', ['participacao' => $participacaoId, 'erro' => $falha::class]);
            try {
                $this->participacoes->liberarEnvioDoComprovante($participacao);
            } catch (\Throwable $semBanco) {
                $this->logger->error('Voto: claim do comprovante não devolvido; o envio automático desta participação não se repete.', ['participacao' => $participacaoId, 'erro' => $semBanco::class]);
            }

            throw $falha;
        }
    }
}
