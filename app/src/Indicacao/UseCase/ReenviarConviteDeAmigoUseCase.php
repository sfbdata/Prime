<?php

declare(strict_types=1);

namespace App\Indicacao\UseCase;

use App\Comercial\Envio\CarteiroInterface;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Indicacao\DTO\ConviteDeAmigoOutput;
use App\Indicacao\Entity\Indicacao;
use App\Indicacao\Exception\IndicacaoRecusada;
use App\Indicacao\Repository\IndicacaoRepository;
use App\Indicacao\Service\ConviteDeIndicacaoPorEmail;
use App\Indicacao\Service\RegistroDeIndicacao;
use App\Indicacao\Service\SituacaoDoConvite;
use Psr\Clock\ClockInterface;

/**
 * "Reenviar" na lista da tela Convidar Amigos (desenho 19 VS 30.11.26): manda o mesmo e-mail de novo, até 3 vezes por
 * convite, renova a validade de 7 dias e reabre um convite cancelado ou expirado. Só para quem enviou; o aceito não
 * reenvia, nem quem já criou a conta depois do convite. Passa pelas mesmas travas do envio (cadastro completo, pausa, limites) e, como ele, numa transação: falha
 * no envio desfaz o reenvio. O reenvio não é indicação nova: não conta nos limites nem no alerta.
 */
final class ReenviarConviteDeAmigoUseCase
{
    public const NAO_ENCONTRADO = 'Convite não encontrado. Recarregue a página.';
    public const LIMITE = 'Limite de 3 reenvios atingido.';
    public const JA_TEM_CONTA = 'Esse amigo já criou a conta depois do convite. Não é preciso reenviar.';

    public function __construct(
        private readonly RegistroDeIndicacao $registro,
        private readonly IndicacaoRepository $indicacoes,
        private readonly SituacaoDoConvite $situacao,
        private readonly ConviteDeIndicacaoPorEmail $convites,
        private readonly CarteiroInterface $carteiro,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** Devolve a mensagem de sucesso; recusa com {@see IndicacaoRecusada}. */
    public function executar(int $conviteId, User $user, ?Tenant $escritorio): string
    {
        return $this->registro->comTrava($user, function () use ($conviteId, $user, $escritorio): string {
            $convite = $this->indicacoes->conviteDaListaDoUsuario($conviteId, (int) $user->getId())
                ?? throw new IndicacaoRecusada(self::NAO_ENCONTRADO);
            if ($this->situacao->de($convite) === ConviteDeAmigoOutput::ACEITO) {
                throw new IndicacaoRecusada(IndicarPorEmailUseCase::JA_ACEITOU);
            }
            if ($convite->getReenvios() >= Indicacao::MAX_REENVIOS) {
                throw new IndicacaoRecusada(self::LIMITE);
            }
            $this->exigirQueAindaFazSentido($convite, $user, $escritorio);
            $convite->reenviar($this->relogio->now());
            $this->indicacoes->salvar($convite);
            $this->carteiro->enviar($this->convites->mensagem($convite, $user));

            return sprintf('Convite reenviado para %s.', (string) $convite->getEmail());
        });
    }

    /**
     * Como no envio novo: não vai a quem já é do meu escritório nem duplica um convite em aberto para o mesmo e-mail.
     * E não vai a quem já criou a conta depois do convite: senão a conta feita com o convite vencido viraria
     * "Aceito" só por causa do reenvio.
     */
    private function exigirQueAindaFazSentido(Indicacao $convite, User $user, ?Tenant $escritorio): void
    {
        $email = (string) $convite->getEmail();
        $id = (int) $convite->getId();
        if ($this->indicacoes->conviteJaVirouConta($id)) {
            throw new IndicacaoRecusada(self::JA_TEM_CONTA);
        }
        if ($escritorio !== null && $this->indicacoes->emailEhMembroDoEscritorio($email, (int) $escritorio->getId())) {
            throw new IndicacaoRecusada(IndicarPorEmailUseCase::JA_FAZ_PARTE);
        }
        if ($this->indicacoes->conviteQueBarraONovo((int) $user->getId(), $email, $this->relogio->now(), $id) !== null) {
            throw new IndicacaoRecusada(IndicarPorEmailUseCase::JA_EM_ABERTO);
        }
    }
}
