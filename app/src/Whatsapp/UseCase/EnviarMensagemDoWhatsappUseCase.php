<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * O envio de uma resposta de texto à Meta, no worker da fila `whatsapp` (spec §3.2).
 *
 * Só a mensagem nossa, de texto, ainda `pendente` e sem wamid segue (pedido repetido não envia duas vezes). A guarda
 * única (O2) confere de novo: a janela pode ter fechado entre o clique e a fila. Sem conexão, sem telefone, recusa da
 * guarda ou recusa definitiva da Meta: a mensagem vira `falha` com a frase para a tela. Falha passageira (rede, vazão,
 * 5xx) sobe para a fila tentar de novo; quando a fila desiste, o {@see \App\Whatsapp\EventListener\EnvioDesistidoListener}
 * marca a falha.
 *
 * Limite conhecido: se a Meta aceitou e a gravação do wamid falhou, a nova tentativa envia de novo (a Cloud API não
 * tem chave de idempotência no envio).
 */
final readonly class EnviarMensagemDoWhatsappUseCase
{
    public const SEM_CONEXAO = 'O WhatsApp do escritório não está conectado. A mensagem não foi enviada.';
    public const SEM_TELEFONE = 'O contato não tem telefone para a resposta. A mensagem não foi enviada.';
    public const DESISTIU = 'A Meta não respondeu depois de várias tentativas. A mensagem não foi enviada.';

    public function __construct(
        private EntityManagerInterface $em,
        private ConexaoWhatsappRepository $conexoes,
        private CofreDoWhatsapp $cofre,
        private ClienteDaMeta $meta,
        private GuardaDeEnvioDoWhatsapp $guarda,
        private LoggerInterface $logger,
    ) {
    }

    public function executar(int $mensagemId): void
    {
        $mensagem = $this->pendente($mensagemId);
        if (null === $mensagem) {
            return;
        }
        $conversa = $mensagem->getConversa();
        $tenant = $conversa->getTenant();
        $conexao = null === $tenant ? null : $this->conexoes->doEscritorio($tenant);
        $para = $conversa->getContato()->getTelefoneE164();
        if (null === $conexao || !$conexao->estaConectada()) {
            $this->falhar($mensagem, null, self::SEM_CONEXAO);

            return;
        }
        if (null === $para) {
            $this->falhar($mensagem, null, self::SEM_TELEFONE);

            return;
        }
        $this->enviarAMeta($mensagem, $conexao, $para);
    }

    private function enviarAMeta(MensagemDoWhatsapp $mensagem, ConexaoWhatsapp $conexao, string $para): void
    {
        try {
            $this->guarda->exigirTexto($mensagem->getConversa());
            $wamid = $this->meta->enviarTexto($this->cofre->acessoDe($conexao), $para, (string) $mensagem->getTexto(), $mensagem->getRespondeA()?->getWamid());
        } catch (EnvioRecusado $recusa) {
            $this->falhar($mensagem, null, $recusa->getMessage());

            return;
        } catch (FalhaNaMeta $falha) {
            if ($falha->passageira()) {
                throw $falha;
            }
            $this->logger->warning('Resposta do WhatsApp recusada pela Meta.', ['mensagem' => $mensagem->getId(), 'codigo' => $falha->codigo]);
            $this->falhar($mensagem, $falha->codigo, $falha->textoSimples());

            return;
        }

        $mensagem->confirmarNaMeta($wamid);
        $this->em->flush();
    }

    /** A fila desistiu (as tentativas acabaram): a mensagem ainda pendente vira `falha`. */
    public function desistir(int $mensagemId): void
    {
        $mensagem = $this->pendente($mensagemId);
        if (null !== $mensagem) {
            $this->falhar($mensagem, null, self::DESISTIU);
        }
    }

    private function pendente(int $mensagemId): ?MensagemDoWhatsapp
    {
        $mensagem = $this->em->find(MensagemDoWhatsapp::class, $mensagemId);

        return $mensagem instanceof MensagemDoWhatsapp
            && DirecaoDaMensagem::Saida === $mensagem->getDirecao()
            && TipoDeMensagem::Texto === $mensagem->getTipo()
            && SituacaoDaMensagem::Pendente === $mensagem->getSituacao()
            && null === $mensagem->getWamid()
            ? $mensagem
            : null;
    }

    private function falhar(MensagemDoWhatsapp $mensagem, ?int $codigo, string $texto): void
    {
        $mensagem->falharNoEnvio($codigo, $texto);
        $this->em->flush();
    }
}
