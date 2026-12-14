<?php

declare(strict_types=1);

namespace App\Auth\UseCase;

use App\Auth\DoisFatores\AvisoDeSeguranca;
use App\Auth\DoisFatores\CodigoRecusado;
use App\Auth\DoisFatores\CodigosDeRecuperacao;
use App\Auth\DoisFatores\ForaDeOrdem;
use App\Auth\DoisFatores\MudancaComCorteDeSessoes;
use App\Auth\DoisFatores\SegredoDoUsuario;
use App\Auth\DoisFatores\Totp;
use App\Auth\DoisFatores\TrilhaDosDoisFatores;
use App\Auth\DTO\CodigosDeRecuperacaoOutput;
use App\Entity\Auth\User;
use Psr\Clock\ClockInterface;

/**
 * História: no passo 2 da ativação, a pessoa digita o código que o aplicativo mostra. Certo, a verificação liga e o
 * passo 3 mostra os oito códigos de recuperação, uma vez só.
 *
 * Fluxo, numa transação com a linha travada: confere que há ativação em curso e que o código bate com o segredo em
 * curso; gera os códigos (o banco guarda só os resumos); liga a verificação; registra na trilha. Pós-condições: as
 * outras sessões e todas as séries de "Manter conectado" caem (o cookie antigo não provou o código); a pessoa recebe
 * o aviso por e-mail. Código errado não muda nada.
 */
final class ConfirmarAtivacaoDoisFatoresUseCase
{
    public function __construct(
        private readonly MudancaComCorteDeSessoes $mudanca,
        private readonly Totp $totp,
        private readonly SegredoDoUsuario $segredo,
        private readonly CodigosDeRecuperacao $codigos,
        private readonly TrilhaDosDoisFatores $trilha,
        private readonly AvisoDeSeguranca $aviso,
        private readonly ClockInterface $relogio,
    ) {
    }

    /**
     * @throws ForaDeOrdem    sem ativação em curso ou já ativa
     * @throws CodigoRecusado código errado
     */
    public function executar(User $usuario, string $codigo): CodigosDeRecuperacaoOutput
    {
        [$visiveis, $corte] = $this->mudanca->aplicar($usuario, fn (User $u): array => $this->ativar($u, $codigo));
        $this->aviso->enviar($usuario, AvisoDeSeguranca::ATIVADA);

        return new CodigosDeRecuperacaoOutput($visiveis, $corte);
    }

    /** @return list<string> os códigos visíveis */
    private function ativar(User $usuario, string $codigo): array
    {
        if ($usuario->temDoisFatores()) {
            throw new ForaDeOrdem(ForaDeOrdem::JA_ATIVA);
        }
        if (null === $usuario->getDoisFatoresSegredo()) {
            throw new ForaDeOrdem(ForaDeOrdem::SEM_ATIVACAO);
        }
        $passo = $this->totp->conferir($this->segredo->decifrar($usuario), $codigo, null);
        if (null === $passo) {
            throw new CodigoRecusado();
        }

        $novos = $this->codigos->gerar($usuario);
        $usuario->ativarDoisFatores($passo, $novos['resumos'], MudancaComCorteDeSessoes::emSegundosInteiros($this->relogio->now()));
        $this->trilha->registrar(TrilhaDosDoisFatores::ATIVOU, $usuario);

        return $novos['visiveis'];
    }
}
