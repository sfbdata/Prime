<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\Entity\MensagemDaMesa;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\MensagemDaMesaRepository;
use App\Voto\Service\AssembleiasDoCanalDaMesa;
use App\Voto\Service\TextoDoCanalDaMesa;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Alguém da equipe, logado, escreve à mesa pelo cartão do Acompanhar (desenho 18 de 09/12/26: "Votação", "Mensagem",
 * "Enviar"). A votação precisa ser de uma assembleia do canal da pessoa ({@see AssembleiasDoCanalDaMesa}): outra,
 * retirada ou de outro escritório é recusada como "Escolha a votação." Texto de 1 a 1000 caracteres.
 */
final class EnviarMensagemAMesaDaEquipeUseCase
{
    public function __construct(
        private readonly AssembleiasDoCanalDaMesa $canal,
        private readonly MensagemDaMesaRepository $mensagens,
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
        $mensagem = new MensagemDaMesa($pauta->getAssembleia(), $pauta, null, $pessoa, $nome, null, $texto, $this->relogio->now());
        $this->mensagens->salvar($mensagem);
        $this->em->flush();

        return $mensagem;
    }
}
