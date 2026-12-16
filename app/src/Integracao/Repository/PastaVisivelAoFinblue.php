<?php

declare(strict_types=1);

namespace App\Integracao\Repository;

use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\CadeadoDaPasta;
use App\Pasta\Entity\PastaProcesso;
use Doctrine\ORM\QueryBuilder;

/**
 * A regra ÚNICA de "esta pasta pode sair para o FinBlue?", usada pela leitura das pastas e pela dos documentos. O
 * escritório vai EXPLÍCITO: as rotas não têm sessão, então o filtro de escritório do Doctrine não está ligado.
 *
 * Nunca saem: a pasta excluída (`excluida_em`, na lixeira), a pasta com cadeado (existe linha em `pasta_cadeado`,
 * qualquer modo) e a pasta com algum processo em segredo de justiça, pela mesma regra de
 * {@see \App\Processo\Entity\Processo::emSegredoDeJustica()}: `nivel_sigilo > 0` (o tribunal informou) ou o "Sim" manual
 * (`segredo_manual`).
 */
final class PastaVisivelAoFinblue
{
    public static function aplicar(QueryBuilder $qb, string $pasta, Tenant $tenant): QueryBuilder
    {
        $em = $qb->getEntityManager();
        $cadeado = $em->createQueryBuilder()->select('c.id')->from(CadeadoDaPasta::class, 'c')->where('c.pasta = ' . $pasta);
        $segredo = $em->createQueryBuilder()->select('pp.id')->from(PastaProcesso::class, 'pp')->join('pp.processo', 'pr')
            ->where('pp.pasta = ' . $pasta)
            ->andWhere('pr.nivelSigilo > 0 OR pr.segredoManual = true');

        return $qb
            ->andWhere($pasta . '.tenant = :tenant')
            ->andWhere($pasta . '.excluidaEm IS NULL')
            ->andWhere('NOT EXISTS (' . $cadeado->getDQL() . ')')
            ->andWhere('NOT EXISTS (' . $segredo->getDQL() . ')')
            ->setParameter('tenant', $tenant);
    }
}
