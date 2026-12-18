<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Repository\PastaRepository;
use App\Service\PermissionChecker;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * A busca da janela "Vincular a uma pasta" (F88; PR 2.4b): "Buscar entre as pastas do escritório". Reaproveita a busca
 * de vínculo da Pasta (`buscarParaVinculoEmCampos`: escritório, fora da lixeira, só a pasta que a pessoa edita pelo
 * cadeado, número, cliente e ação sem acento). Termo vazio: as mais recentes. Sem a permissão de pastas, 403.
 */
final readonly class BuscarPastasParaAConversaUseCase
{
    public const LIMITE = 20;

    public function __construct(
        private PastaRepository $pastas,
        private PermissionChecker $permissionChecker,
    ) {
    }

    /** @return list<array{id: int, titulo: string, detalhe: string}> */
    public function executar(User $usuario, Tenant $tenant, string $termo): array
    {
        if (!$this->permissionChecker->canAccessModule($usuario, $tenant, 'pastas')) {
            throw new AccessDeniedException('Sem acesso às pastas.');
        }
        $linhas = $this->pastas->buscarParaVinculoEmCampos(mb_substr(trim($termo), 0, 100), $tenant, $usuario, self::LIMITE);

        return array_map(static fn (array $l): array => [
            'id' => $l['id'],
            'titulo' => implode(' · ', array_filter([$l['nup'], $l['acao']], static fn (string $p): bool => '' !== trim($p))) ?: 'Pasta ' . $l['id'],
            'detalhe' => $l['cliente'],
        ], $linhas);
    }
}
