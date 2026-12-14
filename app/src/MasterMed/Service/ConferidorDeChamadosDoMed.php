<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\CorrecoesDaConferencia;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\PlanoDaConferencia;
use App\MasterMed\DTO\RetratoDoChamado;
use App\MasterMed\DTO\RetratoDoMed;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Enum\SecaoDaConferencia;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A seção `chamados` da conferência diária no espelho (spec master-med 7.2(a)); vale o Med. Chave `id` do chamado.
 * Chamado novo é criado, o que difere recebe o retrato ({@see MedChamado::aplicarRetrato()}) e o que o Med não
 * devolveu sai (o retrato traz TODOS os chamados, os concluídos também, então o ausente já não existe no Med).
 * Chamado de conta que não fica no espelho é ignorado; o que já está em OUTRA conta não é tocado. Chamado com fato mais
 * novo que a leitura não é tocado. As correções guardam só o NOME do campo, nunca o assunto. Só persiste: o flush é
 * do UseCase.
 */
final class ConferidorDeChamadosDoMed
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @param array<int, MedConta> $contas as contas que ficam no espelho (idNoMed => conta) */
    public function aplicar(RetratoDoMed $retrato, PlanoDaConferencia $plano, array $contas, CorrecoesDaConferencia $correcoes, \DateTimeImmutable $agora): void
    {
        foreach ($retrato->itens(SecaoDaConferencia::Chamados) as $fato) {
            $conta = $contas[$fato->inteiro('conta')] ?? null;
            if ($conta === null) {
                continue;
            }
            $chamado = $plano->chamadosNoEspelho[$fato->inteiro('id')] ?? null;
            $instante = InstanteDoMed::noFusoDoSistema($fato->aconteceuEm);
            if ($chamado === null) {
                $this->criar($conta, $fato, $instante, $agora, $correcoes);
            } elseif ($chamado->getConta()->getIdNoMed() === $conta->getIdNoMed()) {
                $this->corrigir($chamado, $fato, $instante, $agora, $correcoes);
            }
        }
        foreach ($plano->chamadosARemover as $chamado) {
            $this->em->remove($chamado);
            $correcoes->removido(SecaoDaConferencia::Chamados, $chamado->getIdNoMed(), $chamado->getConta()->getIdNoMed());
        }
    }

    private function criar(MedConta $conta, FatoDoMed $fato, \DateTimeImmutable $instante, \DateTimeImmutable $agora, CorrecoesDaConferencia $correcoes): void
    {
        $retrato = RetratoDoChamado::doFato($fato);
        $this->em->persist(MedChamado::doRetrato($conta, $retrato, $instante, $agora));
        $correcoes->criado(SecaoDaConferencia::Chamados, $retrato->idNoMed, $conta->getIdNoMed());
    }

    private function corrigir(MedChamado $chamado, FatoDoMed $fato, \DateTimeImmutable $instante, \DateTimeImmutable $agora, CorrecoesDaConferencia $correcoes): void
    {
        if ($chamado->getInstanteDoUltimoFato() > $instante) {
            return;
        }
        $campos = ComparacaoDoRetrato::camposDiferentes(self::noEspelho($chamado), $fato->dados);
        if ($campos !== [] && $chamado->aplicarRetrato(RetratoDoChamado::doFato($fato), $instante, $agora)) {
            $correcoes->campos(SecaoDaConferencia::Chamados, $chamado->getIdNoMed(), $chamado->getConta()->getIdNoMed(), $campos);
        }
    }

    /**
     * O chamado do espelho com os nomes e os formatos das chaves do contrato (seção 8), sem `id` e `conta`. Os
     * instantes vão em UTC, como o Med os manda: fuso ou formato diferente não pode gerar correção.
     *
     * @return array<string, mixed>
     */
    private static function noEspelho(MedChamado $chamado): array
    {
        return [
            'tipo' => $chamado->getTipo()->value,
            'assunto' => $chamado->getAssunto(),
            'abertoEm' => MedChamado::noFormatoDoContrato($chamado->getAbertoEm()),
            'situacao' => $chamado->getSituacao()->value,
            'minutos' => $chamado->getMinutos(),
            'valorDaHoraCentavos' => $chamado->getValorDaHoraCentavos(),
            'aprovadoEm' => MedChamado::noFormatoDoContrato($chamado->getAprovadoEm()),
        ];
    }
}
