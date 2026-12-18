<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Repository\UserTenantRepository;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Whatsapp\Exception\LimiteDeConferenciasDoCodigo;
use App\Whatsapp\Service\CodigoDoDia;
use App\Whatsapp\Service\LiberacaoDoWhatsappNoEscritorio;
use App\Whatsapp\UseCase\ConferirCodigoDoDiaUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Código do dia do WhatsApp (F09, F120, C27; spec docs/specs/whatsapp-api-oficial-1812.md, PR 5.1). Duas rotas JSON
 * para o modal "Verificação de segurança do cliente" (`whatsapp/_codigo_do_dia.html.twig`): ver o código de hoje e
 * conferir um código informado.
 *
 * As travas da tela do WhatsApp ({@see WhatsappController}): chave `whatsapp`, liberação do escritório e permissão
 * `modules.whatsapp.view`. Mais uma: só quem é da equipe do escritório (vínculo ativo). O Master da plataforma passa na
 * liberação, mas não vê o código de um escritório que não é o dele (B5).
 */
#[Route('/whatsapp/codigo-do-dia')]
final class CodigoDoDiaController extends AbstractController
{
    private const MODULO = 'whatsapp';
    public const CSRF = 'whatsapp_codigo_do_dia';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly LiberacaoDoWhatsappNoEscritorio $liberacao,
        private readonly UserTenantRepository $vinculos,
        private readonly CodigoDoDia $codigo,
        private readonly ConferirCodigoDoDiaUseCase $conferir,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /** O código de hoje (`codDia` do desenho), pedido a cada abertura do modal: nunca guardado no navegador. */
    #[Route('', name: 'whatsapp_codigo_do_dia', methods: ['GET'])]
    public function hoje(): JsonResponse
    {
        [, $tenant] = $this->assertAcesso();

        return self::semCache(new JsonResponse(['codigo' => $this->codigo->deHoje($tenant)]));
    }

    /**
     * "Verificar" (`segVer` do desenho): `{resultado, titulo, descricao, textoPronto, pedeAviso}`, com os textos do
     * desenho para cada resultado. Sessão expirada: 403; passou do limite de conferências: 429.
     */
    #[Route('/conferir', name: 'whatsapp_codigo_do_dia_conferir', methods: ['POST'])]
    public function conferir(Request $request): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            return $this->recusa('whatsapp.recusa.sessao_expirada', Response::HTTP_FORBIDDEN);
        }

        try {
            $resultado = $this->conferir->executar($usuario, $tenant, mb_substr($request->request->getString('codigo'), 0, 40));
        } catch (LimiteDeConferenciasDoCodigo $e) {
            return $this->recusa($e->getMessage(), Response::HTTP_TOO_MANY_REQUESTS);
        }

        $chave = 'whatsapp.codigo_do_dia.resultado.' . $resultado->value . '.';
        $parametros = ['exemplo' => $this->codigo->deHoje($tenant)];

        return self::semCache(new JsonResponse([
            'ok' => true,
            'resultado' => $resultado->value,
            'titulo' => $this->tradutor->trans($chave . 'titulo'),
            'descricao' => $this->tradutor->trans($chave . 'descricao', $parametros),
            'textoPronto' => $this->tradutor->trans($chave . 'texto_pronto'),
            'pedeAviso' => $resultado->pedeAviso(),
        ]));
    }

    private function recusa(string $chave, int $status): JsonResponse
    {
        return self::semCache(new JsonResponse(['ok' => false, 'erro' => $this->tradutor->trans($chave)], $status));
    }

    private static function semCache(JsonResponse $resposta): JsonResponse
    {
        $resposta->headers->set('Cache-Control', 'no-store, private');

        return $resposta;
    }

    /** @return array{User, Tenant} */
    private function assertAcesso(): array
    {
        $usuario = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || $tenant === null || !$this->permissionChecker->canAccessModule($usuario, $tenant, self::MODULO)) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->liberacao->liberadoParaOUsuarioAtual()) {
            throw $this->createAccessDeniedException($this->tradutor->trans('whatsapp.recusa.nao_liberado'));
        }
        if (!$this->vinculos->existeVinculoAtivo($usuario, $tenant)) {
            throw $this->createAccessDeniedException();
        }

        return [$usuario, $tenant];
    }
}
