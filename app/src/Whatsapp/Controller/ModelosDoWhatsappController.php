<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Whatsapp\DTO\ModeloInput;
use App\Whatsapp\DTO\ModeloSaida;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Exception\SoOPrimarioConectaOWhatsappException;
use App\Whatsapp\Exception\WhatsappDesconectado;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\LiberacaoDoWhatsappNoEscritorio;
use App\Whatsapp\Service\MasterNaoLeConversas;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\RecusaDaConexaoEmJson;
use App\Whatsapp\UseCase\CriarModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\EditarModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\EnviarModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\ExcluirModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\SincronizarModelosDoWhatsappUseCase;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Os modelos de mensagem do WhatsApp (PR 2.5b, spec whatsapp-api-oficial-1812 §10 B8): listar, sincronizar com a Meta,
 * criar, editar e excluir (só o primário) e enviar um modelo numa conversa (quem responde a conversa). JSON, para
 * `public/js/whatsapp/modelos.js`.
 *
 * Mesmas travas da central ({@see CentralDoWhatsappController}): chave do Master pelo prefixo da rota, liberação do
 * escritório, `modules.whatsapp.view` e a B5 (o Master que não é membro recebe 403). Os POST levam o token CSRF
 * `whatsapp_central` em `_token` no corpo JSON. Recusa: `{ok: false, erro}` (403 trava, primário ou CSRF; 404 não
 * existe; 422 pedido; 409 sem número conectado; 429 limite).
 */
final class ModelosDoWhatsappController extends AbstractController
{
    private const MODULO = 'whatsapp';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly LiberacaoDoWhatsappNoEscritorio $liberacao,
        private readonly MasterNaoLeConversas $masterNaoLe,
        private readonly PrimarioDoWhatsapp $primario,
        private readonly ModeloDoWhatsappRepository $modelos,
        private readonly RecusaDaConexaoEmJson $recusas,
        private readonly TranslatorInterface $tradutor,
        private readonly RateLimiterFactoryInterface $whatsappResponderLimiter,
        private readonly RateLimiterFactoryInterface $whatsappModelosLimiter,
    ) {
    }

    #[Route('/whatsapp/modelos', name: 'whatsapp_modelos_listar', methods: ['GET'])]
    public function listar(): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();

        return new JsonResponse($this->lista($usuario, $tenant));
    }

    #[Route('/whatsapp/modelos/sincronizar', name: 'whatsapp_modelos_sincronizar', methods: ['POST'])]
    public function sincronizar(Request $request, SincronizarModelosDoWhatsappUseCase $sincronizar): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();

        return $this->gestao($request, $usuario, $tenant, function () use ($sincronizar, $usuario, $tenant): JsonResponse {
            $sincronizar->executar($tenant, $usuario);

            return new JsonResponse($this->lista($usuario, $tenant));
        });
    }

    #[Route('/whatsapp/modelos', name: 'whatsapp_modelo_criar', methods: ['POST'])]
    public function criar(Request $request, CriarModeloDoWhatsappUseCase $criar): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();

        return $this->gestao($request, $usuario, $tenant, function (array $corpo) use ($criar, $usuario, $tenant): JsonResponse {
            $categoria = $this->categoria($corpo);
            if (null === $categoria) {
                return $this->erro($this->tradutor->trans('whatsapp.modelos.recusa.categoria'), Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $modelo = $criar->executar($usuario, $tenant, new ModeloInput(
                self::texto($corpo, 'nome'),
                self::texto($corpo, 'idioma'),
                $categoria,
                self::texto($corpo, 'texto'),
                self::exemplos($corpo),
            ));

            return new JsonResponse(ModeloSaida::fromEntity($modelo, $this->tradutor), Response::HTTP_CREATED);
        });
    }

    #[Route('/whatsapp/modelos/{id}/editar', name: 'whatsapp_modelo_editar', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function editar(int $id, Request $request, EditarModeloDoWhatsappUseCase $editar): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();

        return $this->gestao($request, $usuario, $tenant, function (array $corpo) use ($id, $editar, $usuario, $tenant): JsonResponse {
            $modelo = $this->modelos->doEscritorioPorId($tenant, $id);
            if (null === $modelo) {
                return $this->naoEncontrado();
            }
            $categoria = $this->categoria($corpo);
            if (null === $categoria) {
                return $this->erro($this->tradutor->trans('whatsapp.modelos.recusa.categoria'), Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            // O nome e o idioma não mudam: valem os do modelo, o que vier no corpo é ignorado.
            $editado = $editar->executar($usuario, $tenant, $id, new ModeloInput($modelo->getNome(), $modelo->getIdioma(), $categoria, self::texto($corpo, 'texto'), self::exemplos($corpo)));

            return new JsonResponse(ModeloSaida::fromEntity($editado, $this->tradutor));
        });
    }

    #[Route('/whatsapp/modelos/{id}/excluir', name: 'whatsapp_modelo_excluir', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function excluir(int $id, Request $request, ExcluirModeloDoWhatsappUseCase $excluir): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();

        return $this->gestao($request, $usuario, $tenant, function () use ($id, $excluir, $usuario, $tenant): JsonResponse {
            if (null === $this->modelos->doEscritorioPorId($tenant, $id)) {
                return $this->naoEncontrado();
            }
            $excluir->executar($usuario, $tenant, $id);

            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        });
    }

    #[Route('/whatsapp/conversas/{id}/modelo', name: 'whatsapp_conversa_enviar_modelo', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function enviar(
        int $id,
        Request $request,
        ConversaDoWhatsappRepository $conversas,
        VisibilidadeDasConversas $visibilidade,
        EnviarModeloDoWhatsappUseCase $enviar,
        ApresentacaoDaCentral $apresentacao,
    ): JsonResponse {
        [$usuario, $tenant] = $this->assertAcesso();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }
        // Por pessoa e conversa, o mesmo limite do responder (config/packages/whatsapp_central.yaml), depois do token.
        if (!$this->whatsappResponderLimiter->create($usuario->getId() . '-' . $id)->consume()->isAccepted()) {
            return $this->erro($this->tradutor->trans('whatsapp.modelos.recusa.muitos_envios'), Response::HTTP_TOO_MANY_REQUESTS);
        }
        $recusa = $this->recusaDaConversa($usuario, $tenant, $id, $conversas, $visibilidade);
        if (null !== $recusa) {
            return $recusa;
        }
        $modeloId = $corpo['modeloId'] ?? null;
        $modelo = \is_int($modeloId) || (\is_string($modeloId) && ctype_digit($modeloId)) ? $this->modelos->doEscritorioPorId($tenant, (int) $modeloId) : null;
        if (null === $modelo) {
            return $this->naoEncontrado();
        }

        try {
            $mensagem = $enviar->executar($usuario, $tenant, $id, (int) $modelo->getId(), self::exemplos($corpo, 'variaveis'));
        } catch (PedidoRecusadoNoWhatsapp|EnvioRecusado $e) {
            return $this->erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (WhatsappDesconectado) {
            return $this->erro($this->tradutor->trans('whatsapp.modelos.recusa.desconectado'), Response::HTTP_CONFLICT);
        } catch (\Throwable $e) {
            return $this->recusas->resposta($e) ?? throw $e;
        }

        return new JsonResponse(['ok' => true, 'mensagem' => $apresentacao->mensagem($mensagem, null, null, true)]);
    }

    /**
     * B4: a conversa que a pessoa não vê não existe para ela (404), e a que outra pessoa conduz o colaborador não escreve (403).
     * Devolve a recusa, ou nulo quando pode enviar.
     */
    private function recusaDaConversa(User $usuario, Tenant $tenant, int $id, ConversaDoWhatsappRepository $conversas, VisibilidadeDasConversas $visibilidade): ?JsonResponse
    {
        $conversa = $conversas->doEscritorio($tenant, $id);
        if (null === $conversa || !$visibilidade->podeVer($usuario, $tenant, $conversa)) {
            return $this->erro('Conversa não encontrada.', Response::HTTP_NOT_FOUND);
        }
        if ($visibilidade->ehDeOutro($usuario, $tenant, $conversa)) {
            return $this->erro((new ConversaDeOutroResponsavel($conversa->getResponsavel()?->getFullName() ?? ''))->getMessage(), Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    /** @return array{modelos: list<ModeloSaida>, podeGerenciar: bool} */
    private function lista(User $usuario, Tenant $tenant): array
    {
        $primario = $this->primario->ehPrimario($usuario, $tenant);
        $modelos = $primario ? $this->modelos->doEscritorio($tenant) : $this->modelos->aprovados($tenant);

        return [
            'podeGerenciar' => $primario,
            'modelos' => array_map(fn (ModeloDoWhatsapp $m): ModeloSaida => ModeloSaida::fromEntity($m, $this->tradutor), $modelos),
        ];
    }

    /**
     * Uma ação de gestão: o token do corpo, só o primário e as recusas dos UseCases em JSON.
     *
     * @param callable(array<string, mixed>): JsonResponse $acao
     */
    private function gestao(Request $request, User $usuario, Tenant $tenant, callable $acao): JsonResponse
    {
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }

        try {
            $this->primario->exigir($usuario, $tenant);
            // Por escritório, depois do token e do primário: cada ação chama a Meta (config/packages/whatsapp_modelos.yaml).
            if (!$this->whatsappModelosLimiter->create((string) $tenant->getId())->consume()->isAccepted()) {
                return $this->erro($this->tradutor->trans('whatsapp.modelos.recusa.muitos_pedidos'), Response::HTTP_TOO_MANY_REQUESTS);
            }

            return $acao($corpo);
        } catch (SoOPrimarioConectaOWhatsappException) {
            return $this->erro($this->tradutor->trans('whatsapp.modelos.recusa.so_primario'), Response::HTTP_FORBIDDEN);
        } catch (PedidoRecusadoNoWhatsapp $e) {
            return $this->erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (WhatsappDesconectado) {
            return $this->erro($this->tradutor->trans('whatsapp.modelos.recusa.desconectado'), Response::HTTP_CONFLICT);
        } catch (\Throwable $e) {
            return $this->recusas->resposta($e) ?? throw $e;
        }
    }

    /**
     * O corpo JSON do POST, com o token CSRF conferido; `null` quando o token não vale.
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
        $token = $corpo['_token'] ?? null;

        return \is_string($token) && $this->isCsrfTokenValid(CentralDoWhatsappController::CSRF, $token) ? $corpo : null;
    }

    /** @param array<string, mixed> $corpo */
    private function categoria(array $corpo): ?CategoriaDoModelo
    {
        $categoria = \is_string($corpo['categoria'] ?? null) ? CategoriaDoModelo::tryFrom($corpo['categoria']) : null;

        // A tela só oferece marketing e utilidade; autenticação volta como "escolha a categoria" (o UseCase também a recusa).
        return CategoriaDoModelo::Autenticacao === $categoria ? null : $categoria;
    }

    /** @param array<string, mixed> $corpo */
    private static function texto(array $corpo, string $campo): string
    {
        $valor = $corpo[$campo] ?? null;

        return \is_string($valor) ? $valor : '';
    }

    /**
     * A lista de textos do corpo (exemplos, valores das variáveis). Outro tipo vale como lista vazia; item que não é texto
     * vale como vazio, e o UseCase recusa com a frase certa.
     *
     * @param array<string, mixed> $corpo
     *
     * @return list<string>
     */
    private static function exemplos(array $corpo, string $campo = 'exemplos'): array
    {
        $lista = $corpo[$campo] ?? null;

        return \is_array($lista) ? array_map(static fn (mixed $v): string => \is_string($v) ? $v : '', array_values($lista)) : [];
    }

    private function naoEncontrado(): JsonResponse
    {
        return $this->erro($this->tradutor->trans('whatsapp.modelos.recusa.nao_encontrado'), Response::HTTP_NOT_FOUND);
    }

    private function sessaoExpirada(): JsonResponse
    {
        return $this->erro($this->tradutor->trans('whatsapp.recusa.sessao_expirada'), Response::HTTP_FORBIDDEN);
    }

    private function erro(string $mensagem, int $status): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'erro' => $mensagem], $status);
    }

    /** @return array{User, Tenant} */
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
