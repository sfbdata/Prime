<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Entity\Auth\User;
use App\Master\Service\AvisoDoPainelDoMasterMed;
use App\Master\Service\RegraDosMasters;
use App\MasterMed\DTO\CadastroDePatrocinioInput;
use App\MasterMed\DTO\PedidoDeMudancaDoPatrocinioInput;
use App\MasterMed\Enum\AcaoSobreOPatrocinio;
use App\MasterMed\Exception\CadastroDePatrocinioRecusado;
use App\MasterMed\Exception\MudancaDoPatrocinioRecusada;
use App\MasterMed\UseCase\CadastrarPatrocinioUseCase;
use App\MasterMed\UseCase\PedirMudancaDoPatrocinioUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * As ações da aba Patrocínio e publicidade do /master/med (spec master-med 4, regra 17; 7.3): cadastrar um patrocínio
 * ("Novo patrocínio", sempre desligado, sem ordem ao Med) e ligar ou desligar (bi-power, que PEDE ao Med). Todas POST, com
 * CSRF por ação (e patrocínio), e todas voltam ao painel (303) com a mensagem no toast do painel.
 *
 * Guarda igual à da central: `RegraDosMasters::podeAdministrarOMed` (Master do BlueJus ou Master Med); os demais 403 e o
 * anônimo vai ao login. Sem `#[IsGranted('ROLE_SUPER_ADMIN')]`, de propósito: o Master Med não é Master.
 */
final class AcoesDePatrocinioDoPainelMasterMedController extends AbstractController
{
    public function __construct(
        private readonly RegraDosMasters $regraDosMasters,
        private readonly CadastrarPatrocinioUseCase $cadastrar,
        private readonly PedirMudancaDoPatrocinioUseCase $pedirMudanca,
        private readonly AvisoDoPainelDoMasterMed $aviso,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/master/med/patrocinios', name: 'master_med_patrocinio_novo', methods: ['POST'])]
    public function cadastrarPatrocinio(Request $request): RedirectResponse
    {
        $ator = $this->exigirMaster();
        if (!$this->isCsrfTokenValid('master_med_patrocinio_novo', (string) $request->request->get('_token'))) {
            return $this->voltar(AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.csrf');
        }
        $campos = $request->request;
        try {
            $this->cadastrar->executar(new CadastroDePatrocinioInput(
                $campos->getString('patrocinador'),
                $campos->getString('segmento'),
                $campos->getString('peca'),
                $campos->getString('valor'),
                $campos->getString('inicio'),
                $campos->getString('fim'),
                $campos->getString('ufs'),
                $ator,
            ));
        } catch (CadastroDePatrocinioRecusado $recusa) {
            return $this->voltar(AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.patrocinio_recusa_' . $recusa->codigo);
        }

        return $this->voltar(AvisoDoPainelDoMasterMed::TIPO_OK, 'master.med.aviso_acao.patrocinio_cadastrado');
    }

    #[Route(
        '/master/med/patrocinios/{id}/{acao}',
        name: 'master_med_patrocinio_acao',
        requirements: ['id' => '\d{1,10}', 'acao' => 'publicar|pausar'],
        methods: ['POST'],
    )]
    public function pedirMudancaDoPatrocinio(Request $request, int $id, string $acao): RedirectResponse
    {
        $ator = $this->exigirMaster();
        if (!$this->isCsrfTokenValid('master_med_patrocinio_' . $acao . '_' . $id, (string) $request->request->get('_token'))) {
            return $this->voltar(AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.csrf');
        }
        try {
            $this->pedirMudanca->executar(new PedidoDeMudancaDoPatrocinioInput(AcaoSobreOPatrocinio::from($acao), $id, $ator));
        } catch (MudancaDoPatrocinioRecusada $recusa) {
            return $this->voltar(AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.patrocinio_acao_recusa_' . $recusa->codigo);
        }

        return $this->voltar(AvisoDoPainelDoMasterMed::TIPO_OK, 'master.med.aviso_acao.pedido_patrocinio_' . $acao);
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

        return $this->redirect($this->generateUrl('master_med_painel') . '#sec=pub', 303);
    }
}
