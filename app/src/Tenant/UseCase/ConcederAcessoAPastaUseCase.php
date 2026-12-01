<?php

declare(strict_types=1);

namespace App\Tenant\UseCase;

use App\Entity\Permission\ResourceAccess;
use App\Pasta\Repository\PastaRepository;
use App\Repository\ResourceAccessRepository;
use App\Tenant\DTO\ConcederAcessoAPastaInput;

/**
 * Concede a uma pessoa do escritório acesso item a item a uma pasta, pela aba Acessos da edição do colaborador
 * (spec editar-colaborador-desenho-20 §7, D5). Mesmas regras da aprovação de pedido de acesso
 * (`AccessRequestController::approve`): pelo menos uma permissão; um registro por pessoa e pasta (acha ou cria);
 * `grantedBy` é quem concede; a auditoria é a do próprio `ResourceAccess` (Auditavel).
 *
 * A pasta passa pela mesma consulta da busca da tela: do escritório, não excluída e dentro do que quem concede
 * edita (cadeado e escopo). Assim um POST forjado não concede pasta que a busca não ofereceria.
 */
final class ConcederAcessoAPastaUseCase
{
    public const NENHUMA_PERMISSAO = 'nenhuma_permissao';

    public function __construct(
        private readonly PastaRepository $pastas,
        private readonly ResourceAccessRepository $acessos,
    ) {
    }

    /**
     * @return string o texto da pasta (número, cliente e ação), para o aviso da tela
     *
     * @throws \InvalidArgumentException nenhuma permissão marcada
     * @throws \OutOfBoundsException     pasta fora do alcance (outro escritório, excluída ou fora do cadeado de quem concede)
     */
    public function executar(ConcederAcessoAPastaInput $input): string
    {
        if (!$input->temAlgumaPermissao()) {
            throw new \InvalidArgumentException(self::NENHUMA_PERMISSAO);
        }
        $pasta = $this->pastas->buscarParaVinculoEmCampos('', $input->tenant, $input->concedente, 1, [$input->pastaId])[0] ?? null;
        if ($pasta === null) {
            throw new \OutOfBoundsException('Pasta fora do alcance.');
        }

        $acesso = $this->acessos->findForUserAndResource($input->colaborador, ResourceAccess::RESOURCE_PASTA, $input->pastaId);
        if ($acesso === null) {
            $acesso = new ResourceAccess();
            $acesso->setUser($input->colaborador);
            $acesso->setResourceType(ResourceAccess::RESOURCE_PASTA);
            $acesso->setResourceId($input->pastaId);
            $acesso->setTenant($input->tenant);
        }
        $acesso->setCanView($input->podeVer);
        $acesso->setCanEdit($input->podeEditar);
        $acesso->setCanDelete($input->podeExcluir);
        $acesso->setGrantedBy($input->concedente);
        $this->acessos->save($acesso, true);

        $partes = array_filter([$pasta['nup'], $pasta['cliente'], $pasta['acao']], static fn (string $v): bool => trim($v) !== '');

        return $partes === [] ? 'Pasta #' . $pasta['id'] : implode(' - ', $partes);
    }
}
