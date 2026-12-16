<?php

declare(strict_types=1);

namespace App\Integracao\Controller;

use App\Integracao\DTO\PedidoDeIdsDeDocumentosInput;
use App\Integracao\DTO\PedidoDePastasInput;
use App\Integracao\DTO\PedidoDeVinculoInput;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Exception\CodigoDeVinculoInvalidoException;
use App\Integracao\Exception\DocumentoForaDoAlcanceException;
use App\Integracao\Exception\EscritorioForaDoArException;
use App\Integracao\Exception\ParametroDaApiInvalidoException;
use App\Integracao\Exception\PedidoDeVinculoInvalidoException;
use App\Integracao\Service\AutenticacaoDoFinblue;
use App\Integracao\Service\TokenDoFinblue;
use App\Integracao\UseCase\AbrirDocumentoParaOFinblueUseCase;
use App\Integracao\UseCase\DesvincularPeloFinblueUseCase;
use App\Integracao\UseCase\LerDocumentosParaOFinblueUseCase;
use App\Integracao\UseCase\LerIdsDeDocumentosParaOFinblueUseCase;
use App\Integracao\UseCase\LerPastasParaOFinblueUseCase;
use App\Integracao\UseCase\VincularPeloFinblueUseCase;
use App\Shared\Http\EntregaDeArquivo;
use App\Shared\Http\RedeDoCliente;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A API do BlueJus para o FinBlue, versão 1 (spec configuracoes-m8-secoes-e-finblue §4.1, o contrato). Quem chama é o
 * servidor do FinBlue: sem cookie, sem CSRF e sem sessão de pessoa (firewall `finblue_api`, stateless, e
 * `PUBLIC_ACCESS` no security.yaml). O escritório vem do token, nunca da sessão.
 *
 * Todo erro é `{"erro": "<codigo>", "mensagem": "<texto>"}`; o FinBlue decide pelo `erro`. Limites: 10 pedidos por
 * minuto por endereço no vincular, 60 por minuto por token válido nas listas (pastas, documentos e ids, somados), 30 por
 * minuto por token válido no arquivo e 30 por minuto por endereço para token ausente ou errado (todas menos vincular);
 * acima, `429 muitas_tentativas` com `Retry-After` em segundos. As rotas são públicas no {@see \App\Produto\Service\CatalogoDeProdutos} (nenhuma guarda de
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
        private readonly RateLimiterFactoryInterface $finblueArquivoLimiter,
        private readonly RateLimiterFactoryInterface $finblueTokenErradoLimiter,
        private readonly EntregaDeArquivo $entrega,
    ) {
    }

    /** Troca o código de vínculo pelo token (contrato, item 1). */
    #[Route('/vincular', name: 'vincular', methods: ['POST'])]
    public function vincular(Request $request, VincularPeloFinblueUseCase $useCase): JsonResponse
    {
        $limite = $this->finblueVincularLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume();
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
        return $this->lista($request, static fn (IntegracaoFinblue $i): array => $useCase->executar($i, PedidoDePastasInput::daConsulta($request->query->all())));
    }

    /** Uma página dos documentos das chaves ligadas: novos, alterados e, com `desde`, removidos (contrato, item 4). */
    #[Route('/documentos', name: 'documentos', methods: ['GET'])]
    public function documentos(Request $request, LerDocumentosParaOFinblueUseCase $useCase): JsonResponse
    {
        return $this->lista($request, static fn (IntegracaoFinblue $i): array => $useCase->executar($i, PedidoDePastasInput::daConsulta($request->query->all())));
    }

    /** Uma página dos ids de documentos disponíveis agora: o que não vier saiu do ar (contrato, item 5). */
    #[Route('/documentos/disponiveis', name: 'documentos_disponiveis', methods: ['GET'])]
    public function documentosDisponiveis(Request $request, LerIdsDeDocumentosParaOFinblueUseCase $useCase): JsonResponse
    {
        return $this->lista($request, static fn (IntegracaoFinblue $i): array => $useCase->executar($i, PedidoDeIdsDeDocumentosInput::daConsulta($request->query->all())));
    }

    /**
     * O arquivo de um documento, em fluxo, com as regras da lista conferidas de novo (contrato, item 6). O `{id}` é texto
     * de propósito: valor fora do formato recebe o mesmo 401 ou 404 da API, e não a página de erro do roteador.
     */
    #[Route('/documentos/{id}/arquivo', name: 'documento_arquivo', methods: ['GET'])]
    public function arquivo(string $id, Request $request, AbrirDocumentoParaOFinblueUseCase $useCase): Response
    {
        $integracao = $this->entrar($request, $this->finblueArquivoLimiter);
        if ($integracao instanceof JsonResponse) {
            return $integracao;
        }
        try {
            $arquivo = $useCase->executar($integracao, $id);
            $resposta = $this->entrega->resposta($arquivo->chave, $arquivo->nome, inline: false);
        } catch (EscritorioForaDoArException) {
            return $this->escritorioSuspenso();
        } catch (DocumentoForaDoAlcanceException | NotFoundHttpException) {
            return $this->erro('documento_indisponivel', 'Documento indisponível no BlueJus.', Response::HTTP_NOT_FOUND);
        }
        // O HEAD (que o GET atende junto) não entrega os bytes: não é leitura.
        if (!$request->isMethod('HEAD')) {
            $useCase->registrarLeitura($integracao, $arquivo);
        }
        $resposta->headers->set('Cache-Control', 'no-store');

        return $resposta;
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
     * O caminho comum das três listas: token, cota por token, parâmetros e conta no ar, nessa ordem.
     *
     * @param callable(IntegracaoFinblue): array<string, mixed> $ler
     */
    private function lista(Request $request, callable $ler): JsonResponse
    {
        $integracao = $this->entrar($request, $this->finbluePastasLimiter);
        if ($integracao instanceof JsonResponse) {
            return $integracao;
        }
        try {
            return $this->semCache(new JsonResponse($ler($integracao)));
        } catch (ParametroDaApiInvalidoException $e) {
            return $this->erro('parametro_invalido', 'Valor fora do formato em "' . $e->campo . '".', Response::HTTP_BAD_REQUEST, ['campo' => $e->campo]);
        } catch (EscritorioForaDoArException) {
            return $this->escritorioSuspenso();
        }
    }

    /** A integração do token, com a cota conferida, ou a recusa pronta (401 ou 429). */
    private function entrar(Request $request, RateLimiterFactoryInterface $cota): IntegracaoFinblue|JsonResponse
    {
        $integracao = $this->autenticacao->integracaoDoCabecalho($request->headers->get('Authorization'));
        if ($integracao === null) {
            return $this->recusarToken($request);
        }
        $limite = $cota->create($this->chaveDoToken($request))->consume();

        return $limite->isAccepted() ? $integracao : $this->muitasTentativas($limite);
    }

    /**
     * Token ausente ou errado: 401 do contrato, contado por endereço; acima de 30 por minuto, 429. A cota por token
     * só vale para token já conferido (senão cada token inventado abriria uma cota nova).
     */
    private function recusarToken(Request $request): JsonResponse
    {
        $limite = $this->finblueTokenErradoLimiter->create('ip:' . RedeDoCliente::chaveDoPedido($request))->consume();

        return $limite->isAccepted() ? $this->tokenInvalido() : $this->muitasTentativas($limite);
    }

    /** O limite das leituras é por token: a chave é o resumo dele (o token em si não vai para o cache); sem token, o endereço. */
    private function chaveDoToken(Request $request): string
    {
        $token = TokenDoFinblue::doCabecalho($request->headers->get('Authorization'));

        return $token !== null ? 'token:' . TokenDoFinblue::resumo($token) : 'ip:' . RedeDoCliente::chaveDoPedido($request);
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
