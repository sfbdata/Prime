<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/**
 * Uma unidade na tela "Unidades e links". O `token` é recalculado da semente (o banco não o guarda) e só vai para a
 * tela da equipe, que monta o link `/votar/{token}`.
 */
final readonly class UnidadeNaLista
{
    public function __construct(
        public int $id,
        public string $identificacao,
        public string $bloco,
        public ?string $situacao,
        public bool $apta,
        public ?string $fracao,
        public ?string $responsavel,
        public ?string $email,
        public string $token,
        public ?\DateTimeImmutable $linkEnviadoEm,
        /** A última ocorrência registrada para a unidade (o desenho mostra "Registrada em ... por ..."), ou null. */
        public ?OcorrenciaNaUnidade $ocorrencia = null,
        public ?string $telefone = null,
        /** Só dígitos; aparece só no formulário "Editar" do organizador. */
        public ?string $cpf = null,
        /**
         * Marca "Corrigir": o CPF e/ou o e-mail que vieram inválidos na planilha (chaves `cpf` e `email`, valor cortado).
         * Só a tela de unidades da equipe a mostra; o valor nunca vira CPF nem e-mail da unidade.
         *
         * @var array<string, string>
         */
        public array $corrigir = [],
        /** Só nas incluídas com a assembleia iniciada; a versão da lista que a inclusão criou vem junto. */
        public ?\DateTimeImmutable $incluidaEm = null,
        public int $versaoDaLista = 1,
        /** Em que pé está o e-mail com o link; null na inapta e antes de publicar. */
        public ?SituacaoDoEnvioDoLink $envio = null,
        /** A primeira vez que o link foi aberto (pode ter sido o antivírus do e-mail); null se ainda não foi. */
        public ?\DateTimeImmutable $linkAbertoEm = null,
        /** Usou a cédula durante a assembleia ou votou. Sempre false para quem não vê a relação de votantes. */
        public bool $presente = false,
    ) {
    }

    /** "Ainda não recebeu o acesso": o link atual ainda não saiu para o e-mail atual. */
    public function semAcesso(): bool
    {
        return null !== $this->envio && !$this->envio->estado->saiu();
    }

    public function precisaCorrigir(): bool
    {
        return [] !== $this->corrigir;
    }

    /** O CPF para o formulário "Editar": o da unidade ou, se veio inválido, o da planilha para ser consertado. */
    public function cpfParaEditar(): string
    {
        return $this->cpf ?? $this->corrigir['cpf'] ?? '';
    }

    /** O e-mail para o formulário "Editar": o da unidade ou, se veio inválido, o da planilha para ser consertado. */
    public function emailParaEditar(): string
    {
        return $this->email ?? $this->corrigir['email'] ?? '';
    }

    /** "A-101 · Bloco A" (unidade e depois o bloco, como o desenho), ou só a unidade sem bloco. */
    public function rotulo(): string
    {
        return '' === $this->bloco ? $this->identificacao : $this->identificacao . ' · ' . $this->bloco;
    }
}
