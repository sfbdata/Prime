<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\AndamentoDoEnvioDeLinks;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use Psr\Clock\ClockInterface;

/**
 * O andamento do último "Enviar links por e-mail" da assembleia, só leitura, para a tela se atualizar sozinha. Sai do
 * histórico do envio ({@see HistoricoDoEnvioDeLinks}), olhando a última linha de cada unidade desde o pedido:
 *  - saíram: unidades da assembleia marcadas com o link enviado desde o pedido (só o e-mail aceito pelo servidor marca;
 *    com o worker parado o número não anda);
 *  - falharam: `desistiu` (a fila esgotou as tentativas) ou `recusado` (endereço inválido);
 *  - acabou: todas as unidades do pedido têm um resultado final (saiu, falhou, ignorada, ganhou link novo ou teve o e-mail trocado).
 * `falhou` (a fila ainda vai tentar de novo) não é final. `parado`: {@see SEGUNDOS_SEM_RESULTADO} sem linha nova.
 * A leitura do histórico usa os ids das unidades e o índice (entity_class, entity_id), com `id > marco`.
 */
final class ObterAndamentoDoEnvioDeLinksUseCase
{
    /** Sem nenhum resultado novo por este tempo e ainda faltando unidade: a tela para de consultar e diz que o envio parou. */
    public const SEGUNDOS_SEM_RESULTADO = 600;

    private const FINAIS = [
        HistoricoDoEnvioDeLinks::ENVIADO, HistoricoDoEnvioDeLinks::DESISTIU, HistoricoDoEnvioDeLinks::RECUSADO,
        HistoricoDoEnvioDeLinks::IGNORADA, HistoricoDoEnvioDeLinks::NOVO_LINK, HistoricoDoEnvioDeLinks::EMAIL_TROCADO,
    ];

    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly HistoricoDoEnvioDeLinks $historico,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(Tenant $tenant, int $assembleiaId): AndamentoDoEnvioDeLinks
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();
        $faltam = $this->unidades->contarParaEnvioDoLink($assembleia);
        $rodada = $this->historico->ultimaRodada((int) $tenant->getId(), (int) $assembleia->getId());
        if (null === $rodada) {
            return AndamentoDoEnvioDeLinks::nenhum($faltam);
        }
        // Só as unidades da rodada: numa rodada "só as falhas", o que sai de outra rodada ainda na fila não conta nesta.
        $ids = null === $rodada['unidades'] ? $this->unidades->idsDaAssembleia($assembleia) : array_map(strval(...), $rodada['unidades']);
        $lido = $this->historico->andamento((int) $tenant->getId(), $rodada['marco'], $ids);
        $porResultado = $lido['resultados'];
        $finais = (int) array_sum(array_intersect_key($porResultado, array_flip(self::FINAIS)));
        $concluido = $finais >= $rodada['total'];
        $ultimaAtividade = max($rodada['quando'], $lido['ultima'] ?? $rodada['quando']);

        return new AndamentoDoEnvioDeLinks(
            existe: true,
            total: $rodada['total'],
            // Quem recebeu o link desde o pedido: a marca na unidade (barata) é o fato; o histórico só diz quem falhou.
            enviados: min($rodada['total'], $this->unidades->contarEnviadasDesde($assembleia, $rodada['quando']->modify('-2 seconds'), $ids)),
            falhas: ($porResultado[HistoricoDoEnvioDeLinks::DESISTIU] ?? 0) + ($porResultado[HistoricoDoEnvioDeLinks::RECUSADO] ?? 0),
            concluido: $concluido,
            faltam: $faltam,
            parado: !$concluido && $this->relogio->now() > $ultimaAtividade->modify('+' . self::SEGUNDOS_SEM_RESULTADO . ' seconds'),
            restantes: max(0, $rodada['total'] - $finais),
        );
    }
}
