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
    /** Quantas pastas cada bloco lê, na ordem da lista. O fim da lista é o teto: depois dele, a consulta inteira. */
    private const BLOCOS = [100, 400];
    /** Até onde da lista os blocos valem a pena: eles guardam na memória as linhas antes da página. */
    private const ALCANCE_DOS_BLOCOS = 2000;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NivelNoCadeado $nivelNoCadeado,
    ) {
    }

    /**
     * Número da pasta decrescente e, nela, o nome do arquivo (ordem do desenho). O id fecha o desempate: sem ele,
     * "mostrar mais" poderia repetir ou pular arquivo de mesmo nome.
     *
     * O termo comum enche a página nas primeiras pastas, e o raro o índice acha direto: por isso primeiro os blocos e,
     * se eles não bastarem, a consulta inteira. Os dois caminhos devolvem a mesma lista.
     *
     * @return list<array{id: int, nome: string, bytes: int, enviadoEm: \DateTimeImmutable, modificadoEm: ?\DateTimeImmutable, pastaId: int, secaoId: ?int}>
     */
    public function pagina(string $termo, User $user, Tenant $tenant, AlcanceDosArquivos $alcance, int $desde, int $limite): array
    {
        return $this->paginaEmBlocos($termo, $user, $tenant, $alcance, $desde, $limite)
            ?? $this->paginaInteira($termo, $user, $tenant, $alcance, $desde, $limite);
    }

    /**
     * Ordena todos os arquivos que batem para tirar a página. Com termo comum, é muita leitura para 40 linhas.
     *
     * @return list<array{id: int, nome: string, bytes: int, enviadoEm: \DateTimeImmutable, modificadoEm: ?\DateTimeImmutable, pastaId: int, secaoId: ?int}>
     */
    public function paginaInteira(string $termo, User $user, Tenant $tenant, AlcanceDosArquivos $alcance, int $desde, int $limite): array
    {
        return $this->linhasEmOrdem($this->busca($termo, $user, $tenant, $alcance), $desde, $limite);
    }

    /**
     * Lê as pastas já na ordem da lista, um bloco por vez, e para quando a página enche. Cada bloco é a mesma consulta, com
     * o escritório e toda a permissão dentro, só que limitada às pastas dele.
     *
     * @param non-empty-list<positive-int> $blocos
     *
     * @return list<array{id: int, nome: string, bytes: int, enviadoEm: \DateTimeImmutable, modificadoEm: ?\DateTimeImmutable, pastaId: int, secaoId: ?int}>|null `null` se os blocos acabaram antes das pastas sem encher a página
     */
    public function paginaEmBlocos(string $termo, User $user, Tenant $tenant, AlcanceDosArquivos $alcance, int $desde, int $limite, array $blocos = self::BLOCOS): ?array
    {
        $preciso = $desde + $limite;
        if ($preciso > self::ALCANCE_DOS_BLOCOS) {
            return null;
        }
        $pastas = $this->pastasEmOrdem($user, $tenant, $alcance, array_sum($blocos) + 1);
        $achados = [];
        $lidas = 0;
        foreach ($blocos as $tamanho) {
            $doBloco = \array_slice($pastas, $lidas, $tamanho);
            if ($doBloco === [] || \count($achados) >= $preciso) {
                break;
            }
            $qb = $this->busca($termo, $user, $tenant, $alcance)->andWhere('p.id IN (:doBloco)')->setParameter('doBloco', $doBloco);
            $achados = [...$achados, ...$this->linhasEmOrdem($qb, 0, $preciso - \count($achados))];
            $lidas += \count($doBloco);
        }

        return \count($achados) >= $preciso || $lidas === \count($pastas) ? \array_slice($achados, $desde, $limite) : null;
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

    /** @return list<int> as primeiras pastas que a pessoa alcança, na ordem da lista de arquivos */
    private function pastasEmOrdem(User $user, Tenant $tenant, AlcanceDosArquivos $alcance, int $quantas): array
    {
        $qb = $this->em->createQueryBuilder()->select('p.id')->from(Pasta::class, 'p')
            ->where('p.tenant = :tenant')->andWhere('p.excluidaEm IS NULL')->setParameter('tenant', $tenant);
        $this->soAsPastasDaPessoa($qb, $user, $tenant, $alcance);

        return array_map('intval', $this->naOrdemDasPastas($qb)->setMaxResults($quantas)->getQuery()->getSingleColumnResult());
    }

    /** @return list<array{id: int, nome: string, bytes: int, enviadoEm: \DateTimeImmutable, modificadoEm: ?\DateTimeImmutable, pastaId: int, secaoId: ?int}> */
    private function linhasEmOrdem(QueryBuilder $busca, int $desde, int $limite): array
    {
        $busca->select('d.id', 'd.nomeOriginal AS nome', 'd.tamanhoBytes AS bytes', 'd.carregadoEm AS enviadoEm', 'd.modificadoEm AS modificadoEm')
            ->addSelect('IDENTITY(d.pasta) AS pastaId', 'IDENTITY(d.secao) AS secaoId');
        $linhas = $this->naOrdemDasPastas($busca)
            ->addSelect('NOME_DE_BUSCA(d.nomeOriginal) AS HIDDEN nomeNaOrdem')
            ->addOrderBy('nomeNaOrdem', 'ASC')->addOrderBy('d.id', 'ASC')
            ->setFirstResult($desde)->setMaxResults($limite)
            ->getQuery()->getArrayResult();

        return array_map(static function (array $l): array {
            $l['pastaId'] = (int) $l['pastaId'];
            $l['secaoId'] = $l['secaoId'] !== null ? (int) $l['secaoId'] : null;

            return $l;
        }, $linhas);
    }

    /** A ordem das pastas num lugar só: se os blocos e a consulta inteira ordenassem diferente, a lista mudaria. */
    private function naOrdemDasPastas(QueryBuilder $qb): QueryBuilder
    {
        return $qb
            ->addSelect('CASE WHEN CAST_INT_PREFIXO(p.nup) IS NULL THEN 1 ELSE 0 END AS HIDDEN semNumero')
            ->addSelect('CAST_INT_PREFIXO(p.nup) AS HIDDEN numero')
            ->orderBy('semNumero', 'ASC')->addOrderBy('numero', 'DESC')->addOrderBy('p.nup', 'DESC')->addOrderBy('p.id', 'DESC');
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
        $this->soAsPastasDaPessoa($qb, $user, $tenant, $alcance);
        if ($alcance->semFinanceiro !== []) {
            $qb->andWhere('(d.categoria <> :contrato OR p.id NOT IN (:semFinanceiro))')
                ->setParameter('contrato', PastaDocumento::CATEGORIA_CONTRATO)->setParameter('semFinanceiro', $alcance->semFinanceiro);
        }

        return $qb;
    }

    /** O cadeado, o acesso restrito, o perfil e a aba Documentos oculta, em qualquer consulta com a pasta em `p`. */
    private function soAsPastasDaPessoa(QueryBuilder $qb, User $user, Tenant $tenant, AlcanceDosArquivos $alcance): void
    {
        $this->nivelNoCadeado->restringirAoVisivel($qb, 'p', $user);
        $this->nivelNoCadeado->restringirAoEscopo($qb, 'p', $user, $tenant);

        if ($alcance->somentePastas !== null) {
            $qb->andWhere('p.id IN (:somentePastas)')->setParameter('somentePastas', $alcance->somentePastas);
        }
        if ($alcance->semDocumentos !== []) {
            $qb->andWhere('p.id NOT IN (:semDocumentos)')->setParameter('semDocumentos', $alcance->semDocumentos);
        }
    }
}
