<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\DestinoDaCampanha;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\MotivoDaRecusaDoEnvio;
use App\Whatsapp\Enum\MotivoForaDoEnvio;
use App\Whatsapp\Enum\SituacaoDaCampanha;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Envio\FilaDaCampanha;
use App\Whatsapp\Envio\PublicoDoEnvio;
use App\Whatsapp\Exception\WhatsappDesconectado;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\DestinoNaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\DestinoDaCampanhaRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * O worker manda o modelo da campanha a um contato da fila (spec §3.2, §9 O2 e O6). Confere tudo de novo na hora,
 * porque a fila pode ter andado horas:
 *
 * 1. O destino é travado: o mesmo id pode chegar duas vezes (pausar e retomar reenfileiram), e só um envia. Fora da
 *    fila, ou com a campanha que não está enviando (pausada, cancelada), não faz nada.
 * 2. Modelo apagado ou que deixou de estar aprovado: a campanha pausa e a trilha registra; ninguém mais sai.
 * 3. O contato que ficou bloqueado, descadastrado, sem número ou com a conversa arquivada sai da lista com o motivo.
 * 4. A guarda de envio decide; cota de 24 horas cheia: o contato volta à fila depois da espera, sem mudar nada. Outra
 *    recusa da guarda (o bloqueio que chegou agora) tira o contato da lista.
 * 5. A mensagem é gravada pendente (o destino sai da fila na mesma transação) e só então vai à Meta. A Meta aceitou:
 *    wamid; recusou: falha com a frase simples; não respondeu (ou 5xx): falha com a frase de conferir antes de
 *    reenviar. O último contato da fila conclui a campanha.
 *
 * Sem conexão ativa, ou com o modelo indisponível, a campanha pausa (o primário retoma depois de resolver). Se o worker
 * morrer entre a Meta e a gravação do resultado (processo morto, banco fora), a mensagem fica pendente: nunca é
 * reenviada sozinha, para o cliente não receber duas vezes.
 */
final readonly class EnviarDestinoDaCampanhaUseCase
{
    /**
     * Recusas da Meta que valem para todos os contatos (a conexão expirou, o número foi limitado pela qualidade):
     * a campanha pausa em vez de queimar a fila inteira em falha. O primário retoma depois de resolver.
     */
    private const PAUSAM_A_CAMPANHA = [FalhaNaMeta::TOKEN_INVALIDO, 131048];

    public function __construct(
        private EntityManagerInterface $em,
        private DestinoDaCampanhaRepository $destinos,
        private ConversaDoWhatsappRepository $conversas,
        private ConexaoAtivaDoWhatsapp $conexao,
        private ClienteDaMeta $meta,
        private GuardaDeEnvioDoWhatsapp $guarda,
        private FilaDaCampanha $fila,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    public function executar(int $destinoId): void
    {
        $preparo = $this->em->wrapInTransaction(fn (): ?DestinoDaCampanha => $this->preparar($destinoId));
        if (null === $preparo) {
            return;
        }
        $mensagem = $preparo->getMensagem();
        $modelo = $preparo->getCampanha()->getModelo();
        \assert(null !== $mensagem && null !== $modelo);
        try {
            $acesso = $this->conexao->acessoDe($preparo->getCampanha()->getTenant());
            $wamid = $this->meta->enviarModelo($acesso, DestinoNaMeta::doContato($preparo->getContato()), $modelo->getNome(), $modelo->getIdioma(), $preparo->getCampanha()->valoresPara($preparo->getContato()));
        } catch (FalhaNaMeta|WhatsappDesconectado $e) {
            $falha = $e instanceof FalhaNaMeta ? $e : new FalhaNaMeta(FalhaNaMeta::TOKEN_INVALIDO, 'Sem conexão ativa.');
            $this->concluir($preparo, $mensagem, null, $falha);
            if (\in_array($falha->codigo, self::PAUSAM_A_CAMPANHA, true)) {
                $this->pausarDepois($preparo->getCampanha(), 'meta_' . $falha->codigo);
            }

            return;
        } catch (\Throwable $erro) {
            $this->falharSemConfirmacao($preparo, $mensagem, $erro);
        }
        $this->confirmar($preparo, $mensagem, $wamid);
    }

    /**
     * Um erro qualquer entre a gravação da pendente e a resposta da Meta (o cofre, a rede, um defeito): a mensagem
     * fica em falha com a frase de conferir antes de reenviar, porque o modelo pode ter saído, e o erro sobe para o
     * registro. A fila não tenta de novo: o contato já saiu dela.
     */
    private function falharSemConfirmacao(DestinoDaCampanha $destino, MensagemDoWhatsapp $mensagem, \Throwable $erro): never
    {
        try {
            $this->concluir($destino, $mensagem, null, new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'Erro antes da resposta da Meta.', null, $erro));
        } catch (\Throwable) {
            // O banco caiu de vez: o erro que vale é o primeiro, que sobe abaixo.
        }

        throw $erro;
    }

    /**
     * Dentro da transação: trava o destino e a campanha (o cancelar do primário não cruza com o worker), confere tudo
     * e grava a mensagem pendente.
     */
    private function preparar(int $destinoId): ?DestinoDaCampanha
    {
        $destino = $this->destinos->travado($destinoId);
        if (null === $destino || !$destino->estaNaFila()) {
            return null;
        }
        $campanha = $destino->getCampanha();
        $this->em->refresh($campanha, LockMode::PESSIMISTIC_WRITE);
        if (SituacaoDaCampanha::Enviando !== $campanha->getSituacao()) {
            return null;
        }
        $motivoDaPausa = $this->motivoDaPausa($campanha);
        if (null !== $motivoDaPausa) {
            $this->pausar($campanha, $motivoDaPausa);

            return null;
        }

        return $this->conferirContato($destino);
    }

    /**
     * O contato de novo, na hora: fora da lista (com o motivo), de volta à fila pela cota, ou a mensagem pendente
     * gravada (o destino sai da fila na mesma transação).
     */
    private function conferirContato(DestinoDaCampanha $destino): ?DestinoDaCampanha
    {
        $campanha = $destino->getCampanha();
        $modelo = $campanha->getModelo();
        \assert(null !== $modelo);
        $contato = $destino->getContato();
        $this->em->refresh($contato);
        $conversa = $this->conversas->doContato($contato);
        $motivoFora = PublicoDoEnvio::motivoFora($contato, $conversa?->isArquivada() ?? false);
        if (null !== $motivoFora) {
            return $this->tirar($destino, $motivoFora);
        }
        $conversa ??= $this->novaConversa($destino);
        $recusa = $this->guarda->motivoParaModelo($conversa, $modelo->getSituacao());
        if (MotivoDaRecusaDoEnvio::CotaEsgotada === $recusa) {
            // A fila mora no mesmo banco: a volta do contato entra nesta transação.
            $this->fila->esperarACota((int) $destino->getId(), (int) $destino->getPosicao());

            return null;
        }
        if (null !== $recusa) {
            return $this->tirar($destino, MotivoForaDoEnvio::Bloqueado);
        }
        $mensagem = MensagemDoWhatsapp::modeloEnviado($conversa, null, $modelo, $modelo->preencher($campanha->valoresPara($contato)), $campanha->getCriadaPor(), $this->agora());
        $this->em->persist($mensagem);
        $destino->registrarEnvio($mensagem, $this->agora());
        $this->em->flush();

        return $destino;
    }

    /** Modelo apagado, fora da Meta ou que deixou de estar aprovado, ou conexão desligada: a campanha pausa. */
    private function motivoDaPausa(CampanhaDoWhatsapp $campanha): ?string
    {
        $modelo = $campanha->getModelo();
        if (null === $modelo || null === $modelo->getMetaId() || !$modelo->getSituacao()->podeSerEnviado()) {
            return 'modelo_indisponivel';
        }
        try {
            $this->conexao->doEscritorio($campanha->getTenant());
        } catch (WhatsappDesconectado) {
            return 'sem_conexao';
        }

        return null;
    }

    private function tirar(DestinoDaCampanha $destino, MotivoForaDoEnvio $motivo): null
    {
        $destino->tirarDaLista($motivo, $this->agora());
        $this->fecharSeAcabou($destino->getCampanha(), $destino);
        $this->em->flush();

        return null;
    }

    private function novaConversa(DestinoDaCampanha $destino): ConversaDoWhatsapp
    {
        $conversa = new ConversaDoWhatsapp($destino->getCampanha()->getTenant(), $destino->getContato());
        $this->em->persist($conversa);
        // A guarda consulta as mensagens da conversa: ela precisa do id antes.
        $this->em->flush();

        return $conversa;
    }

    /** A Meta já aceitou: o wamid não pode se perder (mesmo cuidado do envio de modelo do 2.5). */
    private function confirmar(DestinoDaCampanha $destino, MensagemDoWhatsapp $mensagem, string $wamid): void
    {
        try {
            $this->concluir($destino, $mensagem, $wamid, null);
        } catch (\Throwable $erro) {
            try {
                $this->em->getConnection()->executeStatement(
                    'UPDATE whatsapp_mensagem SET wamid = :wamid, situacao = :situacao WHERE id = :id AND wamid IS NULL',
                    ['wamid' => mb_substr($wamid, 0, 128), 'situacao' => SituacaoDaMensagem::Enviada->value, 'id' => $mensagem->getId()],
                );
            } catch (\Throwable) {
                // O banco caiu de vez: o erro que vale é o primeiro, que sobe abaixo.
            }

            throw $erro;
        }
    }

    private function concluir(DestinoDaCampanha $destino, MensagemDoWhatsapp $mensagem, ?string $wamid, ?FalhaNaMeta $falha): void
    {
        $this->em->wrapInTransaction(function () use ($destino, $mensagem, $wamid, $falha): void {
            if (null !== $wamid) {
                $mensagem->confirmarNaMeta($wamid);
            } elseif (null !== $falha) {
                $mensagem->falharNoEnvio($falha->codigo, self::textoDaFalha($falha));
            }
            $destino->registrarEnvio($mensagem, $this->agora());
            $this->fecharSeAcabou($destino->getCampanha(), $destino);
            $this->em->flush();
        });
    }

    /** Sem resposta ou com erro 5xx da Meta, o modelo pode ter saído: a frase manda conferir em vez de reenviar. */
    private static function textoDaFalha(FalhaNaMeta $falha): string
    {
        return FalhaNaMeta::SEM_RESPOSTA === $falha->codigo || ($falha->status ?? 0) >= 500
            ? EnviarModeloDoWhatsappUseCase::SEM_CONFIRMACAO
            : $falha->textoSimples();
    }

    /**
     * O último da fila conclui a campanha, com os números na trilha. A campanha é travada e relida, para dois workers
     * que acabam juntos não concluírem duas vezes.
     */
    private function fecharSeAcabou(CampanhaDoWhatsapp $campanha, DestinoDaCampanha $atual): void
    {
        $this->em->flush();
        if (0 !== $this->destinos->quantosNaFila($campanha)) {
            return;
        }
        $this->em->refresh($campanha, LockMode::PESSIMISTIC_WRITE);
        if (!$campanha->concluir($this->agora())) {
            return;
        }
        $numeros = $this->destinos->numeros($campanha);
        unset($numeros['fora_por_motivo']);
        $this->trilha->acrescentar($campanha->getTenant(), CategoriaDaTrilha::Envio, 'campanha_concluida', ['campanha_id' => $campanha->getId(), 'destino_id' => $atual->getId()] + $numeros);
    }

    private function pausar(CampanhaDoWhatsapp $campanha, string $motivo): void
    {
        if ($campanha->pausar()) {
            $this->trilha->acrescentar($campanha->getTenant(), CategoriaDaTrilha::Envio, 'campanha_pausada', ['campanha_id' => $campanha->getId(), 'motivo' => $motivo]);
        }
        $this->em->flush();
    }

    /** Depois da resposta da Meta, fora da transação do preparo: trava e relê a campanha antes de pausar. */
    private function pausarDepois(CampanhaDoWhatsapp $campanha, string $motivo): void
    {
        $this->em->wrapInTransaction(function () use ($campanha, $motivo): void {
            $this->em->refresh($campanha, LockMode::PESSIMISTIC_WRITE);
            $this->pausar($campanha, $motivo);
        });
    }

    private function agora(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->relogio->now());
    }
}
