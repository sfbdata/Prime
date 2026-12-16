<?php

declare(strict_types=1);

namespace App\Pasta\Controller;

use App\Entity\Auth\User;
use App\Integracao\DTO\EnvioAoFinblueNaTela;
use App\Integracao\Entity\TipoDeDocumentoDoFinblue;
use App\Integracao\Exception\RespostaAoFinblueRecusadaException;
use App\Integracao\UseCase\ResponderEnvioAoFinblueUseCase;
use App\Pasta\Attribute\PastaPelaFilha;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Exception\PastaDeOutroEscritorioException;
use App\Pasta\Exception\SemPermissaoParaEditarPastaException;
use App\Pasta\Repository\PastaDocumentoRepository;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * O "Sim", o "Não" e o "Não enviar mais ao FinBlue" de um documento da aba Documentos.
 *
 * Corpo: `_token` (por documento), `tipo` (o que a pergunta mostrou) e `enviar` (1 ou 0). Resposta: `{ok, finblue}`, com o
 * que a tela passa a mostrar no documento (nulo: nada). Pasta na lápide ou com cadeado recebe a recusa dos listeners da
 * pasta, que a acham pelo `#[PastaPelaFilha]`; posse, permissão e a pergunta aberta são do UseCase.
 */
#[Route('/pasta')]
final class PastaDocumentoFinblueController extends AbstractController
{
    public function __construct(
        private readonly ResponderEnvioAoFinblueUseCase $responder,
        private readonly PastaDocumentoRepository $documentos,
        private readonly TenantContext $tenantContext,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/documento/{id}/finblue', name: 'pasta_documento_finblue', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[PastaPelaFilha(entidade: PastaDocumento::class, argumento: 'id')]
    public function responder(int $id, Request $request): JsonResponse
    {
        /** @var User $usuario */
        $usuario = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        $documento = $tenant !== null ? $this->documentos->findByIdAndTenant($id, $tenant) : null;
        if ($documento === null) {
            return $this->recusa('nao_encontrado', Response::HTTP_NOT_FOUND);
        }
        $token = $request->request->getString('_token');
        if (!$this->isCsrfTokenValid(EnvioAoFinblueNaTela::idDoToken($id), $token)) {
            return $this->recusa('token', Response::HTTP_BAD_REQUEST);
        }
        $tipo = TipoDeDocumentoDoFinblue::tryFrom($request->request->getString('tipo'));
        $enviar = match ($request->request->getString('enviar')) {
            '1' => true,
            '0' => false,
            default => null,
        };
        if ($tipo === null || $enviar === null) {
            return $this->recusa('pedido_invalido', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->responder->executar($documento, $tipo, $enviar, $usuario, $tenant);
        } catch (PastaDeOutroEscritorioException) {
            return $this->recusa('nao_encontrado', Response::HTTP_NOT_FOUND);
        } catch (SemPermissaoParaEditarPastaException) {
            return $this->recusa('sem_permissao', Response::HTTP_FORBIDDEN);
        } catch (RespostaAoFinblueRecusadaException) {
            return $this->recusa('mudou', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json([
            'ok' => true,
            'finblue' => $enviar
                ? EnvioAoFinblueNaTela::confirmado($tipo)->paraTela($this->generateUrl('pasta_documento_finblue', ['id' => $id]), $token)
                : null,
        ]);
    }

    private function recusa(string $motivo, int $status): JsonResponse
    {
        return $this->json(['erro' => $this->tradutor->trans('pasta_documentos.finblue.' . $motivo)], $status);
    }
}
