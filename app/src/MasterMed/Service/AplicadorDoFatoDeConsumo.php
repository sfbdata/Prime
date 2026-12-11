<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\AplicacaoDoFato;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\Entity\MedConsumoDoMes;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Repository\MedConsumoDoMesRepository;
use App\MasterMed\Repository\MedContaRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `consumo.do_mes` no espelho (spec master-med 7.1 e 8): cria ou atualiza a linha da conta no mês. Os limites
 * (armazenamento e usuários) vão para a conta só quando o consumo foi aplicado e a conta não tem mês posterior, para um
 * mês antigo reenviado não desfazer o limite de hoje. Só persiste: o flush é do UseCase.
 */
final class AplicadorDoFatoDeConsumo
{
    public function __construct(
        private readonly MedContaRepository $contas,
        private readonly MedConsumoDoMesRepository $consumos,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function aplicar(FatoDoMed $fato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): AplicacaoDoFato
    {
        $conta = $this->contas->porIdNoMed(AplicadorDosFatosDoMed::PRODUTO, $fato->inteiro('conta'));
        if ($conta === null) {
            return AplicacaoDoFato::naoAplicado(null, AplicacaoDoFato::CONTA_DESCONHECIDA);
        }
        $mes = $fato->texto('mes');
        if (!$this->aplicarNoMes($fato, $conta, $mes, $instanteDoFato, $agora)) {
            return AplicacaoDoFato::naoAplicado($conta, AplicacaoDoFato::MAIS_VELHO);
        }
        if (!$this->consumos->temMesPosteriorA($conta, $mes)) {
            $conta->definirLimites($fato->inteiroOuNulo('armazenamentoLimiteBytes'), $fato->inteiroOuNulo('limiteDeUsuarios'), $agora);
        }

        return AplicacaoDoFato::aplicado($conta);
    }

    private function aplicarNoMes(FatoDoMed $fato, MedConta $conta, string $mes, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): bool
    {
        [$atendimentos, $documentos] = [$fato->inteiro('atendimentos'), $fato->inteiro('documentos')];
        [$armazenamento, $usuarios] = [$fato->inteiro('armazenamentoUsadoBytes'), $fato->inteiro('usuarios')];
        $consumo = $this->consumos->daContaNoMes($conta, $mes);
        if ($consumo === null) {
            $this->em->persist(new MedConsumoDoMes($conta, $mes, $instanteDoFato, $agora, $agora, $atendimentos, $documentos, $armazenamento, $usuarios));

            return true;
        }

        return $consumo->aplicarRetrato($atendimentos, $documentos, $armazenamento, $usuarios, $instanteDoFato, $agora);
    }
}
