<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\ConversaNoAtendimentoOutput;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EtiquetaDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\ItemNaoEncontradoNoWhatsapp;
use App\Whatsapp\Repository\EtiquetaDoWhatsappRepository;
use App\Whatsapp\Service\ConversaVisivel;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Etiquetas da conversa" (C23): marca ou desmarca uma etiqueta do escritório na conversa que a pessoa vê (B4). A
 * etiqueta de outro escritório é "não encontrada". A troca vai para a trilha, na categoria geral, só com os ids.
 * Marcar o que já está marcado (ou desmarcar o que não está) não grava nada. Duas marcações iguais ao mesmo tempo (duplo
 * clique, duas telas): a chave da ponte recusa a segunda, que devolve o estado pedido sem erro 500; a trilha fica com a
 * da primeira.
 */
final readonly class MarcarEtiquetaNaConversaUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversaVisivel $conversaVisivel,
        private EtiquetaDoWhatsappRepository $etiquetas,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws ItemNaoEncontradoNoWhatsapp a etiqueta não é do escritório
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, int $etiquetaId, bool $marcar): ConversaNoAtendimentoOutput
    {
        $conversa = $this->conversaVisivel->buscar($usuario, $tenant, $conversaId);
        $etiqueta = ($etiquetaId > 0 ? $this->etiquetas->doEscritorio($tenant, $etiquetaId) : null)
            ?? throw new ItemNaoEncontradoNoWhatsapp();

        $mudou = $marcar ? $conversa->aplicarEtiqueta($etiqueta) : $conversa->removerEtiqueta($etiqueta);
        if (!$mudou) {
            return ConversaNoAtendimentoOutput::daConversa($conversa);
        }

        try {
            return $this->gravar($usuario, $tenant, $conversa, $etiqueta, $marcar);
        } catch (UniqueConstraintViolationException) {
            return ConversaNoAtendimentoOutput::daConversa($conversa);
        }
    }

    private function gravar(User $usuario, Tenant $tenant, ConversaDoWhatsapp $conversa, EtiquetaDoWhatsapp $etiqueta, bool $marcar): ConversaNoAtendimentoOutput
    {
        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $etiqueta, $marcar): ConversaNoAtendimentoOutput {
            $this->em->flush();
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Geral,
                $marcar ? 'etiqueta_aplicada' : 'etiqueta_removida',
                ['etiqueta_id' => $etiqueta->getId()],
                $usuario,
                $this->papel->de($usuario, $tenant),
                $conversa->getId(),
            );
            $this->em->flush();

            return ConversaNoAtendimentoOutput::daConversa($conversa);
        });
    }
}
