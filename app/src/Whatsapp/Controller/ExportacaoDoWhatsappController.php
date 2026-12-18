<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Shared\Http\EntregaDeArquivo;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Exception\AuditoriaDaEquipeSoDoPrimario;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Exception\PedidoDePacoteInvalido;
use App\Whatsapp\Exception\RegistroExportadoNaoEncontrado;
use App\Whatsapp\Service\LiberacaoDoWhatsappNoEscritorio;
use App\Whatsapp\Service\MasterNaoLeConversas;
use App\Whatsapp\UseCase\BaixarRegistroExportadoUseCase;
use App\Whatsapp\UseCase\CriarPacoteDoWhatsappUseCase;
use App\Whatsapp\UseCase\ExportarConversaDoWhatsappUseCase;
use App\Whatsapp\UseCase\ObterAuditoriaDoWhatsappUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * WhatsApp, PR 2.6 (spec whatsapp-api-oficial-1812, §4.5 e §9 O5): exportar a conversa em PDF com selo, baixar o PDF de
 * novo, criar o "Pacote com link seguro" e a janela "Auditoria e registro de uso". JSON, erro no molde `{ok: false,
 * erro}`. A tela que chama estas rotas entra com a central (PR 2.2).
 *
 * Travas, nesta ordem e antes de qualquer consulta de conversa: a chave `whatsapp` do Master (nome de rota com o
 * prefixo `whatsapp_`, no guarda de rota), `modules.whatsapp.view`, a liberação do escritório e a B5 (o Master só lê
 * conversa do escritório de que é membro). Os POSTs levam o token CSRF `whatsapp_exportar` no cabeçalho `X-CSRF-Token`.
 * 403 trava ou B5, 404 conversa que a pessoa não vê (B4), 422 pedido inválido, 409 envio recusado pela guarda.
 */
#[Route('/whatsapp')]
final class ExportacaoDoWhatsappController extends AbstractController
{
    public const CSRF = 'whatsapp_exportar';
    private const MODULO = 'whatsapp';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly LiberacaoDoWhatsappNoEscritorio $liberacao,
        private readonly MasterNaoLeConversas $masterNaoLe,
        private readonly ExportarConversaDoWhatsappUseCase $exportar,
        private readonly BaixarRegistroExportadoUseCase $baixarRegistro,
        private readonly CriarPacoteDoWhatsappUseCase $criarPacote,
        private readonly ObterAuditoriaDoWhatsappUseCase $auditoria,
        private readonly EntregaDeArquivo $entrega,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/conversas/{id}/exportar', name: 'whatsapp_conversa_exportar', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function exportar(Request $request, int $id): JsonResponse
    {
        [$usuario, $tenant] = $this->guardas();
        if (!$this->csrfValido($request)) {
            return $this->erro('whatsapp.recusa.sessao_expirada', Response::HTTP_FORBIDDEN);
        }
        $notas = self::corpo($request)['notas'] ?? null;
        if (!\is_bool($notas)) {
            return $this->erro('whatsapp.exportar.erro.notas', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $registro = $this->exportar->executar($usuario, $tenant, $id, $notas);
        } catch (ConversaNaoEncontrada) {
            return $this->erro('whatsapp.recusa.conversa_nao_encontrada', Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse([
            'ok' => true,
            'codigo' => $registro->getCodigo(),
            'url' => $this->generateUrl('whatsapp_exportacao_pdf', ['id' => $registro->getId()]),
            'validacao' => $this->generateUrl('publico_whatsapp_validar_token', ['token' => $registro->getTokenValidacao()], UrlGeneratorInterface::ABSOLUTE_URL),
        ], Response::HTTP_CREATED);
    }

    #[Route('/exportacoes/{id}/pdf', name: 'whatsapp_exportacao_pdf', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function pdf(int $id): Response
    {
        [$usuario, $tenant] = $this->guardas();
        try {
            $registro = $this->baixarRegistro->executar($usuario, $tenant, $id);
        } catch (RegistroExportadoNaoEncontrado) {
            throw $this->createNotFoundException();
        }

        return $this->entrega->resposta(ChavesDeWhatsapp::registroExportado($registro), 'registro-atendimento-' . $registro->getCodigo() . '.pdf', inline: true);
    }

    #[Route('/conversas/{id}/pacote', name: 'whatsapp_conversa_pacote', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function pacote(Request $request, int $id): JsonResponse
    {
        [$usuario, $tenant] = $this->guardas();
        if (!$this->csrfValido($request)) {
            return $this->erro('whatsapp.recusa.sessao_expirada', Response::HTTP_FORBIDDEN);
        }
        $anexos = self::corpo($request)['anexos'] ?? null;
        if (!\is_array($anexos) || !array_is_list($anexos) || [] !== array_filter($anexos, static fn (mixed $a): bool => !\is_int($a))) {
            return $this->erro(PedidoDePacoteInvalido::NENHUM, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $pacote = $this->criarPacote->executar($usuario, $tenant, $id, $anexos);
        } catch (ConversaNaoEncontrada) {
            return $this->erro('whatsapp.recusa.conversa_nao_encontrada', Response::HTTP_NOT_FOUND);
        } catch (PedidoDePacoteInvalido $e) {
            return $this->erro($e->chave, Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (EnvioRecusado $e) {
            return new JsonResponse(['ok' => false, 'erro' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse([
            'ok' => true,
            'url' => $pacote->url,
            'expiraEm' => $pacote->expiraEm->format(\DATE_ATOM),
            'mensagemId' => $pacote->mensagemId,
        ], Response::HTTP_CREATED);
    }

    #[Route('/auditoria', name: 'whatsapp_auditoria', methods: ['GET'])]
    public function auditoria(Request $request): JsonResponse
    {
        [$usuario, $tenant] = $this->guardas();
        try {
            $dados = $this->auditoria->executar($usuario, $tenant, $request->query->getString('escopo', ObterAuditoriaDoWhatsappUseCase::MEU));
        } catch (AuditoriaDaEquipeSoDoPrimario $e) {
            return $this->erro($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (\InvalidArgumentException $e) {
            return $this->erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['ok' => true] + $dados);
    }

    /**
     * As três travas do WhatsApp (molde: `WhatsappController::assertAcesso`) e a B5, antes de qualquer consulta.
     *
     * @return array{User, Tenant}
     */
    private function guardas(): array
    {
        $usuario = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || null === $tenant || !$this->permissionChecker->canAccessModule($usuario, $tenant, self::MODULO)) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->liberacao->liberadoParaOUsuarioAtual()) {
            throw $this->createAccessDeniedException($this->tradutor->trans('whatsapp.recusa.nao_liberado'));
        }
        $this->masterNaoLe->exigirQueNaoSejaSoMaster($usuario, $tenant);

        return [$usuario, $tenant];
    }

    private function csrfValido(Request $request): bool
    {
        return $this->isCsrfTokenValid(self::CSRF, (string) $request->headers->get('X-CSRF-Token', ''));
    }

    /** @return array<mixed> o corpo JSON, ou vazio se não for JSON */
    private static function corpo(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (JsonException) {
            return [];
        }
    }

    private function erro(string $chave, int $status): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'erro' => $this->tradutor->trans($chave)], $status);
    }
}
