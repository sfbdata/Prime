<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

/**
 * Uma conta viva como as três saídas (Relatório, CSV da lista e dados da conta) a mostram. Só metadados do espelho: nunca
 * e-mail, telefone, dado de paciente nem conteúdo clínico.
 */
final readonly class ContaExportada
{
    public function __construct(
        /** O id interno (a chave do `audit_log`). */
        public int $id,
        public int $idNoMed,
        public ?string $nome,
        /** "CRM/UF número" da inscrição principal, ou `null`. */
        public ?string $crm,
        public ?string $rqe,
        public ?string $especialidade,
        public ?string $cidade,
        /** Valor de `ModalidadeDoAtendimento` ou `null`. */
        public ?string $modalidade,
        /** Valor de `SituacaoDaAgenda` ou `null`. */
        public ?string $agenda,
        public ?string $enderecoDoSite,
        /** Valor de `SituacaoDaConta`. */
        public string $situacao,
        public ?int $questionario,
        public int $atendimentos,
        public int $documentos,
        public float $armazenamentoEmGb,
        public \DateTimeImmutable $criadaEm,
        public ?\DateTimeImmutable $ultimoAcessoEm,
    ) {
    }
}
