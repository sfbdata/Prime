<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Service\RegraDosMasters;
use App\Repository\UserTenantRepository;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * A guarda da B5 (spec whatsapp-api-oficial-1812, §5 e §10 B5): o Master da plataforma não lê as conversas de um
 * escritório do qual ele não é membro. A chave do catálogo, a liberação e o `PermissionChecker` deixam o Master passar
 * em qualquer escritório; aqui, o acesso que vem só do papel de Master é recusado. No escritório em que ele tem vínculo
 * ativo de membro (o do Farlei, piloto), vale a regra da B4 como para qualquer usuário.
 *
 * Toda rota de conversa, mensagem, mídia e anexo chama esta guarda antes de qualquer consulta. O webhook da Meta não
 * passa por aqui (não tem sessão).
 */
final readonly class MasterNaoLeConversas
{
    public function __construct(
        private RegraDosMasters $regraDosMasters,
        private UserTenantRepository $vinculos,
    ) {
    }

    /** O acesso ao escritório vem só do papel de Master, sem vínculo ativo de membro. */
    public function soMaster(User $usuario, Tenant $tenant): bool
    {
        return $this->regraDosMasters->ehMaster($usuario) && null === $this->vinculos->findAtivoPorUserETenant($usuario, $tenant);
    }

    public function exigirQueNaoSejaSoMaster(User $usuario, Tenant $tenant): void
    {
        if ($this->soMaster($usuario, $tenant)) {
            throw new AccessDeniedException('O Master da plataforma não lê as conversas de um escritório do qual não é membro.');
        }
    }
}
