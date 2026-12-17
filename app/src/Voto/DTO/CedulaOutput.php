<?php

declare(strict_types=1);

namespace App\Voto\DTO;

use App\Voto\Enum\CenarioDaAssembleia;

/**
 * A cédula da unidade (`/votar/{token}`): a assembleia, a unidade e as pautas na ordem. Nada do escritório além do
 * título da assembleia. `simulacao`: a assembleia é de treino, e a cabine mostra a faixa "votação de treino, sem validade".
 */
final readonly class CedulaOutput
{
    /**
     * @param list<PautaNaCedulaOutput> $pautas pela ordem da assembleia
     * @param bool                      $porFracao o peso do voto é a fração ideal (o resultado mostra "{n} un · {fração}")
     */
    public function __construct(
        public string $assembleia,
        public bool $assembleiaPublicada,
        public string $unidade,
        public string $bloco,
        public bool $apta,
        public bool $porFracao,
        public array $pautas,
        public string $email = '',
        /** Nome da entidade (condomínio, associação...) que promove a votação; vazio se não informado. */
        public string $entidade = '',
        /** O cenário só rotula (identificação da unidade, modalidade): nunca entra no hash. */
        public CenarioDaAssembleia $cenario = CenarioDaAssembleia::Condominio,
        public bool $simulacao = false,
        /** A última ocorrência da unidade, mostrada só à unidade não apta (desenho 18, H449); null sem ocorrência. */
        public ?string $ocorrencia = null,
        /** A ocorrência tem avaliação pendente: "(em avaliação pelo conselho)". */
        public bool $ocorrenciaEmAvaliacao = false,
        /** Link da sala virtual do debate (http ou https); null se a organização não informou. */
        public ?string $linkSalaVirtual = null,
        /** A assembleia conta a abertura do link e ela ainda não foi gravada (spec voto-presenca-1612, 6.1). */
        public bool $faltaRegistrarAbertura = false,
        /** A janela da presença está aberta e a unidade, apta, ainda não está presente: o primeiro gesto registra. */
        public bool $pedePresenca = false,
        /** Já presente: pela cédula ou por ter votado. */
        public bool $presente = false,
        /** Hora da presença pela cédula; null quando a unidade só votou. Só a própria unidade a vê. */
        public ?\DateTimeImmutable $presenteEm = null,
    ) {
    }

    /** O estado da votação para a faixa "Acompanhar": aberta (alguma pauta aberta), encerrada (todas) ou aguardando. */
    public function estadoDaVotacao(): string
    {
        $encerradas = 0;
        foreach ($this->pautas as $pauta) {
            if ($pauta->aberta()) {
                return 'aberta';
            }
            $encerradas += $pauta->encerrada() ? 1 : 0;
        }

        return [] !== $this->pautas && $encerradas === \count($this->pautas) ? 'encerrada' : 'aguardando';
    }

    /**
     * As pautas que a mesa liberou e ainda não encerrou (a suspensa continua aqui): com duas ou mais, a cédula mostra a
     * lista "N pautas liberadas" e a unidade vota uma de cada vez, na ordem que quiser.
     *
     * @return list<PautaNaCedulaOutput>
     */
    public function pautasLiberadas(): array
    {
        return $this->assembleiaPublicada
            ? array_values(array_filter($this->pautas, static fn (PautaNaCedulaOutput $p): bool => $p->aberta()))
            : [];
    }

    public function temVariasLiberadas(): bool
    {
        return \count($this->pautasLiberadas()) > 1;
    }

    /** A situação da pauta na lista, na ordem do desenho: sem_direito, registrado, suspensa, aberta ou aguardando. */
    public function situacaoNaLista(PautaNaCedulaOutput $pauta): string
    {
        return match (true) {
            !$this->apta => 'sem_direito',
            null !== $pauta->votouEm => 'registrado',
            $pauta->suspensa() => 'suspensa',
            [] !== $pauta->opcoes => 'aberta',
            default => 'aguardando',
        };
    }

    /** Alguma pauta ainda pode mudar sem ação do morador (abrir, encerrar): a página se atualiza sozinha. */
    public function esperaAMesa(): bool
    {
        foreach ($this->pautas as $pauta) {
            if ($pauta->aguardando() || $pauta->suspensa() || ($pauta->aberta() && (null !== $pauta->votouEm || !$this->apta))) {
                return true;
            }
        }

        return false;
    }
}
