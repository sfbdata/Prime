<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\AplicacaoDoFato;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\RetratoDoArtigo;
use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Repository\MedArtigoRepository;
use App\MasterMed\Repository\MedContaRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `artigo.enviado` e `artigo.atualizado` no espelho (spec master-med 7.1 e 8). Os dois trazem o retrato completo do
 * artigo: o que não existe é criado e o que existe é trocado, com o fato mais velho descartado (igual ou mais novo aplica).
 * A conta tem de estar no espelho (senão `conta_desconhecida`, e a conferência diária corrige); artigo que já existe em
 * OUTRA conta não muda e fica `conta_divergente`. O rascunho é guardado como os outros (a tela é que o esconde). Só
 * persiste: o flush é do UseCase.
 */
final class AplicadorDoFatoDeArtigo
{
    public function __construct(
        private readonly MedContaRepository $contas,
        private readonly MedArtigoRepository $artigos,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function aplicar(FatoDoMed $fato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): AplicacaoDoFato
    {
        $conta = $this->contas->porIdNoMed(AplicadorDosFatosDoMed::PRODUTO, $fato->inteiro('conta'));
        if ($conta === null) {
            return AplicacaoDoFato::naoAplicado(null, AplicacaoDoFato::CONTA_DESCONHECIDA);
        }
        $retrato = RetratoDoArtigo::doFato($fato);
        $artigo = $this->artigos->porIdNoMed($retrato->idNoMed);
        if ($artigo === null) {
            $this->em->persist(MedArtigo::doRetrato($conta, $retrato, $instanteDoFato, $agora));

            return AplicacaoDoFato::aplicado($conta);
        }
        if ($artigo->getConta()->getIdNoMed() !== $conta->getIdNoMed()) {
            // O artigo já é de outra conta: não muda nada; a conferência diária esclarece.
            return AplicacaoDoFato::naoAplicado($artigo->getConta(), AplicacaoDoFato::CONTA_DIVERGENTE);
        }

        return $artigo->aplicarRetrato($retrato, $instanteDoFato, $agora)
            ? AplicacaoDoFato::aplicado($conta)
            : AplicacaoDoFato::naoAplicado($conta, AplicacaoDoFato::MAIS_VELHO);
    }
}
