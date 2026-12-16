<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\MotivoDaFalhaDoEnvio;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Histórico do envio dos links no `audit_log` (precedente: `voto_audoc`, {@see \App\Voto\UseCase\RegistrarAuditoriaDaRelacaoDeVotantesUseCase}).
 * Uma linha por tentativa: hora (a do log), unidade (id), quem pediu, modo e resultado. SIGILO: só ids e palavras fixas;
 * nunca nome, e-mail, CPF, telefone, link nem token da unidade. O e-mail de quem pediu (o gestor) segue o precedente.
 *
 * É também a fonte do andamento mostrado na tela ({@see andamento()}) e da situação de cada unidade ({@see SituacaoDoEnvioPorUnidade}):
 * nenhuma tabela nem coluna a mais.
 *
 * Só persiste; quem chama faz o flush.
 */
final class HistoricoDoEnvioDeLinks
{
    public const ACAO = 'voto_envlk';
    public const EVENTO = 'Envio do link da unidade';

    public const MODO_TODOS = 'todos';
    public const MODO_REENVIO = 'reenvio';
    public const MODO_NOVO_LINK = 'novo_link';
    public const MODO_EMAIL_TROCADO = 'email_trocado';

    public const SOLICITADO = 'solicitado';
    public const ENVIADO = 'enviado';
    /** Falha do servidor de e-mail: a fila tenta de novo. */
    public const FALHOU = 'falhou';
    /** Acabaram as tentativas da fila. */
    public const DESISTIU = 'desistiu';
    /** Endereço recusado: não tenta de novo. */
    public const RECUSADO = 'recusado';
    /** A unidade não estava mais no caso de receber (saiu, ficou inapta, sem e-mail, marcada). */
    public const IGNORADA = 'ignorada';
    public const NOVO_LINK = 'novo_link';
    /** O e-mail da unidade mudou: o que saiu antes foi para outro endereço. Só o fato, nunca o endereço. */
    public const EMAIL_TROCADO = 'email_trocado';

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * O gestor pediu o envio em fila: a linha que abre a rodada e diz quantas unidades foram para a fila, e quais (ids).
     *
     * @param list<int> $unidadeIds
     */
    public function solicitou(int $tenantId, Assembleia $assembleia, ?User $ator, array $unidadeIds): AuditLog
    {
        return $this->gravar($tenantId, Assembleia::class, (int) $assembleia->getId(), (int) $assembleia->getId(), $ator?->getId(), $ator?->getEmail(), [
            'modo' => self::MODO_TODOS, 'resultado' => self::SOLICITADO, 'total' => \count($unidadeIds), 'unidades' => $unidadeIds,
        ]);
    }

    /** O despacho parou no meio: o pedido passa a valer só pelo que de fato entrou na fila. Quem chama faz o flush. */
    public function fecharRodadaCom(AuditLog $pedido, int $total): void
    {
        $dados = $pedido->getChanges() ?? [];
        $pedido->setChanges(['total' => $total, 'unidades' => \array_slice($dados['unidades'] ?? [], 0, $total)] + $dados);
    }

    public function registrar(UnidadeDaAssembleia $unidade, string $modo, string $resultado, ?User $ator, ?MotivoDaFalhaDoEnvio $motivo = null): void
    {
        $this->registrarPorId($unidade->getTenant()->getId() ?? 0, (int) $unidade->getAssembleia()->getId(), (int) $unidade->getId(), $modo, $resultado, $ator?->getId(), $ator?->getEmail(), $motivo);
    }

    public function registrarPorId(int $tenantId, int $assembleiaId, int $unidadeId, string $modo, string $resultado, ?int $atorId, ?string $atorEmail = null, ?MotivoDaFalhaDoEnvio $motivo = null): void
    {
        $this->gravar($tenantId, UnidadeDaAssembleia::class, $unidadeId, $assembleiaId, $atorId, $atorEmail, ['modo' => $modo, 'resultado' => $resultado, 'unidade_id' => $unidadeId]
            + (null === $motivo ? [] : ['motivo' => $motivo->value]));
    }

    /** O e-mail de quem pediu o envio, a partir do id que viaja na fila. */
    public function emailDe(?int $userId): ?string
    {
        return null === $userId ? null : $this->em->find(User::class, $userId)?->getEmail();
    }

    /**
     * A última rodada da assembleia: o id da linha do pedido, quantas unidades foram para a fila, a hora e quais foram
     * (null nas rodadas gravadas antes de o histórico guardar os ids).
     *
     * @return array{marco: int, total: int, quando: \DateTimeImmutable, unidades: list<int>|null}|null
     */
    public function ultimaRodada(int $tenantId, int $assembleiaId): ?array
    {
        $linha = $this->em->getConnection()->fetchAssociative(
            "SELECT id, (changes::jsonb->>'total')::int AS total, created_at, changes::jsonb->'unidades' AS unidades FROM audit_log
                WHERE action = :acao AND tenant_id = :tenant AND entity_class = :classe AND entity_id = :id
                    AND changes::jsonb->>'resultado' = :resultado
                ORDER BY id DESC LIMIT 1",
            ['acao' => self::ACAO, 'tenant' => $tenantId, 'classe' => Assembleia::class, 'id' => (string) $assembleiaId, 'resultado' => self::SOLICITADO],
        );

        return false === $linha ? null : ['marco' => (int) $linha['id'], 'total' => (int) $linha['total'], 'quando' => new \DateTimeImmutable((string) $linha['created_at']), 'unidades' => null === $linha['unidades'] ? null : self::ids((string) $linha['unidades'])];
    }

    /**
     * Todas as rodadas da assembleia, da mais antiga para a mais nova, com as unidades que cada uma levou (vazio nas
     * gravadas antes de o histórico guardar os ids).
     *
     * @return list<array{marco: int, quando: \DateTimeImmutable, unidades: list<int>}>
     */
    public function rodadas(int $tenantId, int $assembleiaId): array
    {
        $linhas = $this->em->getConnection()->fetchAllAssociative(
            "SELECT id, created_at, changes::jsonb->'unidades' AS unidades FROM audit_log
                WHERE action = :acao AND tenant_id = :tenant AND entity_class = :classe AND entity_id = :id
                    AND changes::jsonb->>'resultado' = :resultado
                ORDER BY id",
            ['acao' => self::ACAO, 'tenant' => $tenantId, 'classe' => Assembleia::class, 'id' => (string) $assembleiaId, 'resultado' => self::SOLICITADO],
        );

        return array_map(static fn (array $linha): array => [
            'marco' => (int) $linha['id'],
            'quando' => new \DateTimeImmutable((string) $linha['created_at']),
            'unidades' => self::ids((string) ($linha['unidades'] ?? '[]')),
        ], $linhas);
    }

    /**
     * Todas as linhas das unidades, da mais antiga para a mais nova. Lê pelo índice (entity_class, entity_id), com os ids
     * das unidades da assembleia: nunca varre o log do escritório.
     *
     * @param list<string> $unidadeIds
     *
     * @return list<array{unidade: int, id: int, modo: string, resultado: string, motivo: MotivoDaFalhaDoEnvio|null, quando: \DateTimeImmutable}>
     */
    public function linhasDasUnidades(int $tenantId, array $unidadeIds): array
    {
        if ([] === $unidadeIds) {
            return [];
        }
        $linhas = $this->em->getConnection()->fetchAllAssociative(
            "SELECT id, entity_id, created_at, changes::jsonb->>'modo' AS modo, changes::jsonb->>'resultado' AS resultado, changes::jsonb->>'motivo' AS motivo FROM audit_log
                WHERE entity_class = :classe AND entity_id IN (:ids) AND action = :acao AND tenant_id = :tenant
                ORDER BY id",
            ['acao' => self::ACAO, 'tenant' => $tenantId, 'classe' => UnidadeDaAssembleia::class, 'ids' => $unidadeIds],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $linha): array => [
            'unidade' => (int) $linha['entity_id'],
            'id' => (int) $linha['id'],
            'modo' => (string) $linha['modo'],
            'resultado' => (string) $linha['resultado'],
            'motivo' => MotivoDaFalhaDoEnvio::tryFrom((string) $linha['motivo']),
            'quando' => new \DateTimeImmutable((string) $linha['created_at']),
        ], $linhas);
    }

    /**
     * Quantas unidades da rodada estão em cada resultado, olhando só a ÚLTIMA linha de cada unidade depois do pedido, e a
     * hora da linha mais recente. Lê pelo índice (entity_class, entity_id) e `id > marco`, com os ids das unidades da
     * assembleia: nunca varre o log do escritório.
     *
     * @param list<string> $unidadeIds
     *
     * @return array{resultados: array<string, int>, ultima: \DateTimeImmutable|null}
     */
    public function andamento(int $tenantId, int $marco, array $unidadeIds): array
    {
        if ([] === $unidadeIds) {
            return ['resultados' => [], 'ultima' => null];
        }
        /** @var list<array{resultado: string, total: int|string, ultimo: string}> $linhas */
        $linhas = $this->em->getConnection()->fetchAllAssociative(
            "SELECT ultima.resultado AS resultado, COUNT(*) AS total, MAX(ultima.criado) AS ultimo FROM (
                    SELECT DISTINCT ON (entity_id) changes::jsonb->>'resultado' AS resultado, created_at AS criado FROM audit_log
                        WHERE entity_class = :classe AND entity_id IN (:ids) AND id > :marco AND action = :acao AND tenant_id = :tenant
                        ORDER BY entity_id, id DESC
                ) ultima GROUP BY ultima.resultado",
            ['acao' => self::ACAO, 'tenant' => $tenantId, 'classe' => UnidadeDaAssembleia::class, 'marco' => $marco, 'ids' => $unidadeIds],
            ['marco' => ParameterType::INTEGER, 'ids' => ArrayParameterType::STRING],
        );
        $porResultado = [];
        $ultima = null;
        foreach ($linhas as $linha) {
            $porResultado[$linha['resultado']] = (int) $linha['total'];
            $hora = new \DateTimeImmutable($linha['ultimo']);
            $ultima = null === $ultima || $hora > $ultima ? $hora : $ultima;
        }

        return ['resultados' => $porResultado, 'ultima' => $ultima];
    }

    /** @return list<int> */
    private static function ids(string $json): array
    {
        $ids = json_decode($json, true);

        return \is_array($ids) ? array_values(array_map(intval(...), $ids)) : [];
    }

    /** @param array<string, mixed> $dados */
    private function gravar(int $tenantId, string $classe, int $entidadeId, int $assembleiaId, ?int $atorId, ?string $atorEmail, array $dados): AuditLog
    {
        $log = (new AuditLog())
            ->setAction(self::ACAO)
            ->setEntityClass($classe)
            ->setEntityId((string) $entidadeId)
            ->setTenantId($tenantId)
            ->setActorUserId($atorId)
            ->setActorEmail($atorEmail)
            ->setChanges(['evento' => self::EVENTO, 'assembleia_id' => $assembleiaId] + $dados);
        $this->em->persist($log);

        return $log;
    }
}
