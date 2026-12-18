<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Enum\OrigemDoConsentimento;
use App\Whatsapp\Enum\TipoDeConsentimento;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\RegistroDeConsentimento;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Registrar descadastramento" (menu da conversa, desenho 22): o cliente pediu ao escritório para não receber mais
 * mensagens. Qualquer pessoa com o módulo registra (§5). O consentimento fica retirado, com origem
 * `pedido_do_cliente` e quem registrou, e o contato sai do envio em massa (3.1). A conversa individual segue normal,
 * com texto e modelo (decisão B15).
 *
 * Só conversa do escritório. Registrar de novo quem já está descadastrado não grava nada. O consentimento dado só
 * entra pela planilha do 3.1 (decisão B14), nunca por aqui.
 */
final readonly class RegistrarDescadastroDoWhatsappUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoWhatsappRepository $conversas,
        private RegistroDeConsentimento $registro,
    ) {
    }

    /** Devolve se gravou. */
    public function executar(User $usuario, Tenant $tenant, int $conversaId): bool
    {
        $conversa = $this->conversas->doEscritorioPorId($tenant, $conversaId)
            ?? throw new PedidoRecusadoNoWhatsapp('Conversa não encontrada.');

        return $this->em->wrapInTransaction(fn (): bool => $this->registro->registrar(
            $conversa->getContato(),
            TipoDeConsentimento::Retirado,
            OrigemDoConsentimento::PedidoDoCliente,
            $usuario,
            conversaId: $conversa->getId(),
        ));
    }
}
