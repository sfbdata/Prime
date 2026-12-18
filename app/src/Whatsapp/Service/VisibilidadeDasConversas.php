<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Service\AcessoAPasta;
use App\Service\PermissionChecker;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConversa;
use Doctrine\ORM\QueryBuilder;

/**
 * Quem vê qual conversa (spec whatsapp-api-oficial-1812, §10 B4, aprovada pelo Farlei em 18/12): o primário vê todas;
 * o colaborador vê as sem responsável, as atribuídas a ele e as ligadas a uma pasta que ele pode ver (permissão de
 * pastas e o cadeado da pasta, pelo {@see AcessoAPasta}). Vale na lista e em toda rota que abre uma conversa pelo id.
 */
final readonly class VisibilidadeDasConversas
{
    public function __construct(
        private PrimarioDoWhatsapp $primario,
        private PermissionChecker $permissionChecker,
        private AcessoAPasta $acessoAPasta,
    ) {
    }

    public function podeVer(User $usuario, Tenant $tenant, ConversaDoWhatsapp $conversa): bool
    {
        if ($conversa->getTenant()?->getId() !== $tenant->getId()) {
            return false;
        }
        if ($this->primario->ehPrimario($usuario, $tenant)) {
            return true;
        }
        $responsavel = $conversa->getResponsavel();
        if (null === $responsavel || $responsavel->getId() === $usuario->getId()) {
            return true;
        }
        $pasta = $conversa->getPasta();

        return null !== $pasta && $this->permissionChecker->canAccessModule($usuario, $tenant, 'pastas') && $this->acessoAPasta->podeVer($usuario, $pasta);
    }

    /**
     * A conversa aberta está com outra pessoa e quem pergunta não é o primário (aviso V4): o colaborador não responde
     * nem anota nela. Conversa finalizada ou sem responsável não tem dono.
     */
    public function ehDeOutro(User $usuario, Tenant $tenant, ConversaDoWhatsapp $conversa): bool
    {
        $responsavel = $conversa->getResponsavel();

        return null !== $responsavel
            && $responsavel->getId() !== $usuario->getId()
            && SituacaoDaConversa::Aberta === $conversa->getSituacao()
            && !$this->primario->ehPrimario($usuario, $tenant);
    }

    /**
     * Restringe a consulta da lista (alias `$c` da conversa) ao que o usuário vê. A conversa ligada a pasta entra se a
     * pessoa tem a permissão de pastas e a pasta não está oculta para ela pelo cadeado.
     */
    public function restringir(QueryBuilder $qb, string $c, User $usuario, Tenant $tenant): void
    {
        if ($this->primario->ehPrimario($usuario, $tenant)) {
            return;
        }
        $criterios = [$c . '.responsavel IS NULL', $c . '.responsavel = :visivel_usuario'];
        if ($this->permissionChecker->canAccessModule($usuario, $tenant, 'pastas')) {
            $ocultas = $this->acessoAPasta->idsDasPastasOcultas($usuario, $tenant);
            $criterios[] = [] === $ocultas
                ? $c . '.pasta IS NOT NULL'
                : '(' . $c . '.pasta IS NOT NULL AND IDENTITY(' . $c . '.pasta) NOT IN (:visivel_ocultas))';
            if ([] !== $ocultas) {
                $qb->setParameter('visivel_ocultas', $ocultas);
            }
        }
        $qb->andWhere('(' . implode(' OR ', $criterios) . ')')->setParameter('visivel_usuario', $usuario);
    }
}
