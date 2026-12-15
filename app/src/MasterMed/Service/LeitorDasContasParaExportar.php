<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\ContaExportada;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedInscricao;

/**
 * As contas vivas no formato das três exportações (Relatório, CSV da lista e dados de uma conta), sempre todas e sem
 * depender do filtro da tela. Quatro consultas, com 1 ou com 500 contas (`LeitorDasContasDoPainel`).
 */
final class LeitorDasContasParaExportar
{
    private const BYTES_POR_GB = 1073741824;

    public function __construct(private readonly LeitorDasContasDoPainel $leitor)
    {
    }

    /** @return list<ContaExportada> por nome, como o painel */
    public function todas(): array
    {
        $leitura = $this->leitor->ler();
        $linhas = [];
        foreach ($leitura->contas as $conta) {
            $id = (int) $conta->getId();
            $principal = LeitorDasContasDoPainel::principal($leitura->inscricoesPorConta[$id] ?? []);
            $linhas[] = $this->linha(
                $conta,
                $principal,
                $leitura->totais[$id] ?? ['atendimentos' => 0, 'documentos' => 0],
                $leitura->armazenamento[$id] ?? 0,
            );
        }

        return $linhas;
    }

    /** A conta viva com esse id no Med, ou `null` (não existe ou já saiu da lista: excluída ou eliminada). */
    public function daConta(int $idNoMed): ?ContaExportada
    {
        foreach ($this->todas() as $conta) {
            if ($conta->idNoMed === $idNoMed) {
                return $conta;
            }
        }

        return null;
    }

    /** @param array{atendimentos: int, documentos: int} $totais */
    private function linha(MedConta $conta, ?MedInscricao $principal, array $totais, int $bytes): ContaExportada
    {
        return new ContaExportada(
            id: (int) $conta->getId(),
            idNoMed: $conta->getIdNoMed(),
            nome: $conta->getNomeDoMedico(),
            crm: LeitorDasContasDoPainel::crm($principal),
            rqe: LeitorDasContasDoPainel::rqe($principal),
            especialidade: $conta->getEspecialidade(),
            cidade: $conta->getCidade(),
            modalidade: $conta->getModalidade()?->value,
            agenda: $conta->getAgenda()?->value,
            enderecoDoSite: $conta->getEnderecoDoSite(),
            situacao: $conta->getSituacao()->value,
            questionario: $conta->getQuestionario(),
            atendimentos: $totais['atendimentos'],
            documentos: $totais['documentos'],
            armazenamentoEmGb: $bytes / self::BYTES_POR_GB,
            criadaEm: InstanteDoMed::noFusoDoSistema($conta->getCriadaEm()),
            ultimoAcessoEm: $conta->getUltimoAcessoEm() === null ? null : InstanteDoMed::noFusoDoSistema($conta->getUltimoAcessoEm()),
        );
    }
}
