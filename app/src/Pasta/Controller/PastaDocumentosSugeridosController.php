<?php

declare(strict_types=1);

namespace App\Pasta\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Pasta\Repository\PastaChecklistItemRepository;
use App\Pasta\Service\ConflitoDeNumeroCnj;
use App\Pasta\Service\OrganizacaoSugeridaPorFase;
use App\Pasta\Service\TelaDoCadeado;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Atualizar" do painel "Documentos sugeridos" da aba Documentos (desenho 02 - EXPEDIENTES, dc
 * `dsAtualizar`): devolve só o painel (`#documentosSugeridos`), refeito com os documentos e o
 * checklist de agora, pelo MESMO parcial que a aba usa. É leitura pura: GET, sem gravar nada.
 *
 * Guarda igual à da aba (`PastaController::show`): pasta de outro escritório dá 404 (nunca 403, para
 * não revelar que existe: o resolver busca por PK e o TenantFilter não vale para find()); sem VER a
 * pasta, 403; pasta trancada pelo cadeado para esta pessoa, 403. Aqui não há redirecionamento
 * "peça acesso", porque a resposta é um fragmento lido por fetch.
 *
 * O botão de escrita ("+ Checklist", "Adicionar N faltante(s)") sai do servidor pela mesma regra da
 * aba: EDITAR a pasta e a pasta fora da lápide.
 */
#[Route('/pasta')]
final class PastaDocumentosSugeridosController extends AbstractController
{
    public function __construct(
        private readonly PermissionChecker $permissionChecker,
        private readonly TenantContext $tenantContext,
        private readonly PastaChecklistItemRepository $checklistRepository,
        private readonly TelaDoCadeado $telaDoCadeado,
    ) {
    }

    #[Route('/{id}/documentos-sugeridos', name: 'pasta_documentos_sugeridos', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function __invoke(Pasta $pasta): Response
    {
        $usuario = $this->getUser();
        $tenant  = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || !$tenant instanceof Tenant || $pasta->getTenant()?->getId() !== $tenant->getId()) {
            throw $this->createNotFoundException();
        }

        $pastaId = (int) $pasta->getId();
        if (!$this->permissionChecker->canAccessResource($usuario, $tenant, 'pasta', $pastaId, 'view')
            || $this->telaDoCadeado->mostraATelaTrancada($pasta, $usuario, $this->telaDoCadeado->montar($pasta, $usuario, $tenant))) {
            throw $this->createAccessDeniedException();
        }

        $numeros = [];
        foreach ($pasta->getPastaProcessos() as $vinculo) {
            $numeros[] = $vinculo->getProcesso()->getNumeroProcesso();
        }

        $html = $this->renderView('pasta/_documentos_sugeridos.html.twig', [
            'pasta'               => $pasta,
            'checklistItens'      => $this->checklistRepository->findByPasta($pasta, $tenant),
            'conflitoCnj'         => ConflitoDeNumeroCnj::daPasta($pasta, $numeros, $tenant),
            'organizacaoSugerida' => OrganizacaoSugeridaPorFase::porFase(),
            // O parcial só lê `explorador.podeEditar` (a regra do DOC-118, igual ao `show`).
            'explorador'          => ['podeEditar' => !$pasta->estaExcluida() && $this->permissionChecker->canAccessResource($usuario, $tenant, 'pasta', $pastaId, 'edit')],
            'fragmento'           => true,
        ]);

        // Checklist desativado: o parcial não desenha nada, e não há painel para trocar.
        if (trim($html) === '') {
            throw $this->createNotFoundException();
        }

        return new Response($html, Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }
}
