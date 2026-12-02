<?php

declare(strict_types=1);

namespace App\Legal\Repository;

use App\Legal\Entity\ConsentimentoCookies;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ConsentimentoCookies>
 */
class ConsentimentoCookiesRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConsentimentoCookies::class);
    }

    public function salvar(ConsentimentoCookies $consentimento, bool $flush = false): void
    {
        $this->getEntityManager()->persist($consentimento);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Totais de TODOS os registros, como o `bj-cookies-stats` do desenho: quantas escolhas de cada tipo e quantas
     * deixaram cada categoria ligada.
     *
     * @return array{aceitou: int, recusou: int, personalizou: int, funcionalidade: int, desempenho: int, publicidade: int}
     */
    public function totais(): array
    {
        /** @var array<string, int|string|null> $linha */
        $linha = $this->getEntityManager()->getConnection()->fetchAssociative(
            "SELECT
                COUNT(*) FILTER (WHERE escolha = 'aceitou') AS aceitou,
                COUNT(*) FILTER (WHERE escolha = 'recusou') AS recusou,
                COUNT(*) FILTER (WHERE escolha = 'personalizou') AS personalizou,
                COUNT(*) FILTER (WHERE funcionalidade) AS funcionalidade,
                COUNT(*) FILTER (WHERE desempenho) AS desempenho,
                COUNT(*) FILTER (WHERE publicidade) AS publicidade
             FROM consentimento_cookies",
        );

        return [
            'aceitou' => (int) ($linha['aceitou'] ?? 0),
            'recusou' => (int) ($linha['recusou'] ?? 0),
            'personalizou' => (int) ($linha['personalizou'] ?? 0),
            'funcionalidade' => (int) ($linha['funcionalidade'] ?? 0),
            'desempenho' => (int) ($linha['desempenho'] ?? 0),
            'publicidade' => (int) ($linha['publicidade'] ?? 0),
        ];
    }
}
