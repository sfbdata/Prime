<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Service\ConversaDoPainelDoContato;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Observações internas" do painel (F83; PR 2.4b): texto livre, visível só para a equipe, gravado ao sair do campo. A
 * trilha registra que mudou, nunca o texto.
 */
final readonly class SalvarObservacoesDoContatoUseCase
{
    public const MAXIMO = 4000;

    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoPainelDoContato $conversaDoPainel,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws \InvalidArgumentException texto longo demais
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, string $observacoes): void
    {
        $conversa = $this->conversaDoPainel->paraMudar($usuario, $tenant, $conversaId);
        if (mb_strlen(trim($observacoes)) > self::MAXIMO) {
            throw new \InvalidArgumentException(\sprintf('As observações passam de %d caracteres.', self::MAXIMO));
        }
        $contato = $conversa->getContato();
        $antes = $contato->getObservacoes();
        $contato->anotar($observacoes);
        if ($contato->getObservacoes() === $antes) {
            return;
        }

        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $contato): void {
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Geral, 'observacoes_do_contato', ['contato_id' => $contato->getId()], $usuario, $this->papel->de($usuario, $tenant), $conversa->getId());
            $this->em->flush();
        });
    }
}
