<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Entity\Auth\User;
use App\Master\Service\AvisoDoPainelDoMasterMed;
use App\Master\Service\RegraDosMasters;
use App\MasterMed\DTO\PedidoDeMudancaDoArtigoInput;
use App\MasterMed\Enum\AcaoSobreOArtigo;
use App\MasterMed\Exception\MudancaDoArtigoRecusada;
use App\MasterMed\UseCase\PedirMudancaDoArtigoUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * As ações da aba Artigos e conteúdo do /master/med (spec master-med 4, regra 15; 7.3): liberar ou bloquear um artigo (o
 * botão "Liberar ou bloquear", que PEDE ao Med). Todas POST, com CSRF por ação e artigo, e todas voltam ao painel (303) com a
 * mensagem no toast do painel.
 *
 * Guarda igual à da central: `RegraDosMasters::podeAdministrarOMed` (Master do BlueJus ou Master Med); os demais 403 e o
 * anônimo vai ao login. Sem `#[IsGranted('ROLE_SUPER_ADMIN')]`, de propósito: o Master Med não é Master.
 */
final class AcoesDeArtigoDoPainelMasterMedController extends AbstractController
{
    public function __construct(
        private readonly RegraDosMasters $regraDosMasters,
        private readonly PedirMudancaDoArtigoUseCase $pedirMudanca,
        private readonly AvisoDoPainelDoMasterMed $aviso,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route(
        '/master/med/artigos/{idNoMed}/{acao}',
        name: 'master_med_artigo_acao',
        requirements: ['idNoMed' => '\d{1,10}', 'acao' => 'liberar|bloquear'],
        methods: ['POST'],
    )]
    public function pedirMudancaDoArtigo(Request $request, int $idNoMed, string $acao): RedirectResponse
    {
        $ator = $this->exigirMaster();
        if (!$this->isCsrfTokenValid('master_med_artigo_' . $acao . '_' . $idNoMed, (string) $request->request->get('_token'))) {
            return $this->voltar(AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.csrf');
        }
        try {
            $this->pedirMudanca->executar(new PedidoDeMudancaDoArtigoInput(AcaoSobreOArtigo::from($acao), $idNoMed, $ator, $request->request->getString('motivo')));
        } catch (MudancaDoArtigoRecusada $recusa) {
            return $this->voltar(AvisoDoPainelDoMasterMed::TIPO_ERRO, 'master.med.aviso_acao.artigo_recusa_' . $recusa->codigo);
        }

        return $this->voltar(AvisoDoPainelDoMasterMed::TIPO_OK, 'master.med.aviso_acao.pedido_artigo_' . $acao);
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

        return $this->redirect($this->generateUrl('master_med_painel') . '#sec=blog', 303);
    }
}
