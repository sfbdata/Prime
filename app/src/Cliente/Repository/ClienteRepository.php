<?php

namespace App\Cliente\Repository;

use App\Cliente\Entity\Cliente;
use App\Cliente\Entity\ClientePF;
use App\Cliente\Entity\ClientePJ;
use App\Entity\Tenant\Tenant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Cliente>
 */
class ClienteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Cliente::class);
    }

    public function save(Cliente $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Cliente $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * @param array<string, mixed> $filters
     * @return Cliente[]
     */
    public function findByFilters(array $filters): array
    {
        $qb = $this->createQueryBuilder('c');

        if (!empty($filters['tipo'])) {
            if ($filters['tipo'] === 'PF') {
                $qb->andWhere('c INSTANCE OF App\Cliente\Entity\ClientePF');
            } elseif ($filters['tipo'] === 'PJ') {
                $qb->andWhere('c INSTANCE OF App\Cliente\Entity\ClientePJ');
            }
        }

        if (!empty($filters['celular'])) {
            $qb->andWhere('c.telefoneCelular LIKE :celular')
               ->setParameter('celular', '%' . $filters['celular'] . '%');
        }

        $results = $qb->orderBy('c.id', 'DESC')->getQuery()->getResult();

        // Filtrar por nome (nomeCompleto para PF, razaoSocial para PJ)
        if (!empty($filters['nome'])) {
            $nome = mb_strtolower($filters['nome']);
            $results = array_filter($results, function ($cliente) use ($nome) {
                if ($cliente instanceof ClientePF) {
                    return str_contains(mb_strtolower($cliente->getNomeCompleto()), $nome);
                } else {
                    return str_contains(mb_strtolower($cliente->getRazaoSocial()), $nome);
                }
            });
        }

        // Filtrar por documento (cpf para PF, cnpj para PJ)
        if (!empty($filters['documento'])) {
            $documento = $filters['documento'];
            // O CNPJ com letras (formato novo) casa com o termo em maiúsculas e sem pontuação.
            $doc = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $documento));
            $results = array_filter($results, function ($cliente) use ($documento, $doc) {
                if ($cliente instanceof ClientePF) {
                    return str_contains($cliente->getCpf(), $documento);
                } else {
                    return str_contains($cliente->getCnpj(), $documento)
                        || ($doc !== '' && str_contains(strtoupper($cliente->getCnpj()), $doc));
                }
            });
        }

        return array_values($results);
    }

    /**
     * Opções (nome de exibição => id) dos clientes do tenant, ordenadas por nome, para popular o
     * ChoiceType de credor ao criar uma Carteira de Cobrança (Cobranças 8B). Tenant SEMPRE explícito
     * (isolamento multi-tenant). Como o nome vem de subtipos distintos (PF: nomeCompleto, PJ:
     * razaoSocial) via `getNomeExibicao()`, hidratam-se as entidades e o mapa é montado em PHP.
     *
     * @return array<string, int>
     */
    public function opcoesDoTenant(Tenant $tenant): array
    {
        $clientes = $this->findBy(['tenant' => $tenant]);

        $opcoes = [];
        foreach ($clientes as $cliente) {
            $id = $cliente->getId();
            if ($id !== null) {
                $opcoes[$cliente->getNomeExibicao()] = $id;
            }
        }

        uksort($opcoes, static fn (string $a, string $b): int => strcasecmp($a, $b));

        return $opcoes;
    }

    /**
     * @return array<string, string>
     */
    public function findAllNomes(): array
    {
        $clientes = $this->findAll();
        $nomes = [];
        foreach ($clientes as $cliente) {
            if ($cliente instanceof ClientePF) {
                $nomes[$cliente->getNomeCompleto()] = $cliente->getNomeCompleto();
            } else {
                $nomes[$cliente->getRazaoSocial()] = $cliente->getRazaoSocial();
            }
        }
        return $nomes;
    }

    /**
     * @return array<string, string>
     */
    public function findAllDocumentos(): array
    {
        $clientes = $this->findAll();
        $documentos = [];
        foreach ($clientes as $cliente) {
            if ($cliente instanceof ClientePF) {
                $doc = $cliente->getCpf();
                if ($doc) {
                    $documentos[$doc] = $doc;
                }
            } else {
                $doc = $cliente->getCnpj();
                if ($doc) {
                    $documentos[$doc] = $doc;
                }
            }
        }
        return $documentos;
    }

    /**
     * @return array<string, string>
     */
    public function findAllCelulares(): array
    {
        $clientes = $this->findAll();
        $celulares = [];
        foreach ($clientes as $cliente) {
            $celular = $cliente->getTelefoneCelular();
            if ($celular) {
                $celulares[$celular] = $celular;
            }
        }
        return $celulares;
    }

    /** Nome comparável no SQL: sem acento, sem caixa, pontuação vira espaço, espaços únicos (como {@see \App\Cliente\Service\NomeNormalizado}). */
    private const NOME_NORMALIZADO_SQL = "trim(regexp_replace(lower(unaccent(%s)), '[^a-z0-9]+', ' ', 'g'))";

    /**
     * O mesmo {@see \App\Cliente\Service\NomeNormalizado::de()}, letra por letra: tira os sinais de acento da forma
     * decomposta em vez de usar `unaccent`, que também troca o que não é acento ("º" por "o", "ø" por "o", "ß" por "ss").
     */
    private const NOME_COMPARAVEL_SQL = "btrim(regexp_replace(lower(regexp_replace(normalize(%s, NFD), '[\\u0300-\\u036F\\u1AB0-\\u1ABD\\u1DC0-\\u1DFF\\u20D0-\\u20DC\\uFE20-\\uFE2F]+', '', 'g')), '[^a-z0-9]+', ' ', 'g'))";

    /**
     * Os clientes DESTE escritório cujo nome comparável contém o trecho, com a posição dele no nome, filtrados no banco e
     * sem montar entidade (a Nova Pasta pergunta a cada tecla). Sem permissão aplicada: quem chama filtra.
     * Tenant explícito: não depende do TenantFilter.
     *
     * @param string $trecho já comparável ({@see \App\Cliente\Service\NomeNormalizado::de()})
     *
     * @return list<array{id: int, nome: string, posicao: int}> em ordem de posição; `nome` é o comparável
     */
    public function idsPeloTrechoDoNome(string $trecho, Tenant $tenant): array
    {
        if ($trecho === '') {
            return [];
        }
        $sql = sprintf(
            'SELECT n.id, n.nome, position(:trecho IN n.nome) AS posicao FROM ('
            . ' SELECT c.id, %s AS nome FROM cliente c LEFT JOIN cliente_pf pf ON pf.id = c.id LEFT JOIN cliente_pj pj ON pj.id = c.id'
            . ' WHERE c.tenant_id = :tenant OFFSET 0) n WHERE position(:trecho IN n.nome) > 0 ORDER BY posicao, n.nome, n.id',
            sprintf(self::NOME_COMPARAVEL_SQL, 'COALESCE(pf.nome_completo, pj.razao_social)'),
        );
        $linhas = $this->getEntityManager()->getConnection()->fetchAllAssociative($sql, ['trecho' => $trecho, 'tenant' => $tenant->getId()]);

        return array_map(static fn (array $l): array => ['id' => (int) $l['id'], 'nome' => (string) $l['nome'], 'posicao' => (int) $l['posicao']], $linhas);
    }

    /**
     * Inteligência cadastral (F-A): quantos OUTROS clientes do mesmo tipo (PF ou PJ), DESTE escritório, têm o nome
     * normalizado igual ao do cliente e documento (em dígitos) diferente: os homônimos. Contado no banco, sem teto.
     * Tenant explícito: não depende do TenantFilter.
     */
    public function contarHomonimos(Cliente $cliente, Tenant $tenant, string $digitos): int
    {
        [$tabela, $colNome, $colDoc] = self::colunasDoTipo($cliente);
        $sql = sprintf(
            "SELECT COUNT(*) FROM cliente c JOIN %s x ON x.id = c.id WHERE c.tenant_id = :tenant AND c.id <> :id AND %s = %s AND %s <> :digitos",
            $tabela,
            sprintf(self::NOME_NORMALIZADO_SQL, 'x.' . $colNome),
            sprintf(self::NOME_NORMALIZADO_SQL, ':nome'),
            self::documentoSemMascaraSql($cliente, 'x.' . $colDoc),
        );

        return (int) $this->getEntityManager()->getConnection()->fetchOne($sql, [
            'tenant' => $tenant->getId(), 'id' => (int) $cliente->getId(), 'nome' => $cliente->getNomeExibicao(), 'digitos' => $digitos,
        ]);
    }

    /**
     * Os OUTROS clientes do mesmo tipo, DESTE escritório, com o mesmo documento em dígitos (o banco guarda com e sem
     * máscara). Quem chama separa os de nome diferente.
     *
     * @return list<array{id: int, nome: string, documento: string}>
     */
    public function comOMesmoDocumento(Cliente $cliente, Tenant $tenant, string $digitos): array
    {
        [$tabela, $colNome, $colDoc] = self::colunasDoTipo($cliente);
        $condicao = self::documentoSemMascaraSql($cliente, 'x.' . $colDoc) . ' = :digitos';

        return $this->outrosDoEscritorio($cliente, $tenant, $tabela, $colNome, $colDoc, $condicao, ['digitos' => $digitos]);
    }

    /**
     * @param array<string, string> $parametros
     *
     * @return list<array{id: int, nome: string, documento: string}>
     */
    private function outrosDoEscritorio(Cliente $cliente, Tenant $tenant, string $tabela, string $colNome, string $colDoc, string $condicao, array $parametros): array
    {
        $sql = sprintf(
            'SELECT c.id, x.%s AS nome, x.%s AS documento FROM cliente c JOIN %s x ON x.id = c.id'
            . ' WHERE c.tenant_id = :tenant AND c.id <> :id AND %s ORDER BY c.id ASC LIMIT 50',
            $colNome, $colDoc, $tabela, $condicao,
        );
        $linhas = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            $sql,
            ['tenant' => $tenant->getId(), 'id' => (int) $cliente->getId()] + $parametros,
        );

        return array_map(static fn (array $l): array => ['id' => (int) $l['id'], 'nome' => (string) $l['nome'], 'documento' => (string) $l['documento']], $linhas);
    }

    /**
     * A coluna do documento sem máscara, como o PHP compara. CPF: só os dígitos. CNPJ: letras e números em maiúsculas,
     * porque o CNPJ novo tem letras ({@see \App\Shared\Service\DigitoVerificador::cnpjSemMascara()}).
     */
    private static function documentoSemMascaraSql(Cliente $cliente, string $coluna): string
    {
        return $cliente instanceof ClientePJ
            ? sprintf("upper(regexp_replace(%s, '[^0-9A-Za-z]', '', 'g'))", $coluna)
            : sprintf("regexp_replace(%s, '\\D', '', 'g')", $coluna);
    }

    /** @return array{0: string, 1: string, 2: string} tabela, coluna do nome, coluna do documento */
    private static function colunasDoTipo(Cliente $cliente): array
    {
        return $cliente instanceof ClientePJ ? ['cliente_pj', 'razao_social', 'cnpj'] : ['cliente_pf', 'nome_completo', 'cpf'];
    }
}
