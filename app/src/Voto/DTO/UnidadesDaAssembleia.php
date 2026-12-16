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
    ) {
    }

    /** Quantas unidades aptas ainda não receberam o acesso (na fila, com falha, sem e-mail ou sem envio). */
    public function semAcesso(): int
    {
        return \count(array_filter($this->unidades, static fn (UnidadeNaLista $u): bool => $u->semAcesso()));
    }

    /** Quantas entram no "Reenviar só as falhas". */
    public function falhasParaReenviar(): int
    {
        return \count(array_filter($this->unidades, static fn (UnidadeNaLista $u): bool => true === $u->envio?->valeTentarDeNovo()));
    }
}
