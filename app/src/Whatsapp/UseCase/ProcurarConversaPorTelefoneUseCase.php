<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Repository\ContatoDoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\TelefoneDaNovaConversa;
use App\Whatsapp\Service\VisibilidadeDasConversas;

/**
 * O primeiro passo da "Nova conversa" (desenho 22): já existe conversa do escritório com este telefone? Se existe e a
 * pessoa a vê (B4), a tela abre a existente. Se existe e ela não vê, a resposta diz só que existe: o id não vaza.
 */
final readonly class ProcurarConversaPorTelefoneUseCase
{
    public function __construct(
        private TelefoneDaNovaConversa $telefones,
        private ContatoDoWhatsappRepository $contatos,
        private ConversaDoWhatsappRepository $conversas,
        private VisibilidadeDasConversas $visibilidade,
    ) {
    }

    /**
     * @return array{conversaId: int|null, visivel: bool, existe: bool}
     *
     * @throws PedidoRecusadoNoWhatsapp telefone que não fecha
     */
    public function executar(User $usuario, Tenant $tenant, string $telefone): array
    {
        $tel = $this->telefones->normalizar($telefone);
        $contato = $this->contatos->doEscritorio($tenant, $tel->digitos, null);
        $conversa = null === $contato ? null : $this->conversas->doContato($contato);
        if (null === $conversa) {
            return ['conversaId' => null, 'visivel' => false, 'existe' => false];
        }
        $visivel = $this->visibilidade->podeVer($usuario, $tenant, $conversa);

        return ['conversaId' => $visivel ? $conversa->getId() : null, 'visivel' => $visivel, 'existe' => true];
    }
}
