<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Entity\Auth\User;
use App\Master\Service\RegraDosMasters;
use App\MasterMed\DTO\ArquivoCsvDoMed;
use App\MasterMed\UseCase\ExportarContasDoMedEmCsvUseCase;
use App\MasterMed\UseCase\ExportarDadosDaContaDoMedUseCase;
use App\MasterMed\UseCase\GerarRelatorioDeContasDoMedUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * As três saídas do painel do Master Med (desenho 21; spec master-med 3 e 4, regra 2): o Relatório para imprimir, o CSV da
 * lista de contas e os dados de uma conta (portabilidade). Todas GET, feitas no servidor, e cada uma fica no `audit_log`.
 *
 * Guarda igual à da central e à das ações: `RegraDosMasters::podeAdministrarOMed` (Master do BlueJus ou Master Med); os
 * demais 403 e o anônimo vai ao login. Nenhuma sai com cache (`private, no-store`); o `nosniff` vem do
 * `CabecalhosDeSegurancaDoMaster`. Conta que não existe ou não está viva: 404, sem registro.
 */
final class ExportacoesDoPainelMasterMedController extends AbstractController
{
    public function __construct(private readonly RegraDosMasters $regraDosMasters)
    {
    }

    #[Route('/master/med/contas.csv', name: 'master_med_contas_csv', methods: ['GET'])]
    public function lista(ExportarContasDoMedEmCsvUseCase $exportar): Response
    {
        $ator = $this->exigirMaster();

        return $this->csv($exportar->executar($ator, new \DateTimeImmutable()));
    }

    #[Route('/master/med/contas/{idNoMed}/dados.csv', name: 'master_med_conta_csv', requirements: ['idNoMed' => '\d{1,10}'], methods: ['GET'])]
    public function conta(int $idNoMed, ExportarDadosDaContaDoMedUseCase $exportar): Response
    {
        $ator = $this->exigirMaster();
        $arquivo = $exportar->executar($idNoMed, $ator, new \DateTimeImmutable());
        if ($arquivo === null) {
            throw $this->createNotFoundException('Conta do Med não encontrada.');
        }

        return $this->csv($arquivo);
    }

    #[Route('/master/med/relatorio', name: 'master_med_relatorio', methods: ['GET'])]
    public function relatorio(GerarRelatorioDeContasDoMedUseCase $gerar): Response
    {
        $ator = $this->exigirMaster();
        $resposta = $this->render('master/med/relatorio_contas.html.twig', [
            'relatorio' => $gerar->executar($ator, new \DateTimeImmutable()),
        ]);
        $resposta->headers->set('Cache-Control', 'private, no-store');

        return $resposta;
    }

    private function csv(ArquivoCsvDoMed $arquivo): Response
    {
        return new Response($arquivo->conteudo, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $arquivo->nomeDoArquivo),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function exigirMaster(): User
    {
        $ator = $this->getUser();
        if (!$ator instanceof User || !$this->regraDosMasters->podeAdministrarOMed($ator)) {
            throw $this->createAccessDeniedException('Só o Master pode exportar os dados do Med BlueJus.');
        }

        return $ator;
    }
}
