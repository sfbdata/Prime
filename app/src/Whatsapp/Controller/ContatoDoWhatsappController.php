<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Shared\Http\EntregaDeArquivo;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\PastaRecusadaNaConversa;
use App\Whatsapp\Service\LiberacaoDoWhatsappNoEscritorio;
use App\Whatsapp\Service\MasterNaoLeConversas;
use App\Whatsapp\UseCase\BuscarPastasParaAConversaUseCase;
use App\Whatsapp\UseCase\EditarContatoDoWhatsappUseCase;
use App\Whatsapp\UseCase\GuardarArquivoNaPastaUseCase;
use App\Whatsapp\UseCase\ObterFotoDoContatoUseCase;
use App\Whatsapp\UseCase\ObterPainelDoContatoUseCase;
use App\Whatsapp\UseCase\RegistrarMensagemNaPastaUseCase;
use App\Whatsapp\UseCase\SalvarObservacoesDoContatoUseCase;
use App\Whatsapp\UseCase\TrocarFotoDoContatoUseCase;
use App\Whatsapp\UseCase\VincularConversaAPastaUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * O painel "Dados do contato" da central (PR 2.4b, desenho 22 L432-485, F76 a F88): dados, editar nome e telefone,
 * foto, observações, pasta (vincular, abrir, registrar mensagem e guardar arquivo). Tudo em JSON para
 * `public/js/whatsapp/painel-contato.js`; cada escrita devolve o painel atualizado.
 *
 * Mesmas travas da central em toda rota: chave do Master, liberação do escritório, `modules.whatsapp.view` e a guarda
 * da B5 ({@see MasterNaoLeConversas}). Conversa de outro escritório ou que a pessoa não vê: 404 (B4). POST pede o token
 * `whatsapp_central` (cabeçalho `X-CSRF-Token` ou campo `_token`).
 */
#[Route('/whatsapp/central')]
final class ContatoDoWhatsappController extends AbstractController
{
    private const MODULO = 'whatsapp';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly LiberacaoDoWhatsappNoEscritorio $liberacao,
        private readonly MasterNaoLeConversas $masterNaoLe,
        private readonly TranslatorInterface $tradutor,
        private readonly ObterPainelDoContatoUseCase $painel,
    ) {
    }

    #[Route('/conversas/{id}/painel', name: 'whatsapp_painel', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function ver(int $id): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        try {
            return new JsonResponse($this->painel->executar($usuario, $tenant, $id));
        } catch (ConversaNaoEncontrada $e) {
            return self::erro($e->getMessage(), Response::HTTP_NOT_FOUND);
        }
    }

    #[Route('/conversas/{id}/painel/contato', name: 'whatsapp_painel_editar', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function editar(int $id, Request $request, EditarContatoDoWhatsappUseCase $editar): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }

        return $this->responder(static fn () => $editar->executar($usuario, $tenant, $id, self::texto($corpo, 'nome'), self::texto($corpo, 'telefone')), $usuario, $tenant, $id);
    }

    #[Route('/conversas/{id}/painel/observacoes', name: 'whatsapp_painel_observacoes', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function observacoes(int $id, Request $request, SalvarObservacoesDoContatoUseCase $salvar): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }

        return $this->responder(static fn () => $salvar->executar($usuario, $tenant, $id, self::texto($corpo, 'observacoes')), $usuario, $tenant, $id);
    }

    #[Route('/conversas/{id}/painel/foto', name: 'whatsapp_painel_trocar_foto', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function trocarFoto(int $id, Request $request, TrocarFotoDoContatoUseCase $trocar): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        if (null === $this->corpo($request)) {
            return $this->sessaoExpirada();
        }
        $arquivo = $request->files->get('foto');

        return $this->responder(static fn () => $trocar->executar($usuario, $tenant, $id, $arquivo instanceof UploadedFile ? $arquivo : null), $usuario, $tenant, $id);
    }

    #[Route('/painel/contatos/{id}/foto', name: 'whatsapp_painel_foto', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function foto(int $id, ObterFotoDoContatoUseCase $obter, EntregaDeArquivo $entrega): Response
    {
        [$usuario, $tenant] = $this->assertAcesso();
        try {
            $chave = $obter->executar($usuario, $tenant, $id);
        } catch (ConversaNaoEncontrada) {
            throw $this->createNotFoundException();
        }

        return $entrega->resposta($chave, 'foto-do-contato.' . (pathinfo($chave->nome, \PATHINFO_EXTENSION) ?: 'jpg'), inline: true);
    }

    #[Route('/painel/pastas', name: 'whatsapp_painel_pastas', methods: ['GET'])]
    public function pastas(Request $request, BuscarPastasParaAConversaUseCase $buscar): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();

        return new JsonResponse(['pastas' => $buscar->executar($usuario, $tenant, $request->query->getString('q'))]);
    }

    #[Route('/conversas/{id}/painel/pasta', name: 'whatsapp_painel_vincular_pasta', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function vincularPasta(int $id, Request $request, VincularConversaAPastaUseCase $vincular): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }

        return $this->responder(static fn () => $vincular->executar($usuario, $tenant, $id, self::id($corpo, 'pastaId')), $usuario, $tenant, $id);
    }

    #[Route('/conversas/{id}/painel/registrar', name: 'whatsapp_painel_registrar', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function registrar(int $id, Request $request, RegistrarMensagemNaPastaUseCase $registrar): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }

        return $this->responder(static fn () => $registrar->executar($usuario, $tenant, $id, self::id($corpo, 'mensagemId')), $usuario, $tenant, $id);
    }

    #[Route('/conversas/{id}/painel/guardar', name: 'whatsapp_painel_guardar', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function guardar(int $id, Request $request, GuardarArquivoNaPastaUseCase $guardar): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }

        return $this->responder(static fn () => $guardar->executar($usuario, $tenant, $id, self::id($corpo, 'anexoId')), $usuario, $tenant, $id);
    }

    /** Roda a ação e devolve o painel atualizado; as recusas viram o status da tela, com a frase. */
    private function responder(callable $acao, User $usuario, Tenant $tenant, int $id): JsonResponse
    {
        try {
            $acao();

            return new JsonResponse(['ok' => true, 'painel' => $this->painel->executar($usuario, $tenant, $id)]);
        } catch (ConversaNaoEncontrada $e) {
            return self::erro($e->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (ConversaDeOutroResponsavel $e) {
            return self::erro($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (PastaRecusadaNaConversa $e) {
            return self::erro($e->getMessage(), $e->status);
        } catch (\InvalidArgumentException|FileException $e) {
            return self::erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * O corpo do POST (JSON ou formulário), com o token CSRF conferido no cabeçalho `X-CSRF-Token` ou no campo
     * `_token`; `null` quando o token não vale.
     *
     * @return array<string, mixed>|null
     */
    private function corpo(Request $request): ?array
    {
        try {
            $corpo = $request->toArray();
        } catch (\Throwable) {
            $corpo = $request->request->all();
        }
        $token = $request->headers->get('X-CSRF-Token') ?? ($corpo['_token'] ?? null);

        return \is_string($token) && $this->isCsrfTokenValid(CentralDoWhatsappController::CSRF, $token) ? $corpo : null;
    }

    /** @param array<mixed> $corpo */
    private static function texto(array $corpo, string $campo): string
    {
        $valor = $corpo[$campo] ?? null;

        return \is_string($valor) ? $valor : '';
    }

    /** @param array<mixed> $corpo */
    private static function id(array $corpo, string $campo): int
    {
        $valor = $corpo[$campo] ?? null;

        return \is_int($valor) || (\is_string($valor) && ctype_digit($valor)) ? (int) $valor : 0;
    }

    private function sessaoExpirada(): JsonResponse
    {
        return self::erro($this->tradutor->trans('whatsapp.recusa.sessao_expirada'), Response::HTTP_FORBIDDEN);
    }

    private static function erro(string $mensagem, int $status): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'erro' => $mensagem], $status);
    }

    /** As travas da central ({@see CentralDoWhatsappController}): módulo, liberação do escritório e a B5. @return array{User, Tenant} */
    private function assertAcesso(): array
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
}
