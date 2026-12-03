<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Entity\Auth\User;
use App\Ponto\DTO\MedicaoDoEscritorioOutput;
use App\Ponto\UseCase\ConsultarMedicaoDaFacialUseCase;
use App\Ponto\UseCase\ZerarMedicaoDaFacialUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * O quadro da taxa de falha da facial do Ponto em "Configurações globais" do /master (M19.1, spec
 * facial-sem-fornecedor-m19-1, seção 7; PR 5). Só o Master: ROLE_SUPER_ADMIN na classe. As regras moram nos UseCases do
 * domínio Ponto. O limiar e o número de quadros são campos da própria tela ({@see ConfiguracoesGlobaisController}).
 *
 * JSON. A zeragem leva o token CSRF `master_ponto_facial` no header `X-CSRF-Token` e responde o mesmo corpo do GET.
 */
#[IsGranted('ROLE_SUPER_ADMIN')]
final class FacialDoPontoNoMasterController extends AbstractController
{
    public const CSRF = 'master_ponto_facial';

    public function __construct(
        private readonly ConsultarMedicaoDaFacialUseCase $medicao,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/master/ponto-facial', name: 'master_ponto_facial_dados', methods: ['GET'])]
    public function dados(): JsonResponse
    {
        return $this->estado();
    }

    #[Route('/master/ponto-facial/zerar', name: 'master_ponto_facial_zerar', methods: ['POST'])]
    public function zerar(Request $request, ZerarMedicaoDaFacialUseCase $zerar): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->headers->get('X-CSRF-Token', ''))) {
            return $this->json(['erro' => $this->tradutor->trans('master.js.config.facial.token_invalido')], Response::HTTP_FORBIDDEN);
        }
        $master = $this->getUser();
        if (!$master instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $zerar->executar($master);

        return $this->estado();
    }

    private function estado(): JsonResponse
    {
        return $this->json(['escritorios' => array_map(
            static fn (MedicaoDoEscritorioOutput $e): array => $e->paraArray(),
            $this->medicao->executar(),
        )]);
    }
}
