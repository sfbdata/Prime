<?php

declare(strict_types=1);

namespace App\Ponto\Controller;

use App\Entity\Auth\User;
use App\Ponto\DTO\AlterarOpcoesDaFacialInput;
use App\Ponto\Exception\FuncaoDoPontoRecusadaException;
use App\Ponto\Exception\OpcoesDaFacialRecusadasException;
use App\Ponto\Service\FuncoesDoPonto;
use App\Ponto\UseCase\AlterarOpcoesDaFacialDoEscritorioUseCase;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Shared\Trait\ValidaCsrfAjaxTrait;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * As opções da facial do escritório na aba Configurações (M19.1, spec facial-sem-fornecedor-m19-1, seção 4): "Uso da
 * facial", "Guardar foto de cada batida facial" e "Guardar fotos por". POST JSON
 * `{obrigatoria?: bool, foto?: bool, fotoMeses?: int}`, com o token `ajax` no `X-CSRF-Token` (o interceptador do
 * base.html.twig põe). Devolve `{obrigatoria, foto, fotoMeses}` gravados; a recusa é `{erro}` (com `global: false`
 * quando o Master desligou a facial).
 *
 * Mesmo molde da {@see LimitesDoBancoDoPontoController}: o escritório é SEMPRE o da sessão, nunca do pedido; quem não
 * administra o ponto dele recebe 403 antes do CSRF. A rota cai com a tela `ponto` desligada (prefixo `ponto_` no
 * catálogo do Master). A tela que usa a rota chega no PR 3.
 */
final class OpcoesDaFacialDoPontoController extends AbstractController
{
    use ValidaCsrfAjaxTrait;

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissoes,
        private readonly FuncoesDoPonto $funcoes,
        private readonly AlterarOpcoesDaFacialDoEscritorioUseCase $alterar,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/ponto/configuracoes/facial', name: 'ponto_configuracao_facial', methods: ['POST'])]
    public function alterar(Request $request): JsonResponse
    {
        $eu = $this->getUser();
        $escritorio = $this->tenantContext->getCurrentTenant();
        if (!$eu instanceof User || $escritorio === null || !$this->permissoes->canAccessModule($eu, $escritorio, 'ponto')
            || !$this->funcoes->podeConfigurar($eu, $escritorio)) {
            return $this->json(['erro' => $this->tradutor->trans(FuncaoDoPontoRecusadaException::semPermissao()->chave())], Response::HTTP_FORBIDDEN);
        }

        $this->validarCsrfAjax($request);

        $input = AlterarOpcoesDaFacialInput::doJson($eu, $escritorio, $this->corpo($request));
        if ($input === null) {
            return $this->json(['erro' => $this->tradutor->trans('ponto_servidor.configuracoes.opcoes_facial_invalidas')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            return $this->json($this->alterar->executar($input)->paraJson());
        } catch (FuncaoDoPontoRecusadaException $e) {
            return $this->recusaDaFuncao($e);
        } catch (OpcoesDaFacialRecusadasException $e) {
            return $this->json(['erro' => $this->tradutor->trans($e->chave(), $e->parametros())], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /** 403 sem permissão; travada pelo Master, 422 com `global: false`, para a tela travar os campos na hora. */
    private function recusaDaFuncao(FuncaoDoPontoRecusadaException $e): JsonResponse
    {
        $corpo = ['erro' => $this->tradutor->trans($e->chave(), $e->parametros())];
        if ($e->motivo === FuncaoDoPontoRecusadaException::SEM_PERMISSAO) {
            return $this->json($corpo, Response::HTTP_FORBIDDEN);
        }

        return $this->json($corpo + ['global' => false], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /** @return array<mixed> */
    private function corpo(Request $request): array
    {
        try {
            $dados = json_decode($request->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($dados) ? $dados : [];
    }
}
