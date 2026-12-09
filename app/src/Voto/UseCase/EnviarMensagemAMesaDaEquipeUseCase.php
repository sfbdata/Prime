<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\Entity\MensagemDaMesa;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\MensagemDaMesaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Service\AssembleiasDoCanalDaMesa;
use App\Voto\Service\TextoDoCanalDaMesa;
use App\Voto\Service\TransacaoDoVoto;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Alguém da equipe, logado, escreve à mesa pelo cartão do Acompanhar (desenho 18 de 09/12/26: "Votação", "Mensagem",
 * "Enviar"). A votação precisa ser de uma assembleia do canal da pessoa ({@see AssembleiasDoCanalDaMesa}): outra,
 * retirada ou de outro escritório é recusada como "Escolha a votação." Texto de 1 a 1000 caracteres.
 *
 * O INSERT roda com a pauta TRAVADA e a assembleia relida: a exclusão do histórico trava as mesmas pautas, então um
 * envio que chega no meio dela espera o COMMIT e é recusado em vez de deixar mensagem na casca
 * (spec voto-excluir-historico-0912).
 */
final class EnviarMensagemAMesaDaEquipeUseCase
{
    public function __construct(
        private readonly AssembleiasDoCanalDaMesa $canal,
        private readonly MensagemDaMesaRepository $mensagens,
        private readonly PautaDaAssembleiaRepository $pautas,
        private readonly TransacaoDoVoto $transacao,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $relogio,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /** @throws OperacaoInvalidaNaAssembleiaException texto vazio ou longo, ou votação fora do canal da pessoa */
    public function executar(Tenant $tenant, User $pessoa, string $nome, ?int $pautaId, string $texto): MensagemDaMesa
    {
        $texto = TextoDoCanalDaMesa::valido($texto, $this->tradutor);
        $pauta = null === $pautaId ? null : AssembleiasDoCanalDaMesa::votacao($this->canal->daPessoa($tenant, $pessoa), $pautaId);
        if (null === $pauta) {
            throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.canal.escolha_votacao'));
        }
        $assembleia = $pauta->getAssembleia();
        $pautaId = (int) $pauta->getId();

        return $this->transacao->executar(function () use ($assembleia, $pautaId, $pessoa, $nome, $texto): MensagemDaMesa {
            $travada = $this->pautas->buscarTravadaDaAssembleia($pautaId, $assembleia);
            $this->em->refresh($assembleia);
            if (null === $travada || $assembleia->historicoExcluido()) {
                throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.canal.escolha_votacao'));
            }
            $mensagem = new MensagemDaMesa($assembleia, $travada, null, $pessoa, $nome, null, $texto, $this->relogio->now());
            $this->mensagens->salvar($mensagem);

            return $mensagem;
        });
    }
}
