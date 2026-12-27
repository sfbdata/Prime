<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\SaidaDaCentral;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "Enviar contato" (F91), na central (PR 2.4a): o cartão de uma pessoa da lista de conversas vai para o contato da
 * conversa aberta.
 *
 * 1. A conversa de destino passa pelas regras de envio ({@see SaidaDaCentral}).
 * 2. O contato escolhido sai de uma conversa que a pessoa VÊ (B4): quem não vê a conversa não vê o telefone. Contato
 *    sem telefone (só o identificador da Meta) não tem cartão.
 * 3. O cartão leva o nome que o escritório mostra e o telefone; a trilha registra o envio sem nome nem número (O4).
 */
final readonly class EnviarContatoDaCentralUseCase
{
    public function __construct(
        private SaidaDaCentral $saida,
        private ConversaDoWhatsappRepository $conversas,
        private VisibilidadeDasConversas $visibilidade,
        private EntityManagerInterface $em,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws EnvioRecusado
     * @throws \InvalidArgumentException contato sem telefone
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, int $conversaDoContatoId): MensagemDoWhatsapp
    {
        $doContato = $this->conversas->doEscritorio($tenant, $conversaDoContatoId);
        if (null === $doContato || !$this->visibilidade->podeVer($usuario, $tenant, $doContato)) {
            throw new ConversaNaoEncontrada();
        }
        $contato = $doContato->getContato();
        $telefone = $contato->getTelefoneE164();
        if (null === $telefone || '' === $telefone) {
            throw new \InvalidArgumentException('Este contato não tem telefone para enviar.');
        }
        $conversa = $this->saida->conversaParaEnviar($usuario, $tenant, $conversaId);

        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $contato, $telefone): MensagemDoWhatsapp {
            $mensagem = MensagemDoWhatsapp::contatoEnviado(
                $conversa,
                $conversa->getAtendimentoAtual(),
                [['nome' => $contato->getNomeParaMostrar(), 'telefones' => ['+' . $telefone]]],
                $usuario,
                \DateTimeImmutable::createFromInterface($this->relogio->now()),
            );
            $this->saida->registrar($usuario, $tenant, $conversa, [$mensagem], 'contato_enviado', ['contato_id' => $contato->getId()]);

            return $mensagem;
        });
    }
}
