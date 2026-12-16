<?php

declare(strict_types=1);

namespace App\Integracao\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\DTO\DocumentosDaPastaFinblueInput;
use App\Integracao\DTO\IntegracaoFinblueOutput;
use App\Integracao\Exception\AcaoDaIntegracaoInvalidaException;
use App\Integracao\Exception\SemPermissaoNaIntegracaoException;
use App\Integracao\UseCase\CancelarCodigoDeVinculoUseCase;
use App\Integracao\UseCase\DefinirDocumentosDaPastaParaOFinblueUseCase;
use App\Integracao\UseCase\DesvincularDoFinblueUseCase;
use App\Integracao\UseCase\GerarCodigoDeVinculoUseCase;
use App\Integracao\UseCase\ObterIntegracaoFinblueUseCase;
use App\Integracao\UseCase\PedirSincronizacaoComFinblueUseCase;
use App\Profile\Controller\RecusaDoModalDeConfiguracoes;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A seção INTEGRAÇÕES do modal Configurações (desenho bj-config.js, `fbUi`; spec configuracoes-m8-secoes-e-finblue
 * §4): o estado do vínculo com o FinBlue, gerar e cancelar o código de vínculo, "Sincronizar agora", "Desvincular" e
 * os "Documentos da pasta enviados ao FinBlue" (chaves e modo).
 * Respostas JSON com o estado inteiro; os POSTs exigem o CSRF 'ajax' no X-CSRF-Token, como as outras rotas do modal.
 * Só o usuário primário do escritório da sessão (403 para os outros, Master incluído).
 */
#[Route('/perfil/configuracoes/finblue', name: 'perfil_configuracoes_finblue')]
final class IntegracaoFinblueController extends AbstractController
{
    use RecusaDoModalDeConfiguracoes;

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('', name: '', methods: ['GET'])]
    public function estado(ObterIntegracaoFinblueUseCase $useCase): JsonResponse
    {
        if ($this->tenantContext->getCurrentTenant() === null) {
            return $this->erro('perfil.configuracoes_usuario.erro_sem_escritorio', Response::HTTP_CONFLICT);
        }

        return $this->responder(fn (Tenant $tenant, User $usuario): IntegracaoFinblueOutput => $useCase->executar($tenant, $usuario));
    }

    /** "Vincular ao FinBlue": o código novo só aparece nesta resposta. */
    #[Route('/codigo', name: '_codigo', methods: ['POST'])]
    public function codigo(Request $request, GerarCodigoDeVinculoUseCase $useCase): JsonResponse
    {
        return $this->recusar($request) ?? $this->responder(fn (Tenant $tenant, User $usuario): IntegracaoFinblueOutput => $useCase->executar($tenant, $usuario));
    }

    #[Route('/cancelar', name: '_cancelar', methods: ['POST'])]
    public function cancelar(Request $request, CancelarCodigoDeVinculoUseCase $useCase): JsonResponse
    {
        return $this->recusar($request) ?? $this->responder(fn (Tenant $tenant, User $usuario): IntegracaoFinblueOutput => $useCase->executar($tenant, $usuario));
    }

    #[Route('/sincronizar', name: '_sincronizar', methods: ['POST'])]
    public function sincronizar(Request $request, PedirSincronizacaoComFinblueUseCase $useCase): JsonResponse
    {
        return $this->recusar($request) ?? $this->responder(fn (Tenant $tenant, User $usuario): IntegracaoFinblueOutput => $useCase->executar($tenant, $usuario));
    }

    #[Route('/desvincular', name: '_desvincular', methods: ['POST'])]
    public function desvincular(Request $request, DesvincularDoFinblueUseCase $useCase): JsonResponse
    {
        return $this->recusar($request) ?? $this->responder(fn (Tenant $tenant, User $usuario): IntegracaoFinblueOutput => $useCase->executar($tenant, $usuario));
    }

    /** Corpo: `{contrato: bool, identificacao: bool, modo: 'referencia'|'copia'}`. Corpo fora disso dá 422. */
    #[Route('/documentos', name: '_documentos', methods: ['POST'])]
    public function documentos(Request $request, DefinirDocumentosDaPastaParaOFinblueUseCase $useCase): JsonResponse
    {
        $recusa = $this->recusar($request);
        if ($recusa !== null) {
            return $recusa;
        }
        $corpo = json_decode($request->getContent(), true);
        $pedido = is_array($corpo) ? DocumentosDaPastaFinblueInput::doCorpo($corpo) : null;
        if ($pedido === null) {
            return $this->erro('menu.usuario.configuracoes.finblue.erro_documentos', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->responder(fn (Tenant $tenant, User $usuario): IntegracaoFinblueOutput => $useCase->executar($tenant, $usuario, $pedido));
    }

    /** @param callable(Tenant, User): IntegracaoFinblueOutput $acao */
    private function responder(callable $acao): JsonResponse
    {
        $tenant = $this->tenantContext->getCurrentTenant();
        $usuario = $this->getUser();
        \assert($tenant !== null && $usuario instanceof User);
        try {
            $saida = $acao($tenant, $usuario);
        } catch (SemPermissaoNaIntegracaoException $e) {
            return $this->erro($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (AcaoDaIntegracaoInvalidaException $e) {
            return $this->erro($e->getMessage(), Response::HTTP_CONFLICT);
        }

        return new JsonResponse(['ok' => true, 'finblue' => $saida->paraResposta()]);
    }
}
