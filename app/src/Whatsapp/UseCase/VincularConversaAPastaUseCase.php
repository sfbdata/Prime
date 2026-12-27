<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Service\RegistroDoSistemaNaPasta;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\PastaRecusadaNaConversa;
use App\Whatsapp\Service\ConversaDoPainelDoContato;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\PastaDaConversa;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Vincular a uma pasta" / "Trocar a pasta vinculada" (F46, F56, F82, F88; PR 2.4b). "O vínculo deixa a conversa
 * visível no histórico da pasta": um cartão do sistema do tipo `whatsapp` no Registro da pasta. A pasta passa pelo
 * cadeado e pede "movimentar"; a conversa aberta de outra pessoa só o primário vincula (V4), porque o vínculo muda
 * quem vê a conversa (B4).
 */
final readonly class VincularConversaAPastaUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoPainelDoContato $conversaDoPainel,
        private PastaDaConversa $pastaDaConversa,
        private RegistroDoSistemaNaPasta $registro,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws PastaRecusadaNaConversa
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, int $pastaId): void
    {
        $conversa = $this->conversaDoPainel->paraMudar($usuario, $tenant, $conversaId);
        $pasta = $this->pastaDaConversa->paraVincular($usuario, $tenant, $pastaId);
        $anterior = $conversa->getPasta();
        if ($anterior?->getId() === $pasta->getId()) {
            return;
        }
        $texto = \sprintf('Conversa do WhatsApp com %s vinculada a esta pasta.', $this->pastaDaConversa->quem($conversa->getContato()));

        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $pasta, $anterior, $texto): void {
            $conversa->vincularPasta($pasta);
            $this->registro->registrar($pasta, $usuario, 'whatsapp', $texto);
            $dados = ['pasta_id' => $pasta->getId(), 'pasta_anterior_id' => $anterior?->getId()];
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Pasta, 'pasta_vinculada', $dados, $usuario, $this->papel->de($usuario, $tenant), $conversa->getId());
            $this->em->flush();
        });
    }
}
