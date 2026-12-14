<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Entity\Auth\User;
use App\Master\Service\AvisoDoPainelDoMasterMed;
use App\Master\Service\RegraDosMasters;
use App\MasterMed\DTO\CadastroDeAvisoInput;
use App\MasterMed\Exception\CadastroDeAvisoRecusado;
use App\MasterMed\UseCase\CadastrarAvisoUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A ação da aba Central de Notificações do /master/med (spec master-med 4, regra 13; 7.3): criar um aviso ("Novo aviso"),
 * que grava o aviso e PEDE ao Med que o publique para todas as contas. POST com CSRF, e volta ao painel (303) com a
 * mensagem no toast do painel.
 *
 * Guarda igual à da central: `RegraDosMasters::podeAdministrarOMed` (Master do BlueJus ou Master Med); os demais 403 e o
 * anônimo vai ao login. Sem `#[IsGranted('ROLE_SUPER_ADMIN')]`, de propósito: o Master Med não é Master.
 */
final class AcoesDeAvisoDoPainelMasterMedController extends AbstractController
{
    public function __construct(
        private readonly RegraDosMasters $regraDosMasters,
        private readonly CadastrarAvisoUseCase $cadastrar,
        private readonly AvisoDoPainelDoMasterMed $aviso,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/master/med/avisos', name: 'master_med_aviso_novo', methods: ['POST'])]
    public function cadastrarAviso(Request $request): RedirectResponse
    {
        $ator = $this->exigirMaster();
        if (!$this->isCsrfTokenValid('master_med_aviso_novo', (string) $request->request->get('_token'))) {
            return $this->voltar(AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.csrf');
        }
        $campos = $request->request;
        try {
            $this->cadastrar->executar(new CadastroDeAvisoInput(
                $campos->getString('titulo'),
                $campos->getString('texto'),
                $campos->getString('expira'),
                $ator,
            ));
        } catch (CadastroDeAvisoRecusado $recusa) {
            return $this->voltar(AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.aviso_recusa_' . $recusa->codigo);
        }

        return $this->voltar(AvisoDoPainelDoMasterMed::TIPO_OK, 'master.med.aviso_acao.aviso_cadastrado');
    }

    private function exigirMaster(): User
    {
        $ator = $this->getUser();
        if (!$ator instanceof User || !$this->regraDosMasters->podeAdministrarOMed($ator)) {
            throw $this->createAccessDeniedException('Só o Master pode agir na central do Med BlueJus.');
        }

        return $ator;
    }

    private function voltar(string $tipo, string $chaveDoTexto): RedirectResponse
    {
        $this->aviso->guardar($tipo, $this->tradutor->trans($chaveDoTexto));

        return $this->redirect($this->generateUrl('master_med_painel') . '#sec=notif', 303);
    }
}
