<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\MensagemNaoEncontrada;
use App\Whatsapp\Service\MensagemNaCentral;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Importante" (estrela, F67) e "Destacar em amarelo" (F69) no botão direito da mensagem (PR 2.4a). As duas marcas
 * valem para a equipe toda e só existem no BlueJus: nada vai para a Meta.
 *
 * 1. A mensagem é do escritório e a pessoa vê a conversa (B4); na conversa aberta de outro responsável, só o primário
 *    marca (V4), como na resposta.
 * 2. Mensagem apagada não ganha marca (o apagamento tira as duas).
 */
final readonly class MarcarMensagemDaCentralUseCase
{
    public function __construct(
        private MensagemNaCentral $mensagens,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @throws MensagemNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws \InvalidArgumentException mensagem apagada
     */
    public function importante(User $usuario, Tenant $tenant, int $mensagemId, bool $importante): MensagemDoWhatsapp
    {
        return $this->marcar($usuario, $tenant, $mensagemId, static fn (MensagemDoWhatsapp $m) => $m->marcarImportante($importante));
    }

    /**
     * @throws MensagemNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws \InvalidArgumentException mensagem apagada
     */
    public function destacar(User $usuario, Tenant $tenant, int $mensagemId, bool $destacada): MensagemDoWhatsapp
    {
        return $this->marcar($usuario, $tenant, $mensagemId, static fn (MensagemDoWhatsapp $m) => $m->destacar($destacada));
    }

    /**
     * Trava a mensagem e relê antes de marcar: o B6 apaga em lote, sem passar pela entidade já carregada, e a marca não
     * pode voltar a uma mensagem apagada.
     *
     * @param \Closure(MensagemDoWhatsapp): mixed $marca
     */
    private function marcar(User $usuario, Tenant $tenant, int $mensagemId, \Closure $marca): MensagemDoWhatsapp
    {
        $mensagem = $this->mensagens->paraMudar($usuario, $tenant, $mensagemId);
        $marcou = $this->em->wrapInTransaction(function () use ($mensagem, $marca): bool {
            $this->em->refresh($mensagem, LockMode::PESSIMISTIC_WRITE);
            if ($mensagem->estaApagada()) {
                return false;
            }
            $marca($mensagem);
            $this->em->flush();

            return true;
        });
        if (!$marcou) {
            throw new \InvalidArgumentException('Esta mensagem foi apagada.');
        }

        return $mensagem;
    }
}
