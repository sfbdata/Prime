<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Entity\Auth\User;
use App\Master\Service\AvisoDoPainelDoMasterMed;
use App\Master\Service\RegraDosMasters;
use App\MasterMed\DTO\ConferenciaDeCrmInput;
use App\MasterMed\DTO\PedidoDeMudancaDaContaInput;
use App\MasterMed\DTO\PedidoDeMudancaDoChamadoInput;
use App\MasterMed\DTO\SalvarConfiguracaoInput;
use App\MasterMed\Enum\AcaoSobreAConta;
use App\MasterMed\Enum\AcaoSobreOChamado;
use App\MasterMed\Exception\ConferenciaDeCrmRecusada;
use App\MasterMed\Exception\ConfiguracaoRecusada;
use App\MasterMed\Exception\MudancaDaContaRecusada;
use App\MasterMed\Exception\MudancaDoChamadoRecusada;
use App\MasterMed\UseCase\MarcarCrmConferidoUseCase;
use App\MasterMed\UseCase\PedirMudancaDaContaDoMedUseCase;
use App\MasterMed\UseCase\PedirMudancaDoChamadoUseCase;
use App\MasterMed\UseCase\SalvarConfiguracaoDoMedUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * As ações das abas Contas, Chamados e orçamentos, Revisão de CRM e Configurações globais do /master/med (spec master-med
 * 4, regras 2, 8, 11 e 16; 7.3). Todas POST, com CSRF por ação e conta (ou chamado), e todas voltam ao painel (303) com a
 * mensagem no toast do painel.
 *
 * Guarda igual à da central: `RegraDosMasters::podeAdministrarOMed` (Master do BlueJus ou Master Med); os demais 403 e o
 * anônimo vai ao login. Sem `#[IsGranted('ROLE_SUPER_ADMIN')]`, de propósito: o Master Med não é Master.
 * Suspender, reativar e excluir só PEDEM ao Med: a conta muda quando ele confirma. O mesmo vale para lançar o orçamento e
 * concluir um chamado.
 */
final class AcoesDoPainelMasterMedController extends AbstractController
{
    public function __construct(
        private readonly RegraDosMasters $regraDosMasters,
        private readonly PedirMudancaDaContaDoMedUseCase $pedirMudanca,
        private readonly PedirMudancaDoChamadoUseCase $pedirMudancaDoChamado,
        private readonly MarcarCrmConferidoUseCase $marcarConferido,
        private readonly SalvarConfiguracaoDoMedUseCase $salvarConfiguracao,
        private readonly AvisoDoPainelDoMasterMed $aviso,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route(
        '/master/med/contas/{idNoMed}/{acao}',
        name: 'master_med_conta_acao',
        requirements: ['idNoMed' => '\d{1,10}', 'acao' => 'suspender|reativar|excluir'],
        methods: ['POST'],
    )]
    public function pedirMudancaDaConta(Request $request, int $idNoMed, string $acao): RedirectResponse
    {
        $ator = $this->exigirMaster();
        $acaoDaConta = AcaoSobreAConta::from($acao);
        if (!$this->isCsrfTokenValid('master_med_' . $acao . '_' . $idNoMed, (string) $request->request->get('_token'))) {
            return $this->voltar('contas', AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.csrf');
        }
        try {
            $this->pedirMudanca->executar(new PedidoDeMudancaDaContaInput($acaoDaConta, $idNoMed, $ator, $request->request->getString('confirmada') === '1'));
        } catch (MudancaDaContaRecusada $recusa) {
            return $this->voltar('contas', AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.recusa_' . $recusa->codigo);
        }

        return $this->voltar('contas', AvisoDoPainelDoMasterMed::TIPO_OK, 'master.med.aviso_acao.pedido_' . $acao);
    }

    #[Route(
        '/master/med/chamados/{idNoMed}/{acao}',
        name: 'master_med_chamado_acao',
        requirements: ['idNoMed' => '\d{1,10}', 'acao' => 'orcar|concluir'],
        methods: ['POST'],
    )]
    public function pedirMudancaDoChamado(Request $request, int $idNoMed, string $acao): RedirectResponse
    {
        $ator = $this->exigirMaster();
        if (!$this->isCsrfTokenValid('master_med_chamado_' . $acao . '_' . $idNoMed, (string) $request->request->get('_token'))) {
            return $this->voltar('sd', AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.csrf');
        }
        $campos = $request->request;
        try {
            $this->pedirMudancaDoChamado->executar(new PedidoDeMudancaDoChamadoInput(
                AcaoSobreOChamado::from($acao),
                $idNoMed,
                $ator,
                $campos->getString('confirmada') === '1',
                $campos->getString('horas'),
                $campos->getString('valor'),
            ));
        } catch (MudancaDoChamadoRecusada $recusa) {
            return $this->voltar('sd', AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.chamado_recusa_' . $recusa->codigo);
        }

        return $this->voltar('sd', AvisoDoPainelDoMasterMed::TIPO_OK, 'master.med.aviso_acao.pedido_chamado_' . $acao);
    }

    #[Route(
        '/master/med/contas/{idNoMed}/crm-conferido',
        name: 'master_med_crm_conferido',
        requirements: ['idNoMed' => '\d{1,10}'],
        methods: ['POST'],
    )]
    public function marcarCrmConferido(Request $request, int $idNoMed): RedirectResponse
    {
        $ator = $this->exigirMaster();
        if (!$this->isCsrfTokenValid('master_med_crm_conferido_' . $idNoMed, (string) $request->request->get('_token'))) {
            return $this->voltar('rcrm', AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.csrf');
        }
        try {
            $this->marcarConferido->executar(new ConferenciaDeCrmInput($idNoMed, $ator, $request->request->getString('sem_rqe') === '1'));
        } catch (ConferenciaDeCrmRecusada $recusa) {
            return $this->voltar('rcrm', AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.conferencia_' . $recusa->codigo);
        }

        return $this->voltar('rcrm', AvisoDoPainelDoMasterMed::TIPO_OK, 'master.med.aviso_acao.conferido');
    }

    #[Route('/master/med/configuracoes', name: 'master_med_configuracao_salvar', methods: ['POST'])]
    public function salvarConfiguracao(Request $request): RedirectResponse
    {
        $ator = $this->exigirMaster();
        if (!$this->isCsrfTokenValid('master_med_configuracao_salvar', (string) $request->request->get('_token'))) {
            return $this->voltar('config', AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.csrf');
        }
        $campos = $request->request;
        try {
            $gravou = $this->salvarConfiguracao->executar(new SalvarConfiguracaoInput(
                $campos->getString('dominio'),
                $campos->getString('modelo'),
                $campos->getString('armazenamento'),
                $campos->getString('usuarios'),
                $campos->getString('agenda'),
                $campos->has('exige_questionario') ? $campos->getBoolean('exige_questionario') : null,
                $campos->has('exige_crm') ? $campos->getBoolean('exige_crm') : null,
                $ator,
            ));
        } catch (ConfiguracaoRecusada $recusa) {
            return $this->voltar('config', AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.configuracao_recusa_' . $recusa->codigo);
        }

        return $this->voltar('config', AvisoDoPainelDoMasterMed::TIPO_OK, $gravou ? 'master.med.aviso_acao.configuracao_salva' : 'master.med.aviso_acao.configuracao_sem_mudanca');
    }

    private function exigirMaster(): User
    {
        $ator = $this->getUser();
        if (!$ator instanceof User || !$this->regraDosMasters->podeAdministrarOMed($ator)) {
            throw $this->createAccessDeniedException('Só o Master pode agir na central do Med BlueJus.');
        }

        return $ator;
    }

    private function voltar(string $aba, string $tipo, string $chaveDoTexto): RedirectResponse
    {
        $this->aviso->guardar($tipo, $this->tradutor->trans($chaveDoTexto));

        return $this->redirect($this->generateUrl('master_med_painel') . '#sec=' . $aba, 303);
    }
}
