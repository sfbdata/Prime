<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\Entity\MensagemDaMesa;
use App\Voto\Enum\NivelNaAssembleia;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Exception\SemPermissaoNoCanalDaMesaException;
use App\Voto\Repository\MensagemDaMesaRepository;
use App\Voto\Service\AssembleiasDoCanalDaMesa;
use App\Voto\Service\TextoDoCanalDaMesa;
use App\Voto\Service\TransacaoDoVoto;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A mesa responde uma mensagem do canal (desenho 18 de 09/12/26: "Responder", "Resposta registrada."). Responde quem
 * conduz a assembleia (nível Editar) ou a pessoa a quem a mensagem foi encaminhada. Uma resposta só; a mensagem é travada
 * para duas respostas ao mesmo tempo não passarem. O morador vê a resposta no próprio link.
 *
 * Mensagem de outro escritório, de assembleia que a pessoa não vê, arquivada ou fora do canal: 404. Vê mas não pode: 403.
 */
final class ResponderMensagemDaMesaUseCase
{
    public function __construct(
        private readonly AssembleiasDoCanalDaMesa $canal,
        private readonly MensagemDaMesaRepository $mensagens,
        private readonly TransacaoDoVoto $transacao,
        private readonly ClockInterface $relogio,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /**
     * @throws AssembleiaNaoEncontradaException      404
     * @throws SemPermissaoNoCanalDaMesaException     403
     * @throws OperacaoInvalidaNaAssembleiaException  resposta vazia ou longa, ou já respondida
     */
    public function executar(Tenant $tenant, User $pessoa, string $nome, int $mensagemId, string $resposta): MensagemDaMesa
    {
        $resposta = TextoDoCanalDaMesa::valido($resposta, $this->tradutor);
        $daPessoa = $this->canal->daPessoa($tenant, $pessoa);

        return $this->transacao->executar(function () use ($tenant, $pessoa, $nome, $mensagemId, $resposta, $daPessoa): MensagemDaMesa {
            $mensagem = $this->mensagens->buscarDoEscritorioTravada($mensagemId, $tenant);
            $nivel = null === $mensagem ? null : ($daPessoa[(int) $mensagem->getAssembleia()->getId()]['nivel'] ?? null);
            if (null === $mensagem || null === $nivel) {
                throw new AssembleiaNaoEncontradaException();
            }
            if (NivelNaAssembleia::Editar !== $nivel && !$mensagem->encaminhadaA($pessoa)) {
                throw new SemPermissaoNoCanalDaMesaException();
            }
            if ($mensagem->respondida()) {
                throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.canal.ja_respondida'));
            }
            $mensagem->responder($resposta, $pessoa, $nome, $this->relogio->now());

            return $mensagem;
        });
    }
}
