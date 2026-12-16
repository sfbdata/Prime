<?php

declare(strict_types=1);

namespace App\Voto\Repository;

use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\ParticipacaoNaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * As buscas da equipe recebem a assembleia e filtram pelo escritório DELA, por escrito. A da cédula pública
 * ({@see findOneByTokenHash()}) roda sem escritório na sessão.
 *
 * @extends ServiceEntityRepository<UnidadeDaAssembleia>
 */
// Não-final: os testes de UseCase do Voto o substituem por mock.
class UnidadeDaAssembleiaRepository extends ServiceEntityRepository
{
    private const VOTOU_EM_PAUTA_QUE_VALE = 'EXISTS (SELECT 1 FROM ' . ParticipacaoNaPauta::class . ' pp JOIN pp.pauta p
        WHERE pp.unidade = u AND pp.tenant = u.tenant AND p.retiradaEm IS NULL AND p.canceladaEm IS NULL)';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UnidadeDaAssembleia::class);
    }

    public function salvar(UnidadeDaAssembleia $entidade, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entidade);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remover(UnidadeDaAssembleia $entidade, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entidade);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * A unidade do link pessoal, com a assembleia junto, pelo hash do token (TokenDaUnidade::hash()). Roda na página
     * pública, onde o filtro de tenant está desligado; por isso não depende dele: o hash é único no banco inteiro, e o
     * filtro é suspenso durante a consulta se estiver ligado (morador logado em outro escritório também abre o link).
     * Hash fora do formato (64 hex) devolve null sem consultar.
     */
    public function findOneByTokenHash(string $tokenHash): ?UnidadeDaAssembleia
    {
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $tokenHash)) {
            return null;
        }
        $filtros = $this->getEntityManager()->getFilters();
        $estavaLigado = $filtros->isEnabled('tenant');
        if ($estavaLigado) {
            $filtros->suspend('tenant');
        }
        try {
            return $this->buscarPeloHash($tokenHash);
        } finally {
            if ($estavaLigado) {
                $filtros->restore('tenant');
            }
        }
    }

    /** Guarda de posse: a unidade pelo id, só se for da assembleia (e do escritório dela). */
    public function buscarDaAssembleia(int $id, Assembleia $assembleia): ?UnidadeDaAssembleia
    {
        return $this->findOneBy(['id' => $id, 'assembleia' => $assembleia, 'tenant' => $assembleia->getTenant()]);
    }

    /** @return list<UnidadeDaAssembleia> por bloco e identificação */
    public function listarDaAssembleia(Assembleia $assembleia): array
    {
        /** @var list<UnidadeDaAssembleia> $unidades */
        $unidades = $this->daAssembleia($assembleia)->getQuery()->getResult();

        return $unidades;
    }

    /**
     * As unidades que votaram em pelo menos uma pauta que vale (nem retirada nem cancelada), uma vez cada, por bloco e
     * identificação: a lista de presença. Só se participou; nada sobre a hora nem sobre o voto.
     *
     * @return list<UnidadeDaAssembleia>
     */
    public function listarQueVotaram(Assembleia $assembleia): array
    {
        /** @var list<UnidadeDaAssembleia> $unidades */
        $unidades = $this->daAssembleia($assembleia)
            ->andWhere(self::VOTOU_EM_PAUTA_QUE_VALE)
            ->getQuery()
            ->getResult();

        return $unidades;
    }

    /**
     * As unidades presentes, por bloco e identificação: as que votaram ({@see listarQueVotaram()}) e as que só usaram a
     * cédula durante a assembleia (spec voto-presenca-1612). Assembleia sem presença registrada devolve quem votou.
     *
     * @return list<UnidadeDaAssembleia>
     */
    public function listarPresentes(Assembleia $assembleia): array
    {
        /** @var list<UnidadeDaAssembleia> $unidades */
        $unidades = $this->daAssembleia($assembleia)
            ->andWhere('u.presenteEm IS NOT NULL OR ' . self::VOTOU_EM_PAUTA_QUE_VALE)
            ->getQuery()
            ->getResult();

        return $unidades;
    }

    /**
     * Próximo lote de "Enviar links por e-mail": unidade apta que tem e-mail e ainda não recebeu o link atual (a inapta
     * não vota e não recebe link).
     *
     * @return list<UnidadeDaAssembleia>
     */
    public function listarParaEnvioDoLink(Assembleia $assembleia, int $limite = 25): array
    {
        /** @var list<UnidadeDaAssembleia> $unidades */
        $unidades = $this->semLinkEnviado($this->daAssembleia($assembleia))
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult();

        return $unidades;
    }

    /**
     * Os ids de todas as unidades do envio por e-mail ("Enviar links por e-mail" enfileira uma mensagem por id): as
     * mesmas do {@see listarParaEnvioDoLink()}, sem limite e sem carregar a entidade.
     *
     * @return list<int>
     */
    public function idsParaEnvioDoLink(Assembleia $assembleia): array
    {
        /** @var list<array{id: int|string}> $linhas */
        $linhas = $this->semLinkEnviado($this->daAssembleia($assembleia))
            ->select('u.id AS id')
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $linha): int => (int) $linha['id'], $linhas);
    }

    /**
     * A unidade do escritório, relida do banco (sem trava: o envio ao servidor de e-mail nunca segura transação nem linha).
     * O escritório vem da mensagem da fila (o worker não tem usuário nem filtro): a linha de outro escritório não aparece.
     */
    public function buscarParaEnvio(int $id, int $tenantId): ?UnidadeDaAssembleia
    {
        $unidade = $this->findOneBy(['id' => $id, 'tenant' => $tenantId]);
        if (null !== $unidade) {
            $this->getEntityManager()->refresh($unidade);
        }

        return $unidade;
    }

    /**
     * Grava "link enviado em" SÓ se a unidade ainda tem a semente com que o e-mail foi montado (um "Gerar novo link" no
     * meio troca a semente e este UPDATE não pega) E o mesmo e-mail para onde ele foi (corrigir o e-mail no meio também
     * não marca: o endereço novo ainda não recebeu). Com `$soSeNaoEnviada`, também exige que ninguém tenha marcado antes
     * (o envio da fila); o "Reenviar" passa false, porque a marca anterior pode existir. Devolve false com zero linhas:
     * houve link novo, e-mail corrigido ou outro envio no meio, e a unidade não é marcada.
     */
    public function marcarEnvioDoLink(int $id, int $tenantId, string $semente, ?string $email, \DateTimeImmutable $agora, bool $soSeNaoEnviada): bool
    {
        $sql = 'UPDATE voto.assembleia_unidade SET link_enviado_em = :agora WHERE id = :id AND tenant_id = :tenant AND semente = :semente AND email = :email'
            . ($soSeNaoEnviada ? ' AND link_enviado_em IS NULL' : '');

        return 1 === $this->getEntityManager()->getConnection()->executeStatement(
            $sql,
            ['agora' => $agora->format('Y-m-d H:i:s'), 'id' => $id, 'tenant' => $tenantId, 'semente' => $semente, 'email' => $email],
        );
    }

    /**
     * "Gerar novo link" ou e-mail trocado: depois de gravar, zera a marca que um envio do link antigo (ou ao e-mail antigo)
     * possa ter deixado, e com ela a abertura do link, que só vale para o convite vigente.
     */
    public function zerarMarcaDoEnvio(int $id, int $tenantId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE voto.assembleia_unidade SET link_enviado_em = NULL, link_aberto_em = NULL WHERE id = :id AND tenant_id = :tenant',
            ['id' => $id, 'tenant' => $tenantId],
        );
    }

    /**
     * Os ids de todas as unidades da assembleia (para o andamento ler o histórico pelo índice de entidade).
     *
     * @return list<string>
     */
    public function idsDaAssembleia(Assembleia $assembleia): array
    {
        return array_map('strval', $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM voto.assembleia_unidade WHERE assembleia_id = :assembleia AND tenant_id = :tenant',
            ['assembleia' => $assembleia->getId(), 'tenant' => $assembleia->getTenant()->getId()],
        ));
    }

    /**
     * Quantas destas unidades da assembleia tiveram o link enviado desde a hora dada (o "saíram" do andamento).
     *
     * @param list<string> $ids
     */
    public function contarEnviadasDesde(Assembleia $assembleia, \DateTimeImmutable $desde, array $ids): int
    {
        if ([] === $ids) {
            return 0;
        }

        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM voto.assembleia_unidade WHERE assembleia_id = :assembleia AND tenant_id = :tenant AND link_enviado_em >= :desde AND id IN (:ids)',
            ['assembleia' => $assembleia->getId(), 'tenant' => $assembleia->getTenant()->getId(), 'desde' => $desde->format('Y-m-d H:i:s'), 'ids' => array_map(intval(...), $ids)],
            ['ids' => ArrayParameterType::INTEGER],
        );
    }

    /** O "faltam N" do envio por e-mail (só aptas). */
    public function contarParaEnvioDoLink(Assembleia $assembleia): int
    {
        return (int) $this->semLinkEnviado($this->daAssembleia($assembleia))
            ->select('COUNT(u.id)')
            ->resetDQLPart('orderBy')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Soma do peso apto e número de unidades aptas da assembleia (base do quórum e da apuração). Peso com 6 casas, em
     * string: a soma das frações das aptas quando o peso é a fração ideal; o número de aptas quando é uma unidade, um
     * voto.
     *
     * Com `$grupos` (os grupos aptos de uma pauta), só entram as unidades de bloco igual a um deles, sem distinguir
     * caixa nem espaços das pontas; vazio = todas. Com `$ateVersao`, só entra quem já estava na lista nessa versão. Para os
     * números de uma pauta, use {@see totaisAptosDaPauta()}.
     *
     * @param list<string> $grupos
     *
     * @return array{pesoApto: string, unidadesAptas: int}
     */
    public function totaisAptos(Assembleia $assembleia, array $grupos = [], ?int $ateVersao = null): array
    {
        $parametros = ['assembleia' => $assembleia->getId(), 'tenant' => $assembleia->getTenant()->getId()];
        $tipos = [];
        $filtroDeGrupos = '';
        if ([] !== $grupos) {
            $filtroDeGrupos = ' AND LOWER(BTRIM(bloco, E\' \\t\\r\\n\')) IN (:grupos)';
            $parametros['grupos'] = array_map(static fn (string $g): string => mb_strtolower(trim($g, PautaDaAssembleia::ESPACOS)), $grupos);
            $tipos['grupos'] = ArrayParameterType::STRING;
        }
        $filtroDeVersao = '';
        if (null !== $ateVersao) {
            $filtroDeVersao = ' AND versao_da_lista <= :versao';
            $parametros['versao'] = $ateVersao;
        }
        $linha = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT COUNT(*) AS unidades, COALESCE(SUM(fracao), 0) AS fracoes
               FROM voto.assembleia_unidade
              WHERE assembleia_id = :assembleia AND tenant_id = :tenant AND apta = TRUE' . $filtroDeGrupos . $filtroDeVersao,
            $parametros,
            $tipos,
        );
        $unidades = (int) ($linha['unidades'] ?? 0);
        $peso = PesoDoVoto::Unidade === $assembleia->getPeso() ? (string) $unidades : (string) ($linha['fracoes'] ?? '0');

        return ['pesoApto' => bcadd($peso, '0', 6), 'unidadesAptas' => $unidades];
    }

    /**
     * Os aptos DESTA pauta: só os grupos dela e só quem já estava na lista quando ela encerrou (a regra de
     * {@see PautaDaAssembleia::aceitaUnidade()}). É o denominador do quórum e dos percentuais.
     *
     * @return array{pesoApto: string, unidadesAptas: int}
     */
    public function totaisAptosDaPauta(PautaDaAssembleia $pauta): array
    {
        return $this->totaisAptos($pauta->getAssembleia(), $pauta->getGrupos(), $pauta->getVersaoDaLista());
    }

    /** A versão atual da lista: 1 sem nenhuma inclusão depois da abertura. Para gravar, leia com as pautas travadas. */
    public function versaoAtualDaLista(Assembleia $assembleia): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COALESCE(MAX(versao_da_lista), 1) FROM voto.assembleia_unidade WHERE assembleia_id = :assembleia AND tenant_id = :tenant',
            ['assembleia' => $assembleia->getId(), 'tenant' => $assembleia->getTenant()->getId()],
        );
    }

    /**
     * Soma das frações da lista inteira (aptas e não aptas), 6 casas em string; null se nenhuma unidade tem fração.
     * Base do aviso "a soma não fecha 1 nem 100%".
     */
    public function somarFracoes(Assembleia $assembleia): ?string
    {
        $soma = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT SUM(fracao) FROM voto.assembleia_unidade WHERE assembleia_id = :assembleia AND tenant_id = :tenant',
            ['assembleia' => $assembleia->getId(), 'tenant' => $assembleia->getTenant()->getId()],
        );

        return null === $soma || false === $soma ? null : bcadd((string) $soma, '0', 6);
    }

    private function buscarPeloHash(string $tokenHash): ?UnidadeDaAssembleia
    {
        /** @var UnidadeDaAssembleia|null $unidade */
        $unidade = $this->createQueryBuilder('u')
            ->addSelect('a')
            ->innerJoin('u.assembleia', 'a')
            ->andWhere('u.tokenHash = :hash')
            ->setParameter('hash', $tokenHash)
            ->getQuery()
            ->getOneOrNullResult();

        return $unidade;
    }

    private function daAssembleia(Assembleia $assembleia): QueryBuilder
    {
        return $this->createQueryBuilder('u')
            ->andWhere('u.assembleia = :assembleia')
            ->andWhere('u.tenant = :tenant')
            ->setParameter('assembleia', $assembleia)
            ->setParameter('tenant', $assembleia->getTenant())
            ->orderBy('u.bloco', 'ASC')
            ->addOrderBy('u.identificacao', 'ASC')
            ->addOrderBy('u.id', 'ASC');
    }

    /**
     * Não enumera moradores: só encontra uma correspondência completa, apta e com e-mail cadastrado. Com CPF no input, o
     * critério é nome e CPF exato (a unidade e o bloco só entram se a pessoa escolheu uma de várias); sem CPF, nome, unidade e bloco, como sempre foi.
     */
    public function localizarParaCodigo(Assembleia $assembleia, \App\Voto\DTO\SolicitarCodigoDaAssembleiaInput $input): ?UnidadeDaAssembleia
    {
        $qb = $this->createQueryBuilder('u')
            ->andWhere('u.assembleia = :assembleia AND u.tenant = :tenant AND u.apta = true')
            ->andWhere('LOWER(TRIM(u.responsavel)) = :nome AND LOWER(TRIM(u.email)) = :email')
            ->setParameter('assembleia', $assembleia)->setParameter('tenant', $assembleia->getTenant())
            ->setParameter('nome', mb_strtolower(trim($input->nome)))->setParameter('email', mb_strtolower(trim($input->email)));
        if ($input->porCpf()) {
            $qb->andWhere('u.cpf = :cpf')->setParameter('cpf', $input->cpf);
            if (null !== $input->escolhaUnidade) {
                // Dono de mais de uma unidade: o código é da unidade escolhida (identificação e bloco).
                $qb->andWhere('LOWER(TRIM(u.identificacao)) = :escolhaUnidade AND LOWER(TRIM(u.bloco)) = :escolhaBloco')
                    ->setParameter('escolhaUnidade', mb_strtolower(trim($input->escolhaUnidade)))
                    ->setParameter('escolhaBloco', mb_strtolower(trim((string) $input->escolhaBloco)));
            }
        } else {
            $qb->andWhere('LOWER(TRIM(u.identificacao)) = :unidade AND LOWER(TRIM(u.bloco)) = :bloco')
                ->setParameter('unidade', mb_strtolower(trim($input->unidade)))->setParameter('bloco', mb_strtolower(trim($input->bloco)));
        }
        $linhas = $qb->setMaxResults(2)->getQuery()->getResult();

        return \count($linhas) === 1 ? $linhas[0] : null;
    }

    /**
     * Para o passo 2 do portal: as unidades aptas que casam com nome e CPF (sem o e-mail), em ordem de bloco e unidade. Quem
     * é dono de mais de uma aparece com todas e escolhe uma. O controller só a chama com o limitador do portal já consumido.
     *
     * @return list<UnidadeDaAssembleia>
     */
    public function localizarPorNomeECpf(Assembleia $assembleia, string $nome, string $cpf): array
    {
        return array_values($this->createQueryBuilder('u')
            ->andWhere('u.assembleia = :assembleia AND u.tenant = :tenant AND u.apta = true')
            ->andWhere('LOWER(TRIM(u.responsavel)) = :nome AND u.cpf = :cpf')
            ->setParameter('assembleia', $assembleia)->setParameter('tenant', $assembleia->getTenant())
            ->setParameter('nome', mb_strtolower(trim($nome)))->setParameter('cpf', $cpf)
            ->orderBy('u.bloco', 'ASC')->addOrderBy('u.identificacao', 'ASC')->addOrderBy('u.id', 'ASC')
            ->getQuery()->getResult());
    }

    /**
     * Unidades aptas com e sem CPF. O portal pede CPF só quando TODAS as aptas têm (com > 0 e sem = 0): numa lista
     * mista, quem está sem CPF ficaria sem entrar, então o portal segue no modo antigo e a tela de unidades avisa.
     *
     * @return array{com: int, sem: int}
     */
    public function contarAptasPorCpf(Assembleia $assembleia): array
    {
        /** @var array{com: int|string|null, sem: int|string|null} $linha */
        $linha = $this->createQueryBuilder('u')
            ->select('COUNT(u.cpf) AS com', 'SUM(CASE WHEN u.cpf IS NULL THEN 1 ELSE 0 END) AS sem')
            ->andWhere('u.assembleia = :assembleia AND u.tenant = :tenant AND u.apta = true')
            ->setParameter('assembleia', $assembleia)->setParameter('tenant', $assembleia->getTenant())
            ->getQuery()->getSingleResult();

        return ['com' => (int) $linha['com'], 'sem' => (int) $linha['sem']];
    }

    /** Quantas unidades da assembleia ainda têm a marca "Corrigir" (CPF ou e-mail inválido que veio na importação). */
    public function contarParaCorrigir(Assembleia $assembleia): int
    {
        return (int) $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->andWhere('u.assembleia = :assembleia AND u.tenant = :tenant AND u.marcaCorrigir IS NOT NULL')
            ->setParameter('assembleia', $assembleia)->setParameter('tenant', $assembleia->getTenant())
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * Unidades com a marca "Corrigir" de várias assembleias do escritório, numa consulta só (o painel).
     *
     * @param list<int> $assembleiaIds
     *
     * @return array<int, int> assembleia => quantas (só as que têm alguma)
     */
    public function contarParaCorrigirPorAssembleia(Tenant $tenant, array $assembleiaIds): array
    {
        if ([] === $assembleiaIds) {
            return [];
        }
        /** @var list<array{id: int|string, total: int|string}> $linhas */
        $linhas = $this->createQueryBuilder('u')
            ->select('IDENTITY(u.assembleia) AS id', 'COUNT(u.id) AS total')
            ->andWhere('u.tenant = :tenant AND u.assembleia IN (:ids) AND u.marcaCorrigir IS NOT NULL')
            ->setParameter('tenant', $tenant)->setParameter('ids', $assembleiaIds)
            ->groupBy('u.assembleia')
            ->getQuery()->getArrayResult();

        return array_column(array_map(static fn (array $l): array => [(int) $l['id'], (int) $l['total']], $linhas), 1, 0);
    }

    /** O portal identifica o eleitor por nome e CPF: todas as unidades aptas têm CPF (ver contarAptasPorCpf). */
    public function portalPedeCpf(Assembleia $assembleia): bool
    {
        $contagem = $this->contarAptasPorCpf($assembleia);

        return $contagem['com'] > 0 && 0 === $contagem['sem'];
    }

    /** A trava serializa tentativas simultâneas e pedidos, inclusive com a purga da unidade. */
    public function buscarDaAssembleiaTravada(int $id, Assembleia $assembleia): ?UnidadeDaAssembleia
    {
        $unidade = $this->buscarDaAssembleia($id, $assembleia);
        if ($unidade !== null) {
            $this->getEntityManager()->refresh($unidade, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
        }

        return $unidade;
    }

    private function semLinkEnviado(QueryBuilder $qb): QueryBuilder
    {
        return $qb->andWhere('u.apta = true')
            ->andWhere('u.email IS NOT NULL')
            ->andWhere("u.email <> ''")
            ->andWhere('u.linkEnviadoEm IS NULL');
    }
}
