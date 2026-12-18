<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Shared\Http\RedeDoCliente;
use App\Whatsapp\DTO\RegistroValidadoOutput;
use App\Whatsapp\UseCase\ValidarRegistroDoWhatsappUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Validação pública do registro exportado do WhatsApp (spec whatsapp-api-oficial-1812, §9 O5), SEM login
 * (`access_control` PUBLIC_ACCESS em `^/validar/whatsapp`). Molde: `ValidacaoDoComprovanteController` do Ponto.
 *
 * Nomes de rota SEM o prefixo `whatsapp_`, de propósito: a chave `whatsapp` do Master derruba toda rota `whatsapp_*`, e
 * a validação de um documento já emitido não pode cair junto. Só leitura, por GET e sem CSRF. Limitada por IP
 * (`whatsapp_validacao`); a página vazia não gasta a cota. Código fora do formato e código que não existe dão a mesma
 * resposta. Mostra só código, data e hora da emissão, escritório, os dois SHA-256 e se tem notas internas.
 */
final class ValidacaoPublicaDoWhatsappController extends AbstractController
{
    public const ROTA = 'publico_whatsapp_validar';
    public const ROTA_DA_CONSULTA = 'publico_whatsapp_validar_consulta';
    public const ROTA_DO_TOKEN = 'publico_whatsapp_validar_token';

    public function __construct(
        private readonly ValidarRegistroDoWhatsappUseCase $validar,
        private readonly RateLimiterFactoryInterface $whatsappValidacaoLimiter,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/validar/whatsapp', name: self::ROTA, methods: ['GET'])]
    public function pagina(Request $request): Response
    {
        $codigo = trim($request->query->getString('codigo'));
        if ('' === $codigo) {
            return $this->responder('', false, null, null);
        }
        if (!$this->dentroDoLimite($request)) {
            return $this->responder($codigo, false, null, Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $this->responder($codigo, true, $this->validar->porCodigo($codigo), null);
    }

    #[Route('/validar/whatsapp/consulta', name: self::ROTA_DA_CONSULTA, methods: ['GET'], priority: 1)]
    public function consulta(Request $request): JsonResponse
    {
        if (!$this->dentroDoLimite($request)) {
            return self::protegida(new JsonResponse(['encontrado' => false, 'erro' => $this->tradutor->trans('whatsapp.validar.limite')], Response::HTTP_TOO_MANY_REQUESTS));
        }
        $registro = $this->validar->porCodigo($request->query->getString('codigo'));

        return self::protegida(new JsonResponse(null === $registro ? ['encontrado' => false] : ['encontrado' => true, 'registro' => $registro->paraJson()]));
    }

    #[Route('/validar/whatsapp/{token}', name: self::ROTA_DO_TOKEN, requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET'])]
    public function token(Request $request, string $token): Response
    {
        if (!$this->dentroDoLimite($request)) {
            return $this->responder('', false, null, Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $this->responder('', true, $this->validar->porToken($token), null);
    }

    private function dentroDoLimite(Request $request): bool
    {
        return $this->whatsappValidacaoLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted();
    }

    /** A página, com o resultado da consulta (ou o aviso do limite, com o status 429). */
    private function responder(string $codigo, bool $consultou, ?RegistroValidadoOutput $registro, ?int $limite): Response
    {
        return self::protegida($this->render('whatsapp/publico/validar.html.twig', [
            'codigo' => $codigo,
            'consultou' => $consultou,
            'registro' => $registro,
            'limite' => null !== $limite,
        ], new Response('', $limite ?? Response::HTTP_OK)));
    }

    /**
     * Fora dos buscadores, do cache e do Referer.
     *
     * @template T of Response
     *
     * @param T $resposta
     *
     * @return T
     */
    public static function protegida(Response $resposta): Response
    {
        $resposta->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $resposta->headers->set('Cache-Control', 'no-store, private');
        $resposta->headers->set('Referrer-Policy', 'no-referrer');

        return $resposta;
    }
}
