<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use App\Voto\Service\TokenDaUnidade;
use App\Voto\Service\TransacaoDoVoto;

/**
 * "Gerar novo link": troca a semente da unidade e o link anterior deixa de valer (link perdido ou repassado a quem
 * não devia). A unidade volta a "ainda não recebeu" para o envio por e-mail. Vale a qualquer momento: a participação
 * já registrada continua da unidade. Entra no histórico do envio dos links (`audit_log`), sem o link nem a semente.
 *
 * Com um envio da fila em andamento para a mesma unidade, espera a trava da linha ({@see EnviarLinkDaUnidadeUseCase}):
 * o envio do link antigo nunca marca como enviada a unidade que já tem link novo.
 */
final class GerarNovoLinkDaUnidadeUseCase
{
    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly TokenDaUnidade $tokens,
        private readonly HistoricoDoEnvioDeLinks $historico,
        private readonly TransacaoDoVoto $transacao,
    ) {
    }

    public function executar(Tenant $tenant, int $assembleiaId, int $unidadeId, ?User $ator = null): void
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();
        $this->unidades->buscarDaAssembleia($unidadeId, $assembleia) ?? throw new AssembleiaNaoEncontradaException();
        $this->transacao->executar(fn () => $this->trocarComAUnidadeTravada($assembleia, $unidadeId, $ator));
    }

    /**
     * Trava a linha e a relê antes de trocar: um envio da fila que acabou de marcar a unidade como enviada não pode
     * ficar de pé com a semente nova (a marca zera de verdade, não só na cópia velha da memória).
     */
    private function trocarComAUnidadeTravada(Assembleia $assembleia, int $unidadeId, ?User $ator): void
    {
        $unidade = $this->unidades->buscarDaAssembleiaTravada($unidadeId, $assembleia) ?? throw new AssembleiaNaoEncontradaException();
        $semente = $this->tokens->novaSemente();
        $unidade->trocarSemente($semente, $this->tokens->hash($this->tokens->token($semente)));
        $this->historico->registrar($unidade, HistoricoDoEnvioDeLinks::MODO_NOVO_LINK, HistoricoDoEnvioDeLinks::NOVO_LINK, $ator);
    }
}
