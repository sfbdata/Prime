<?php

declare(strict_types=1);

namespace App\Voto\Repository;

use App\Entity\Audit\AuditLog;
use App\Voto\Entity\Assembleia;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A exclusão do histórico da assembleia no banco (spec voto-excluir-historico-0912, seções 3 e 6): apaga por SQL direto,
 * filha antes da mãe, os votos nominais, as participações, as ocorrências da votação e da unidade, as mensagens do Canal
 * com a mesa (do morador e da equipe), as opções e as unidades, e zera os nulos das pautas. Assembleia, pautas e equipe
 * ficam (a casca). As mensagens saem antes das unidades: a do morador aponta para a unidade.
 *
 * TODO comando filtra pelo escritório e pela assembleia, por escrito: o SQL direto ignora o TenantFilter. Participação e
 * voto nominal não têm `assembleia_id` e filtram por `pauta_id IN (pautas desta assembleia e deste escritório)`. Os nulos
 * saem por SQL para não gerar um `update` automático da pauta (Auditavel) com os totais antigos: eles estão no
 * `voto_exclh`. Roda dentro da transação do UseCase.
 */
// Não-final: o teste do UseCase o substitui por mock.
class HistoricoDaAssembleiaRepository
{
    private const DAS_PAUTAS = 'pauta_id IN (SELECT p.id FROM voto.assembleia_pauta p WHERE p.assembleia_id = :assembleia AND p.tenant_id = :tenant)';

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @return array{votos_nominais: int, participacoes: int, ocorrencias_da_votacao: int, ocorrencias_da_unidade: int, mensagens_da_mesa: int, opcoes: int, unidades: int} quantas linhas saíram de cada tabela
     */
    public function apagar(Assembleia $assembleia): array
    {
        $apagadas = [
            'votos_nominais' => $this->executar('DELETE FROM voto.assembleia_voto_nominal WHERE tenant_id = :tenant AND ' . self::DAS_PAUTAS, $assembleia),
            'participacoes' => $this->executar('DELETE FROM voto.assembleia_participacao WHERE tenant_id = :tenant AND ' . self::DAS_PAUTAS, $assembleia),
            'ocorrencias_da_votacao' => $this->executar('DELETE FROM voto.ocorrencia_da_votacao WHERE tenant_id = :tenant AND assembleia_id = :assembleia', $assembleia),
            'ocorrencias_da_unidade' => $this->executar('DELETE FROM voto.ocorrencia_da_unidade WHERE tenant_id = :tenant AND assembleia_id = :assembleia', $assembleia),
            'mensagens_da_mesa' => $this->executar('DELETE FROM voto.mensagem_da_mesa WHERE tenant_id = :tenant AND assembleia_id = :assembleia', $assembleia),
            'opcoes' => $this->executar('DELETE FROM voto.assembleia_opcao WHERE tenant_id = :tenant AND ' . self::DAS_PAUTAS, $assembleia),
            'unidades' => $this->executar('DELETE FROM voto.assembleia_unidade WHERE tenant_id = :tenant AND assembleia_id = :assembleia', $assembleia),
        ];
        $this->executar('UPDATE voto.assembleia_pauta SET nulos_unidades = 0, nulos_peso = 0 WHERE tenant_id = :tenant AND assembleia_id = :assembleia', $assembleia);

        return $apagadas;
    }

    /**
     * Grava o que está pendente (o encerramento por prazo) e esquece tudo o que estava carregado: o UnitOfWork guarda
     * coleções de pautas, opções e unidades que o SQL direto apagou. Quem chama recarrega a assembleia.
     */
    public function gravarEEsquecer(): void
    {
        $this->em->flush();
        $this->em->clear();
    }

    /** Persiste a trilha `voto_exclh`; o flush é o da transação do UseCase. */
    public function registrarTrilha(AuditLog $trilha): void
    {
        $this->em->persist($trilha);
    }

    private function executar(string $sql, Assembleia $assembleia): int
    {
        return (int) $this->em->getConnection()->executeStatement($sql, [
            'tenant' => $assembleia->getTenant()->getId(),
            'assembleia' => $assembleia->getId(),
        ]);
    }
}
