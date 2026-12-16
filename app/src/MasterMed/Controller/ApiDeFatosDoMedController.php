<?php

declare(strict_types=1);

namespace App\MasterMed\Controller;

use App\MasterMed\DTO\FatoRecebidoInput;
use App\MasterMed\DTO\PedidoAssinadoDoMed;
use App\MasterMed\DTO\ResultadoDoRecebimento;
use App\MasterMed\Exception\AssinaturaDoMedRecusada;
use App\MasterMed\Service\RegistroDeSegurancaDoMed;
use App\MasterMed\Service\VerificacaoDaAssinaturaDoMed;
use App\MasterMed\UseCase\ReceberFatoDoMedUseCase;
use App\Shared\Http\RedeDoCliente;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API 1 do Master Med, versão 1 (spec master-med 7.0 e 7.1): o servidor do Med manda um fato por mensagem, assinado
 * com HMAC. Sem cookie, sem CSRF e sem sessão de pessoa (firewall `med_api`, stateless, e `PUBLIC_ACCESS` no
 * security.yaml); quem confere a chamada é a assinatura, a cada pedido.
 *
 * Ordem: limite por endereço (429), tamanho do corpo (413), assinatura (401, sem gravar nada: o identificador da
 * mensagem ainda não é confiável), limite por chave (429) e então o UseCase (200 aceito ou repetido, 422 recusado).
 * Todo erro é `{"erro": "<codigo>", "mensagem": "<texto>"}` e toda resposta sai com `Cache-Control: no-store`.
 */
final class ApiDeFatosDoMedController extends AbstractController
{
    /** Tamanho máximo do corpo, em bytes. */
    public const CORPO_MAXIMO = 65536;

    private const MENSAGENS = [
        'corpo_invalido' => 'O corpo não segue o envelope do fato',
        'versao_invalida' => 'Versão do contrato não aceita',
        'tipo_desconhecido' => 'Tipo de fato desconhecido',
        'campo_proibido' => 'Campo proibido nos dados',
        'campo_desconhecido' => 'Campo fora da lista fechada do tipo',
        'campo_ausente' => 'Campo obrigatório ausente',
        'valor_invalido' => 'Valor fora do formato',
    ];

    public function __construct(
        private readonly VerificacaoDaAssinaturaDoMed $verificacao,
        private readonly RegistroDeSegurancaDoMed $registro,
        private readonly RateLimiterFactoryInterface $medFatosIpLimiter,
        private readonly RateLimiterFactoryInterface $medFatosChaveLimiter,
    ) {
    }

    #[Route('/api/med/v1/fatos', name: 'master_med_api_fatos', methods: ['POST'])]
    public function receber(Request $request, ReceberFatoDoMedUseCase $useCase): JsonResponse
    {
        $limite = $this->medFatosIpLimiter->create('ip:' . RedeDoCliente::chaveDoPedido($request))->consume();
        if (!$limite->isAccepted()) {
            return $this->limiteDePedidos($limite);
        }
        // O tamanho declarado é conferido antes de ler o corpo; o lido, de novo depois (pedido sem Content-Length).
        $corpo = (int) $request->headers->get('Content-Length', '0') > self::CORPO_MAXIMO ? null : $request->getContent();
        if ($corpo === null || \strlen($corpo) > self::CORPO_MAXIMO) {
            return $this->erro('corpo_muito_grande', 'O corpo passa do tamanho máximo de 64 KB.', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        try {
            $idDaChave = $this->verificacao->verificar(PedidoAssinadoDoMed::daRequisicao($request, $corpo));
        } catch (AssinaturaDoMedRecusada $recusa) {
            return $this->assinaturaInvalida($request, $recusa);
        }
        $limite = $this->medFatosChaveLimiter->create('chave:' . $idDaChave)->consume();
        if (!$limite->isAccepted()) {
            return $this->limiteDePedidos($limite);
        }
        $idDaMensagem = (string) $request->headers->get('X-Bluejus-Mensagem');
        $resultado = $useCase->executar(new FatoRecebidoInput($idDaChave, $idDaMensagem, $corpo));

        return $resultado->foiRecusado()
            ? $this->fatoRecusado($request, $resultado, $idDaChave, $idDaMensagem)
            : $this->semCache(new JsonResponse(['resultado' => $resultado->resultado]));
    }

    /** Mesmo código e mesma mensagem para todo motivo; o motivo vai só para o registro de segurança. */
    private function assinaturaInvalida(Request $request, AssinaturaDoMedRecusada $recusa): JsonResponse
    {
        $this->registro->recusa(
            Response::HTTP_UNAUTHORIZED,
            $recusa->motivo,
            $request->headers->get('X-Bluejus-Chave'),
            $request->getClientIp(),
            $request->headers->get('X-Bluejus-Mensagem'),
        );

        return $this->erro('assinatura_invalida', 'Assinatura ausente, inválida ou fora da janela de tempo.', Response::HTTP_UNAUTHORIZED);
    }

    private function fatoRecusado(Request $request, ResultadoDoRecebimento $resultado, string $idDaChave, string $idDaMensagem): JsonResponse
    {
        $codigo = (string) $resultado->codigo;
        $campo = (string) $resultado->campo;
        $this->registro->recusa(Response::HTTP_UNPROCESSABLE_ENTITY, $codigo . ':' . $campo, $idDaChave, $request->getClientIp(), $idDaMensagem);
        $mensagem = (self::MENSAGENS[$codigo] ?? 'Fato recusado') . ' (campo "' . $campo . '"). A mensagem inteira foi recusada.';

        return $this->erro($codigo, $mensagem, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function limiteDePedidos(RateLimit $limite): JsonResponse
    {
        $resposta = $this->erro('limite_de_pedidos', 'Muitos pedidos. Tente de novo em instantes.', Response::HTTP_TOO_MANY_REQUESTS);
        $resposta->headers->set('Retry-After', (string) max(1, $limite->getRetryAfter()->getTimestamp() - time()));

        return $resposta;
    }

    private function erro(string $codigo, string $mensagem, int $status): JsonResponse
    {
        return $this->semCache(new JsonResponse(['erro' => $codigo, 'mensagem' => $mensagem], $status));
    }

    private function semCache(JsonResponse $resposta): JsonResponse
    {
        $resposta->headers->set('Cache-Control', 'no-store');

        return $resposta;
    }
}
