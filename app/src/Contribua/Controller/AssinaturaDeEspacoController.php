<?php

declare(strict_types=1);

namespace App\Contribua\Controller;

use App\Contribua\DTO\InicioDaAssinatura;
use App\Contribua\Service\SolicitanteDaSessao;
use App\Contribua\UseCase\AssinarComTokenUseCase;
use App\Contribua\UseCase\CancelarAssinaturaUseCase;
use App\Contribua\UseCase\ConfigurarPagamentoUseCase;
use App\Contribua\UseCase\ConfirmarPagamentoUseCase;
use App\Contribua\UseCase\DefinirAmpliacaoAutomaticaUseCase;
use App\Contribua\UseCase\EncerrarPixVencidoUseCase;
use App\Contribua\UseCase\IniciarAssinaturaUseCase;
use App\Contribua\UseCase\VerQrDoPixUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Cartão (C3): o checkout "Pagamento seguro", o cancelamento (Meu Perfil) e o modal "Pagamento por cartão ·
 * só Master" do desenho 08. Respostas no formato que o JS da página lê: `{ok, ...}` ou `{ok: false, erro}`.
 * Nenhuma rota recebe número, validade ou CVV de cartão: só o token gerado no navegador.
 */
#[Route('/contribua')]
final class AssinaturaDeEspacoController extends AbstractController
{
    private const CSRF = 'contribua';
    private const SESSAO_EXPIRADA = 'Sessão expirada. Recarregue a página.';

    public function __construct(
        private readonly SolicitanteDaSessao $sessao,
    ) {
    }

    #[Route('/assinatura', name: 'contribua_assinatura_iniciar', methods: ['POST'])]
    public function iniciar(Request $request, IniciarAssinaturaUseCase $iniciar): JsonResponse
    {
        return $this->acao($request, fn (): array => $iniciar->executar(
            $this->sessao->atual(),
            (string) $request->request->get('plano', ''),
            (string) $request->request->get('documento', ''),
            $request->getClientIp(),
            (int) $request->request->get('multiplicador', 1),
            (string) $request->request->get('forma', 'cartao'),
            $request->request->has('ampliacao') ? $request->request->getBoolean('ampliacao') : null,
        )->paraJson());
    }

    /**
     * Reabre o QR do Pix recorrente do próprio escritório (a resposta do POST pode vir sem QR). Leitura: sem CSRF, como
     * as outras leituras da página; pedido de outro escritório ou de cartão responde 404.
     */
    #[Route('/assinatura/{id}/pix', name: 'contribua_assinatura_pix', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function pix(int $id, VerQrDoPixUseCase $ver): JsonResponse
    {
        try {
            $resultado = $ver->executar($this->sessao->atual(), $id);
        } catch (\DomainException $recusa) {
            return $this->json(['ok' => false, 'erro' => $recusa->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!$resultado['encontrado']) {
            return $this->json(['ok' => false, 'erro' => 'Pedido não encontrado.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['ok' => true, 'qr' => InicioDaAssinatura::qrParaJson($resultado['qr']), 'segundosRestantes' => $resultado['segundosRestantes']]);
    }

    /**
     * O tempo limite do Pix zerou na tela: o servidor confere o prazo, consulta o gateway e só cancela se nada foi pago.
     * Com CSRF; pedido de outro escritório ou de cartão responde 404.
     */
    #[Route('/assinatura/{id}/pix/encerrar', name: 'contribua_assinatura_pix_encerrar', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function encerrarPix(int $id, Request $request, EncerrarPixVencidoUseCase $encerrar): JsonResponse
    {
        if (!$this->csrfValido($request)) {
            return $this->json(['ok' => false, 'erro' => self::SESSAO_EXPIRADA], Response::HTTP_FORBIDDEN);
        }
        try {
            $resultado = $encerrar->executar($this->sessao->atual(), $id);
        } catch (\DomainException $recusa) {
            return $this->json(['ok' => false, 'erro' => $recusa->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($resultado === null) {
            return $this->json(['ok' => false, 'erro' => 'Pedido não encontrado.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['ok' => true, ...$resultado->paraJson()]);
    }

    #[Route('/assinatura/{id}/token', name: 'contribua_assinatura_token', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function token(int $id, Request $request, AssinarComTokenUseCase $assinar): JsonResponse
    {
        return $this->acao($request, fn (): array => $assinar->executar(
            $this->sessao->atual(),
            $id,
            (string) $request->request->get('token', ''),
            (string) $request->request->get('documento', ''),
            $request->getClientIp(),
        ));
    }

    #[Route('/assinatura/cancelar', name: 'contribua_assinatura_cancelar', methods: ['POST'])]
    public function cancelar(Request $request, CancelarAssinaturaUseCase $cancelar): JsonResponse
    {
        return $this->acao($request, fn (): array => ['mensagem' => $cancelar->executar($this->sessao->atual())]);
    }

    /** A chave "Ampliação de GB automática" do checkout (desenho 08 VS 03.11.26): grava na hora, por escritório. */
    #[Route('/espaco/ampliacao-automatica', name: 'contribua_ampliacao_automatica', methods: ['POST'])]
    public function ampliacaoAutomatica(Request $request, DefinirAmpliacaoAutomaticaUseCase $definir): JsonResponse
    {
        return $this->acao($request, fn (): array => ['ligada' => $definir->executar($this->sessao->atual(), $request->request->getBoolean('ligada'))]);
    }

    #[Route('/pagamento', name: 'contribua_pagamento_configurar', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    public function configurar(Request $request, ConfigurarPagamentoUseCase $configurar): JsonResponse
    {
        return $this->acao($request, function () use ($request, $configurar): array {
            $links = $request->request->all('links');
            $configurar->executar(
                (string) $request->request->get('gateway', ''),
                (string) $request->request->get('chavePublica', ''),
                array_map(static fn (mixed $link): string => \is_string($link) ? $link : '', $links),
                (int) $request->request->get('carencia', 7),
            );

            return ['mensagem' => 'Pagamento por cartão salvo.'];
        });
    }

    #[Route('/pagamento/{id}/confirmar', name: 'contribua_pagamento_confirmar', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    public function confirmar(int $id, Request $request, ConfirmarPagamentoUseCase $confirmar): JsonResponse
    {
        return $this->acao($request, function () use ($id, $confirmar): array {
            $confirmar->executar($this->sessao->usuario(), $id);

            return ['mensagem' => 'Pagamento confirmado e espaço liberado.'];
        });
    }

    private function csrfValido(Request $request): bool
    {
        return $this->isCsrfTokenValid(self::CSRF, (string) $request->request->get('_token'));
    }

    /** @param callable(): array<string, mixed> $acao */
    private function acao(Request $request, callable $acao): JsonResponse
    {
        if (!$this->csrfValido($request)) {
            return $this->json(['ok' => false, 'erro' => self::SESSAO_EXPIRADA], Response::HTTP_FORBIDDEN);
        }

        try {
            return $this->json(['ok' => true, ...$acao()]);
        } catch (\DomainException $recusa) {
            return $this->json(['ok' => false, 'erro' => $recusa->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
