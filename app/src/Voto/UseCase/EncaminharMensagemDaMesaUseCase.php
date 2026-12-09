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
use App\Voto\Service\TransacaoDoVoto;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A mesa encaminha uma mensagem a alguém da equipe da assembleia (desenho 18 de 09/12/26: "Encaminhar para", "Encaminhado
 * para X."). Só quem conduz (nível Editar). O destino precisa ser uma pessoa da equipe da assembleia com conta
 * ({@see AssembleiasDoCanalDaMesa::destinos()}); senão, "Escolha quem atende." A mensagem passa a "Com {nome}" e a
 * pessoa pode respondê-la. Respondida não se encaminha.
 *
 * Mensagem de outro escritório, de assembleia que a pessoa não vê, arquivada ou fora do canal: 404. Vê mas não conduz: 403.
 */
final class EncaminharMensagemDaMesaUseCase
{
    public function __construct(
        private readonly AssembleiasDoCanalDaMesa $canal,
        private readonly MensagemDaMesaRepository $mensagens,
        private readonly TransacaoDoVoto $transacao,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $relogio,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /**
     * @throws AssembleiaNaoEncontradaException      404
     * @throws SemPermissaoNoCanalDaMesaException     403
     * @throws OperacaoInvalidaNaAssembleiaException  destino fora da equipe ou mensagem já respondida
     */
    public function executar(Tenant $tenant, User $pessoa, string $nome, int $mensagemId, ?int $destinoId): MensagemDaMesa
    {
        $daPessoa = $this->canal->daPessoa($tenant, $pessoa);

        return $this->transacao->executar(function () use ($tenant, $nome, $mensagemId, $destinoId, $daPessoa): MensagemDaMesa {
            $mensagem = $this->mensagens->buscarDoEscritorioTravada($mensagemId, $tenant);
            $nivel = null === $mensagem ? null : ($daPessoa[(int) $mensagem->getAssembleia()->getId()]['nivel'] ?? null);
            if (null === $mensagem || null === $nivel) {
                throw new AssembleiaNaoEncontradaException();
            }
            if (NivelNaAssembleia::Editar !== $nivel) {
                throw new SemPermissaoNoCanalDaMesaException();
            }
            if ($mensagem->respondida()) {
                throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.canal.ja_respondida'));
            }
            $destinos = $this->canal->destinos($mensagem->getAssembleia());
            if (null === $destinoId || !isset($destinos[$destinoId])) {
                throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.canal.escolha_destino'));
            }
            $destino = $this->em->getReference(User::class, $destinoId);
            $mensagem->encaminhar($destino, $destinos[$destinoId]['nome'], $nome, $this->relogio->now());

            return $mensagem;
        });
    }
}
