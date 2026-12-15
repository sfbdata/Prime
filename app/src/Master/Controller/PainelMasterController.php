<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Auth\Service\PaginaDeEntrada;
use App\Contribua\UseCase\MontarConfiguracoesDoContribuaNoMasterUseCase;
use App\Entity\Auth\User;
use App\Master\Repository\PainelMasterRepository;
use App\Master\Service\RecursosDoSistema;
use App\Master\Service\RegraDosMasters;
use App\ServiceDesk\UseCase\ConsultarPainelDoServiceDeskUseCase;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Editar Perfil: Master do Sistema" (desenho 05 - Perfis 1.2): abas Painel do sistema | Permissões |
 * Telas e recursos. Exclusivo do Master (ROLE_SUPER_ADMIN). Specs: docs/specs/perfis-master-1.0.md §4.3,
 * docs/specs/perfis-1.2-masters.md §4.1 (Masters primário e secundários) e
 * docs/specs/perfis-1.2-telas-e-recursos.md §3 (ligar e desligar: {@see RecursosDoSistemaController}).
 *
 * A página só monta a moldura e a aba Permissões; as seções do painel chegam pelos endpoints JSON
 * de {@see PainelMasterDadosController}. Promover e remover Master (e Master Med): {@see MastersDoSistemaController}.
 *
 * As configurações só do Master que ficavam na página Contribua (pagamento por cartão, pedidos de espaço, integração
 * bancária e modo campanha; pedido do Farlei, lote 2, L2-M5) vêm prontas no HTML, com as rotas do Contribua.
 * Do mesmo jeito, os links do rodapé da tela de entrada e quem recebe o suporte (que o Master editava na própria tela
 * de login; pedido do dono de 01/12, M1.2c), com as rotas de {@see \App\Auth\Controller\SuporteEntradaController}.
 */
#[IsGranted('ROLE_SUPER_ADMIN')]
final class PainelMasterController extends AbstractController
{
    public function __construct(
        private readonly PainelMasterRepository $repositorio,
        private readonly RegraDosMasters $regraDosMasters,
        private readonly TenantContext $tenantContext,
        private readonly RecursosDoSistema $recursos,
    ) {
    }

    #[Route('/master', name: 'master_painel', methods: ['GET'])]
    public function __invoke(Request $request, MontarConfiguracoesDoContribuaNoMasterUseCase $contribua, PaginaDeEntrada $paginaDeEntrada, ConsultarPainelDoServiceDeskUseCase $serviceDesk): Response
    {
        $ator = $this->getUser();
        $souPrimario = $ator instanceof User && $this->regraDosMasters->ehMasterPrimario($ator);
        $escritorio = $souPrimario ? $this->tenantContext->getCurrentTenant() : null;

        return $this->render('master/painel.html.twig', [
            'masters'     => $this->repositorio->masters(),
            // Spec master-med §4c, P4: quem é só Master Med, depois dos Masters do BlueJus.
            'mastersMed'  => $this->repositorio->mastersMed(),
            'souPrimario' => $souPrimario,
            // M5: só secundários do escritório em que o Master primário está.
            'candidatos'  => $escritorio !== null ? $this->repositorio->candidatosAMaster((int) $escritorio->getId()) : [],
            'recursos'    => $this->recursos->paraOPainel(),
            'contribua'   => $contribua->executar(),
            'serviceDesk' => $serviceDesk->executar()->paraArray(),
            'entrada'     => $paginaDeEntrada->montar($ator instanceof User ? $ator : null),
            // PR 9c: `?central=med` abre a Central de envios do Comercial marcada como Med; qualquer outro valor é ignorado.
            'centralMed'  => ($request->query->all()['central'] ?? null) === 'med',
        ]);
    }
}
