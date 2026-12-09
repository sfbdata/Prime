<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Enum\NivelNaAssembleia;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\MembroDaEquipeRepository;

/**
 * As assembleias do Canal com a mesa na tela da equipe: publicadas, não arquivadas, sem o histórico excluído (a casca
 * não tem mais as mensagens) e que a pessoa vê (o mesmo recorte da aba Acompanhar), com o nível dela em cada uma.
 * Conduz a conversa (vê todas as mensagens, responde e encaminha) quem tem o nível Editar: sem equipe própria, quem edita
 * o módulo; com equipe, a comissão e a Administração (a "mesa" do desenho). Os demais veem só o que escreveram e o que
 * foi encaminhado a eles.
 */
final class AssembleiasDoCanalDaMesa
{
    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly AcessoAAssembleia $acesso,
        private readonly MembroDaEquipeRepository $equipe,
    ) {
    }

    /** @return array<int, array{assembleia: Assembleia, nivel: NivelNaAssembleia}> por id da assembleia */
    public function daPessoa(Tenant $tenant, User $pessoa): array
    {
        $abertas = array_values(array_filter(
            $this->assembleias->listarDoEscritorio($tenant),
            static fn (Assembleia $a): bool => EstadoDaAssembleia::Publicada === $a->getEstado() && !$a->arquivada() && !$a->historicoExcluido(),
        ));
        $niveis = $this->acesso->niveisEmLote($pessoa, $abertas);
        $porId = [];
        foreach ($abertas as $assembleia) {
            $nivel = $niveis[(int) $assembleia->getId()] ?? NivelNaAssembleia::Editar;
            if (NivelNaAssembleia::Oculto !== $nivel) {
                $porId[(int) $assembleia->getId()] = ['assembleia' => $assembleia, 'nivel' => $nivel];
            }
        }

        return $porId;
    }

    /**
     * A votação (pauta) pelo id, só se for de uma assembleia do canal da pessoa e não estiver retirada.
     *
     * @param array<int, array{assembleia: Assembleia, nivel: NivelNaAssembleia}> $daPessoa
     */
    public static function votacao(array $daPessoa, int $pautaId): ?PautaDaAssembleia
    {
        foreach ($daPessoa as ['assembleia' => $assembleia]) {
            foreach ($assembleia->getPautas() as $pauta) {
                if ($pauta->getId() === $pautaId && !$pauta->retirada()) {
                    return $pauta;
                }
            }
        }

        return null;
    }

    /**
     * A quem a mesa pode encaminhar: as pessoas da equipe da assembleia com conta (id da conta => nome e papel), como o
     * desenho ("nome · papel"). Assembleia sem equipe própria: ninguém (o select fica só com "Escolha quem atende").
     *
     * @return array<int, array{nome: string, papel: string}>
     */
    public function destinos(Assembleia $assembleia): array
    {
        $destinos = [];
        foreach ($this->equipe->daAssembleia($assembleia) as $membro) {
            $conta = $membro->getUser();
            if (null !== $conta && null !== $conta->getId()) {
                $destinos[(int) $conta->getId()] = ['nome' => $membro->getNome(), 'papel' => $membro->rotulo()];
            }
        }

        return $destinos;
    }
}
