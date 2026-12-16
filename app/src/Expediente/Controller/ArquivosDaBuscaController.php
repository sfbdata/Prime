<?php

declare(strict_types=1);

namespace App\Expediente\Controller;

use App\Entity\Auth\User;
use App\Expediente\UseCase\BuscarArquivosDoExpedienteUseCase;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A seção "Arquivos com esse nome" do Acervo geral, pedida por public/js/expediente-arquivos.js depois da lista de
 * pastas: a busca de pastas não espera por ela. `desde` é de onde continua o "Mostrar mais".
 */
final class ArquivosDaBuscaController extends AbstractController
{
    public function __construct(
        private readonly BuscarArquivosDoExpedienteUseCase $buscarArquivos,
        private readonly PermissionChecker $permissionChecker,
        private readonly TenantContext $tenantContext,
    ) {
    }

    #[Route('/expediente/painel/arquivos', name: 'expediente_painel_arquivos', methods: ['GET'])]
    public function buscar(Request $request): Response
    {
        $user   = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        if (!$user instanceof User || $tenant === null || !$this->permissionChecker->canAccessModule($user, $tenant, 'expediente')) {
            throw $this->createAccessDeniedException('Sem acesso ao módulo Expediente.');
        }
        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('expediente_index');
        }

        $resposta = $this->render('expediente/_arquivos.html.twig', [
            'achados' => $this->buscarArquivos->executar((string) $request->query->get('busca', ''), $request->query->getInt('desde'), $user, $tenant),
        ]);
        $resposta->headers->set('Cache-Control', 'no-store');

        return $resposta;
    }
}
