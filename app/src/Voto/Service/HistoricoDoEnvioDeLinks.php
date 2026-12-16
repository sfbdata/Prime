<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Histórico do envio dos links no `audit_log` (precedente: `voto_audoc`, {@see \App\Voto\UseCase\RegistrarAuditoriaDaRelacaoDeVotantesUseCase}).
 * Uma linha por tentativa: hora (a do log), unidade (id), quem pediu, modo e resultado. SIGILO: só ids e palavras fixas;
 * nunca nome, e-mail, CPF, telefone, link nem token da unidade. O e-mail de quem pediu (o gestor) segue o precedente.
 *
 * É também a fonte do andamento mostrado na tela ({@see andamento()}): nenhuma tabela nem coluna a mais.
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

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** O gestor pediu "enviar a todos": a linha que abre a rodada e diz quantas unidades foram para a fila. */
    public function solicitou(int $tenantId, Assembleia $assembleia, ?User $ator, int $total): void
    {
        $this->gravar($tenantId, Assembleia::class, (int) $assembleia->getId(), (int) $assembleia->getId(), $ator?->getId(), $ator?->getEmail(), [
            'modo' => self::MODO_TODOS, 'resultado' => self::SOLICITADO, 'total' => $total,
        ]);
    }

    public function registrar(UnidadeDaAssembleia $unidade, string $modo, string $resultado, ?User $ator): void
    {
        $this->registrarPorId($unidade->getTenant()->getId() ?? 0, (int) $unidade->getAssembleia()->getId(), (int) $unidade->getId(), $modo, $resultado, $ator?->getId(), $ator?->getEmail());
    }

    public function registrarPorId(int $tenantId, int $assembleiaId, int $unidadeId, string $modo, string $resultado, ?int $atorId, ?string $atorEmail = null): void
    {
        $this->gravar($tenantId, UnidadeDaAssembleia::class, $unidadeId, $assembleiaId, $atorId, $atorEmail, ['modo' => $modo, 'resultado' => $resultado, 'unidade_id' => $unidadeId]);
    }

    /** O e-mail de quem pediu o envio, a partir do id que viaja na fila. */
    public function emailDe(?int $userId): ?string
    {
        return null === $userId ? null : $this->em->find(User::class, $userId)?->getEmail();
    }

    /**
     * A última rodada "enviar a todos" da assembleia: o id da linha do pedido e quantas unidades foram para a fila.
     *
     * @return array{marco: int, total: int}|null
     */
    public function ultimaRodada(int $tenantId, int $assembleiaId): ?array
    {
        $linha = $this->em->getConnection()->fetchAssociative(
            "SELECT id, (changes::jsonb->>'total')::int AS total FROM audit_log
                WHERE action = :acao AND tenant_id = :tenant AND entity_class = :classe AND entity_id = :id
                    AND changes::jsonb->>'resultado' = :resultado
                ORDER BY id DESC LIMIT 1",
            ['acao' => self::ACAO, 'tenant' => $tenantId, 'classe' => Assembleia::class, 'id' => (string) $assembleiaId, 'resultado' => self::SOLICITADO],
        );

        return false === $linha ? null : ['marco' => (int) $linha['id'], 'total' => (int) $linha['total']];
    }

    /**
     * Quantas unidades da rodada estão em cada resultado, olhando só a ÚLTIMA linha de cada unidade depois do pedido.
     *
     * @return array<string, int> resultado => unidades
     */
    public function andamento(int $tenantId, int $assembleiaId, int $marco): array
    {
        /** @var list<array{resultado: string, total: int|string}> $linhas */
        $linhas = $this->em->getConnection()->fetchAllAssociative(
            "SELECT ultima.resultado AS resultado, COUNT(*) AS total FROM (
                    SELECT DISTINCT ON (entity_id) changes::jsonb->>'resultado' AS resultado FROM audit_log
                        WHERE action = :acao AND tenant_id = :tenant AND entity_class = :classe AND id > :marco
                            AND changes::jsonb->>'assembleia_id' = :assembleia
                        ORDER BY entity_id, id DESC
                ) ultima GROUP BY ultima.resultado",
            ['acao' => self::ACAO, 'tenant' => $tenantId, 'classe' => UnidadeDaAssembleia::class, 'marco' => $marco, 'assembleia' => (string) $assembleiaId],
            ['marco' => ParameterType::INTEGER],
        );
        $porResultado = [];
        foreach ($linhas as $linha) {
            $porResultado[$linha['resultado']] = (int) $linha['total'];
        }

        return $porResultado;
    }

    /** @param array<string, mixed> $dados */
    private function gravar(int $tenantId, string $classe, int $entidadeId, int $assembleiaId, ?int $atorId, ?string $atorEmail, array $dados): void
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
    }
}
