<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\AplicacaoDoFato;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Repository\MedContaRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `conta.criada` e `conta.atualizada` no espelho (spec master-med 7.1): a conta que não existe é criada (o retrato é
 * completo, então `conta.atualizada` também cria); a que existe recebe o retrato inteiro, salvo fato mais velho.
 * Só persiste: o flush é do UseCase.
 */
final class AplicadorDoFatoDeConta
{
    public function __construct(
        private readonly MedContaRepository $contas,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function aplicar(FatoDoMed $fato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): AplicacaoDoFato
    {
        $retrato = RetratoDaConta::doFato($fato);
        $conta = $this->contas->porIdNoMed(AplicadorDosFatosDoMed::PRODUTO, $retrato->idNoMed);
        if ($conta === null) {
            $conta = MedConta::doRetrato($retrato, $instanteDoFato, $agora);
            $this->em->persist($conta);

            return AplicacaoDoFato::aplicado($conta);
        }

        return $conta->aplicarRetrato($retrato, $instanteDoFato, $agora)
            ? AplicacaoDoFato::aplicado($conta)
            : AplicacaoDoFato::naoAplicado($conta, AplicacaoDoFato::MAIS_VELHO);
    }
}
