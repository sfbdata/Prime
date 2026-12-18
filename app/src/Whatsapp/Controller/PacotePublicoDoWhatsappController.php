<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Shared\Http\EntregaDeArquivoGerado;
use App\Shared\Http\RedeDoCliente;
use App\Whatsapp\Exception\PacoteIndisponivel;
use App\Whatsapp\UseCase\BaixarPacoteDoWhatsappUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * O contato baixa o "Pacote com link seguro" (spec whatsapp-api-oficial-1812, §4.5), SEM login (`access_control`
 * PUBLIC_ACCESS em `^/pacote/whatsapp/`). Nome de rota sem o prefixo `whatsapp_`: o link já enviado ao contato não
 * fecha com a chave do Master. Limitado por IP (`whatsapp_pacote`). Link que não existe: 404; expirado ou sem nenhum
 * arquivo disponível: 410 com a página simples.
 */
final class PacotePublicoDoWhatsappController extends AbstractController
{
    public const ROTA = 'publico_whatsapp_pacote';

    public function __construct(
        private readonly BaixarPacoteDoWhatsappUseCase $baixar,
        private readonly EntregaDeArquivoGerado $entrega,
        private readonly RateLimiterFactoryInterface $whatsappPacoteLimiter,
    ) {
    }

    #[Route('/pacote/whatsapp/{token}', name: self::ROTA, requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET'])]
    public function baixar(Request $request, string $token): Response
    {
        if (!$this->whatsappPacoteLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted()) {
            return $this->pagina('whatsapp.pacote.limite', Response::HTTP_TOO_MANY_REQUESTS);
        }

        try {
            $pacote = $this->baixar->executar($token);
        } catch (PacoteIndisponivel $e) {
            if (!$e->expirado) {
                throw $this->createNotFoundException();
            }

            return $this->pagina('whatsapp.pacote.expirado', Response::HTTP_GONE);
        }

        return ValidacaoPublicaDoWhatsappController::protegida($this->entrega->resposta($pacote->arquivo, $pacote->nome, 'application/zip'));
    }

    private function pagina(string $chave, int $status): Response
    {
        return ValidacaoPublicaDoWhatsappController::protegida(
            $this->render('whatsapp/publico/pacote.html.twig', ['chave' => $chave], new Response('', $status)),
        );
    }
}
