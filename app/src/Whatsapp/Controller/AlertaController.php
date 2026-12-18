<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Repository\UserTenantRepository;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Whatsapp\DTO\DestinatarioDoAlertaOutput;
use App\Whatsapp\DTO\ModeloDeAlertaOutput;
use App\Whatsapp\Exception\AlertaRecusado;
use App\Whatsapp\Service\LiberacaoDoWhatsappNoEscritorio;
use App\Whatsapp\UseCase\ExcluirModeloDeAlertaUseCase;
use App\Whatsapp\UseCase\ListarDestinatariosDoAlertaUseCase;
use App\Whatsapp\UseCase\ObterAlertaDoWhatsappUseCase;
use App\Whatsapp\UseCase\PreverAlertaUseCase;
use App\Whatsapp\UseCase\SalvarModeloDeAlertaUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Aba Alerta do WhatsApp (F121, F122, C28; spec docs/specs/whatsapp-api-oficial-1812.md, PR 5.2): rotas JSON para o
 * texto padrão, a prévia, os modelos salvos e a lista de quem recebe. O disparo fica para o 5.2b.
 *
 * As travas da tela do WhatsApp ({@see WhatsappController}): chave `whatsapp`, liberação do escritório, permissão
 * `modules.whatsapp.view` e vínculo ativo com o escritório. Por cima delas, cada caso de uso exige o primário (§5).
 */
#[Route('/whatsapp/alerta')]
final class AlertaController extends AbstractController
{
    private const MODULO = 'whatsapp';
    public const CSRF = 'whatsapp_alerta';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly LiberacaoDoWhatsappNoEscritorio $liberacao,
        private readonly UserTenantRepository $vinculos,
        private readonly ObterAlertaDoWhatsappUseCase $obter,
        private readonly ListarDestinatariosDoAlertaUseCase $destinatarios,
        private readonly PreverAlertaUseCase $prever,
        private readonly SalvarModeloDeAlertaUseCase $salvar,
        private readonly ExcluirModeloDeAlertaUseCase $excluir,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /** Abertura da aba: texto padrão (com `?numero=` do golpista, se houver), prévia, modelos e o resumo do público. */
    #[Route('', name: 'whatsapp_alerta', methods: ['GET'])]
    public function abrir(Request $request): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $numero = mb_substr($request->query->getString('numero'), 0, 40);

        return $this->responder(function () use ($usuario, $tenant, $numero): array {
            $alerta = $this->obter->executar($usuario, $tenant, $numero);

            return [
                'textoPadrao' => $alerta->textoPadrao,
                'previaDoPadrao' => $alerta->previaDoPadrao,
                'numeroDoGolpista' => $alerta->numeroDoGolpista,
                'modelos' => array_map(static fn (ModeloDeAlertaOutput $m): array => $m->paraJson(), $alerta->modelos),
                'publico' => $alerta->publico->resumoParaJson(),
            ];
        });
    }

    /** "Escolher quem recebe" (F122): a lista dos elegíveis; todos vêm marcados na tela. */
    #[Route('/destinatarios', name: 'whatsapp_alerta_destinatarios', methods: ['GET'])]
    public function destinatarios(): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();

        return $this->responder(function () use ($usuario, $tenant): array {
            $publico = $this->destinatarios->executar($usuario, $tenant);

            return [
                'destinatarios' => array_map(static fn (DestinatarioDoAlertaOutput $d): array => $d->paraJson(), $publico->elegiveis),
                'publico' => $publico->resumoParaJson(),
            ];
        });
    }

    /** "Prévia": o texto com o cliente de exemplo no lugar das variáveis. */
    #[Route('/previa', name: 'whatsapp_alerta_previa', methods: ['POST'])]
    public function previa(Request $request): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        if (!$this->csrfValido($request)) {
            return $this->recusa('whatsapp.recusa.sessao_expirada', [], Response::HTTP_FORBIDDEN);
        }
        $texto = $request->request->getString('texto');

        return $this->responder(fn (): array => ['previa' => $this->prever->executar($usuario, $tenant, $texto)]);
    }

    /**
     * "Salvar este texto como modelo": cria, ou troca o texto do modelo de mesmo nome. Com 30 salvos, o mais antigo sai
     * e `aviso` diz qual.
     */
    #[Route('/modelos', name: 'whatsapp_alerta_modelo_salvar', methods: ['POST'])]
    public function salvarModelo(Request $request): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        if (!$this->csrfValido($request)) {
            return $this->recusa('whatsapp.recusa.sessao_expirada', [], Response::HTTP_FORBIDDEN);
        }
        $nome = $request->request->getString('nome');
        $texto = $request->request->getString('texto');

        return $this->responder(function () use ($usuario, $tenant, $nome, $texto): array {
            $salvo = $this->salvar->executar($usuario, $tenant, $nome, $texto);

            return [
                'modelo' => $salvo->modelo->paraJson(),
                'aviso' => null === $salvo->maisAntigoSubstituido
                    ? null
                    : $this->tradutor->trans('whatsapp.alerta.aviso.mais_antigo_substituido', ['nome' => $salvo->maisAntigoSubstituido]),
            ];
        });
    }

    /** A lixeira de um modelo. */
    #[Route('/modelos/{id}/excluir', name: 'whatsapp_alerta_modelo_excluir', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function excluirModelo(Request $request, int $id): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        if (!$this->csrfValido($request)) {
            return $this->recusa('whatsapp.recusa.sessao_expirada', [], Response::HTTP_FORBIDDEN);
        }

        return $this->responder(function () use ($usuario, $tenant, $id): array {
            $this->excluir->executar($usuario, $tenant, $id);

            return [];
        });
    }

    /** @param callable(): array<string, mixed> $acao */
    private function responder(callable $acao): JsonResponse
    {
        try {
            $dados = $acao();
        } catch (AlertaRecusado $e) {
            return $this->recusa($e->getMessage(), $e->getParametros(), $e->getCode());
        }

        return self::semCache(new JsonResponse(['ok' => true] + $dados));
    }

    private function csrfValido(Request $request): bool
    {
        return $this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'));
    }

    /** @param array<string, int|string> $parametros */
    private function recusa(string $chave, array $parametros, int $status): JsonResponse
    {
        return self::semCache(new JsonResponse(['ok' => false, 'erro' => $this->tradutor->trans($chave, $parametros)], $status));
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
