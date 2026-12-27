<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use App\Whatsapp\Enum\TipoDeMensagem;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MensagemDoWhatsapp>
 */
class MensagemDoWhatsappRepository extends ServiceEntityRepository
{
    /**
     * Classe da trava consultiva da cota de destinatários de modelo (`pg_advisory_xact_lock(6203, tenant_id)`; 6201 é a
     * corrente da trilha e 6202 a numeração dos atendimentos).
     */
    public const CLASSE_TRAVA_DA_COTA = 6203;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MensagemDoWhatsapp::class);
    }

    /**
     * As mensagens da conversa na ordem da transcrição (momento, depois id), só do escritório. Sem notas, as de direção
     * `nota` ficam de fora (exportação "Documento sem notas internas").
     *
     * @return list<MensagemDoWhatsapp>
     */
    public function daConversaEmOrdem(Tenant $tenant, ConversaDoWhatsapp $conversa, bool $comNotas): array
    {
        $qb = $this->createQueryBuilder('m')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.conversa = :conversa')
            ->setParameter('tenant', $tenant)
            ->setParameter('conversa', $conversa)
            ->orderBy('m.momento', 'ASC')
            ->addOrderBy('m.id', 'ASC');
        if (!$comNotas) {
            $qb->andWhere('m.direcao <> :nota')->setParameter('nota', DirecaoDaMensagem::Nota);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * A mensagem pelo id da Meta, só se for do escritório: o `wamid` é único no banco, mas um aviso forjado de um
     * escritório não pode carimbar a mensagem de outro.
     */
    public function porWamid(Tenant $tenant, string $wamid): ?MensagemDoWhatsapp
    {
        return $this->findOneBy(['tenant' => $tenant, 'wamid' => $wamid]);
    }

    /**
     * Quantas mensagens o cliente mandou no atendimento, sem contar as reações. A primeira abre a boas-vindas; uma
     * reação sozinha não é conversa.
     */
    public function entradasNoAtendimento(AtendimentoDoWhatsapp $atendimento): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.atendimento = :atendimento')
            ->andWhere('m.direcao = :entrada')
            ->andWhere('m.tipo <> :reacao')
            ->setParameter('tenant', $atendimento->getTenant())
            ->setParameter('atendimento', $atendimento)
            ->setParameter('entrada', DirecaoDaMensagem::Entrada)
            ->setParameter('reacao', TipoDeMensagem::Reacao)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Quantas conversas do escritório receberam modelo desde `$desde` (cada pessoa conta uma vez). É a conta do limite
     * de destinatários em 24 horas da Meta, que vale para a conversa aberta pelo escritório (§9 O2).
     */
    public function conversasComModeloDesde(Tenant $tenant, \DateTimeImmutable $desde): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(DISTINCT IDENTITY(m.conversa))')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.direcao = :saida')
            ->andWhere('m.tipo = :modelo')
            ->andWhere('m.momento >= :desde')
            ->andWhere('(m.situacao IS NULL OR m.situacao <> :falha)')
            ->setParameter('falha', SituacaoDaMensagem::Falha)
            ->setParameter('tenant', $tenant)
            ->setParameter('saida', DirecaoDaMensagem::Saida)
            ->setParameter('modelo', TipoDeMensagem::Modelo)
            ->setParameter('desde', $desde)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Trava a cota de destinatários do escritório até o fim da transação (auditoria de 18/12/2026, B5): quem confere a
     * vaga e grava a pendente segura a trava entre uma coisa e outra, e o envio concorrente do mesmo escritório espera e
     * conta a pendente do primeiro. Só segura até o commit: sem transação aberta, recusa.
     */
    public function travarACotaDoEscritorio(Tenant $tenant): void
    {
        $conexao = $this->getEntityManager()->getConnection();
        if (!$conexao->isTransactionActive()) {
            throw new \LogicException('A trava da cota de modelos exige uma transação aberta: ela só segura até o commit.');
        }
        $conexao->executeStatement('SELECT pg_advisory_xact_lock(?, ?)', [self::CLASSE_TRAVA_DA_COTA, $tenant->getId()]);
    }

    /** Se a conversa já recebeu modelo desde `$desde` (o que falhou não conta): um modelo a mais para ela não ocupa vaga nova. */
    public function conversaRecebeuModeloDesde(ConversaDoWhatsapp $conversa, \DateTimeImmutable $desde): bool
    {
        return null !== $this->createQueryBuilder('m')
            ->select('m.id')
            ->andWhere('m.conversa = :conversa')
            ->andWhere('m.direcao = :saida')
            ->andWhere('m.tipo = :modelo')
            ->andWhere('m.momento >= :desde')
            ->andWhere('(m.situacao IS NULL OR m.situacao <> :falha)')
            ->setParameter('falha', SituacaoDaMensagem::Falha)
            ->setParameter('conversa', $conversa)
            ->setParameter('saida', DirecaoDaMensagem::Saida)
            ->setParameter('modelo', TipoDeMensagem::Modelo)
            ->setParameter('desde', $desde)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * As últimas mensagens da conversa, em ordem cronológica, para a central (reação nunca vira linha: entra no balão
     * que ela marca).
     *
     * @return list<MensagemDoWhatsapp>
     */
    public function ultimasDaConversa(ConversaDoWhatsapp $conversa, int $limite): array
    {
        /** @var list<MensagemDoWhatsapp> $mensagens */
        $mensagens = $this->createQueryBuilder('m')
            ->leftJoin('m.autor', 'autor')->addSelect('autor')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.conversa = :conversa')
            ->andWhere('m.tipo <> :reacao')
            ->setParameter('tenant', $conversa->getTenant())
            ->setParameter('conversa', $conversa)
            ->setParameter('reacao', TipoDeMensagem::Reacao)
            ->orderBy('m.momento', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult();

        return array_reverse($mensagens);
    }

    /**
     * A reação que vale em cada mensagem da conversa: a mais recente do cliente para aquele wamid (a Meta manda a nova
     * reação no lugar da antiga, e a reação sem emoji tira a anterior).
     *
     * @return array<string, string> wamid da mensagem marcada => emoji
     */
    public function reacoesDaConversa(ConversaDoWhatsapp $conversa): array
    {
        /** @var list<array{alvo: string, texto: ?string}> $linhas */
        $linhas = $this->createQueryBuilder('m')
            ->select('m.reageAWamid AS alvo', 'm.texto AS texto')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.conversa = :conversa')
            ->andWhere('m.tipo = :reacao')
            ->andWhere('m.reageAWamid IS NOT NULL')
            ->setParameter('tenant', $conversa->getTenant())
            ->setParameter('conversa', $conversa)
            ->setParameter('reacao', TipoDeMensagem::Reacao)
            ->orderBy('m.momento', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->getQuery()
            ->getArrayResult();
        $reacoes = [];
        foreach ($linhas as $linha) {
            $reacoes[$linha['alvo']] = $linha['texto'];
        }

        return array_filter($reacoes, static fn (?string $emoji): bool => null !== $emoji && '' !== $emoji);
    }

    /**
     * Os anexos das mensagens, pelo id da mensagem.
     *
     * @param list<int> $mensagemIds
     *
     * @return array<int, AnexoDoWhatsapp>
     */
    public function anexosDas(Tenant $tenant, array $mensagemIds): array
    {
        if ([] === $mensagemIds) {
            return [];
        }
        /** @var list<AnexoDoWhatsapp> $anexos */
        $anexos = $this->getEntityManager()->createQueryBuilder()
            ->select('a')->from(AnexoDoWhatsapp::class, 'a')
            ->andWhere('a.tenant = :tenant')
            ->andWhere('a.mensagem IN (:ids)')
            ->setParameter('tenant', $tenant)
            ->setParameter('ids', $mensagemIds)
            ->getQuery()
            ->getResult();
        $porMensagem = [];
        foreach ($anexos as $anexo) {
            $porMensagem[(int) $anexo->getMensagem()->getId()] = $anexo;
        }

        return $porMensagem;
    }

    /**
     * De quem é a última mensagem de verdade de cada conversa (reação não conta): `entrada`, `saida` ou `nota`.
     *
     * @param list<int> $conversaIds
     *
     * @return array<int, string>
     */
    public function direcaoDaUltima(Tenant $tenant, array $conversaIds): array
    {
        if ([] === $conversaIds) {
            return [];
        }
        $linhas = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT DISTINCT ON (conversa_id) conversa_id, direcao FROM whatsapp_mensagem
             WHERE tenant_id = :tenant AND conversa_id IN (:ids) AND tipo <> 'reacao'
             ORDER BY conversa_id, momento DESC, id DESC",
            ['tenant' => $tenant->getId(), 'ids' => $conversaIds],
            ['ids' => ArrayParameterType::INTEGER],
        );
        $direcoes = [];
        foreach ($linhas as $linha) {
            $direcoes[(int) $linha['conversa_id']] = (string) $linha['direcao'];
        }

        return $direcoes;
    }

    /**
     * Quantas mensagens do cliente chegaram depois da última resposta do escritório, por conversa (o contador verde da
     * lista). Quem chama passa só as conversas não lidas.
     *
     * @param list<int> $conversaIds
     *
     * @return array<int, int>
     */
    public function naoLidasPorConversa(Tenant $tenant, array $conversaIds): array
    {
        if ([] === $conversaIds) {
            return [];
        }
        $linhas = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT m.conversa_id, COUNT(*) AS n FROM whatsapp_mensagem m
             WHERE m.tenant_id = :tenant AND m.conversa_id IN (:ids) AND m.direcao = 'entrada' AND m.tipo <> 'reacao'
               AND m.momento > COALESCE((SELECT MAX(s.momento) FROM whatsapp_mensagem s
                                         WHERE s.conversa_id = m.conversa_id AND s.direcao = 'saida'), '-infinity')
             GROUP BY m.conversa_id",
            ['tenant' => $tenant->getId(), 'ids' => $conversaIds],
            ['ids' => ArrayParameterType::INTEGER],
        );
        $contagem = [];
        foreach ($linhas as $linha) {
            $contagem[(int) $linha['conversa_id']] = (int) $linha['n'];
        }

        return $contagem;
    }

    /**
     * Mensagens das conversas visíveis com o termo no texto (cliente, nossas e notas), da mais recente para a mais
     * antiga.
     *
     * @param list<int> $conversaIds
     *
     * @return array{total: int, itens: list<MensagemDoWhatsapp>}
     */
    public function comOTexto(Tenant $tenant, array $conversaIds, string $termo, int $limite): array
    {
        if ([] === $conversaIds) {
            return ['total' => 0, 'itens' => []];
        }
        $qb = $this->createQueryBuilder('m')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.conversa IN (:ids)')
            ->andWhere('m.tipo <> :reacao')
            ->andWhere('m.apagadaEm IS NULL')
            ->andWhere('LOWER(m.texto) LIKE :termo')
            ->setParameter('tenant', $tenant)
            ->setParameter('ids', $conversaIds)
            ->setParameter('reacao', TipoDeMensagem::Reacao)
            ->setParameter('termo', '%' . addcslashes(mb_strtolower($termo), '%_\\') . '%');
        $total = (int) (clone $qb)->select('COUNT(m.id)')->getQuery()->getSingleScalarResult();
        /** @var list<MensagemDoWhatsapp> $itens */
        $itens = $qb->orderBy('m.momento', 'DESC')->addOrderBy('m.id', 'DESC')->setMaxResults($limite)->getQuery()->getResult();

        return ['total' => $total, 'itens' => $itens];
    }

    /**
     * Anexos das conversas visíveis com o termo no nome do arquivo, separados em fotos e vídeos e documentos.
     *
     * @param list<int> $conversaIds
     *
     * @return list<AnexoDoWhatsapp>
     */
    public function anexosComONome(Tenant $tenant, array $conversaIds, string $termo): array
    {
        if ([] === $conversaIds) {
            return [];
        }

        /** @var list<AnexoDoWhatsapp> $anexos */
        $anexos = $this->getEntityManager()->createQueryBuilder()
            ->select('a', 'm')->from(AnexoDoWhatsapp::class, 'a')
            ->join('a.mensagem', 'm')
            ->andWhere('a.tenant = :tenant')
            ->andWhere('m.conversa IN (:ids)')
            ->andWhere('a.apagadoEm IS NULL')
            ->andWhere('m.apagadaEm IS NULL')
            ->andWhere('LOWER(a.nomeOriginal) LIKE :termo')
            ->setParameter('tenant', $tenant)
            ->setParameter('ids', $conversaIds)
            ->setParameter('termo', '%' . addcslashes(mb_strtolower($termo), '%_\\') . '%')
            ->orderBy('m.momento', 'DESC')
            ->setMaxResults(200)
            ->getQuery()
            ->getResult();

        return $anexos;
    }

    /**
     * Os arquivos da conversa para o painel "Dados do contato" (F84, PR 2.4b): só os já baixados, não apagados e de
     * mensagem que não foi apagada, do mais novo ao mais antigo.
     *
     * @return list<AnexoDoWhatsapp>
     */
    public function anexosDoPainel(ConversaDoWhatsapp $conversa, int $limite): array
    {
        /** @var list<AnexoDoWhatsapp> $anexos */
        $anexos = $this->consultaDosAnexosDoPainel($conversa)
            ->select('a', 'm')
            ->orderBy('m.momento', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult();

        return $anexos;
    }

    /** Quantos arquivos a conversa tem, pelo mesmo critério de {@see self::anexosDoPainel()}. */
    public function contarAnexosDoPainel(ConversaDoWhatsapp $conversa): int
    {
        return (int) $this->consultaDosAnexosDoPainel($conversa)->select('COUNT(a.id)')->getQuery()->getSingleScalarResult();
    }

    /** Um arquivo disponível desta conversa, de mensagem viva; nulo se for de outra conversa ou não servir. */
    public function anexoDoPainel(ConversaDoWhatsapp $conversa, int $anexoId): ?AnexoDoWhatsapp
    {
        /** @var AnexoDoWhatsapp|null $anexo */
        $anexo = $this->consultaDosAnexosDoPainel($conversa)
            ->select('a', 'm')
            ->andWhere('a.id = :anexo')
            ->setParameter('anexo', $anexoId)
            ->getQuery()
            ->getOneOrNullResult();

        return $anexo;
    }

    /** Uma mensagem desta conversa, não apagada; nulo se for de outra conversa. */
    public function vivaDaConversa(ConversaDoWhatsapp $conversa, int $mensagemId): ?MensagemDoWhatsapp
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.conversa = :conversa')
            ->andWhere('m.id = :id')
            ->andWhere('m.apagadaEm IS NULL')
            ->setParameter('tenant', $conversa->getTenant())
            ->setParameter('conversa', $conversa)
            ->setParameter('id', $mensagemId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function consultaDosAnexosDoPainel(ConversaDoWhatsapp $conversa): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->from(AnexoDoWhatsapp::class, 'a')
            ->join('a.mensagem', 'm')
            ->andWhere('a.tenant = :tenant')
            ->andWhere('m.conversa = :conversa')
            ->andWhere('m.apagadaEm IS NULL')
            ->andWhere('a.apagadoEm IS NULL')
            ->andWhere('a.situacao = :disponivel')
            ->setParameter('tenant', $conversa->getTenant())
            ->setParameter('conversa', $conversa)
            ->setParameter('disponivel', SituacaoDoAnexo::Disponivel);
    }

    /**
     * A busca do conector de I.A. (`buscar_mensagens`, PR 2.8): mensagens das conversas passadas (quem chama já aplicou
     * a B4), com o termo no texto quando há termo e dentro do período quando há período, da mais recente para a mais
     * antiga. Reação e mensagem apagada ficam de fora, como na busca da central.
     *
     * O termo é procurado no texto cru, sem máscara, e isso é de propósito (auditoria de 18/12/2026, B12): buscar um CPF
     * diz se ele aparece nas conversas, mas quem busca já pode ler essas mesmas conversas, então não revela nada novo; o
     * advogado procura o cliente pelo CPF. Recusar termo com cara de documento seria trava inventada. A saída continua
     * mascarada por quem chama.
     *
     * @param list<int> $conversaIds
     *
     * @return array{total: int, itens: list<MensagemDoWhatsapp>}
     */
    public function paraABuscaDoConector(Tenant $tenant, array $conversaIds, ?string $termo, ?\DateTimeImmutable $de, ?\DateTimeImmutable $ate, int $limite): array
    {
        if ([] === $conversaIds) {
            return ['total' => 0, 'itens' => []];
        }
        $qb = $this->createQueryBuilder('m')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.conversa IN (:ids)')
            ->andWhere('m.tipo <> :reacao')
            ->andWhere('m.apagadaEm IS NULL')
            ->setParameter('tenant', $tenant)
            ->setParameter('ids', $conversaIds)
            ->setParameter('reacao', TipoDeMensagem::Reacao);
        if (null !== $termo) {
            $qb->andWhere('LOWER(m.texto) LIKE :termo')->setParameter('termo', '%' . addcslashes(mb_strtolower($termo), '%_\\') . '%');
        }
        self::noPeriodo($qb, 'm.momento', $de, $ate);
        $total = (int) (clone $qb)->select('COUNT(m.id)')->getQuery()->getSingleScalarResult();
        /** @var list<MensagemDoWhatsapp> $itens */
        $itens = $qb->orderBy('m.momento', 'DESC')->addOrderBy('m.id', 'DESC')->setMaxResults($limite)->getQuery()->getResult();

        return ['total' => $total, 'itens' => $itens];
    }

    /**
     * Das conversas passadas, as que têm mensagem apagada no instante do resumo da lista ou depois dele
     * (`ultimaMensagemEm`): o resumo (`ultimaMensagemResumo`) é gravado com a mensagem e não muda quando ela é apagada,
     * então pode ser o texto da apagada. O `ler_conversas` do conector não o mostra nessas (auditoria de 18/12/2026,
     * B14). Na dúvida (duas mensagens no mesmo instante), esconde.
     *
     * @param list<int> $conversaIds
     *
     * @return list<int>
     */
    public function conversasComAUltimaApagada(Tenant $tenant, array $conversaIds): array
    {
        if ([] === $conversaIds) {
            return [];
        }
        $ids = $this->createQueryBuilder('m')
            ->select('DISTINCT IDENTITY(m.conversa) AS conversa_id')
            ->join('m.conversa', 'c')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('c.tenant = :tenant')
            ->andWhere('c.id IN (:ids)')
            ->andWhere('m.apagadaEm IS NOT NULL')
            ->andWhere('c.ultimaMensagemEm IS NOT NULL')
            ->andWhere('m.momento >= c.ultimaMensagemEm')
            ->setParameter('tenant', $tenant)
            ->setParameter('ids', $conversaIds)
            ->getQuery()
            ->getSingleColumnResult();

        return array_values(array_map('intval', $ids));
    }

    /**
     * Os anexos não apagados das conversas passadas com o termo no nome do arquivo, dentro do período quando há, do mais
     * recente para o mais antigo (conector de I.A., `buscar_mensagens`, PR 2.8).
     *
     * @param list<int> $conversaIds
     *
     * @return array{total: int, itens: list<AnexoDoWhatsapp>}
     */
    public function anexosParaABuscaDoConector(Tenant $tenant, array $conversaIds, string $termo, ?\DateTimeImmutable $de, ?\DateTimeImmutable $ate, int $limite): array
    {
        if ([] === $conversaIds) {
            return ['total' => 0, 'itens' => []];
        }
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('a', 'm')->from(AnexoDoWhatsapp::class, 'a')
            ->join('a.mensagem', 'm')
            ->andWhere('a.tenant = :tenant')
            ->andWhere('m.conversa IN (:ids)')
            ->andWhere('a.apagadoEm IS NULL')
            ->andWhere('m.apagadaEm IS NULL')
            ->andWhere('LOWER(a.nomeOriginal) LIKE :termo')
            ->setParameter('tenant', $tenant)
            ->setParameter('ids', $conversaIds)
            ->setParameter('termo', '%' . addcslashes(mb_strtolower($termo), '%_\\') . '%');
        self::noPeriodo($qb, 'm.momento', $de, $ate);
        $total = (int) (clone $qb)->select('COUNT(a.id)')->getQuery()->getSingleScalarResult();
        /** @var list<AnexoDoWhatsapp> $itens */
        $itens = $qb->orderBy('m.momento', 'DESC')->addOrderBy('a.id', 'DESC')->setMaxResults($limite)->getQuery()->getResult();

        return ['total' => $total, 'itens' => $itens];
    }

    private static function noPeriodo(QueryBuilder $qb, string $campo, ?\DateTimeImmutable $de, ?\DateTimeImmutable $ate): void
    {
        if (null !== $de) {
            $qb->andWhere($campo . ' >= :de')->setParameter('de', $de);
        }
        if (null !== $ate) {
            $qb->andWhere($campo . ' < :ate')->setParameter('ate', $ate);
        }
    }
}
