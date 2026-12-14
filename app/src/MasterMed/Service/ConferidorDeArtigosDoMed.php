<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\CorrecoesDaConferencia;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\PlanoDaConferencia;
use App\MasterMed\DTO\RetratoDoArtigo;
use App\MasterMed\DTO\RetratoDoMed;
use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Enum\SecaoDaConferencia;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A seção `artigos` da conferência diária no espelho (spec master-med 7.2(a)); vale o Med. Chave `id` do artigo. Artigo
 * novo é criado, o que difere recebe o retrato ({@see MedArtigo::aplicarRetrato()}) e o que o Med não devolveu sai (o
 * retrato traz todos os artigos que não são rascunho, então o ausente já não existe no Med ou voltou a ser rascunho).
 * Artigo de conta que não fica no espelho é ignorado; o que já está em OUTRA conta não é tocado. Artigo com fato mais novo
 * que a leitura não é tocado. As correções guardam só o NOME do campo, nunca o título nem o autor. Só persiste: o flush é
 * do UseCase.
 */
final class ConferidorDeArtigosDoMed
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @param array<int, MedConta> $contas as contas que ficam no espelho (idNoMed => conta) */
    public function aplicar(RetratoDoMed $retrato, PlanoDaConferencia $plano, array $contas, CorrecoesDaConferencia $correcoes, \DateTimeImmutable $agora): void
    {
        foreach ($retrato->itens(SecaoDaConferencia::Artigos) as $fato) {
            $conta = $contas[$fato->inteiro('conta')] ?? null;
            if ($conta === null) {
                continue;
            }
            $artigo = $plano->artigosNoEspelho[$fato->inteiro('id')] ?? null;
            $instante = InstanteDoMed::noFusoDoSistema($fato->aconteceuEm);
            if ($artigo === null) {
                $this->criar($conta, $fato, $instante, $agora, $correcoes);
            } elseif ($artigo->getConta()->getIdNoMed() === $conta->getIdNoMed()) {
                $this->corrigir($artigo, $fato, $instante, $agora, $correcoes);
            }
        }
        foreach ($plano->artigosARemover as $artigo) {
            $this->em->remove($artigo);
            $correcoes->removido(SecaoDaConferencia::Artigos, $artigo->getIdNoMed(), $artigo->getConta()->getIdNoMed());
        }
    }

    private function criar(MedConta $conta, FatoDoMed $fato, \DateTimeImmutable $instante, \DateTimeImmutable $agora, CorrecoesDaConferencia $correcoes): void
    {
        $retrato = RetratoDoArtigo::doFato($fato);
        $this->em->persist(MedArtigo::doRetrato($conta, $retrato, $instante, $agora));
        $correcoes->criado(SecaoDaConferencia::Artigos, $retrato->idNoMed, $conta->getIdNoMed());
    }

    private function corrigir(MedArtigo $artigo, FatoDoMed $fato, \DateTimeImmutable $instante, \DateTimeImmutable $agora, CorrecoesDaConferencia $correcoes): void
    {
        if ($artigo->getInstanteDoUltimoFato() > $instante) {
            return;
        }
        $campos = ComparacaoDoRetrato::camposDiferentes(self::noEspelho($artigo), $fato->dados);
        if ($campos !== [] && $artigo->aplicarRetrato(RetratoDoArtigo::doFato($fato), $instante, $agora)) {
            $correcoes->campos(SecaoDaConferencia::Artigos, $artigo->getIdNoMed(), $artigo->getConta()->getIdNoMed(), $campos);
        }
    }

    /**
     * O artigo do espelho com os nomes e os formatos das chaves do contrato (seção 8), sem `id` e `conta`. A data vai como
     * `AAAA-MM-DD`, como o Med a manda: formato diferente não pode gerar correção.
     *
     * @return array<string, mixed>
     */
    private static function noEspelho(MedArtigo $artigo): array
    {
        return [
            'titulo' => $artigo->getTitulo(),
            'autor' => $artigo->getAutor(),
            'data' => $artigo->getData()->format('Y-m-d'),
            'resultadoDaConferencia' => $artigo->getResultadoDaConferencia(),
            'motivo' => $artigo->getMotivo(),
            'situacao' => $artigo->getSituacao()->value,
        ];
    }
}
