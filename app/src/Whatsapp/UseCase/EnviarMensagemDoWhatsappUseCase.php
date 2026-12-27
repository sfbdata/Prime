<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Shared\Armazenamento\MaterializadorDeArquivo;
use App\Shared\Armazenamento\Exception\ArquivoNaoEncontrado;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Meta\AcessoAMeta;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * O envio de uma mensagem do escritório à Meta, no worker da fila `whatsapp` (spec §3.2): texto, arquivo (PR 2.4a: sobe
 * o arquivo guardado e envia pelo id da mídia, que fica no anexo para a nova tentativa não subir de novo) e cartão de
 * contato.
 *
 * Só a mensagem nossa, ainda `pendente` e sem wamid segue (pedido repetido não envia duas vezes); a que foi apagada
 * antes de sair não vai (fica `falha`), nem a apagada enquanto o arquivo subia para a Meta. A guarda única (O2)
 * confere de novo: a janela pode ter fechado entre o clique e a fila. Sem conexão, sem telefone, recusa da guarda ou
 * recusa definitiva da Meta: a mensagem vira `falha` com a frase para a tela. Falha passageira (rede, vazão, 5xx) sobe
 * para a fila tentar de novo; quando a fila desiste, o {@see \App\Whatsapp\EventListener\EnvioDesistidoListener}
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
    public const APAGADA = 'A mensagem foi apagada antes do envio.';
    public const SEM_ARQUIVO = 'O arquivo não está mais disponível. A mensagem não foi enviada.';

    public function __construct(
        private EntityManagerInterface $em,
        private ConexaoWhatsappRepository $conexoes,
        private CofreDoWhatsapp $cofre,
        private ClienteDaMeta $meta,
        private GuardaDeEnvioDoWhatsapp $guarda,
        private LoggerInterface $logger,
        private MensagemDoWhatsappRepository $mensagens,
        private MaterializadorDeArquivo $materializador,
    ) {
    }

    public function executar(int $mensagemId): void
    {
        $mensagem = $this->pendente($mensagemId);
        if (null === $mensagem) {
            return;
        }
        if ($mensagem->estaApagada()) {
            $this->falhar($mensagem, null, self::APAGADA);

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
            $wamid = $this->enviarConformeOTipo($mensagem, $conexao, $para);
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

        if (null === $wamid) {
            $this->falhar($mensagem, null, $mensagem->estaApagada() ? self::APAGADA : self::SEM_ARQUIVO);

            return;
        }
        $mensagem->confirmarNaMeta($wamid);
        $this->em->flush();
    }

    /** O wamid da Meta; nulo quando o arquivo da mensagem não está mais guardado. */
    private function enviarConformeOTipo(MensagemDoWhatsapp $mensagem, ConexaoWhatsapp $conexao, string $para): ?string
    {
        $acesso = $this->cofre->acessoDe($conexao);
        $respondeA = $mensagem->getRespondeA()?->getWamid();
        $tipo = $mensagem->getTipo();
        if (TipoDeMensagem::Contato === $tipo) {
            return $this->meta->enviarContatos($acesso, $para, $mensagem->getContatoCompartilhado() ?? [], $respondeA);
        }
        if (!$tipo->enviavelComArquivo()) {
            return $this->meta->enviarTexto($acesso, $para, (string) $mensagem->getTexto(), $respondeA);
        }
        $tenant = $mensagem->getTenant();
        $anexo = null === $tenant ? null : ($this->mensagens->anexosDas($tenant, [(int) $mensagem->getId()])[(int) $mensagem->getId()] ?? null);
        if (null === $anexo || SituacaoDoAnexo::Disponivel !== $anexo->getSituacao()) {
            return null;
        }
        try {
            $mediaId = $anexo->getMediaIdMeta() ?? $this->subir($anexo, $acesso);
        } catch (ArquivoNaoEncontrado) {
            return null;
        }
        if (null === $mediaId || $this->apagadaDuranteOEnvio($mensagem, $anexo)) {
            return null;
        }

        return $this->meta->enviarMidia($acesso, $para, $tipo->tipoNaMeta(), $mediaId, $mensagem->getTexto(), $anexo->getNomeOriginal(), $respondeA);
    }

    /** Sobe o arquivo guardado para a Meta (leitura emprestada, sem cópia) e guarda o id no anexo, para reenviar. */
    private function subir(AnexoDoWhatsapp $anexo, AcessoAMeta $acesso): ?string
    {
        $arquivo = $this->materializador->paraLeitura(ChavesDeWhatsapp::anexo($anexo));
        $mediaId = $this->meta->subirMidia($acesso, $arquivo->caminho(), $anexo->getMime(), $anexo->getNomeOriginal() ?? 'arquivo');
        // Trava e relê: o anexo apagado durante a subida não ganha de volta o id da Meta.
        $registrou = $this->em->wrapInTransaction(function () use ($anexo, $mediaId): bool {
            $this->em->refresh($anexo, LockMode::PESSIMISTIC_WRITE);
            if (SituacaoDoAnexo::Disponivel !== $anexo->getSituacao()) {
                return false;
            }
            $anexo->registrarNaMeta($mediaId);
            $this->em->flush();

            return true;
        });

        return $registrou ? $mediaId : null;
    }

    /** A subida para a Meta pode demorar: quem apagou a mensagem ou o arquivo nesse meio tempo é respeitado. */
    private function apagadaDuranteOEnvio(MensagemDoWhatsapp $mensagem, AnexoDoWhatsapp $anexo): bool
    {
        $this->em->refresh($mensagem);
        $this->em->refresh($anexo);

        return $mensagem->estaApagada() || SituacaoDoAnexo::Disponivel !== $anexo->getSituacao();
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
            && (TipoDeMensagem::Texto === $mensagem->getTipo() || TipoDeMensagem::Contato === $mensagem->getTipo() || $mensagem->getTipo()->enviavelComArquivo())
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
