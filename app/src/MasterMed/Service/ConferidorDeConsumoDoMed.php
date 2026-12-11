<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\CorrecoesDaConferencia;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\RetratoDoMed;
use App\MasterMed\Entity\MedConsumoDoMes;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Enum\SecaoDaConferencia;
use App\MasterMed\Repository\MedConsumoDoMesRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A seção `consumo` da conferência diária no espelho (spec master-med 7.2(a) e 8); vale o Med. Chave (conta, mês).
 * Linha nova é criada; a que difere em atendimentos, documentos, armazenamentoUsadoBytes ou usuarios recebe o retrato
 * ({@see MedConsumoDoMes::aplicarRetrato()}). Os limites vão para a conta como nos fatos (P2), só do mês MAIS RECENTE
 * da conta, olhando o retrato inteiro e o banco (sem depender de flush), e a diferença também vira correção
 * (`armazenamentoLimiteBytes`, `limiteDeUsuarios`). Consumo de conta
 * que não fica no espelho é ignorado; linha com fato mais novo que a leitura não é tocada. As correções usam o id da
 * conta como `idNoMed`. Só persiste: o flush é do UseCase.
 */
final class ConferidorDeConsumoDoMed
{
    public function __construct(
        private readonly MedConsumoDoMesRepository $consumos,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @param array<int, MedConta> $contas as contas que ficam no espelho (idNoMed => conta) */
    public function aplicar(RetratoDoMed $retrato, array $contas, CorrecoesDaConferencia $correcoes, \DateTimeImmutable $agora): void
    {
        $mesMaisRecente = self::mesMaisRecentePorConta($retrato);
        foreach ($retrato->itens(SecaoDaConferencia::Consumo) as $fato) {
            $conta = $contas[$fato->inteiro('conta')] ?? null;
            if ($conta === null) {
                continue;
            }
            $instante = InstanteDoMed::noFusoDoSistema($fato->aconteceuEm);
            $mes = $fato->texto('mes');
            // Conta criada nesta conferência ainda não tem id: nem consumo nem mês posterior no banco.
            $consumo = $conta->getId() === null ? null : $this->consumos->daContaNoMes($conta, $mes);
            if ($consumo !== null && $consumo->getInstanteDoUltimoFato() > $instante) {
                continue;
            }
            $this->corrigirNumeros($conta, $consumo, $fato, $instante, $agora, $correcoes);
            if ($mes === $mesMaisRecente[$conta->getIdNoMed()] && ($conta->getId() === null || !$this->consumos->temMesPosteriorA($conta, $mes))) {
                $this->corrigirLimites($conta, $fato, $agora, $correcoes);
            }
        }
    }

    /**
     * O mês mais recente de cada conta no retrato (`AAAA-MM` compara como texto). Só ele leva os limites para a conta,
     * qualquer que seja a ordem dos itens; o banco ainda pode ter um mês posterior ({@see MedConsumoDoMesRepository::temMesPosteriorA()}).
     *
     * @return array<int, string> idNoMed da conta => mês
     */
    private static function mesMaisRecentePorConta(RetratoDoMed $retrato): array
    {
        $meses = [];
        foreach ($retrato->itens(SecaoDaConferencia::Consumo) as $fato) {
            $conta = $fato->inteiro('conta');
            $meses[$conta] = max($meses[$conta] ?? '', $fato->texto('mes'));
        }

        return $meses;
    }

    private function corrigirNumeros(
        MedConta $conta,
        ?MedConsumoDoMes $consumo,
        FatoDoMed $fato,
        \DateTimeImmutable $instante,
        \DateTimeImmutable $agora,
        CorrecoesDaConferencia $correcoes,
    ): void {
        [$atendimentos, $documentos] = [$fato->inteiro('atendimentos'), $fato->inteiro('documentos')];
        [$armazenamento, $usuarios] = [$fato->inteiro('armazenamentoUsadoBytes'), $fato->inteiro('usuarios')];
        $id = $conta->getIdNoMed();
        if ($consumo === null) {
            $this->em->persist(new MedConsumoDoMes($conta, $fato->texto('mes'), $instante, $agora, $agora, $atendimentos, $documentos, $armazenamento, $usuarios));
            $correcoes->criado(SecaoDaConferencia::Consumo, $id, $id);

            return;
        }
        $noEspelho = [
            'atendimentos' => $consumo->getAtendimentos(),
            'documentos' => $consumo->getDocumentos(),
            'armazenamentoUsadoBytes' => (int) $consumo->getArmazenamentoUsado(),
            'usuarios' => $consumo->getUsuarios(),
        ];
        $campos = ComparacaoDoRetrato::camposDiferentes($noEspelho, $fato->dados);
        if ($campos !== [] && $consumo->aplicarRetrato($atendimentos, $documentos, $armazenamento, $usuarios, $instante, $agora)) {
            $correcoes->campos(SecaoDaConferencia::Consumo, $id, $id, $campos);
        }
    }

    private function corrigirLimites(MedConta $conta, FatoDoMed $fato, \DateTimeImmutable $agora, CorrecoesDaConferencia $correcoes): void
    {
        $noEspelho = [
            'armazenamentoLimiteBytes' => $conta->getLimiteDeArmazenamento() === null ? null : (int) $conta->getLimiteDeArmazenamento(),
            'limiteDeUsuarios' => $conta->getLimiteDeUsuarios(),
        ];
        $campos = ComparacaoDoRetrato::camposDiferentes($noEspelho, $fato->dados);
        if ($campos === []) {
            return;
        }
        $conta->definirLimites($fato->inteiroOuNulo('armazenamentoLimiteBytes'), $fato->inteiroOuNulo('limiteDeUsuarios'), $agora);
        if ($conta->getId() === null) {
            return; // conta criada nesta conferência: a correção dela já é o `Criado`
        }
        $correcoes->campos(SecaoDaConferencia::Consumo, $conta->getIdNoMed(), $conta->getIdNoMed(), $campos);
    }
}
