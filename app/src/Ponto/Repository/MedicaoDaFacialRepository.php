<?php

declare(strict_types=1);

namespace App\Ponto\Repository;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Os contadores da facial de TODOS os escritórios, para a medição do Master (M19.1, spec facial-sem-fornecedor-m19-1,
 * seção 7). Consulta de plataforma: quem chama são só os UseCases da medição, atrás de `ROLE_SUPER_ADMIN`. SQL direto de
 * propósito: pelo ORM, o filtro de tenant deixaria só o escritório em que o Master está navegando.
 *
 * Só lê nomes e contadores. O template, o IP e o navegador do `ponto_cadastro_facial` não entram em consulta nenhuma
 * daqui; o resto do cadastro é do {@see CadastroFacialDoPontoRepository}, sempre por pessoa e escritório.
 */
// Não-final: o teste do UseCase mocka o repositório do domínio (skill criar-repository).
class MedicaoDaFacialRepository
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Uma linha por pessoa e escritório com ao menos uma tentativa, pela ordem dos nomes.
     *
     * @return list<array{escritorioId: int, escritorio: string, pessoa: string, tentativas: int, falhas: int}>
     */
    public function porPessoa(): array
    {
        $linhas = $this->em->getConnection()->fetchAllAssociative(
            'SELECT t.id AS escritorio_id, t.name AS escritorio, u.full_name AS pessoa, c.tentativas, c.falhas
               FROM ponto_cadastro_facial c
               JOIN tenant t ON t.id = c.tenant_id
               JOIN "user" u ON u.id = c.user_id
              WHERE c.tentativas > 0
              ORDER BY t.name, t.id, u.full_name, u.id',
        );

        return array_map(static fn (array $l): array => [
            'escritorioId' => (int) $l['escritorio_id'],
            'escritorio' => (string) $l['escritorio'],
            'pessoa' => (string) $l['pessoa'],
            'tentativas' => (int) $l['tentativas'],
            'falhas' => (int) $l['falhas'],
        ], $linhas);
    }

    /**
     * Zera as tentativas e as falhas de todos. As falhas seguidas ficam: são elas que liberam o "Registrar sem facial"
     * (P2) de quem está tentando bater o ponto agora.
     *
     * @return int quantos cadastros foram zerados
     */
    public function zerar(): int
    {
        return (int) $this->em->getConnection()->executeStatement(
            'UPDATE ponto_cadastro_facial SET tentativas = 0, falhas = 0 WHERE tentativas > 0 OR falhas > 0',
        );
    }

    /**
     * Roda o trabalho numa transação só, com o `flush` no fim.
     *
     * @template T
     *
     * @param \Closure(): T $trabalho
     *
     * @return T
     */
    public function emTransacao(\Closure $trabalho): mixed
    {
        return $this->em->wrapInTransaction(static fn (): mixed => $trabalho());
    }
}
