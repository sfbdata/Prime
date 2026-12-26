<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Pasta\Service\AcessoAPasta;
use App\Service\PermissionChecker;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConversa;
use Doctrine\ORM\EntityManagerInterface;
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
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * Os ids das conversas que a pessoa vê, na ordem da consulta, sem carregar as conversas: a consulta corta pela
     * {@see restringir()} e a conversa que entrou só pela pasta passa pelo {@see AcessoAPasta}, como no
     * {@see podeVer()}. É a base dos KPIs e da busca da central, que contam todas as conversas e não só as da tela.
     * Cada conversa sai uma vez só: a consulta da central junta as etiquetas, e a conversa com duas etiquetas vem em
     * duas linhas (sem isso, os 300 ids da lista teriam repetição e menos de 300 conversas).
     *
     * @return list<int>
     */
    public function idsVisiveis(QueryBuilder $qb, string $c, User $usuario, Tenant $tenant): array
    {
        $this->restringir($qb, $c, $usuario, $tenant);
        /** @var list<array{conversa_id: int|string, pasta_id: int|string|null, responsavel_id: int|string|null}> $linhas */
        $linhas = $qb->select($c . '.id AS conversa_id', 'IDENTITY(' . $c . '.pasta) AS pasta_id', 'IDENTITY(' . $c . '.responsavel) AS responsavel_id')
            ->getQuery()->getArrayResult();
        $primario = $this->primario->ehPrimario($usuario, $tenant);
        $pastasQueVe = [];
        $ids = [];
        foreach ($linhas as $linha) {
            if (isset($ids[(int) $linha['conversa_id']])) {
                continue;
            }
            $pelaPasta = !$primario && null !== $linha['responsavel_id'] && (int) $linha['responsavel_id'] !== $usuario->getId();
            if ($pelaPasta) {
                $pasta = (int) $linha['pasta_id'];
                $pastasQueVe[$pasta] ??= $this->acessoAPasta->podeVer($usuario, $this->em->getReference(Pasta::class, $pasta));
                if (!$pastasQueVe[$pasta]) {
                    continue;
                }
            }
            $ids[(int) $linha['conversa_id']] = (int) $linha['conversa_id'];
        }

        return array_values($ids);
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
