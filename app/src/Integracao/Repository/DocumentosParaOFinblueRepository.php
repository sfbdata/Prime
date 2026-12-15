<?php

declare(strict_types=1);

namespace App\Integracao\Repository;

use App\Entity\Tenant\Tenant;
use App\Integracao\DTO\CursorDasPastas;
use App\Integracao\DTO\DocumentoParaOFinblue;
use App\Integracao\Entity\TipoDeDocumentoDoFinblue;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Entity\PastaSecao;
use App\Shared\Doctrine\Filter\AcessoALixeira;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Os documentos da pasta que o FinBlue pode ler (contrato §4.1, itens 4 a 6, com as regras do que
 * nunca sai). As três leituras (lista, ids e arquivo) partem de {@see alcance()}, então o que uma
 * nega as outras negam:
 *  - escritório do token, na pasta E no documento;
 *  - pasta que pode sair ({@see PastaVisivelAoFinblue}): sem cadeado, sem processo em segredo e não excluída;
 *  - categoria exata de uma chave ligada ({@see comTipoConfirmado()}).
 *
 * `disponivel` é ainda o que está fora da lixeira, ele e a seção em que está. O que foi para a lixeira só aparece na
 * lista com `desde`, como `removido`, e some de vez quando a pasta, a categoria ou a chave deixam de valer.
 *
 * O `LixeiraFilter` fica desligado só durante a consulta da lista ({@see AcessoALixeira}); nas outras, a condição da
 * lixeira também vai escrita, e não depende do filtro.
 */
class DocumentosParaOFinblueRepository
{
    /**
     * A marca do documento (`alterado_em` do contrato): o mais recente entre o envio, a última edição dos dados e a ida
     * para a lixeira. Equivale ao GREATEST do contrato, que o DQL não tem.
     */
    private const ALTERADO = 'CASE'
        . ' WHEN d.excluidoEm >= d.carregadoEm AND d.excluidoEm >= COALESCE(d.modificadoEm, d.carregadoEm) THEN d.excluidoEm'
        . ' WHEN d.modificadoEm >= d.carregadoEm THEN d.modificadoEm'
        . ' ELSE d.carregadoEm END';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AcessoALixeira $lixeira,
    ) {
    }

    /**
     * Uma página da lista, por `alterado_em` e `id`. Sem `$desde` (varredura) só vem o que está disponível; com ele, vem
     * também o que foi para a lixeira desde então, como `removido`.
     *
     * @param list<TipoDeDocumentoDoFinblue> $tipos as chaves ligadas
     *
     * @return list<DocumentoParaOFinblue> até `$limite` documentos
     */
    public function pagina(Tenant $tenant, array $tipos, ?\DateTimeImmutable $desde, ?CursorDasPastas $cursor, int $limite): array
    {
        if ($tipos === []) {
            return [];
        }
        $qb = $desde === null ? $this->disponiveis($tenant, $tipos) : $this->disponiveisOuNaLixeira($tenant, $tipos, $desde);
        $this->aplicarCursor($qb, $cursor);
        $qb->select('d.id', 'IDENTITY(d.pasta) AS pastaId', 'd.categoria', 'd.nomeOriginal', 'd.titulo', 'd.mimeType')
            ->addSelect('d.tamanhoBytes', 'd.sha256', 'd.carregadoEm', 'd.excluidoEm', self::ALTERADO . ' AS alterado')
            ->orderBy('alterado', 'ASC')
            ->addOrderBy('d.id', 'ASC')
            ->setMaxResults($limite);

        return $this->lixeira->comLixeiraVisivel(
            static fn (): array => array_map(self::daLinha(...), array_values($qb->getQuery()->getArrayResult())),
        );
    }

    /**
     * Os ids do que está disponível agora, por id: o mesmo conjunto da lista sem `desde`.
     *
     * @param list<TipoDeDocumentoDoFinblue> $tipos
     *
     * @return list<int>
     */
    public function idsDisponiveis(Tenant $tenant, array $tipos, int $depoisDoId, int $limite): array
    {
        if ($tipos === []) {
            return [];
        }
        $linhas = $this->disponiveis($tenant, $tipos)
            ->select('d.id')
            ->andWhere('d.id > :depoisDoId')
            ->setParameter('depoisDoId', $depoisDoId)
            ->orderBy('d.id', 'ASC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), array_values($linhas));
    }

    /**
     * O documento, só se estiver disponível neste instante (as mesmas regras da lista, conferidas de novo).
     *
     * @param list<TipoDeDocumentoDoFinblue> $tipos
     */
    public function disponivel(Tenant $tenant, array $tipos, int $id): ?PastaDocumento
    {
        if ($tipos === []) {
            return null;
        }

        return $this->disponiveis($tenant, $tipos)
            ->select('d')
            ->andWhere('d.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @param list<TipoDeDocumentoDoFinblue> $tipos */
    private function disponiveis(Tenant $tenant, array $tipos): QueryBuilder
    {
        return $this->alcance($tenant, $tipos)->andWhere($this->foraDaLixeira());
    }

    /** @param list<TipoDeDocumentoDoFinblue> $tipos */
    private function disponiveisOuNaLixeira(Tenant $tenant, array $tipos, \DateTimeImmutable $desde): QueryBuilder
    {
        return $this->alcance($tenant, $tipos)
            ->andWhere('d.excluidoEm IS NOT NULL OR (' . $this->foraDaLixeira() . ')')
            ->andWhere(self::ALTERADO . ' >= :desde')
            ->setParameter('desde', $desde);
    }

    /** @param list<TipoDeDocumentoDoFinblue> $tipos */
    private function alcance(Tenant $tenant, array $tipos): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()
            ->from(PastaDocumento::class, 'd')
            ->join('d.pasta', 'p')
            ->where('d.tenant = :tenant');
        PastaVisivelAoFinblue::aplicar($qb, 'p', $tenant);

        return $this->comTipoConfirmado($qb, $tipos);
    }

    /**
     * Só o documento de que se tem certeza do tipo, e só de chave ligada. Hoje a certeza é a categoria exata marcada na
     * pasta; documento sem ela não sai, por mais que o nome pareça.
     *
     * PONTO DE EXTENSÃO (decisão D1, "Enviar ao FinBlue?"): o documento confirmado com "Sim" pelo escritório entra AQUI,
     * com um OR por tipo, e em {@see daLinha()}, de onde sai o `tipo` da resposta. As três rotas herdam os dois.
     *
     * @param list<TipoDeDocumentoDoFinblue> $tipos
     */
    private function comTipoConfirmado(QueryBuilder $qb, array $tipos): QueryBuilder
    {
        return $qb->andWhere('d.categoria IN (:categorias)')
            ->setParameter('categorias', array_map(static fn (TipoDeDocumentoDoFinblue $t): string => $t->categoria(), $tipos));
    }

    /**
     * O documento vivo numa seção que está na lixeira não aparece em tela nenhuma, então também não sai. É um EXISTS, e
     * não um JOIN: com o `LixeiraFilter` ligado, o JOIN traria a seção excluída como "sem seção".
     */
    private function foraDaLixeira(): string
    {
        $secaoViva = $this->em->createQueryBuilder()->select('s.id')->from(PastaSecao::class, 's')
            ->where('s = d.secao')
            ->andWhere('s.excluidoEm IS NULL');

        return 'd.excluidoEm IS NULL AND (d.secao IS NULL OR EXISTS (' . $secaoViva->getDQL() . '))';
    }

    private function aplicarCursor(QueryBuilder $qb, ?CursorDasPastas $cursor): void
    {
        if ($cursor !== null) {
            $qb->andWhere('(' . self::ALTERADO . ' > :cursorEm OR (' . self::ALTERADO . ' = :cursorEm AND d.id > :cursorId))')
                ->setParameter('cursorEm', $cursor->alteradaEm)
                ->setParameter('cursorId', $cursor->id);
        }
    }

    /** @param array<string, mixed> $linha */
    private static function daLinha(array $linha): DocumentoParaOFinblue
    {
        $alteradoEm = new \DateTimeImmutable((string) $linha['alterado']);
        if ($linha['excluidoEm'] !== null) {
            return DocumentoParaOFinblue::removido((int) $linha['id'], (int) $linha['pastaId'], $alteradoEm);
        }

        return DocumentoParaOFinblue::disponivel(
            id: (int) $linha['id'],
            pastaId: (int) $linha['pastaId'],
            alteradoEm: $alteradoEm,
            tipo: TipoDeDocumentoDoFinblue::daCategoria($linha['categoria']),
            nome: trim($linha['nomeOriginal']) !== '' ? $linha['nomeOriginal'] : $linha['titulo'],
            mime: $linha['mimeType'],
            tamanho: (int) $linha['tamanhoBytes'],
            sha256: $linha['sha256'],
            enviadoEm: $linha['carregadoEm'],
        );
    }
}
