<?php

declare(strict_types=1);

namespace App\Pasta\Repository;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\DTO\AlcanceDosArquivos;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Entity\PastaSecao;
use App\Pasta\Service\NivelNoCadeado;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Os arquivos das pastas do escritório pelo nome: a seção "Arquivos com esse nome" da busca do Expediente (desenho 03,
 * VS 09.12.26). Vale o que a aba Documentos mostra: arquivo vivo, de pasta viva, com o nome original.
 *
 * Toda a permissão entra no SQL, antes do limite: cadeado, acesso restrito, perfil e abas ocultas. Filtrar depois
 * deixaria páginas furadas e um total que conta o que a pessoa não pode ver.
 */
final class ArquivosPorNomeRepository
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NivelNoCadeado $nivelNoCadeado,
    ) {
    }

    /**
     * Número da pasta decrescente e, nela, o nome do arquivo (ordem do desenho). O id fecha o desempate: sem ele,
     * "mostrar mais" poderia repetir ou pular arquivo de mesmo nome.
     *
     * @return list<array{id: int, nome: string, bytes: int, enviadoEm: \DateTimeImmutable, modificadoEm: ?\DateTimeImmutable, pastaId: int, secaoId: ?int}>
     */
    public function pagina(string $termo, User $user, Tenant $tenant, AlcanceDosArquivos $alcance, int $desde, int $limite): array
    {
        $linhas = $this->busca($termo, $user, $tenant, $alcance)
            ->select('d.id', 'd.nomeOriginal AS nome', 'd.tamanhoBytes AS bytes', 'd.carregadoEm AS enviadoEm', 'd.modificadoEm AS modificadoEm')
            ->addSelect('IDENTITY(d.pasta) AS pastaId', 'IDENTITY(d.secao) AS secaoId')
            ->addSelect('CASE WHEN CAST_INT_PREFIXO(p.nup) IS NULL THEN 1 ELSE 0 END AS HIDDEN semNumero')
            ->addSelect('CAST_INT_PREFIXO(p.nup) AS HIDDEN numero')
            ->addSelect('NOME_DE_BUSCA(d.nomeOriginal) AS HIDDEN nomeNaOrdem')
            ->orderBy('semNumero', 'ASC')->addOrderBy('numero', 'DESC')->addOrderBy('p.nup', 'DESC')->addOrderBy('p.id', 'DESC')
            ->addOrderBy('nomeNaOrdem', 'ASC')->addOrderBy('d.id', 'ASC')
            ->setFirstResult($desde)->setMaxResults($limite)
            ->getQuery()->getArrayResult();

        return array_map(static function (array $l): array {
            $l['pastaId'] = (int) $l['pastaId'];
            $l['secaoId'] = $l['secaoId'] !== null ? (int) $l['secaoId'] : null;

            return $l;
        }, $linhas);
    }

    /** Quantos arquivos batem, contando no máximo até o teto: contar todos custaria ler a tabela inteira num termo curto. */
    public function contarAte(int $teto, string $termo, User $user, Tenant $tenant, AlcanceDosArquivos $alcance): int
    {
        return \count($this->busca($termo, $user, $tenant, $alcance)
            ->select('d.id')->setMaxResults($teto)
            ->getQuery()->getSingleColumnResult());
    }

    /**
     * As pastas da página com os clientes juntos: o nome da pasta confere se o principal ainda está vinculado, e sem isto
     * cada pasta faria duas consultas (a lista de clientes e o principal, que por ter herança não ganha proxy).
     *
     * @param list<int> $ids
     *
     * @return array<int, Pasta> por id
     */
    public function pastas(array $ids, Tenant $tenant): array
    {
        if ($ids === []) {
            return [];
        }
        /** @var list<Pasta> $pastas */
        $pastas = $this->em->createQueryBuilder()
            ->select('p', 'cp', 'c')->from(Pasta::class, 'p')->leftJoin('p.clientePrincipal', 'cp')->leftJoin('p.clientes', 'c')
            ->where('p.tenant = :tenant')->andWhere('p.id IN (:ids)')
            ->setParameter('tenant', $tenant)->setParameter('ids', $ids)
            ->orderBy('p.id', 'ASC')->addOrderBy('c.id', 'ASC')
            ->getQuery()->getResult();
        $porId = [];
        foreach ($pastas as $pasta) {
            $porId[(int) $pasta->getId()] = $pasta;
        }

        return $porId;
    }

    /**
     * O caminho das subpastas destas pastas ("Provas/Fotos"), numa consulta para a página inteira.
     *
     * @param list<int> $pastaIds
     *
     * @return array<int, string> por id da subpasta
     */
    public function caminhosDasSubpastas(array $pastaIds, Tenant $tenant): array
    {
        if ($pastaIds === []) {
            return [];
        }
        $porId = [];
        foreach ($this->em->createQueryBuilder()
            ->select('s.id', 's.nome', 'IDENTITY(s.pai) AS pai')->from(PastaSecao::class, 's')
            ->where('s.tenant = :tenant')->andWhere('s.pasta IN (:pastas)')
            ->setParameter('tenant', $tenant)->setParameter('pastas', $pastaIds)
            ->getQuery()->getArrayResult() as $secao) {
            $porId[(int) $secao['id']] = ['nome' => (string) $secao['nome'], 'pai' => $secao['pai'] !== null ? (int) $secao['pai'] : null];
        }

        $caminhos = [];
        foreach (array_keys($porId) as $id) {
            $partes = [];
            // O teto só impede volta infinita num ciclo gravado errado.
            for ($atual = $id; $atual !== null && isset($porId[$atual]) && \count($partes) < PastaSecao::LIMITE_SEGURANCA; $atual = $porId[$atual]['pai']) {
                array_unshift($partes, $porId[$atual]['nome']);
            }
            $caminhos[$id] = implode('/', $partes);
        }

        return $caminhos;
    }

    private function busca(string $termo, User $user, Tenant $tenant, AlcanceDosArquivos $alcance): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()
            ->from(PastaDocumento::class, 'd')
            ->join('d.pasta', 'p')
            ->leftJoin('d.secao', 's')
            ->where('d.tenant = :tenant')->andWhere('p.tenant = :tenant')
            ->andWhere('d.excluidoEm IS NULL')->andWhere('p.excluidaEm IS NULL')
            // A subpasta na lixeira: com o LixeiraFilter ligado o LEFT JOIN não a traz; sem ele, traz com a data.
            ->andWhere('(d.secao IS NULL OR (s.id IS NOT NULL AND s.excluidoEm IS NULL))')
            ->andWhere('NOME_DE_BUSCA(d.nomeOriginal) LIKE NOME_DE_BUSCA(:termo)')
            ->setParameter('tenant', $tenant)
            // "100%" e "a_b" são nomes de arquivo, e não curingas.
            ->setParameter('termo', '%' . addcslashes($termo, '%_\\') . '%');
        $this->nivelNoCadeado->restringirAoVisivel($qb, 'p', $user);
        $this->nivelNoCadeado->restringirAoEscopo($qb, 'p', $user, $tenant);

        if ($alcance->somentePastas !== null) {
            $qb->andWhere('p.id IN (:somentePastas)')->setParameter('somentePastas', $alcance->somentePastas);
        }
        if ($alcance->semDocumentos !== []) {
            $qb->andWhere('p.id NOT IN (:semDocumentos)')->setParameter('semDocumentos', $alcance->semDocumentos);
        }
        if ($alcance->semFinanceiro !== []) {
            $qb->andWhere('(d.categoria <> :contrato OR p.id NOT IN (:semFinanceiro))')
                ->setParameter('contrato', PastaDocumento::CATEGORIA_CONTRATO)->setParameter('semFinanceiro', $alcance->semFinanceiro);
        }

        return $qb;
    }
}
