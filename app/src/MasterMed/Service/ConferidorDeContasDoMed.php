<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\CorrecoesDaConferencia;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\PlanoDaConferencia;
use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\DTO\RetratoDoMed;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Enum\SecaoDaConferencia;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A seção `contas` da conferência diária no espelho (spec master-med 7.2(a)); vale o Med. Conta nova é criada
 * (`Criado`); a que difere recebe o retrato inteiro pelo mesmo caminho dos fatos ({@see MedConta::aplicarRetrato()},
 * com o instante da página) e uma correção `Campo` por campo que mudou; a que o Med não devolveu sai (`Removido`),
 * levando usuários, consumo e inscrições por CASCADE. Conta com fato mais novo que a leitura não é tocada.
 * Só persiste: o flush é do UseCase.
 */
final class ConferidorDeContasDoMed
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @return array<int, MedConta> as contas que ficam no espelho (idNoMed => conta), para os usuários e o consumo
     */
    public function aplicar(RetratoDoMed $retrato, PlanoDaConferencia $plano, CorrecoesDaConferencia $correcoes, \DateTimeImmutable $agora): array
    {
        $contas = $plano->contasNoEspelho;
        foreach ($retrato->itens(SecaoDaConferencia::Contas) as $fato) {
            $retratoDaConta = RetratoDaConta::doFato($fato);
            $instante = InstanteDoMed::noFusoDoSistema($fato->aconteceuEm);
            $conta = $contas[$retratoDaConta->idNoMed] ?? null;
            if ($conta === null) {
                $contas[$retratoDaConta->idNoMed] = $this->criar($retratoDaConta, $instante, $agora, $correcoes);
                continue;
            }
            $this->corrigir($conta, $fato, $retratoDaConta, $instante, $agora, $correcoes);
        }
        foreach ($plano->contasARemover as $conta) {
            $this->em->remove($conta);
            $correcoes->removido(SecaoDaConferencia::Contas, $conta->getIdNoMed(), $conta->getIdNoMed());
            unset($contas[$conta->getIdNoMed()]);
        }

        return $contas;
    }

    private function criar(RetratoDaConta $retrato, \DateTimeImmutable $instante, \DateTimeImmutable $agora, CorrecoesDaConferencia $correcoes): MedConta
    {
        $conta = MedConta::doRetrato($retrato, $instante, $agora);
        $this->em->persist($conta);
        $correcoes->criado(SecaoDaConferencia::Contas, $retrato->idNoMed, $retrato->idNoMed);

        return $conta;
    }

    private function corrigir(
        MedConta $conta,
        FatoDoMed $fato,
        RetratoDaConta $retrato,
        \DateTimeImmutable $instante,
        \DateTimeImmutable $agora,
        CorrecoesDaConferencia $correcoes,
    ): void {
        if ($conta->getInstanteDoUltimoFato() > $instante) {
            return;
        }
        $noRetrato = ['motivosDoSite' => self::comoConjunto((array) $fato->dados['motivosDoSite'])] + $fato->dados;
        $campos = ComparacaoDoRetrato::camposDiferentes(self::noEspelho($conta), $noRetrato);
        if ($campos !== [] && $conta->aplicarRetrato($retrato, $instante, $agora)) {
            $correcoes->campos(SecaoDaConferencia::Contas, $retrato->idNoMed, $retrato->idNoMed, $campos);
        }
    }

    /**
     * Os motivos do site comparados como conjunto: a ordem não gera correção (o valor gravado continua o do Med).
     *
     * @param array<array-key, mixed> $motivos
     *
     * @return list<string>
     */
    private static function comoConjunto(array $motivos): array
    {
        $conjunto = array_values(array_unique(array_map('strval', $motivos)));
        sort($conjunto);

        return $conjunto;
    }

    /**
     * A conta do espelho com os nomes e os formatos das chaves do contrato (seção 8), sem o `id`.
     *
     * @return array<string, mixed>
     */
    private static function noEspelho(MedConta $conta): array
    {
        return [
            'nomeDoMedico' => $conta->getNomeDoMedico(),
            'especialidade' => $conta->getEspecialidade(),
            'cidade' => $conta->getCidade(),
            'uf' => $conta->getUf(),
            'modalidade' => $conta->getModalidade()?->value,
            'agenda' => $conta->getAgenda()?->value,
            'enderecoDoSite' => $conta->getEnderecoDoSite(),
            'situacaoDoSite' => $conta->getSituacaoDoSite()->value,
            'motivosDoSite' => self::comoConjunto($conta->getMotivosDoSite()),
            'situacaoDaConta' => $conta->getSituacao()->value,
            'questionario' => $conta->getQuestionario(),
            'criadaEm' => $conta->getCriadaEm()->format('Y-m-d'),
            'ultimoAcesso' => $conta->getUltimoAcessoEm()?->format('Y-m-d'),
        ];
    }
}
