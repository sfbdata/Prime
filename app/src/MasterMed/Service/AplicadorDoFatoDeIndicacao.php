<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\AplicacaoDoFato;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\RetratoDaIndicacao;
use App\MasterMed\Entity\MedIndicacao;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedIndicacaoRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `indicacao.criada` e `indicacao.atualizada` no espelho (spec master-med 7.1 e 8): o retrato completo da indicação.
 * A que não existe é criada e a que existe é trocada, com o fato mais velho descartado (igual ou mais novo aplica). A
 * conta (quem indicou) tem de estar no espelho (senão `conta_desconhecida`); indicação que já existe em OUTRA conta
 * não muda e fica `conta_divergente`. Só persiste: o flush é do UseCase.
 */
final class AplicadorDoFatoDeIndicacao
{
    public function __construct(
        private readonly MedContaRepository $contas,
        private readonly MedIndicacaoRepository $indicacoes,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function aplicar(FatoDoMed $fato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): AplicacaoDoFato
    {
        $conta = $this->contas->porIdNoMed(AplicadorDosFatosDoMed::PRODUTO, $fato->inteiro('conta'));
        if ($conta === null) {
            return AplicacaoDoFato::naoAplicado(null, AplicacaoDoFato::CONTA_DESCONHECIDA);
        }
        $retrato = RetratoDaIndicacao::doFato($fato);
        $indicacao = $this->indicacoes->porIdNoMed($retrato->idNoMed);
        if ($indicacao === null) {
            $this->em->persist(MedIndicacao::doRetrato($conta, $retrato, $instanteDoFato, $agora));

            return AplicacaoDoFato::aplicado($conta);
        }
        if ($indicacao->getConta()->getIdNoMed() !== $conta->getIdNoMed()) {
            return AplicacaoDoFato::naoAplicado($indicacao->getConta(), AplicacaoDoFato::CONTA_DIVERGENTE);
        }

        return $indicacao->aplicarRetrato($retrato, $instanteDoFato, $agora)
            ? AplicacaoDoFato::aplicado($conta)
            : AplicacaoDoFato::naoAplicado($conta, AplicacaoDoFato::MAIS_VELHO);
    }
}
