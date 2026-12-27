<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\SituacaoDaConversa;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Message\EnviarMensagemDoWhatsapp;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\UseCase\ResponderConversaUseCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * O caminho comum de tudo o que a central envia além do texto digitado (PR 2.4a: arquivo, vários arquivos, cartão de
 * contato, encaminhar), com as mesmas regras da resposta ({@see ResponderConversaUseCase}):
 *
 * 1. A conversa é do escritório e a pessoa a vê (B4); a de outro responsável só o primário (V4); a guarda única (O2)
 *    confere a janela de 24 horas e o bloqueio antes de gravar.
 * 2. Depois de gravar a mensagem `pendente`: a conversa mostra o resumo, o atendimento conta a resposta, quem envia
 *    assume a conversa sem responsável (com trilha) e o primário que entra na conversa de outro deixa a nota do desenho.
 * 3. A trilha registra o envio sem o texto (O4) e a mensagem entra na fila `whatsapp` na MESMA transação.
 */
final readonly class SaidaDaCentral
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoWhatsappRepository $conversas,
        private VisibilidadeDasConversas $visibilidade,
        private GuardaDeEnvioDoWhatsapp $guarda,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws EnvioRecusado
     */
    public function conversaParaEnviar(User $usuario, Tenant $tenant, int $conversaId): ConversaDoWhatsapp
    {
        $conversa = $this->conversas->doEscritorio($tenant, $conversaId);
        if (null === $conversa || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }
        if ($this->visibilidade->ehDeOutro($usuario, $tenant, $conversa)) {
            throw new ConversaDeOutroResponsavel($conversa->getResponsavel()?->getFullName() ?? '');
        }
        $this->guarda->exigirTexto($conversa);

        return $conversa;
    }

    /**
     * Fecha a saída das mensagens já criadas (ainda não persistidas), na ordem. Chame DENTRO da transação.
     *
     * @param list<MensagemDoWhatsapp> $mensagens
     * @param array<string, mixed>     $dados     o que a trilha guarda além dos ids (nunca texto)
     */
    public function registrar(
        User $usuario,
        Tenant $tenant,
        ConversaDoWhatsapp $conversa,
        array $mensagens,
        string $acao,
        array $dados = [],
        CategoriaDaTrilha $categoria = CategoriaDaTrilha::Envio,
    ): void {
        foreach ($mensagens as $mensagem) {
            $this->em->persist($mensagem);
            $conversa->responder($mensagem->getMomento(), self::resumo($mensagem));
            $conversa->getAtendimentoAtual()?->registrarResposta($mensagem->getMomento());
        }
        $primeira = $mensagens[0] ?? throw new \LogicException('Nada para enviar.');
        $this->anotarEntradaDoPrimario($usuario, $conversa, $mensagens[\count($mensagens) - 1]);
        $assumiu = $conversa->assumirSeLivre($usuario, $primeira->getMomento());
        $this->em->flush();

        $papel = $this->papel->de($usuario, $tenant);
        if ($assumiu) {
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Responsavel, 'conversa_assumida', ['ao_responder' => true], $usuario, $papel, $conversa->getId());
        }
        $ids = array_map(static fn (MensagemDoWhatsapp $m): int => (int) $m->getId(), $mensagens);
        $this->trilha->acrescentar($tenant, $categoria, $acao, ['mensagem_ids' => $ids] + $dados, $usuario, $papel, $conversa->getId());
        $this->em->flush();
        foreach ($ids as $id) {
            $this->bus->dispatch(new EnviarMensagemDoWhatsapp($id));
        }
    }

    /** Para quem grava junto com a saída (o anexo do arquivo enviado), dentro da mesma transação. */
    public function persistir(object $entidade): void
    {
        $this->em->persist($entidade);
    }

    /** O que a lista mostra embaixo do nome: a legenda, ou o tipo do que saiu (como no recebimento). */
    public static function resumo(MensagemDoWhatsapp $mensagem): string
    {
        $texto = $mensagem->getTexto();
        if (null !== $texto && '' !== $texto) {
            return $texto;
        }

        return match ($mensagem->getTipo()) {
            TipoDeMensagem::Imagem => 'Foto',
            TipoDeMensagem::Documento => 'Documento',
            TipoDeMensagem::Audio => 'Áudio',
            TipoDeMensagem::Video => 'Vídeo',
            TipoDeMensagem::Figurinha => 'Figurinha',
            TipoDeMensagem::Contato => 'Contato: ' . ($mensagem->getContatoCompartilhado()[0]['nome'] ?? ''),
            default => 'Mensagem',
        };
    }

    /** A nota do desenho quando o primário envia na conversa que outra pessoa conduz (aviso V4), logo depois do último envio. */
    private function anotarEntradaDoPrimario(User $usuario, ConversaDoWhatsapp $conversa, MensagemDoWhatsapp $ultima): void
    {
        $responsavel = $conversa->getResponsavel();
        if (null === $responsavel || $responsavel->getId() === $usuario->getId() || SituacaoDaConversa::Aberta !== $conversa->getSituacao()) {
            return;
        }
        $texto = \sprintf(ResponderConversaUseCase::NOTA_DO_PRIMARIO, $responsavel->getFullName() ?? '');
        $this->em->persist(MensagemDoWhatsapp::nota($conversa, $conversa->getAtendimentoAtual(), $texto, $usuario, $ultima->getMomento()->modify('+1 millisecond')));
    }
}
