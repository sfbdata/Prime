<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/** O formulário "Incluir participante", como foi digitado: quem valida é o leitor da lista e o UseCase. */
final readonly class IncluirParticipanteInput
{
    public function __construct(
        public string $identificacao,
        public string $bloco = '',
        public string $situacao = '',
        public string $fracao = '',
        public string $responsavel = '',
        public string $email = '',
        public string $telefone = '',
        public string $cpf = '',
        public string $motivo = '',
    ) {
    }

    /** @return list<string> na ordem das colunas da lista; a coluna 8 (ocorrência) não existe aqui */
    public function colunas(): array
    {
        return [$this->identificacao, $this->bloco, $this->situacao, $this->fracao, $this->responsavel, $this->email, $this->telefone, '', $this->cpf];
    }
}
