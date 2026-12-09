<?php

declare(strict_types=1);

namespace App\Voto\Controller;

use App\Voto\DTO\EnviarComprovantePorEmailInput;
use App\Voto\Exception\CedulaNaoEncontradaException;
use App\Voto\Exception\LimiteDeEnviosDoComprovanteException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\UseCase\BaixarComprovanteUseCase;
use App\Voto\UseCase\EnviarComprovantePorEmailUseCase;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ComprovanteDaCedulaController extends AbstractController
{
    public function __construct(
        private readonly EnviarComprovantePorEmailUseCase $enviar,
        private readonly BaixarComprovanteUseCase $baixar,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/votar/{token}/pauta/{pauta}/comprovante/email', name: 'voto_assembleia_cedula_comprovante_email', requirements: ['token' => '[a-f0-9]{40}', 'pauta' => '\d+'], methods: ['POST'])]
    public function enviar(Request $request, string $token, int $pauta): Response
    {
        if (!$this->isCsrfTokenValid(CedulaController::CSRF_PREFIXO . $token, $request->request->getString('_token'))) {
            return $this->responder($request, $token, 'A página expirou. Recarregue e tente novamente.', 400);
        }
        $email = trim($request->request->getString('email'));
        try {
            $this->enviar->executar(new EnviarComprovantePorEmailInput($token, $pauta, $email));
        } catch (CedulaNaoEncontradaException) {
            throw $this->createNotFoundException();
        } catch (LimiteDeEnviosDoComprovanteException $recusa) {
            return $this->responder($request, $token, $recusa->getMessage(), 429);
        } catch (OperacaoInvalidaNaAssembleiaException $recusa) {
            return $this->responder($request, $token, $recusa->getMessage(), 422);
        } catch (\Exception) {
            $this->logger->warning('Falha ao enviar comprovante de participação por e-mail.');

            return $this->responder($request, $token, 'Não foi possível enviar o comprovante. Tente novamente.', 503);
        }

        return $this->responder($request, $token, \sprintf('Comprovante enviado para %s.', $email), 200);
    }

    /**
     * "Baixar comprovante" do painel de voto registrado (desenho 18 de 09/12/26): o PDF do comprovante, sem a escolha. Não
     * consome a cota de envios por e-mail. Sai como a cédula: sem cache, sem Referer e fora da busca (o link é pessoal).
     */
    #[Route('/votar/{token}/pauta/{pauta}/comprovante.pdf', name: 'voto_assembleia_cedula_comprovante_pdf', requirements: ['token' => '[a-f0-9]{40}', 'pauta' => '\d+'], methods: ['GET'])]
    public function baixar(string $token, int $pauta): Response
    {
        try {
            $arquivo = $this->baixar->executar($token, $pauta);
        } catch (CedulaNaoEncontradaException) {
            throw $this->createNotFoundException();
        } catch (OperacaoInvalidaNaAssembleiaException $recusa) {
            $this->addFlash(CedulaController::FLASH_ERRO, $recusa->getMessage());

            return $this->redirectToRoute('voto_assembleia_cedula', ['token' => $token], 303);
        }

        return new Response($arquivo->conteudo, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $arquivo->nome),
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private function responder(Request $request, string $token, string $mensagem, int $status): Response
    {
        if (str_contains($request->headers->get('Accept', ''), 'application/json')) {
            return new JsonResponse(['ok' => $status === 200, 'mensagem' => $mensagem], $status);
        }
        $this->addFlash($status === 200 ? CedulaController::FLASH_OK : CedulaController::FLASH_ERRO, $mensagem);

        return $this->redirectToRoute('voto_assembleia_cedula', ['token' => $token], 303);
    }
}
