<?php

declare(strict_types=1);

namespace App\Indicacao\UseCase;

use App\Entity\Auth\User;
use App\Indicacao\DTO\ConviteDeAmigoOutput;
use App\Indicacao\Exception\IndicacaoRecusada;
use App\Indicacao\Repository\IndicacaoRepository;
use App\Indicacao\Service\SituacaoDoConvite;
use Psr\Clock\ClockInterface;

/**
 * "Cancelar" na lista da tela Convidar Amigos (desenho 19 VS 30.11.26): só o convite em aberto, só de quem enviou.
 * Cancelado sai de AGUARDANDO e não vira "Aceito". O e-mail leva o link pessoal de quem indica, o mesmo de todos os
 * convites: cancelar não desliga o link (decisão de 01/12/2026), por isso a mensagem não promete isso.
 */
final class CancelarConviteDeAmigoUseCase
{
    public const SO_EM_ABERTO = 'Só o convite em aberto pode ser cancelado.';

    public function __construct(
        private readonly IndicacaoRepository $indicacoes,
        private readonly SituacaoDoConvite $situacao,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(int $conviteId, User $user): string
    {
        $convite = $this->indicacoes->conviteDaListaDoUsuario($conviteId, (int) $user->getId())
            ?? throw new IndicacaoRecusada(ReenviarConviteDeAmigoUseCase::NAO_ENCONTRADO);
        if ($this->situacao->de($convite) !== ConviteDeAmigoOutput::ENVIADO) {
            throw new IndicacaoRecusada(self::SO_EM_ABERTO);
        }
        $convite->cancelar($this->relogio->now());
        $this->indicacoes->salvar($convite, true);

        return 'Convite cancelado.';
    }
}
