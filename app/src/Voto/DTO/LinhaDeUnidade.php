<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/** Uma linha válida da lista colada, já limpa e no tamanho das colunas. Fração com ponto ("0.025000") ou null. */
final readonly class LinhaDeUnidade
{
    public function __construct(
        public int $linha,
        public string $identificacao,
        public string $bloco,
        public ?string $situacao,
        public ?string $fracao,
        public ?string $responsavel,
        public ?string $email,
        public ?string $telefone = null,
        /** Coluna 8 (opcional): ocorrência da importação, até 80 caracteres; entra sem avaliação (N97 do desenho). */
        public ?string $ocorrencia = null,
        /** Coluna 9 (opcional): CPF só com os 11 dígitos, já conferido. */
        public ?string $cpf = null,
        /**
         * Marca "Corrigir" (só na importação): o CPF e/ou o e-mail que vieram inválidos, com o valor da planilha cortado.
         * Quando preenchida, `cpf`/`email` correspondentes ficam null: o valor inválido nunca vira dado da unidade.
         *
         * @var array<string, string>
         */
        public array $corrigir = [],
    ) {
    }

    /** Chave de duplicidade: bloco e unidade sem caixa. */
    public function chave(): string
    {
        return self::chaveDe($this->bloco, $this->identificacao);
    }

    public static function chaveDe(string $bloco, string $identificacao): string
    {
        return mb_strtolower(trim($bloco)) . '|' . mb_strtolower(trim($identificacao));
    }
}
