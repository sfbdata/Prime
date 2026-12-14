<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\AplicacaoDoFato;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\RetratoDoChamado;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Repository\MedChamadoRepository;
use App\MasterMed\Repository\MedContaRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `chamado.aberto`, `chamado.atualizado` e `orcamento.respondido` no espelho (spec master-med 7.1 e 8).
 *
 * Os dois primeiros trazem o retrato completo do chamado: o que não existe é criado e o que existe é trocado, com o
 * fato mais velho descartado (igual ou mais novo aplica). A conta tem de estar no espelho (senão `conta_desconhecida`,
 * e a conferência diária corrige); chamado que já existe em OUTRA conta não muda e fica `conta_divergente`.
 *
 * `orcamento.respondido` só traz o chamado: aceito grava a data da aprovação, não aceito a zera. Chamado que ainda não
 * está no espelho não aplica (`chamado_desconhecido`). No Med os dois fatos saem juntos (o `orcamento.respondido` e
 * depois o `chamado.atualizado`), e a ordem de chegada não estraga o resultado: o retrato completo, quando chega
 * depois, manda; quando chega antes, o orçamento mais velho que ele é descartado.
 * Só persiste: o flush é do UseCase.
 */
final class AplicadorDoFatoDeChamado
{
    public function __construct(
        private readonly MedContaRepository $contas,
        private readonly MedChamadoRepository $chamados,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function aplicar(FatoDoMed $fato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): AplicacaoDoFato
    {
        if ($fato->tipo === 'orcamento.respondido') {
            return $this->aplicarOrcamento($fato, $instanteDoFato, $agora);
        }
        $conta = $this->contas->porIdNoMed(AplicadorDosFatosDoMed::PRODUTO, $fato->inteiro('conta'));
        if ($conta === null) {
            return AplicacaoDoFato::naoAplicado(null, AplicacaoDoFato::CONTA_DESCONHECIDA);
        }
        $retrato = RetratoDoChamado::doFato($fato);
        $chamado = $this->chamados->porIdNoMed($retrato->idNoMed);
        if ($chamado === null) {
            $this->em->persist(MedChamado::doRetrato($conta, $retrato, $instanteDoFato, $agora));

            return AplicacaoDoFato::aplicado($conta);
        }
        if ($chamado->getConta()->getIdNoMed() !== $conta->getIdNoMed()) {
            // O chamado já é de outra conta: não muda nada; a conferência diária esclarece.
            return AplicacaoDoFato::naoAplicado($chamado->getConta(), AplicacaoDoFato::CONTA_DIVERGENTE);
        }

        return $chamado->aplicarRetrato($retrato, $instanteDoFato, $agora)
            ? AplicacaoDoFato::aplicado($conta)
            : AplicacaoDoFato::naoAplicado($conta, AplicacaoDoFato::MAIS_VELHO);
    }

    private function aplicarOrcamento(FatoDoMed $fato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): AplicacaoDoFato
    {
        $chamado = $this->chamados->porIdNoMed($fato->inteiro('chamado'));
        if ($chamado === null) {
            return AplicacaoDoFato::naoAplicado(null, AplicacaoDoFato::CHAMADO_DESCONHECIDO);
        }
        $respondidoEm = InstanteDoMed::instante($fato->texto('respondidoEm'));
        \assert($respondidoEm !== null);
        $aceito = $fato->dados['aceito'] === true;

        return $chamado->aplicarRespostaDoOrcamento($aceito, InstanteDoMed::noFusoDoSistema($respondidoEm), $instanteDoFato, $agora)
            ? AplicacaoDoFato::aplicado($chamado->getConta())
            : AplicacaoDoFato::naoAplicado($chamado->getConta(), AplicacaoDoFato::MAIS_VELHO);
    }
}
