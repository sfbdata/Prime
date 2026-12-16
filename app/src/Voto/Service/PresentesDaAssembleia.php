<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Voto\DTO\PresencaPorPauta;
use App\Voto\DTO\PresenteNaLista;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Repository\PresencaDaUnidadeRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;

/**
 * Quem esteve presente na assembleia e quando ela começou, do mesmo jeito para a lista de presença que sai, para a ata e
 * para a validação que compara a lista com a de hoje. Presente é quem usou a cédula durante a assembleia ou votou (spec
 * docs/specs/voto-presenca-1612.md). Lê só se a unidade participou, nunca opção, contador, voto nominal nem hora.
 */
final class PresentesDaAssembleia
{
    public function __construct(
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly PresencaDaUnidadeRepository $presencas,
        private readonly ParticipacaoNaPautaRepository $participacoes,
    ) {
    }

    /**
     * Alguma unidade registrou presença pela cédula. Sem nenhuma, presente é igual a quem votou, e lista e ata saem como
     * antes da presença (documento, textos e resumo do código BJL idênticos).
     */
    public function comPresencaRegistrada(Assembleia $assembleia): bool
    {
        return $this->presencas->temRegistrada($assembleia);
    }

    /**
     * "Votaram em cada pauta": as votações abertas que valem, com quantos votaram e quantos presentes a pauta aceita. Vazio
     * sem presença registrada pela cédula ({@see comPresencaRegistrada()}).
     *
     * @return list<PresencaPorPauta>
     */
    public function porPauta(Assembleia $assembleia): array
    {
        if (!$this->comPresencaRegistrada($assembleia)) {
            return [];
        }
        $presentes = $this->unidades->listarPresentes($assembleia);
        $votaram = $this->participacoes->contarPorPauta($assembleia);
        $linhas = [];
        foreach (self::pautasQueContam($assembleia) as $pauta) {
            if (null !== $pauta->getAbertaEm()) {
                $linhas[] = new PresencaPorPauta(
                    (int) $pauta->getId(),
                    $pauta->getTitulo(),
                    $votaram[(int) $pauta->getId()]['unidades'] ?? 0,
                    \count(array_filter($presentes, static fn (UnidadeDaAssembleia $u): bool => $pauta->aceitaBloco($u->getBloco()))),
                );
            }
        }

        return $linhas;
    }

    /**
     * Uma linha por unidade presente, com o CPF do cadastro, em ordem de unidade ("2" antes de "10"). O bloco vem na frente
     * em todas quando a assembleia repete identificação em blocos diferentes.
     *
     * @return list<PresenteNaLista>
     */
    public function listar(Assembleia $assembleia): array
    {
        $comBloco = [] !== IdentificacaoDaUnidade::repetidas($this->unidades->listarDaAssembleia($assembleia));
        $presentes = array_map(static fn (UnidadeDaAssembleia $u): PresenteNaLista => new PresenteNaLista(
            IdentificacaoDaUnidade::exibir($u, $comBloco),
            trim((string) $u->getResponsavel()),
            PresenteNaLista::formatarCpf((string) $u->getCpf()),
        ), $this->unidades->listarPresentes($assembleia));
        $colacao = new \Collator('pt_BR');
        $colacao->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
        usort($presentes, static fn (PresenteNaLista $x, PresenteNaLista $y): int => (int) $colacao->compare($x->identificacao, $y->identificacao));

        return $presentes;
    }

    /** @return list<PautaDaAssembleia> as da ordem do dia que valem: nem retirada nem cancelada */
    public static function pautasQueContam(Assembleia $assembleia): array
    {
        return array_values(array_filter(
            $assembleia->getPautas()->toArray(),
            static fn (PautaDaAssembleia $p): bool => !$p->retirada() && !$p->cancelada(),
        ));
    }

    /** A primeira votação que abriu, entre as que valem: a data e a hora da assembleia. */
    public static function primeiraAberta(Assembleia $assembleia): ?PautaDaAssembleia
    {
        $abertas = array_values(array_filter(self::pautasQueContam($assembleia), static fn (PautaDaAssembleia $p): bool => null !== $p->getAbertaEm()));
        usort($abertas, static fn (PautaDaAssembleia $x, PautaDaAssembleia $y): int => $x->getAbertaEm() <=> $y->getAbertaEm());

        return $abertas[0] ?? null;
    }
}
