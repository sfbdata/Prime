<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\DTO\SituacaoDoEnvioDoLink;
use App\Voto\Entity\Assembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Message\EnviarLinkDaUnidade;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use App\Voto\Service\SituacaoDoEnvioPorUnidade;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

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
 * pendente (a unidade só sai de "pendente" com o e-mail aceito pelo servidor); a linha do pedido é corrigida para o
 * total que de fato entrou na fila, e o andamento da tela fecha.
 *
 * Cada mensagem leva um {@see DelayStamp} crescente ({@see ESPERA_ENTRE_LINKS_MS} por posição), para não ocupar o worker
 * de uma vez só com 1.500 links.
 */
final class EnfileirarEnvioDosLinksUseCase
{
    /** Espera crescente entre um link e o seguinte na fila (vazão de cerca de 30 por minuto, no ritmo de hoje). */
    public const ESPERA_ENTRE_LINKS_MS = 2000;

    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly HistoricoDoEnvioDeLinks $historico,
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
        private readonly SituacaoDoEnvioPorUnidade $situacoes,
    ) {
    }

    /**
     * @param bool $soFalhas true = "Reenviar só as falhas": só as unidades cuja última tentativa falhou e que um novo envio
     *                       pode resolver (endereço inválido fica de fora até ser corrigido)
     *
     * @return int quantas unidades foram para a fila
     */
    public function executar(Tenant $tenant, int $assembleiaId, ?User $ator = null, bool $soFalhas = false): int
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();
        if (EstadoDaAssembleia::Publicada !== $assembleia->getEstado()) {
            throw new OperacaoInvalidaNaAssembleiaException('Publique a assembleia antes de enviar os links.');
        }
        $ids = $soFalhas ? $this->idsDasFalhas($assembleia) : $this->unidades->idsParaEnvioDoLink($assembleia);
        if ([] === $ids) {
            throw new OperacaoInvalidaNaAssembleiaException($soFalhas ? 'Nenhum envio com falha para repetir.' : 'Não há ninguém para enviar: todas as unidades aptas com e-mail já receberam o link.');
        }
        $pedido = $this->historico->solicitou((int) $tenant->getId(), $assembleia, $ator, $ids);
        $this->em->flush();
        $naFila = 0;
        try {
            foreach ($ids as $posicao => $unidadeId) {
                // Cada link espera um pouco mais que o anterior: o comprovante de quem vota e a fila `async` têm vez entre um e outro.
                $this->bus->dispatch(
                    new EnviarLinkDaUnidade($unidadeId, (int) $tenant->getId(), (int) $assembleia->getId(), $ator?->getId()),
                    [new DelayStamp($posicao * self::ESPERA_ENTRE_LINKS_MS)],
                );
                ++$naFila;
            }
        } catch (\Throwable $falha) {
            // A rodada vale só pelo que entrou na fila: o andamento não espera por quem nunca foi enfileirado.
            $this->historico->fecharRodadaCom($pedido, $naFila);
            $this->em->flush();

            throw $falha;
        }

        return $naFila;
    }

    /** @return list<int> */
    private function idsDasFalhas(Assembleia $assembleia): array
    {
        $falhas = array_filter(
            $this->situacoes->daAssembleia($assembleia, $this->unidades->listarDaAssembleia($assembleia)),
            static fn (SituacaoDoEnvioDoLink $s): bool => $s->valeTentarDeNovo(),
        );

        return array_keys($falhas);
    }
}
