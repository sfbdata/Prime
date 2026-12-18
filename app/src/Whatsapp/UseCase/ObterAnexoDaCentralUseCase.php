<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Doctrine\ORM\EntityManagerInterface;

/**
 * O anexo de uma mensagem para a central (áudio, figurinha, foto, documento): só do escritório, só de conversa que a
 * pessoa vê (B4) e só se já foi baixado. A autorização vem antes da chave (INV-5); quem entrega é o controller.
 */
final readonly class ObterAnexoDaCentralUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private VisibilidadeDasConversas $visibilidade,
    ) {
    }

    /** @throws ConversaNaoEncontrada anexo inexistente, de outro escritório, de conversa que a pessoa não vê, indisponível, apagado ou de mensagem apagada */
    public function executar(User $usuario, Tenant $tenant, int $anexoId): AnexoDoWhatsapp
    {
        $anexo = $this->em->getRepository(AnexoDoWhatsapp::class)->findOneBy(['id' => $anexoId, 'tenant' => $tenant]);
        if (!$anexo instanceof AnexoDoWhatsapp
            || SituacaoDoAnexo::Disponivel !== $anexo->getSituacao()
            || null !== $anexo->getApagadoEm()
            || null !== $anexo->getMensagem()->getApagadaEm()
            || !$this->visibilidade->podeVer($usuario, $tenant, $anexo->getMensagem()->getConversa())) {
            throw new ConversaNaoEncontrada();
        }

        return $anexo;
    }
}
