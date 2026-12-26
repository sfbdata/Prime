<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Service\FiltrosDaCentral;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ConversaDoWhatsapp>
 */
class ConversaDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConversaDoWhatsapp::class);
    }

    /** A conversa do contato (uma só por contato; o contato já é do escritório certo). */
    public function doContato(ContatoDoWhatsapp $contato): ?ConversaDoWhatsapp
    {
        return $this->findOneBy(['contato' => $contato, 'tenant' => $contato->getTenant()]);
    }

    /**
     * Os ids das conversas não lidas do escritório (alias `$c`), para quem chama restringir à visibilidade da pessoa
     * ({@see \App\Whatsapp\Service\VisibilidadeDasConversas::restringir()}) antes de executar (PR 2.3).
     */
    public function consultaDasNaoLidas(Tenant $tenant, string $c): QueryBuilder
    {
        return $this->createQueryBuilder($c)
            ->select($c . '.id')
            ->andWhere($c . '.tenant = :tenant')
            ->andWhere($c . '.lida = false')
            ->setParameter('tenant', $tenant);
    }

    /**
     * Marca como lidas as conversas da lista, só se forem do escritório. Devolve quantas mudaram.
     *
     * @param list<int> $ids
     */
    public function marcarLidas(Tenant $tenant, array $ids): int
    {
        if ([] === $ids) {
            return 0;
        }

        return (int) $this->getEntityManager()->createQueryBuilder()
            ->update(ConversaDoWhatsapp::class, 'c')
            ->set('c.lida', 'true')
            ->andWhere('c.tenant = :tenant')
            ->andWhere('c.id IN (:ids)')
            ->andWhere('c.lida = false')
            ->setParameter('tenant', $tenant)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();
    }

    /** Pelo id, só se for do escritório (o worker e o caso de uso não contam com o filtro de tenant). */
    public function doEscritorioPorId(Tenant $tenant, int $id): ?ConversaDoWhatsapp
    {
        return $this->findOneBy(['tenant' => $tenant, 'id' => $id]);
    }

    /** A conversa pelo id, só se for do escritório (o filtro de tenant não basta no worker). */
    public function doEscritorio(Tenant $tenant, int $id): ?ConversaDoWhatsapp
    {
        return $this->findOneBy(['id' => $id, 'tenant' => $tenant]);
    }

    /**
     * A consulta da lista da central: conversas do escritório, com o contato, o responsável e as etiquetas, fixadas
     * primeiro e depois a última mensagem mais recente. As arquivadas só entram com `$comArquivadas` ("Mostrar
     * arquivadas" da engrenagem, PR 2.3). Quem chama aplica a visibilidade (B4) antes de executar.
     */
    public function consultaDaCentral(Tenant $tenant, bool $comArquivadas = false): QueryBuilder
    {
        $qb = $this->createQueryBuilder('c')
            ->join('c.contato', 'contato')->addSelect('contato')
            ->leftJoin('c.responsavel', 'responsavel')->addSelect('responsavel')
            ->leftJoin('c.etiquetas', 'etiqueta')->addSelect('etiqueta')
            ->andWhere('c.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('c.fixada', 'DESC')
            ->addOrderBy('c.ultimaMensagemEm', 'DESC')
            ->addOrderBy('c.id', 'DESC');
        if (!$comArquivadas) {
            $qb->andWhere('c.arquivada = false');
        }

        return $qb;
    }

    /**
     * Assume a conversa só se ela ainda está sem responsável, num UPDATE condicional: entre duas pessoas respondendo ao
     * mesmo tempo, o Postgres faz a segunda esperar a primeira e reavaliar o `responsavel_id IS NULL`, e ela recebe
     * false. Quem chama sincroniza a entidade depois do true.
     */
    public function assumirSeLivre(ConversaDoWhatsapp $conversa, User $usuario): bool
    {
        return 1 === (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE whatsapp_conversa SET responsavel_id = :usuario WHERE id = :id AND tenant_id = :tenant AND responsavel_id IS NULL',
            ['usuario' => $usuario->getId(), 'id' => $conversa->getId(), 'tenant' => $conversa->getTenant()?->getId()],
        );
    }

    /**
     * Os KPIs e os contadores dos chips da central, contados no banco sobre todas as conversas visíveis (sem teto). Cada
     * contagem repete a regra de {@see \App\Whatsapp\Service\FiltrosDaCentral::passa()} sobre a última mensagem que não
     * é reação (a mesma de `MensagemDoWhatsappRepository::direcaoDaUltima`) e as não lidas (a mesma de
     * `naoLidasPorConversa`); o `ContagemDaCentralTest` confere que os dois lados batem.
     *
     * @param list<int> $ids as conversas que a pessoa vê, já filtradas pela B4
     *
     * @return array<string, int>
     */
    public function contagemDaCentral(Tenant $tenant, array $ids, User $eu): array
    {
        $chaves = ['todas', 'abertas', 'fim', 'sem', 'minhas', 'atend', 'aguard', 'naoresp', 'nlidas'];
        if ([] === $ids) {
            return array_fill_keys($chaves, 0);
        }
        $linha = $this->getEntityManager()->getConnection()->fetchAssociative(
            "SELECT COUNT(*) AS todas,
                    COUNT(*) FILTER (WHERE c.situacao = 'aberta') AS abertas,
                    COUNT(*) FILTER (WHERE c.situacao <> 'aberta') AS fim,
                    COUNT(*) FILTER (WHERE c.situacao = 'aberta' AND c.responsavel_id IS NULL) AS sem,
                    COUNT(*) FILTER (WHERE c.situacao = 'aberta' AND c.responsavel_id = :eu) AS minhas,
                    COUNT(*) FILTER (WHERE c.situacao = 'aberta' AND c.responsavel_id IS NOT NULL) AS atend,
                    COUNT(*) FILTER (WHERE c.situacao = 'aberta' AND c.responsavel_id IS NOT NULL
                                       AND ultima.direcao IS DISTINCT FROM 'entrada') AS aguard,
                    COUNT(*) FILTER (WHERE c.situacao = 'aberta' AND ultima.direcao = 'entrada') AS naoresp,
                    COUNT(*) FILTER (WHERE NOT c.lida AND EXISTS (
                        SELECT 1 FROM whatsapp_mensagem e
                        WHERE e.conversa_id = c.id AND e.direcao = 'entrada' AND e.tipo <> 'reacao'
                          AND e.momento > COALESCE((SELECT MAX(s.momento) FROM whatsapp_mensagem s
                                                    WHERE s.conversa_id = c.id AND s.direcao = 'saida'), '-infinity'))) AS nlidas
             FROM whatsapp_conversa c
             LEFT JOIN LATERAL (SELECT m.direcao FROM whatsapp_mensagem m
                                WHERE m.conversa_id = c.id AND m.tipo <> 'reacao'
                                ORDER BY m.momento DESC, m.id DESC LIMIT 1) ultima ON TRUE
             WHERE c.tenant_id = :tenant AND c.id = ANY(CAST(:ids AS integer[]))",
            ['tenant' => $tenant->getId(), 'eu' => $eu->getId(), 'ids' => '{' . implode(',', array_map('intval', $ids)) . '}'],
        );
        $contagem = [];
        foreach ($chaves as $chave) {
            $contagem[$chave] = (int) (\is_array($linha) ? ($linha[$chave] ?? 0) : 0);
        }

        return $contagem;
    }

    /**
     * O chip de cada etiqueta usada (PR 2.3): quantas das conversas visíveis têm a etiqueta, contado no banco sobre
     * todas elas (sem teto), com a chave `etq:<id>` da {@see FiltrosDaCentral}.
     *
     * @param list<int> $ids as conversas que a pessoa vê, já filtradas pela B4
     *
     * @return array<string, int>
     */
    public function contagemPorEtiqueta(Tenant $tenant, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $linhas = $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            'SELECT ce.etiqueta_id, COUNT(*) FROM whatsapp_conversa_etiqueta ce
             JOIN whatsapp_conversa c ON c.id = ce.conversa_id
             WHERE c.tenant_id = :tenant AND c.id = ANY(CAST(:ids AS integer[]))
             GROUP BY ce.etiqueta_id ORDER BY ce.etiqueta_id',
            ['tenant' => $tenant->getId(), 'ids' => '{' . implode(',', array_map('intval', $ids)) . '}'],
        );
        $contagem = [];
        foreach ($linhas as $etiqueta => $total) {
            $contagem[FiltrosDaCentral::PREFIXO_ETIQUETA . $etiqueta] = (int) $total;
        }

        return $contagem;
    }

    /**
     * As conversas da busca da central pelo nome do contato ou, com 4 dígitos ou mais no termo, pelo telefone: o total
     * e as primeiras, na ordem da lista.
     *
     * @param list<int> $ids as conversas que a pessoa vê
     *
     * @return array{total: int, itens: list<ConversaDoWhatsapp>}
     */
    public function comONomeOuTelefone(Tenant $tenant, array $ids, string $termo, int $limite): array
    {
        if ([] === $ids) {
            return ['total' => 0, 'itens' => []];
        }
        $digitos = (string) preg_replace('/\D/', '', $termo);
        $qb = $this->consultaDaCentral($tenant, true)
            ->andWhere('c.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->setParameter('termo', '%' . addcslashes(mb_strtolower($termo), '%_\\') . '%');
        $criterio = "LOWER(COALESCE(contato.nome, contato.nomeNoWhatsapp, '')) LIKE :termo";
        if (\strlen($digitos) > 3) {
            $criterio .= ' OR contato.telefoneE164 LIKE :digitos';
            $qb->setParameter('digitos', '%' . $digitos . '%');
        }
        $qb->andWhere('(' . $criterio . ')');
        // A consulta junta as etiquetas (uma linha por etiqueta): o total conta conversas distintas e o Paginator corta
        // por conversa, não por linha.
        $total = (int) (clone $qb)->select('COUNT(DISTINCT c.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
        /** @var list<ConversaDoWhatsapp> $itens */
        $itens = iterator_to_array(new Paginator($qb->setMaxResults($limite), fetchJoinCollection: true), false);

        return ['total' => $total, 'itens' => $itens];
    }
}
