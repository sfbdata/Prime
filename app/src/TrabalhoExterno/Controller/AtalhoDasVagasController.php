<?php

declare(strict_types=1);

namespace App\TrabalhoExterno\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Atalho `bluejus.com.br/vagas` (pedido M5.3 de 01/12): endereço curto para divulgar a página pública de
 * vagas. Responde 301 para `/vagas-juridicas`, levando a query string (por exemplo `?p=esc`, que abre em
 * "Quero contratar"). Sem login (security.yaml) e fora do sitemap: o endereço que o buscador indexa é o
 * `/vagas-juridicas`. O nginx de produção já manda o `/vagas` para o PHP (location /).
 */
final class AtalhoDasVagasController extends AbstractController
{
    #[Route('/vagas', name: 'trabalho_externo_vagas_atalho', methods: ['GET', 'HEAD'])]
    public function __invoke(Request $request): RedirectResponse
    {
        $destino = $this->generateUrl('trabalho_externo_vagas_publicas');
        $consulta = $request->getQueryString();

        return $this->redirect($consulta !== null ? $destino . '?' . $consulta : $destino, Response::HTTP_MOVED_PERMANENTLY);
    }
}
