<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\CorrecoesDaConferencia;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\PlanoDaConferencia;
use App\MasterMed\DTO\RetratoDaIndicacao;
use App\MasterMed\DTO\RetratoDoMed;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedIndicacao;
use App\MasterMed\Enum\SecaoDaConferencia;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A seção `indicacoes` da conferência diária no espelho (spec master-med 7.2(a)); vale o Med. Chave `id` da indicação.
 * Indicação nova é criada, a que difere recebe o retrato ({@see MedIndicacao::aplicarRetrato()}) e a que o Med não
 * devolveu sai. Indicação de conta que não fica no espelho é ignorada; a que já está em OUTRA conta não é tocada. Com
 * fato mais novo que a leitura não é tocada. As correções guardam só o NOME do campo, nunca o nome do indicado. Só
 * persiste: o flush é do UseCase.
 */
final class ConferidorDeIndicacoesDoMed
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @param array<int, MedConta> $contas as contas que ficam no espelho (idNoMed => conta) */
    public function aplicar(RetratoDoMed $retrato, PlanoDaConferencia $plano, array $contas, CorrecoesDaConferencia $correcoes, \DateTimeImmutable $agora): void
    {
        foreach ($retrato->itens(SecaoDaConferencia::Indicacoes) as $fato) {
            $conta = $contas[$fato->inteiro('conta')] ?? null;
            if ($conta === null) {
                continue;
            }
            $indicacao = $plano->indicacoesNoEspelho[$fato->inteiro('id')] ?? null;
            $instante = InstanteDoMed::noFusoDoSistema($fato->aconteceuEm);
            if ($indicacao === null) {
                $this->criar($conta, $fato, $instante, $agora, $correcoes);
            } elseif ($indicacao->getConta()->getIdNoMed() === $conta->getIdNoMed()) {
                $this->corrigir($indicacao, $fato, $instante, $agora, $correcoes);
            }
        }
        foreach ($plano->indicacoesARemover as $indicacao) {
            $this->em->remove($indicacao);
            $correcoes->removido(SecaoDaConferencia::Indicacoes, $indicacao->getIdNoMed(), $indicacao->getConta()->getIdNoMed());
        }
    }

    private function criar(MedConta $conta, FatoDoMed $fato, \DateTimeImmutable $instante, \DateTimeImmutable $agora, CorrecoesDaConferencia $correcoes): void
    {
        $retrato = RetratoDaIndicacao::doFato($fato);
        $this->em->persist(MedIndicacao::doRetrato($conta, $retrato, $instante, $agora));
        $correcoes->criado(SecaoDaConferencia::Indicacoes, $retrato->idNoMed, $conta->getIdNoMed());
    }

    private function corrigir(MedIndicacao $indicacao, FatoDoMed $fato, \DateTimeImmutable $instante, \DateTimeImmutable $agora, CorrecoesDaConferencia $correcoes): void
    {
        if ($indicacao->getInstanteDoUltimoFato() > $instante) {
            return;
        }
        $noEspelho = [
            'nomeDoIndicado' => $indicacao->getNomeDoIndicado(),
            'data' => $indicacao->getData()->format('Y-m-d'),
            'situacao' => $indicacao->getSituacao()->value,
        ];
        $campos = ComparacaoDoRetrato::camposDiferentes($noEspelho, $fato->dados);
        if ($campos !== [] && $indicacao->aplicarRetrato(RetratoDaIndicacao::doFato($fato), $instante, $agora)) {
            $correcoes->campos(SecaoDaConferencia::Indicacoes, $indicacao->getIdNoMed(), $indicacao->getConta()->getIdNoMed(), $campos);
        }
    }
}
