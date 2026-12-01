<?php

declare(strict_types=1);

namespace App\ServiceDesk\Controller;

use App\Entity\Auth\User;
use App\ServiceDesk\DTO\AlterarServicoDoServiceDeskInput;
use App\ServiceDesk\Enum\ChaveDaCobranca;
use App\ServiceDesk\Exception\ServicoDoServiceDeskNaoEncontrado;
use App\ServiceDesk\Exception\ServicoDoServiceDeskRecusado;
use App\ServiceDesk\UseCase\AlterarCobrancaDoServiceDeskUseCase;
use App\ServiceDesk\UseCase\AlterarServicoDoServiceDeskUseCase;
use App\ServiceDesk\UseCase\ConsultarPainelDoServiceDeskUseCase;
use App\ServiceDesk\UseCase\CriarServicoDoServiceDeskUseCase;
use App\ServiceDesk\UseCase\ExcluirServicoDoServiceDeskUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Aba "Service Desk" do Financeiro do Painel do Master (desenho 05 Perfis 1.2 VS 03.11.26): as cinco chaves da
 * cobrança e o catálogo "Serviços e valores". Só o Master: ROLE_SUPER_ADMIN na classe.
 *
 * JSON. Todo POST leva o token CSRF `master_service_desk` no header `X-CSRF-Token` (o padrão das outras seções do
 * /master) e responde o estado inteiro (chaves, serviços e contagem de ofertados) para a tela se redesenhar: 403 sem
 * token válido, 404 para chave ou serviço que não existe, 422 com `{erro}` para pedido recusado.
 */
#[IsGranted('ROLE_SUPER_ADMIN')]
final class ServiceDeskDoMasterController extends AbstractController
{
    public const TOKEN = 'master_service_desk';

    public function __construct(
        private readonly ConsultarPainelDoServiceDeskUseCase $painel,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/master/service-desk', name: 'master_service_desk_dados', methods: ['GET'])]
    public function dados(): JsonResponse
    {
        return $this->json($this->painel->executar()->paraArray());
    }

    /** Liga ou desliga uma chave da cobrança. Corpo `{ligado: true|false}`. */
    #[Route('/master/service-desk/cobranca/{chave}', name: 'master_service_desk_cobranca', methods: ['POST'])]
    public function cobranca(string $chave, Request $request, AlterarCobrancaDoServiceDeskUseCase $alterar): JsonResponse
    {
        return $this->mutar($request, function () use ($chave, $request, $alterar): void {
            $enum = ChaveDaCobranca::tryFrom($chave) ?? throw new ServicoDoServiceDeskNaoEncontrado();
            $ligado = self::corpo($request)['ligado'] ?? null;
            \is_bool($ligado) || throw new ServicoDoServiceDeskRecusado('ligado_invalido');
            $alterar->executar($enum, $ligado, $this->ator());
        });
    }

    /** "Novo serviço": nasce no fim, com valor zero e fora da oferta. */
    #[Route('/master/service-desk/servicos', name: 'master_service_desk_servico_criar', methods: ['POST'])]
    public function criar(Request $request, CriarServicoDoServiceDeskUseCase $criar): JsonResponse
    {
        return $this->mutar($request, static fn () => $criar->executar());
    }

    /** Mudança parcial. Corpo `{nome?, valorCentavos?, cobradoPor?, ofertado?}`. */
    #[Route('/master/service-desk/servicos/{id}', name: 'master_service_desk_servico_alterar', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function alterar(int $id, Request $request, AlterarServicoDoServiceDeskUseCase $alterar): JsonResponse
    {
        return $this->mutar($request, function () use ($id, $request, $alterar): void {
            $alterar->executar(AlterarServicoDoServiceDeskInput::doJson($this->ator(), $id, self::corpo($request)));
        });
    }

    #[Route('/master/service-desk/servicos/{id}/excluir', name: 'master_service_desk_servico_excluir', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function excluir(int $id, Request $request, ExcluirServicoDoServiceDeskUseCase $excluir): JsonResponse
    {
        return $this->mutar($request, static fn () => $excluir->executar($id));
    }

    /** CSRF, a mudança e a resposta com o estado novo; as recusas viram 404 e 422. */
    private function mutar(Request $request, \Closure $mudanca): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::TOKEN, (string) $request->headers->get('X-CSRF-Token', ''))) {
            return $this->json(['erro' => $this->tradutor->trans('master.financeiro.sd.erro.token_invalido')], Response::HTTP_FORBIDDEN);
        }

        try {
            $mudanca();
        } catch (ServicoDoServiceDeskNaoEncontrado) {
            return $this->json(['erro' => $this->tradutor->trans('master.financeiro.sd.erro.nao_encontrado')], Response::HTTP_NOT_FOUND);
        } catch (ServicoDoServiceDeskRecusado $e) {
            return $this->json(['erro' => $this->tradutor->trans('master.financeiro.sd.erro.' . $e->motivo)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->painel->executar()->paraArray());
    }

    private function ator(): ?User
    {
        $ator = $this->getUser();

        return $ator instanceof User ? $ator : null;
    }

    /** @return array<mixed> vazio quando o corpo não é um JSON de objeto */
    private static function corpo(Request $request): array
    {
        try {
            $dados = json_decode($request->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($dados) ? $dados : [];
    }
}
