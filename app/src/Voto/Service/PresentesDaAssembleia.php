<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Voto\DTO\PresenteNaLista;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;

/**
 * Quem participou da assembleia e quando ela começou, do mesmo jeito para a lista de presença que sai e para a validação
 * que a compara com a de hoje. Lê só se a unidade participou, nunca opção, contador, voto nominal nem hora de voto.
 */
final class PresentesDaAssembleia
{
    public function __construct(private readonly UnidadeDaAssembleiaRepository $unidades)
    {
    }

    /**
     * Uma linha por unidade que votou, com o CPF do cadastro, em ordem de unidade ("2" antes de "10"). O bloco vem na frente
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
        ), $this->unidades->listarQueVotaram($assembleia));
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
