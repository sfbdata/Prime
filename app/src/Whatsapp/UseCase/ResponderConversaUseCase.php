<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Message\EnviarMensagemDoWhatsapp;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Responder em texto na central (PR 2.2, spec §3.2): a mensagem nasce `pendente` e a resposta da tela é imediata; o
 * envio à Meta vai pela fila `whatsapp`, na MESMA transação da mensagem (transporte doctrine), e o carimbo muda quando
 * a Meta confirma.
 *
 * 1. A conversa tem de ser do escritório e visível para a pessoa (B4); senão, "não encontrada".
 * 2. A guarda única de envio (O2) confere a janela de 24 horas e o bloqueio antes de gravar (o descadastro não trava,
 *    B15); o handler da fila confere de novo antes de chamar a Meta.
 * 3. Conversa sem responsável passa a ser de quem respondeu (como no desenho), com registro na trilha.
 * 4. A trilha registra o envio sem o texto (O4).
 */
final readonly class ResponderConversaUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoWhatsappRepository $conversas,
        private VisibilidadeDasConversas $visibilidade,
        private GuardaDeEnvioDoWhatsapp $guarda,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private MessageBusInterface $bus,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws EnvioRecusado
     * @throws \InvalidArgumentException texto vazio ou longo demais
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, string $texto): MensagemDoWhatsapp
    {
        $conversa = $this->conversas->doEscritorio($tenant, $conversaId);
        if (null === $conversa || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }
        $this->guarda->exigirTexto($conversa);

        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $texto): MensagemDoWhatsapp {
            $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
            $mensagem = MensagemDoWhatsapp::enviada($conversa, $conversa->getAtendimentoAtual(), $texto, $usuario, $agora);
            $this->em->persist($mensagem);
            $conversa->responder($agora, (string) $mensagem->getTexto());
            $conversa->getAtendimentoAtual()?->registrarResposta($agora);
            $assumiu = $conversa->assumirSeLivre($usuario, $agora);
            $this->em->flush();
            $papel = $this->papel->de($usuario, $tenant);
            if ($assumiu) {
                // "Responsável alterado" fica em Geral no filtro do desenho.
                $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Geral, 'conversa_assumida', ['ao_responder' => true], $usuario, $papel, $conversa->getId());
            }
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Responsavel, // 'resp': "Mensagens respondidas" no desenho
                'mensagem_respondida',
                ['mensagem_id' => $mensagem->getId()],
                $usuario,
                $papel,
                $conversa->getId(),
            );
            $this->em->flush();
            $this->bus->dispatch(new EnviarMensagemDoWhatsapp((int) $mensagem->getId()));

            return $mensagem;
        });
    }
}
