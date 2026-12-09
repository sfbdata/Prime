<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\DTO\CanalDaMesa;
use App\Voto\DTO\MensagemNoCanal;
use App\Voto\Entity\MensagemDaMesa;
use App\Voto\Enum\NivelNaAssembleia;
use App\Voto\Repository\MensagemDaMesaRepository;
use App\Voto\Service\AssembleiasDoCanalDaMesa;

/**
 * O cartão "Canal com a mesa" da aba Acompanhar (desenho 18 de 09/12/26). Assembleias: as do canal da pessoa
 * ({@see AssembleiasDoCanalDaMesa}). Quem conduz (nível Editar) vê todas as mensagens delas e responde ou encaminha;
 * os demais veem só as que escreveram e as encaminhadas a eles (e respondem as encaminhadas). Mais recentes primeiro.
 * O selo conta as que ainda esperam resposta entre as que a pessoa vê.
 */
final class MontarCanalDaMesaUseCase
{
    public function __construct(
        private readonly AssembleiasDoCanalDaMesa $canal,
        private readonly MensagemDaMesaRepository $mensagens,
    ) {
    }

    public function executar(Tenant $tenant, User $pessoa): CanalDaMesa
    {
        $daPessoa = $this->canal->daPessoa($tenant, $pessoa);
        $conduzIds = array_keys(array_filter($daPessoa, static fn (array $item): bool => NivelNaAssembleia::Editar === $item['nivel']));
        $outrasIds = array_values(array_diff(array_keys($daPessoa), $conduzIds));

        $destinos = [];
        $lista = [];
        foreach ($this->mensagens->doCanal($tenant, $pessoa, $conduzIds, $outrasIds) as $mensagem) {
            $assembleiaId = (int) $mensagem->getAssembleia()->getId();
            $conduz = NivelNaAssembleia::Editar === $daPessoa[$assembleiaId]['nivel'];
            $aberta = !$mensagem->respondida();
            if ($conduz && $aberta && !isset($destinos[$assembleiaId])) {
                $destinos[$assembleiaId] = array_map(
                    static fn (array $d): string => $d['nome'] . ' · ' . $d['papel'],
                    $this->canal->destinos($mensagem->getAssembleia()),
                );
            }
            $lista[] = MensagemNoCanal::daMensagem(
                $mensagem,
                $aberta && ($conduz || $mensagem->encaminhadaA($pessoa)),
                $aberta && $conduz,
                $conduz && $aberta ? $destinos[$assembleiaId] : [],
            );
        }

        return new CanalDaMesa(self::votacoes($daPessoa), $lista, $this->mensagens->aguardandoNoCanal($tenant, $pessoa, $conduzIds, $outrasIds), MensagemDaMesa::MAXIMO_DO_TEXTO);
    }

    /**
     * As votações em que a pessoa pode escrever: as pautas não retiradas das assembleias do canal dela.
     *
     * @param array<int, array{assembleia: \App\Voto\Entity\Assembleia, nivel: NivelNaAssembleia}> $daPessoa
     *
     * @return array<int, string>
     */
    private static function votacoes(array $daPessoa): array
    {
        $votacoes = [];
        foreach ($daPessoa as ['assembleia' => $assembleia]) {
            foreach ($assembleia->getPautas() as $pauta) {
                if (!$pauta->retirada()) {
                    $votacoes[(int) $pauta->getId()] = $pauta->getTitulo() . ' · ' . $assembleia->getTitulo();
                }
            }
        }

        return $votacoes;
    }
}
