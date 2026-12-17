<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Repository\PresencaDaUnidadeRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use App\Voto\Service\TokenDaUnidade;
use App\Voto\Service\TransacaoDoVoto;
use Psr\Clock\ClockInterface;

/**
 * "Gerar novo link": troca a semente da unidade e o link anterior deixa de valer (link perdido ou repassado a quem
 * não devia). A unidade volta a "ainda não recebeu" para o envio por e-mail. Vale a qualquer momento: a participação
 * já registrada continua da unidade. Entra no histórico do envio dos links (`audit_log`), sem o link nem a semente.
 *
 * Sem trava: o envio da fila marca a unidade só com a semente que usou ({@see EnviarLinkDaUnidadeUseCase}), então o
 * envio do link antigo nunca marca como enviada a unidade que já tem link novo; o UPDATE final só garante a marca zerada.
 *
 * Com a assembleia em andamento, a presença registrada pelo link antigo também é apagada (spec voto-presenca-1612, seção
 * 7): ele costuma ser trocado porque foi parar com a pessoa errada. Quem votou continua presente. Com ela terminada, a
 * presença fica, para a lista final já emitida não mudar.
 */
final class GerarNovoLinkDaUnidadeUseCase
{
    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly TokenDaUnidade $tokens,
        private readonly HistoricoDoEnvioDeLinks $historico,
        private readonly PautaDaAssembleiaRepository $pautas,
        private readonly PresencaDaUnidadeRepository $presencas,
        private readonly TransacaoDoVoto $transacao,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @return bool havia presença registrada pelo link antigo, e ela foi apagada */
    public function executar(Tenant $tenant, int $assembleiaId, int $unidadeId, ?User $ator = null): bool
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();
        $unidade = $this->unidades->buscarDaAssembleia($unidadeId, $assembleia) ?? throw new AssembleiaNaoEncontradaException();
        $semente = $this->tokens->novaSemente();
        $unidade->trocarSemente($semente, $this->tokens->hash($this->tokens->token($semente)));
        $this->historico->registrar($unidade, HistoricoDoEnvioDeLinks::MODO_NOVO_LINK, HistoricoDoEnvioDeLinks::NOVO_LINK, $ator);
        $this->unidades->salvar($unidade, flush: true);
        // Com a semente nova gravada, um envio do link antigo já não consegue marcar (a marca exige a semente usada);
        // zerar a marca agora apaga a que ele possa ter deixado entre a leitura desta cópia e o flush.
        $this->unidades->zerarMarcaDoEnvio($unidadeId, (int) $assembleia->getTenant()->getId());

        return $this->transacao->executar(function () use ($assembleia, $unidade): bool {
            // A mesma ordem de travas da presença: pautas e depois a unidade. A semente nova já está gravada, então uma
            // presença atrasada do link antigo não volta depois daqui.
            $this->pautas->travarParaLeitura($assembleia);

            return !$assembleia->acabou($this->relogio->now()) && $this->presencas->apagarPresenca($unidade);
        });
    }
}
