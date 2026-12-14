<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\Entity\Auth\User;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Enum\AcaoDeExportacao;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * O registro das três exportações do painel do Master Med no `audit_log` (spec master-med 4, regra 2 e regra 7): a
 * conta (`med_export`, com o id interno), a lista (`med_lista`) e o Relatório (`med_relat`), as duas últimas com
 * `{"linhas": N}`. Sem `tenant_id` (a linha é da plataforma), com o autor, a rota e a data. Nunca grava nome, CRM nem
 * valor exportado. Se a gravação falha, a exceção sobe e a exportação não sai.
 */
class AuditoriaDasExportacoesDoMedRepository
{
    public function __construct(
        private readonly Connection $conexao,
        private readonly ?RequestStack $requisicoes = null,
    ) {
    }

    /** `$idDaConta` é o id interno da conta (só na ação `Conta`); `$linhas` é a quantidade de contas (só nas outras duas). */
    public function registrar(AcaoDeExportacao $acao, User $autor, \DateTimeImmutable $agora, ?int $idDaConta = null, ?int $linhas = null): void
    {
        $this->conexao->executeStatement(
            'INSERT INTO audit_log (action, entity_class, entity_id, changes, actor_user_id, actor_email, tenant_id, created_at, route)
             VALUES (:acao, :classe, :id, :changes, :por, :email, NULL, :agora, :rota)',
            [
                'acao' => $acao->value,
                'classe' => MedConta::class,
                'id' => $idDaConta === null ? null : (string) $idDaConta,
                'changes' => $linhas === null ? null : json_encode(['linhas' => $linhas], JSON_THROW_ON_ERROR),
                'por' => $autor->getId(),
                'email' => $autor->getEmail(),
                'agora' => $agora->format('Y-m-d H:i:s'),
                'rota' => $this->rota(),
            ],
        );
    }

    /**
     * As exportações desde `$desde`, da mais nova para a mais velha, com o nome de quem exportou (nulo se a pessoa já não
     * existe ou está sem nome). Uma consulta, com teto.
     *
     * @return list<array{acao: string, idDaConta: ?int, linhas: ?int, quando: \DateTimeImmutable, autor: ?string}>
     */
    public function desde(\DateTimeImmutable $desde, int $limite): array
    {
        $linhas = $this->conexao->fetchAllAssociative(
            'SELECT a.action, a.entity_id, a.changes, a.created_at, NULLIF(TRIM(u.full_name), \'\') AS full_name
               FROM audit_log a LEFT JOIN "user" u ON u.id = a.actor_user_id
              WHERE a.action IN (:acoes) AND a.entity_class = :classe AND a.created_at >= :desde
              ORDER BY a.created_at DESC, a.id DESC
              LIMIT ' . $limite,
            ['acoes' => AcaoDeExportacao::valores(), 'classe' => MedConta::class, 'desde' => $desde->format('Y-m-d H:i:s')],
            ['acoes' => ArrayParameterType::STRING],
        );

        return array_map(static function (array $linha): array {
            $mudancas = \is_string($linha['changes']) ? json_decode($linha['changes'], true) : null;

            return [
                'acao' => (string) $linha['action'],
                'idDaConta' => $linha['entity_id'] === null ? null : (int) $linha['entity_id'],
                'linhas' => \is_array($mudancas) && isset($mudancas['linhas']) ? (int) $mudancas['linhas'] : null,
                'quando' => new \DateTimeImmutable((string) $linha['created_at']),
                'autor' => $linha['full_name'] === null ? null : (string) $linha['full_name'],
            ];
        }, $linhas);
    }

    private function rota(): ?string
    {
        $rota = $this->requisicoes?->getMainRequest()?->attributes->get('_route');

        return \is_string($rota) ? $rota : null;
    }
}
