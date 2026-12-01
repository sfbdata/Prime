<?php

declare(strict_types=1);

namespace App\Ponto\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\DecisaoFacialInput;
use App\Ponto\DTO\SituacaoFacialOutput;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\UseCase\AutorizarFacialUseCase;
use App\Ponto\UseCase\ExcluirCadastroFacialUseCase;
use App\Ponto\UseCase\RecusarFacialUseCase;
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
 * O cadastro facial da PRÓPRIA pessoa (M19.1, spec facial-sem-fornecedor-m19-1, seção 4): autorizar e não autorizar
 * (janela "Cadastro facial") e "Excluir meu cadastro". POST sem corpo, com o token `ajax` no `X-CSRF-Token`, como a
 * batida. Devolve `{situacao, desde}` (`autorizado`, `recusado` ou `sem_cadastro`; "desde" em dd/mm/aaaa ou nulo); a
 * recusa é `{erro}`.
 *
 * A pessoa e o escritório são SEMPRE os da sessão: não há id de pessoa nem de escritório no endereço nem no corpo, e
 * nenhum caminho mexe no cadastro de outra pessoa ou de outro escritório. Sem o módulo do ponto, 403 antes do CSRF (a
 * falha de autorização tem prioridade e fica testável); a facial desligada é 422. Autorizar e recusar caem com a tela
 * `ponto` desligada pelo Master (prefixo `ponto_` no CatalogoDeRecursos) e sem o produto Ponto (CatalogoDeProdutos).
 *
 * A exclusão é a exceção (LGPD): basta a sessão no escritório, sem o módulo, sem a facial valendo, com a tela `ponto`
 * desligada e sem o produto Ponto (`ponto_facial_excluir` em `CatalogoDeRecursos::ROTAS_SEMPRE_ABERTAS` e em
 * `CatalogoDeProdutos::NUCLEO`). O CSRF continua valendo. A tela que usa as rotas chega no PR 3.
 */
final class CadastroFacialDoPontoController extends AbstractController
{
    use ValidaCsrfAjaxTrait;

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissoes,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/ponto/facial/autorizar', name: 'ponto_facial_autorizar', methods: ['POST'])]
    public function autorizar(Request $request, AutorizarFacialUseCase $autorizar): JsonResponse
    {
        return $this->responder($request, fn (User $eu, Tenant $escritorio): SituacaoFacialOutput => $autorizar->executar($this->decisao($request, $eu, $escritorio)));
    }

    #[Route('/ponto/facial/recusar', name: 'ponto_facial_recusar', methods: ['POST'])]
    public function recusar(Request $request, RecusarFacialUseCase $recusar): JsonResponse
    {
        return $this->responder($request, fn (User $eu, Tenant $escritorio): SituacaoFacialOutput => $recusar->executar($this->decisao($request, $eu, $escritorio)));
    }

    #[Route('/ponto/facial/excluir', name: 'ponto_facial_excluir', methods: ['POST'])]
    public function excluir(Request $request, ExcluirCadastroFacialUseCase $excluir): JsonResponse
    {
        // LGPD: a pessoa exclui o próprio cadastro com a facial desligada e mesmo sem o módulo do ponto; basta a sessão.
        return $this->responder($request, static fn (User $eu, Tenant $escritorio): SituacaoFacialOutput => $excluir->executar($eu, $escritorio), exigeModulo: false);
    }

    /** @param \Closure(User, Tenant): SituacaoFacialOutput $acao */
    private function responder(Request $request, \Closure $acao, bool $exigeModulo = true): JsonResponse
    {
        $eu = $this->getUser();
        $escritorio = $this->tenantContext->getCurrentTenant();
        if (!$eu instanceof User || $escritorio === null || ($exigeModulo && !$this->permissoes->canAccessModule($eu, $escritorio, 'ponto'))) {
            return $this->json(['erro' => $this->tradutor->trans(CadastroFacialRecusadoException::semModulo()->chave())], Response::HTTP_FORBIDDEN);
        }

        $this->validarCsrfAjax($request);

        try {
            return $this->json($acao($eu, $escritorio)->paraJson());
        } catch (CadastroFacialRecusadoException $e) {
            $status = $e->motivo === CadastroFacialRecusadoException::SEM_MODULO ? Response::HTTP_FORBIDDEN : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->json(['erro' => $this->tradutor->trans($e->chave(), $e->parametros())], $status);
        }
    }

    private function decisao(Request $request, User $eu, Tenant $escritorio): DecisaoFacialInput
    {
        return new DecisaoFacialInput($eu, $escritorio, $request->getClientIp(), $request->headers->get('User-Agent'));
    }
}
