<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Entity\Auth\User;
use App\Master\Service\AvisoDoPainelDoMasterMed;
use App\Master\Service\RegraDosMasters;
use App\MasterMed\UseCase\MontarPainelDoMasterMedUseCase;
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
 * A página é a do desenho 21. As abas Visão geral, Contas, Usuários e CRMs e Revisão de CRM mostram o que o espelho
 * do Med guarda (só leitura, `MontarPainelDoMasterMedUseCase`); sem dado, ficam como a casca: estado vazio e
 * indicadores em zero. As demais abas seguem em estado vazio. Nenhum dado de demonstração do protótipo vem para cá.
 * As ações de Contas e Revisão de CRM (P5b) são do `AcoesDoPainelMasterMedController`; a mensagem delas volta aqui, no toast.
 */
final class PainelMasterMedController extends AbstractController
{
    public function __construct(
        private readonly RegraDosMasters $regraDosMasters,
        private readonly MontarPainelDoMasterMedUseCase $montarPainel,
        private readonly AvisoDoPainelDoMasterMed $aviso,
    ) {
    }

    #[Route('/master/med', name: 'master_med_painel', methods: ['GET'])]
    public function __invoke(): Response
    {
        $ator = $this->getUser();
        if (!$ator instanceof User || !$this->regraDosMasters->podeAdministrarOMed($ator)) {
            throw $this->createAccessDeniedException('Só o Master pode abrir a central do Med BlueJus.');
        }

        return $this->render('master/med/painel.html.twig', [
            'painel' => $this->montarPainel->executar(new \DateTimeImmutable(), (int) $ator->getId()),
            'aviso' => $this->aviso->retirar(),
        ]);
    }
}
