<?php

declare(strict_types=1);

namespace App\Voto\Controller;

use App\Shared\Http\RedeDoCliente;
use App\Voto\Exception\CedulaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\UseCase\EnviarMensagemAMesaPeloLinkUseCase;
use App\Voto\UseCase\MontarCanalDoEleitorUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Falar com a mesa" do morador (Canal com a mesa, desenho 18 de 09/12/26), pelo link pessoal `/votar/{token}/mesa`. Mesma
 * porta da cédula: sem login, pelo token da unidade, com o `TenantFilter` desligado (`CedulaSemTenantFilterListener`).
 * O morador vê só as mensagens da própria unidade e a resposta da mesa. Token que não leva a nenhuma unidade responde 404
 * e consome o limitador da cédula. O envio é POST com o CSRF da cédula e volta à página (PRG) com o aviso.
 */
#[Route('/votar/{token}/mesa', requirements: ['token' => '[a-f0-9]{40}'])]
final class CanalDoEleitorController extends AbstractController
{
    public function __construct(
        private readonly MontarCanalDoEleitorUseCase $montar,
        private readonly EnviarMensagemAMesaPeloLinkUseCase $enviar,
        private readonly RateLimiterFactoryInterface $votoCedulaInvalidoLimiter,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('', name: 'voto_assembleia_cedula_mesa', methods: ['GET'])]
    public function canal(Request $request, string $token): Response
    {
        $canal = $this->montar->executar($token);
        if (null === $canal) {
            return $this->naoEncontrada($request);
        }

        return $this->protegida($this->render('voto/cedula/mesa.html.twig', ['canal' => $canal, 'token' => $token]));
    }

    #[Route('', name: 'voto_assembleia_cedula_mesa_enviar', methods: ['POST'])]
    public function enviar(Request $request, string $token): Response
    {
        if (!$this->isCsrfTokenValid(CedulaController::CSRF_PREFIXO . $token, $request->request->getString('_token'))) {
            $this->addFlash(CedulaController::FLASH_ERRO, $this->tradutor->trans('voto.assembleia.cedula.toast.expirada'));

            return $this->volta($token);
        }
        $pauta = $request->request->getString('pauta');

        try {
            $this->enviar->executar($token, 1 === preg_match('/^\d{1,9}$/', $pauta) ? (int) $pauta : null, $request->request->getString('texto'));
            $this->addFlash(CedulaController::FLASH_OK, $this->tradutor->trans('voto.assembleia.canal.enviada'));
        } catch (CedulaNaoEncontradaException) {
            return $this->naoEncontrada($request);
        } catch (OperacaoInvalidaNaAssembleiaException $recusa) {
            $this->addFlash(CedulaController::FLASH_ERRO, $recusa->getMessage());
        }

        return $this->volta($token);
    }

    private function volta(string $token): Response
    {
        return $this->protegida($this->redirectToRoute('voto_assembleia_cedula_mesa', ['token' => $token], 303));
    }

    private function naoEncontrada(Request $request): Response
    {
        $aceito = $this->votoCedulaInvalidoLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted();

        return $this->protegida($this->render('voto/cedula/indisponivel.html.twig', [
            'limite' => !$aceito,
        ], new Response('', $aceito ? Response::HTTP_NOT_FOUND : Response::HTTP_TOO_MANY_REQUESTS)));
    }

    private function protegida(Response $resposta): Response
    {
        $resposta->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $resposta->headers->set('Cache-Control', 'no-store, private');
        $resposta->headers->set('Referrer-Policy', 'no-referrer');

        return $resposta;
    }
}
