<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Message\EnviarLinkDaUnidade;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Enviar links por e-mail": um clique coloca na fila TODAS as unidades aptas, com e-mail e sem o link atual enviado.
 * A requisição só enfileira e volta na hora; quem manda cada e-mail é o worker, uma unidade por vez
 * ({@see EnviarLinkDaUnidadeUseCase}). Só depois de publicada.
 *
 * Primeiro grava a linha "solicitado" do histórico (abre a rodada e guarda o total, que a tela usa no "Enviando: 40 de
 * 107"), depois despacha uma {@see EnviarLinkDaUnidade} por unidade. A ordem importa: o que o worker grava depois tem
 * id maior que o do pedido. Dois cliques seguidos não mandam dois e-mails: o worker confere de novo na hora.
 *
 * Se o transporte da fila falhar no meio do despacho, o erro sobe: o que já entrou na fila segue e o resto fica
 * pendente (a unidade só sai de "pendente" com o e-mail aceito pelo servidor).
 */
final class EnfileirarEnvioDosLinksUseCase
{
    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly HistoricoDoEnvioDeLinks $historico,
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
    ) {
    }

    /** @return int quantas unidades foram para a fila */
    public function executar(Tenant $tenant, int $assembleiaId, ?User $ator = null): int
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();
        if (EstadoDaAssembleia::Publicada !== $assembleia->getEstado()) {
            throw new OperacaoInvalidaNaAssembleiaException('Publique a assembleia antes de enviar os links.');
        }
        $ids = $this->unidades->idsParaEnvioDoLink($assembleia);
        if ([] === $ids) {
            throw new OperacaoInvalidaNaAssembleiaException('Não há ninguém para enviar: todas as unidades aptas com e-mail já receberam o link.');
        }
        $this->abrirRodada($tenant, $assembleia, $ator, \count($ids));
        foreach ($ids as $unidadeId) {
            $this->bus->dispatch(new EnviarLinkDaUnidade($unidadeId, (int) $tenant->getId(), (int) $assembleia->getId(), $ator?->getId()));
        }

        return \count($ids);
    }

    private function abrirRodada(Tenant $tenant, Assembleia $assembleia, ?User $ator, int $total): void
    {
        $this->historico->solicitou((int) $tenant->getId(), $assembleia, $ator, $total);
        $this->em->flush();
    }
}
