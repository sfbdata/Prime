<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Voto\DTO\PresencaRegistradaOutput;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Exception\CedulaNaoEncontradaException;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Repository\PresencaDaUnidadeRepository;
use App\Voto\Service\EquipeNoLink;
use App\Voto\Service\TransacaoDoVoto;
use App\Voto\Service\UnidadeDoLink;
use Psr\Clock\ClockInterface;

/**
 * Presença pela cédula (spec docs/specs/voto-presenca-1612.md, 6.2): o primeiro gesto da pessoa na página, com a
 * assembleia em andamento, marca a unidade apta como presente. Separada do voto, que não a grava: presente é quem tem
 * esta marca OU votou.
 *
 * As pautas são lidas com a linha travada antes do UPDATE: sem isso a presença poderia confirmar logo depois do
 * encerramento da última pauta, com a lista de presença final já emitida. A ordem é a do voto (pautas, depois a
 * unidade), então uma não trava a outra. A primeira hora vale; repetir devolve a mesma.
 */
final class RegistrarPresencaUseCase
{
    public function __construct(
        private readonly UnidadeDoLink $link,
        private readonly PautaDaAssembleiaRepository $pautas,
        private readonly PresencaDaUnidadeRepository $presencas,
        private readonly EquipeNoLink $equipe,
        private readonly TransacaoDoVoto $transacao,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @throws CedulaNaoEncontradaException link inexistente ou escritório sem o Voto liberado (404) */
    public function executar(string $token, ?User $logado = null): PresencaRegistradaOutput
    {
        $unidade = $this->link->localizar($token) ?? throw new CedulaNaoEncontradaException();
        if (!$unidade->isApta() || $this->equipe->estaConferindo($logado, $unidade->getTenant())) {
            return new PresencaRegistradaOutput(false);
        }
        $this->transacao->executar(fn (): bool => $this->marcarComAsPautasTravadas($unidade));
        $em = $this->presencas->presenteEm($unidade);

        return new PresencaRegistradaOutput(null !== $em, $em);
    }

    private function marcarComAsPautasTravadas(UnidadeDaAssembleia $unidade): bool
    {
        $this->pautas->travarParaLeitura($unidade->getAssembleia());
        // A hora é lida depois da espera pela trava: o prazo pode ter vencido nesse meio tempo.
        $agora = $this->relogio->now();

        return $unidade->getAssembleia()->contaPresencaEm($agora) && $this->presencas->marcarPresenca($unidade, $agora);
    }
}
