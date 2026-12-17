<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/** A tela "Unidades e links": a assembleia, a lista e o "faltam N" do envio por e-mail. */
final readonly class UnidadesDaAssembleia
{
    /** @param list<UnidadeNaLista> $unidades */
    public function __construct(
        public AssembleiaNoPainel $assembleia,
        public array $unidades,
        public int $faltamEnvio,
        public ?string $somaDasFracoes = null,
        public bool $somaForaDoEsperado = false,
        /** Hash da lista (sha256) gravado quando ela travou; null até lá (e nas travadas antes dele existir). */
        public ?string $hashDaLista = null,
        /** "N alteração(ões) por decisão do conselho": tornadas aptas depois da trava. */
        public int $alteracoesDoConselho = 0,
        /** A assembleia ainda não acabou: dá para registrar ocorrência (a pessoa pode, ver `voto_edita`). */
        public bool $aceitaOcorrencia = true,
        /** Lista mista: aptas sem CPF enquanto outras têm. O portal fica no modo antigo (nome, unidade e bloco). */
        public int $aptasSemCpf = 0,
        /** A votação começou e não acabou: a Administração pode incluir participante (ver `voto_gere_equipe`). */
        public bool $aceitaInclusao = false,
        /** O acesso do portal é por nome e CPF: a inclusão exige o CPF. */
        public bool $inclusaoPedeCpf = false,
        /** @var list<InclusaoDepoisDaAbertura> uma por versão da lista depois da abertura */
        public array $inclusoes = [],
        public int $abriramOLink = 0,
        /** Quantas unidades estão presentes; null para quem não vê a relação de votantes. */
        public ?int $presentes = null,
        /** A votação que abriu a lista; null mostra a lista inteira da assembleia. */
        public ?int $votacaoId = null,
        public ?string $votacaoTitulo = null,
        /** @var list<UnidadeNaLista>|null só as que podem votar nessa votação; null sem ela */
        public ?array $unidadesDaVotacao = null,
    ) {
    }

    /** @return list<UnidadeNaLista> as que a tela lista: as da votação escolhida ou todas */
    public function naTela(): array
    {
        return $this->unidadesDaVotacao ?? $this->unidades;
    }

    /** @return array{aptos: int, inaptos: int} os números da lista que está na tela */
    public function resumo(): array
    {
        $aptos = \count(array_filter($this->naTela(), static fn (UnidadeNaLista $u): bool => $u->apta));

        return ['aptos' => $aptos, 'inaptos' => \count($this->naTela()) - $aptos];
    }

    /** @return list<UnidadeNaLista> as que ainda precisam de correção, entre as que estão na tela */
    public function paraCorrigir(): array
    {
        return array_values(array_filter($this->naTela(), static fn (UnidadeNaLista $u): bool => $u->precisaCorrigir()));
    }

    /** Quantas unidades aptas ainda não receberam o acesso (na fila, com falha, sem e-mail ou sem envio). */
    public function semAcesso(): int
    {
        return \count(array_filter($this->naTela(), static fn (UnidadeNaLista $u): bool => $u->semAcesso()));
    }

    /** Quantas entram no "Reenviar só as falhas". */
    public function falhasParaReenviar(): int
    {
        return \count(array_filter($this->unidades, static fn (UnidadeNaLista $u): bool => true === $u->envio?->valeTentarDeNovo()));
    }
}
