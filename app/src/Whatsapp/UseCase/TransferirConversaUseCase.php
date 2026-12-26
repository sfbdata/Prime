<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\ConversaNoAtendimentoOutput;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\AtendimentoDeOutraPessoaException;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\DadoInvalidoNoWhatsappException;
use App\Whatsapp\Service\ConversaVisivel;
use App\Whatsapp\Service\EquipeDoWhatsapp;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "Transferir atendimento" (F45; desenho: "A conversa inteira vai junto, com o histórico e as notas internas. A troca
 * fica registrada."). Quem vê a conversa (B4) pode transferi-la para alguém da equipe com vínculo ativo no escritório e
 * acesso ao WhatsApp ({@see EquipeDoWhatsapp}). A troca vai para a trilha, na categoria geral (a resp é "Mensagens respondidas").
 */
final readonly class TransferirConversaUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversaVisivel $conversaVisivel,
        private EquipeDoWhatsapp $equipe,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws AtendimentoDeOutraPessoaException a conversa aberta é de outra pessoa e quem pede não é o primário (V4)
     * @throws DadoInvalidoNoWhatsappException quem receberia não é da equipe do WhatsApp ou já é o responsável
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, int $paraUsuarioId): ConversaNoAtendimentoOutput
    {
        $conversa = $this->conversaVisivel->buscarParaMudarOAtendimento($usuario, $tenant, $conversaId);
        $para = $this->equipe->membro($tenant, $paraUsuarioId)
            ?? throw new DadoInvalidoNoWhatsappException('whatsapp.recusa.transferir_quem');

        $de = $conversa->getResponsavel()?->getId();
        // A recusa da entidade vem antes da transação: dentro dela, a exceção fecharia o EntityManager.
        $conversa->transferir($para, \DateTimeImmutable::createFromInterface($this->relogio->now()));

        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $para, $de): ConversaNoAtendimentoOutput {
            $this->em->flush();
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Geral,
                'conversa_transferida',
                ['de_id' => $de, 'para_id' => $para->getId()],
                $usuario,
                $this->papel->de($usuario, $tenant),
                $conversa->getId(),
            );
            $this->em->flush();

            return ConversaNoAtendimentoOutput::daConversa($conversa);
        });
    }
}
