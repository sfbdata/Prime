<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\ResultadoDoLoteDePautas;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use Psr\Log\LoggerInterface;

/**
 * A mesma ação da mesa em várias pautas da assembleia, uma de cada vez e em id crescente. Cada pauta tem a própria
 * transação (a da ação): se uma for recusada ou der erro, as outras seguem e o resultado diz qual foi e por quê.
 */
final class LoteDePautas
{
    private const PAUTA_SUMIU = 'Esta pauta não existe mais.';
    private const ERRO_AO_GRAVAR = 'Erro ao gravar. Tente de novo.';

    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<int>           $pautaIds
     * @param callable(int): void $acao     recebe o id da pauta; a recusa dela vira falha do lote
     */
    public function executar(Tenant $tenant, int $assembleiaId, array $pautaIds, callable $acao): ResultadoDoLoteDePautas
    {
        $feitas = 0;
        $falhas = [];
        foreach ($this->pautasPedidas($tenant, $assembleiaId, $pautaIds) as $pauta) {
            try {
                $acao((int) $pauta->getId());
                ++$feitas;
            } catch (OperacaoInvalidaNaAssembleiaException $recusa) {
                $falhas[] = ['pauta' => $pauta->getTitulo(), 'motivo' => $recusa->getMessage()];
            } catch (AssembleiaNaoEncontradaException) {
                $falhas[] = ['pauta' => $pauta->getTitulo(), 'motivo' => self::PAUTA_SUMIU];
            } catch (\Throwable $erro) {
                // As anteriores já estão gravadas: a tela precisa dizer o que foi feito, e não só mostrar uma página de erro.
                // Se o erro veio do banco, o EntityManager fecha e as seguintes também caem aqui: nenhuma é dada como feita.
                $this->logger->error('Voto: falha ao gravar uma pauta do lote da mesa.', ['pauta' => $pauta->getId(), 'exception' => $erro]);
                $falhas[] = ['pauta' => $pauta->getTitulo(), 'motivo' => self::ERRO_AO_GRAVAR];
            }
        }

        return new ResultadoDoLoteDePautas($feitas, $falhas);
    }

    /**
     * As pautas pedidas, sem repetir. Id que não é desta assembleia recusa o pedido inteiro antes de qualquer ação.
     *
     * @param list<int> $pautaIds
     *
     * @return list<PautaDaAssembleia>
     */
    private function pautasPedidas(Tenant $tenant, int $assembleiaId, array $pautaIds): array
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();
        $pedidas = array_unique($pautaIds);
        $pautas = array_values(array_filter(
            $assembleia->pautasNaOrdemDaTrava(),
            static fn (PautaDaAssembleia $p): bool => \in_array((int) $p->getId(), $pedidas, true),
        ));
        if (\count($pautas) !== \count($pedidas)) {
            throw new AssembleiaNaoEncontradaException();
        }

        return $pautas;
    }
}
