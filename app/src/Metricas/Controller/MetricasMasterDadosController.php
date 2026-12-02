<?php

declare(strict_types=1);

namespace App\Metricas\Controller;

use App\Metricas\UseCase\ConsultarMetricasUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Dados da seção "Métricas e cookies" do Painel do Master, em JSON, só leitura (spec
 * docs/specs/metricas-e-consentimento-login-v137.md §3). `dias`: 7, 14, 30 ou 90 (outro valor cai em 14).
 */
#[IsGranted('ROLE_SUPER_ADMIN')]
final class MetricasMasterDadosController extends AbstractController
{
    #[Route('/master/dados/metricas', name: 'master_dados_metricas', methods: ['GET'])]
    public function __invoke(Request $request, ConsultarMetricasUseCase $useCase): JsonResponse
    {
        return $this->json($useCase->executar($request->query->getInt('dias', ConsultarMetricasUseCase::PERIODO_PADRAO_EM_DIAS)));
    }
}
