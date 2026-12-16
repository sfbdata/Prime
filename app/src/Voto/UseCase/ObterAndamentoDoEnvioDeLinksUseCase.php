<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\AndamentoDoEnvioDeLinks;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;

/**
 * O andamento do último "Enviar links por e-mail" da assembleia, só leitura, para a tela se atualizar sozinha. Sai do
 * histórico do envio ({@see HistoricoDoEnvioDeLinks}), olhando a última linha de cada unidade desde o pedido:
 *  - saíram: `enviado` (só o e-mail aceito pelo servidor conta; com o worker parado o número não anda);
 *  - falharam: `desistiu` (a fila esgotou as tentativas) ou `recusado` (endereço inválido);
 *  - acabou: todas as unidades do pedido têm um resultado final (saiu, falhou, ignorada ou ganhou link novo).
 * `falhou` (a fila ainda vai tentar de novo) não é final.
 */
final class ObterAndamentoDoEnvioDeLinksUseCase
{
    private const FINAIS = [
        HistoricoDoEnvioDeLinks::ENVIADO, HistoricoDoEnvioDeLinks::DESISTIU, HistoricoDoEnvioDeLinks::RECUSADO,
        HistoricoDoEnvioDeLinks::IGNORADA, HistoricoDoEnvioDeLinks::NOVO_LINK,
    ];

    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly HistoricoDoEnvioDeLinks $historico,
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
        $porResultado = $this->historico->andamento((int) $tenant->getId(), (int) $assembleia->getId(), $rodada['marco']);
        $finais = array_sum(array_intersect_key($porResultado, array_flip(self::FINAIS)));

        return new AndamentoDoEnvioDeLinks(
            existe: true,
            total: $rodada['total'],
            enviados: min($rodada['total'], $porResultado[HistoricoDoEnvioDeLinks::ENVIADO] ?? 0),
            falhas: ($porResultado[HistoricoDoEnvioDeLinks::DESISTIU] ?? 0) + ($porResultado[HistoricoDoEnvioDeLinks::RECUSADO] ?? 0),
            concluido: $finais >= $rodada['total'],
            faltam: $faltam,
        );
    }
}
