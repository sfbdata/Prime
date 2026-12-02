<?php

declare(strict_types=1);

namespace App\Integracao\Controller;

use App\Integracao\DTO\PedidoDePastasInput;
use App\Integracao\DTO\PedidoDeVinculoInput;
use App\Integracao\Exception\CodigoDeVinculoInvalidoException;
use App\Integracao\Exception\EscritorioForaDoArException;
use App\Integracao\Exception\ParametroDaApiInvalidoException;
use App\Integracao\Exception\PedidoDeVinculoInvalidoException;
use App\Integracao\Service\AutenticacaoDoFinblue;
use App\Integracao\Service\TokenDoFinblue;
use App\Integracao\UseCase\DesvincularPeloFinblueUseCase;
use App\Integracao\UseCase\LerPastasParaOFinblueUseCase;
use App\Integracao\UseCase\VincularPeloFinblueUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A API do BlueJus para o FinBlue, versão 1 (spec configuracoes-m8-secoes-e-finblue §4.1, o contrato). Quem chama é o
 * servidor do FinBlue: sem cookie, sem CSRF e sem sessão de pessoa (firewall `finblue_api`, stateless, e
 * `PUBLIC_ACCESS` no security.yaml). O escritório vem do token, nunca da sessão.
 *
 * Todo erro é `{"erro": "<codigo>", "mensagem": "<texto>"}`; o FinBlue decide pelo `erro`. Limites: 10 pedidos por
 * minuto por endereço no vincular, 60 por minuto por token válido nas pastas e 30 por minuto por endereço para token
 * ausente ou errado (pastas e desvincular); acima, `429 muitas_tentativas` com
 * `Retry-After` em segundos. As rotas são públicas no {@see \App\Produto\Service\CatalogoDeProdutos} (nenhuma guarda de
 * produto, módulo ou "Telas e recursos" as fecha) e, sem pessoa logada, passam ao largo do termo de aceite e da
 * escolha de escritório.
 */
#[Route('/api/finblue', name: 'integracao_finblue_api_')]
final class ApiDoFinblueController extends AbstractController
{
    public function __construct(
        private readonly AutenticacaoDoFinblue $autenticacao,
        private readonly RateLimiterFactoryInterface $finblueVincularLimiter,
        private readonly RateLimiterFactoryInterface $finbluePastasLimiter,
        private readonly RateLimiterFactoryInterface $finblueTokenErradoLimiter,
    ) {
    }

    /** Troca o código de vínculo pelo token (contrato, item 1). */
    #[Route('/vincular', name: 'vincular', methods: ['POST'])]
    public function vincular(Request $request, VincularPeloFinblueUseCase $useCase): JsonResponse
    {
        $limite = $this->finblueVincularLimiter->create((string) $request->getClientIp())->consume();
        if (!$limite->isAccepted()) {
            return $this->muitasTentativas($limite);
        }
        try {
            $vinculo = $useCase->executar(PedidoDeVinculoInput::deCorpo($request->getContent()));
        } catch (PedidoDeVinculoInvalidoException) {
            return $this->erro('pedido_invalido', 'O pedido precisa do código e da organização do FinBlue.', Response::HTTP_BAD_REQUEST);
        } catch (CodigoDeVinculoInvalidoException) {
            return $this->erro('codigo_invalido', 'Código de vínculo errado, vencido ou já usado.', Response::HTTP_BAD_REQUEST);
        } catch (EscritorioForaDoArException) {
            return $this->escritorioSuspenso();
        }

        return $this->semCache(new JsonResponse($vinculo->paraResposta()));
    }

    /** Uma página das pastas do escritório do token (contrato, item 2). */
    #[Route('/pastas', name: 'pastas', methods: ['GET'])]
    public function pastas(Request $request, LerPastasParaOFinblueUseCase $useCase): JsonResponse
    {
        $integracao = $this->autenticacao->integracaoDoCabecalho($request->headers->get('Authorization'));
        if ($integracao === null) {
            return $this->recusarToken($request);
        }
        $limite = $this->finbluePastasLimiter->create($this->chaveDoToken($request))->consume();
        if (!$limite->isAccepted()) {
            return $this->muitasTentativas($limite);
        }
        try {
            $pedido = PedidoDePastasInput::daConsulta($request->query->all());
        } catch (ParametroDaApiInvalidoException $e) {
            return $this->erro('parametro_invalido', 'Valor fora do formato em "' . $e->campo . '".', Response::HTTP_BAD_REQUEST, ['campo' => $e->campo]);
        }

        try {
            return $this->semCache(new JsonResponse($useCase->executar($integracao, $pedido)));
        } catch (EscritorioForaDoArException) {
            return $this->escritorioSuspenso();
        }
    }

    /** O FinBlue desfaz o vínculo (contrato, item 3). */
    #[Route('/desvincular', name: 'desvincular', methods: ['POST'])]
    public function desvincular(Request $request, DesvincularPeloFinblueUseCase $useCase): Response
    {
        $integracao = $this->autenticacao->integracaoDoCabecalho($request->headers->get('Authorization'));
        if ($integracao === null) {
            return $this->recusarToken($request);
        }
        $useCase->executar($integracao);

        return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store']);
    }

    /**
     * Token ausente ou errado: 401 do contrato, contado por endereço; acima de 30 por minuto, 429. A cota por token das
     * pastas só vale para token já conferido (senão cada token inventado abriria uma cota nova).
     */
    private function recusarToken(Request $request): JsonResponse
    {
        $limite = $this->finblueTokenErradoLimiter->create('ip:' . $request->getClientIp())->consume();

        return $limite->isAccepted() ? $this->tokenInvalido() : $this->muitasTentativas($limite);
    }

    /** O limite das pastas é por token: a chave é o resumo dele (o token em si não vai para o cache); sem token, o endereço. */
    private function chaveDoToken(Request $request): string
    {
        $token = TokenDoFinblue::doCabecalho($request->headers->get('Authorization'));

        return $token !== null ? 'token:' . TokenDoFinblue::resumo($token) : 'ip:' . $request->getClientIp();
    }

    private function muitasTentativas(RateLimit $limite): JsonResponse
    {
        $resposta = $this->erro('muitas_tentativas', 'Muitas tentativas. Tente de novo em instantes.', Response::HTTP_TOO_MANY_REQUESTS);
        $resposta->headers->set('Retry-After', (string) max(1, $limite->getRetryAfter()->getTimestamp() - time()));

        return $resposta;
    }

    /** Conta do escritório suspensa, excluída ou suspensa a pedido: o vínculo fica, e volta a responder com a conta no ar. */
    private function escritorioSuspenso(): JsonResponse
    {
        return $this->erro('escritorio_suspenso', 'A conta do escritório está suspensa no BlueJus.', Response::HTTP_FORBIDDEN);
    }

    private function tokenInvalido(): JsonResponse
    {
        $resposta = $this->erro('token_invalido', 'Token ausente, errado ou vínculo desfeito no BlueJus.', Response::HTTP_UNAUTHORIZED);
        $resposta->headers->set('WWW-Authenticate', 'Bearer');

        return $resposta;
    }

    /** @param array<string, string> $extra */
    private function erro(string $codigo, string $mensagem, int $status, array $extra = []): JsonResponse
    {
        return $this->semCache(new JsonResponse(['erro' => $codigo, 'mensagem' => $mensagem] + $extra, $status));
    }

    private function semCache(JsonResponse $resposta): JsonResponse
    {
        $resposta->headers->set('Cache-Control', 'no-store');

        return $resposta;
    }
}
