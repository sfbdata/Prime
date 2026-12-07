<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Entity\Auth\User;
use App\Master\Service\RegraDosMasters;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Master do Sistema Med BlueJus" (spec docs/specs/master-med-perfil-e-casca.md, MM3 e MM6): a central do Med, aberta
 * pela linha do Master Med na lista de perfis, em outra aba.
 *
 * Guarda: `RegraDosMasters::podeAdministrarOMed` (o Master do BlueJus ou quem tem `ROLE_MASTER_MED`); os demais
 * recebem 403 e o anônimo vai ao login (access_control). Sem `#[IsGranted('ROLE_SUPER_ADMIN')]`, de propósito: o
 * Master Med não é Master e só esta rota lhe é aberta.
 *
 * PR 1 da spec: só a moldura, sem dado (nenhum dado do Med chega ao BlueJus ainda). As abas do desenho 21 são do PR 2.
 */
final class PainelMasterMedController extends AbstractController
{
    public function __construct(
        private readonly RegraDosMasters $regraDosMasters,
    ) {
    }

    #[Route('/master/med', name: 'master_med_painel', methods: ['GET'])]
    public function __invoke(): Response
    {
        $ator = $this->getUser();
        if (!$ator instanceof User || !$this->regraDosMasters->podeAdministrarOMed($ator)) {
            throw $this->createAccessDeniedException('Só o Master pode abrir a central do Med BlueJus.');
        }

        return $this->render('master/med/painel.html.twig');
    }
}
