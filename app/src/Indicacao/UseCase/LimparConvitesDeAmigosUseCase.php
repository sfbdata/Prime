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
 * "Limpar" na lista da tela Convidar Amigos (desenho 19 VS 30.11.26: lixeira da linha, "Limpar selecionados" e
 * "Limpar concluídos"): tira os convites da lista de quem os enviou. Não desfaz a conta de quem aceitou; o convite
 * ainda em aberto é cancelado junto. A linha fica no banco (limites, alerta e painel do Master seguem contando).
 * Id que não é da pessoa, ou que já saiu da lista, é ignorado.
 */
final class LimparConvitesDeAmigosUseCase
{
    /** Teto de ids por pedido: a lista da pessoa é limitada pelos limites de envio, e o pedido não vira laço sem fim. */
    public const MAXIMO = 1000;
    public const NADA = 'Nenhum convite para limpar. Recarregue a página.';

    public function __construct(
        private readonly IndicacaoRepository $indicacoes,
        private readonly SituacaoDoConvite $situacao,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @param list<int> $ids */
    public function executar(array $ids, User $user): string
    {
        $agora = $this->relogio->now();
        $limpos = 0;
        $ultimo = null;
        foreach (\array_slice(array_values(array_unique($ids)), 0, self::MAXIMO) as $id) {
            $convite = $this->indicacoes->conviteDaListaDoUsuario($id, (int) $user->getId());
            if ($convite === null) {
                continue;
            }
            $convite->limpar($agora, $this->situacao->de($convite) === ConviteDeAmigoOutput::ENVIADO);
            $this->indicacoes->salvar($convite);
            $ultimo = $convite;
            ++$limpos;
        }
        if ($ultimo === null) {
            throw new IndicacaoRecusada(self::NADA);
        }
        $this->indicacoes->salvar($ultimo, true);

        return sprintf('%d convite(s) limpo(s) da lista.', $limpos);
    }
}
