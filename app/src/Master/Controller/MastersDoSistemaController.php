<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Entity\Auth\User;
use App\Master\DTO\PromoverMasterInput;
use App\Master\DTO\RemoverMasterInput;
use App\Master\Enum\ProdutoDoMaster;
use App\Master\Exception\OperacaoDeMasterRecusada;
use App\Master\UseCase\PromoverMasterUseCase;
use App\Master\UseCase\RemoverMasterUseCase;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Bloco "Masters do sistema" da aba Permissões de /master (desenho 05 - Perfis 1.2, spec
 * docs/specs/perfis-1.2-masters.md §4.2): promover um secundário do escritório a Master secundário
 * e remover um Master secundário. Com o campo `produto` do POST (spec docs/specs/master-med-perfil-e-casca.md §4c), o
 * mesmo par de rotas promove e remove o Master Med: "med" mexe só no ROLE_MASTER_MED; sem o campo, BlueJus, como antes;
 * valor desconhecido é recusado no flash sem chegar ao UseCase (nunca vira BlueJus).
 *
 * Duas camadas: ROLE_SUPER_ADMIN na classe (quem não é Master recebe 403) e, nos UseCases, a regra
 * de que só o Master PRIMÁRIO promove e remove (o secundário recebe a recusa no flash).
 * Volta sempre para /master#aba=perm, que o painel.js abre direto na aba Permissões.
 *
 * Idioma (spec idioma-do-sistema, P3 da b5): os flashes saem do catálogo (master.masters.*) no idioma da requisição,
 * a recusa pela chave da OperacaoDeMasterRecusada; o termo Master vem de termos.master por parâmetro.
 */
#[IsGranted('ROLE_SUPER_ADMIN')]
final class MastersDoSistemaController extends AbstractController
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/master/masters/promover', name: 'master_promover', methods: ['POST'])]
    public function promover(Request $request, PromoverMasterUseCase $promover): RedirectResponse
    {
        $this->exigirCsrf('master_promover', $request);

        try {
            $produto = $this->produto($request);
            $promovido = $promover->executar(new PromoverMasterInput(
                $this->ator(),
                $this->tenantContext->getCurrentTenant(),
                $request->request->getInt('usuario'),
                $produto,
            ));
            $this->addFlash('success', $this->texto($produto === ProdutoDoMaster::Med ? 'master.masters.promovido_med' : 'master.masters.promovido', $promovido->nome));
        } catch (OperacaoDeMasterRecusada $e) {
            $this->addFlash('error', $this->texto($e->chave()));
        }

        return $this->voltarParaPermissoes();
    }

    #[Route('/master/masters/{userId}/remover', name: 'master_remover', requirements: ['userId' => '\d+'], methods: ['POST'])]
    public function remover(int $userId, Request $request, RemoverMasterUseCase $remover): RedirectResponse
    {
        $this->exigirCsrf('master_remover_' . $userId, $request);

        try {
            $produto = $this->produto($request);
            $removido = $remover->executar(new RemoverMasterInput($this->ator(), $userId, $produto));
            $this->addFlash('success', $this->texto($produto === ProdutoDoMaster::Med ? 'master.masters.removido_med' : 'master.masters.removido', $removido->nome));
        } catch (OperacaoDeMasterRecusada $e) {
            $this->addFlash('error', $this->texto($e->chave()));
        }

        return $this->voltarParaPermissoes();
    }

    /**
     * Produto do POST (P1 e P5): sem o campo, BlueJus (o POST de antes continua igual); valor fora da lista é recusado,
     * nunca tratado como BlueJus.
     */
    private function produto(Request $request): ProdutoDoMaster
    {
        if (!$request->request->has('produto')) {
            return ProdutoDoMaster::BlueJus;
        }

        return ProdutoDoMaster::tryFrom($request->request->getString('produto'))
            ?? throw new OperacaoDeMasterRecusada(OperacaoDeMasterRecusada::RECUSA_PRODUTO_DESCONHECIDO);
    }

    private function texto(string $chave, string $nome = ''): string
    {
        return $this->tradutor->trans($chave, ['nome' => $nome, 'papel' => $this->tradutor->trans('termos.master')]);
    }

    private function exigirCsrf(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF inválido.');
        }
    }

    private function ator(): User
    {
        $ator = $this->getUser();
        if (!$ator instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $ator;
    }

    private function voltarParaPermissoes(): RedirectResponse
    {
        return $this->redirect($this->generateUrl('master_painel') . '#aba=perm');
    }
}
