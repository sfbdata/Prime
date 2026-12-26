<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\SituacaoDaConversa;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaJaAssumida;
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
 * 5. A mensagem de segurança do modal do código do dia (F120) passa por aqui com `$seguranca` ('orientacao' ou
 *    'aviso'): fica marcada como de segurança e a trilha diz qual foi.
 */
final readonly class ResponderConversaUseCase
{
    public const NOTA_DO_PRIMARIO = 'Resposta enviada pelo gestor master, com o atendimento sob responsabilidade de %s.';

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
     * @throws ConversaDeOutroResponsavel
     * @throws EnvioRecusado
     * @throws ConversaJaAssumida outra pessoa assumiu a conversa livre ao mesmo tempo
     * @throws \InvalidArgumentException texto vazio ou longo demais
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, string $texto, ?string $seguranca = null): MensagemDoWhatsapp
    {
        $conversa = $this->conversaQuePodeResponder($usuario, $tenant, $conversaId);
        // O texto antes da guarda e fora da transação: vazio é "mensagem vazia", não "fora da janela", e a exceção não
        // fecha o EntityManager.
        MensagemDoWhatsapp::textoValido($texto);
        $this->guarda->exigirTexto($conversa);

        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $texto, $seguranca): MensagemDoWhatsapp {
            $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
            $mensagem = MensagemDoWhatsapp::enviada($conversa, $conversa->getAtendimentoAtual(), $texto, $usuario, $agora);
            if (null !== $seguranca) {
                $mensagem->marcarDeSeguranca();
            }
            $this->em->persist($mensagem);
            $conversa->responder($agora, (string) $mensagem->getTexto());
            $conversa->getAtendimentoAtual()?->registrarResposta($agora);
            $this->anotarRespostaDoPrimario($usuario, $conversa, $agora);
            $assumiu = $this->assumirSeLivre($usuario, $conversa, $agora);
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
                null === $seguranca ? ['mensagem_id' => $mensagem->getId()] : ['mensagem_id' => $mensagem->getId(), 'seguranca' => $seguranca],
                $usuario,
                $papel,
                $conversa->getId(),
            );
            $this->em->flush();
            $this->bus->dispatch(new EnviarMensagemDoWhatsapp((int) $mensagem->getId()));

            return $mensagem;
        });
    }

    /**
     * Quem responde a conversa sem responsável a assume, no UPDATE condicional do repositório: se outra pessoa assumiu
     * entre a leitura e agora, a transação inteira desiste (a resposta não é gravada nem enviada).
     *
     * @throws ConversaJaAssumida
     */
    private function assumirSeLivre(User $usuario, ConversaDoWhatsapp $conversa, \DateTimeImmutable $agora): bool
    {
        if (null !== $conversa->getResponsavel()) {
            return false;
        }
        if (!$this->conversas->assumirSeLivre($conversa, $usuario)) {
            throw new ConversaJaAssumida();
        }

        return $conversa->assumirSeLivre($usuario, $agora);
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     */
    private function conversaQuePodeResponder(User $usuario, Tenant $tenant, int $conversaId): ConversaDoWhatsapp
    {
        $conversa = $this->conversas->doEscritorio($tenant, $conversaId);
        if (null === $conversa || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }
        if ($this->visibilidade->ehDeOutro($usuario, $tenant, $conversa)) {
            throw new ConversaDeOutroResponsavel($conversa->getResponsavel()?->getFullName() ?? '');
        }

        return $conversa;
    }

    /**
     * O primário respondeu a conversa que outra pessoa conduz (aviso V4): a conversa ganha a nota do desenho, logo depois
     * da resposta, para a equipe ver quem entrou no atendimento.
     */
    private function anotarRespostaDoPrimario(User $usuario, ConversaDoWhatsapp $conversa, \DateTimeImmutable $agora): void
    {
        $responsavel = $conversa->getResponsavel();
        if (null === $responsavel || $responsavel->getId() === $usuario->getId() || SituacaoDaConversa::Aberta !== $conversa->getSituacao()) {
            return;
        }
        $texto = \sprintf(self::NOTA_DO_PRIMARIO, $responsavel->getFullName() ?? '');
        $this->em->persist(MensagemDoWhatsapp::nota($conversa, $conversa->getAtendimentoAtual(), $texto, $usuario, $agora->modify('+1 millisecond')));
    }
}
