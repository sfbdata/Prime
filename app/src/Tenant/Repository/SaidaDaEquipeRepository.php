<?php

declare(strict_types=1);

namespace App\Tenant\Repository;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Tenant\Entity\SaidaDaEquipe;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SaidaDaEquipe> */
class SaidaDaEquipeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SaidaDaEquipe::class);
    }

    public function registrar(SaidaDaEquipe $saida): void
    {
        $this->getEntityManager()->persist($saida);
    }

    /** A pessoa saiu da equipe deste escritório (a saída é gravada desde 19/10/2026). */
    public function existeDe(User $usuario, Tenant $tenant): bool
    {
        return $this->createQueryBuilder('s')
            ->select('s.id')
            ->andWhere('s.usuario = :usuario')
            ->andWhere('s.tenant = :tenant')
            ->setParameter('usuario', $usuario)
            ->setParameter('tenant', $tenant)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult() !== null;
    }

    /**
     * Leitor para o painel do Master (b5): quantas saídas houve no período, em todos os escritórios. SQL direto
     * de propósito: o painel é da plataforma, sem escritório na sessão, e o TenantFilter não se aplica a ele.
     */
    public function contarNoPeriodo(\DateTimeImmutable $de, \DateTimeImmutable $ate, bool $soPrimarios = false): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM saida_da_equipe WHERE saiu_em >= :de AND saiu_em < :ate'
                . ($soPrimarios ? ' AND era_primario = true' : ''),
            ['de' => $de->format('Y-m-d H:i:s'), 'ate' => $ate->format('Y-m-d H:i:s')],
        );
    }

    /**
     * "Desligados" da tela Colaboradores (desenho 20 VS 30.11.26, pedido M8.1): quem saiu da equipe deste escritório e
     * não voltou, uma linha por pessoa (a saída mais recente). O vínculo é apagado na saída
     * (RemoverColaboradorDoEscritorioUseCase); o código e o perfil que a pessoa tinha saem do rastro da remoção no
     * audit_log, que guarda o nome gravado do perfil; `perfil_de_sistema` diz se era o do primário, que a tela mostra
     * com o nome exibido. Conta apagada (usuário nulo) fica fora: não há nome nem e-mail para mostrar.
     *
     * Com `$userId`, só a linha dessa pessoa (a tela "Ver" do desligado, M8.2 etapa 3). `foto` é o nome do arquivo da
     * foto do perfil (nulo sem foto), na mesma consulta: a lista mostra a foto sem uma consulta por pessoa.
     *
     * @return list<array{user_id: int, nome: string, email: string, codigo: ?string, perfil: ?string, perfil_de_sistema: bool, saiu_em: string, motivo: ?string, foto: ?string}>
     */
    public function desligadosDoEscritorio(int $tenantId, ?int $userId = null): array
    {
        $linhas = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            // Primeiro uma linha por pessoa (a saída mais recente); só então o rastro, buscado na janela de um dia em
            // volta da saída para usar o índice (tenant_id, created_at) do audit_log em vez de varrer o do escritório.
            'SELECT d.user_id, u.full_name AS nome, u.email, d.saiu_em, d.motivo_texto AS motivo, pf.foto_url AS foto,
                    rastro.changes->>\'codigo_funcionario\' AS codigo, rastro.changes->>\'perfil\' AS perfil,
                    EXISTS (SELECT 1 FROM tenant_role tr WHERE tr.tenant_id = d.tenant_id AND tr.is_system = true
                              AND tr.name = rastro.changes->>\'perfil\') AS perfil_de_sistema
             FROM (
                SELECT DISTINCT ON (s.user_id) s.user_id, s.tenant_id, s.saiu_em, s.motivo_texto
                FROM saida_da_equipe s
                WHERE s.tenant_id = :tenant AND s.user_id IS NOT NULL AND (CAST(:usuario AS INT) IS NULL OR s.user_id = CAST(:usuario AS INT))
                  AND NOT EXISTS (SELECT 1 FROM user_tenant ut WHERE ut.user_id = s.user_id AND ut.tenant_id = s.tenant_id AND ut.is_active = true)
                ORDER BY s.user_id, s.saiu_em DESC, s.id DESC
             ) d
             JOIN "user" u ON u.id = d.user_id
             LEFT JOIN user_profiles pf ON pf.user_id = d.user_id
             LEFT JOIN LATERAL (SELECT a.changes FROM audit_log a
                      WHERE a.tenant_id = d.tenant_id
                        AND a.created_at BETWEEN d.saiu_em - INTERVAL \'1 day\' AND d.saiu_em + INTERVAL \'1 day\'
                        AND a.entity_class = :classe AND a.action = \'delete\'
                        AND a.changes->>\'colaborador_id\' = d.user_id::text
                      ORDER BY a.id DESC LIMIT 1) rastro ON true
             ORDER BY d.saiu_em DESC, d.user_id',
            ['tenant' => $tenantId, 'classe' => UserTenant::class, 'usuario' => $userId],
        );

        return array_map(static fn (array $l): array => [
            'user_id' => (int) $l['user_id'], 'nome' => (string) $l['nome'], 'email' => (string) $l['email'],
            'codigo' => $l['codigo'] !== null && $l['codigo'] !== '' ? (string) $l['codigo'] : null,
            'perfil' => $l['perfil'] !== null && $l['perfil'] !== '' ? (string) $l['perfil'] : null,
            'perfil_de_sistema' => (bool) $l['perfil_de_sistema'],
            'saiu_em' => (string) $l['saiu_em'],
            'motivo' => $l['motivo'] !== null && $l['motivo'] !== '' ? (string) $l['motivo'] : null,
            'foto' => $l['foto'] !== null && $l['foto'] !== '' ? (string) $l['foto'] : null,
        ], $linhas);
    }
}
