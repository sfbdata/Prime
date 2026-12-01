<?php

declare(strict_types=1);

namespace App\Recompensa\Service;

use App\Contribua\DTO\PlanoDoCatalogo;
use App\Contribua\Service\CatalogoDePlanos;
use App\Master\Service\ApuracaoDeCustos;
use App\Master\UseCase\ConsultarContasUseCase;

/**
 * A receita mensal recorrente de hoje, em centavos, que o repasse ao caixa de recompensas usa: a mesma conta do KPI
 * "Receita recorrente" da seção Custos (por conta ativa, o plano vezes o multiplicador mais o convênio da UF nos modos
 * `dif` e `sem`), vinda de {@see ApuracaoDeCustos::receitaRecorrenteDeHoje()}. Não é final para os testes trocarem a fonte.
 */
class ReceitaRecorrenteDoMes
{
    public function __construct(
        private readonly ConsultarContasUseCase $contas,
        private readonly CatalogoDePlanos $catalogo,
    ) {
    }

    public function centavos(): int
    {
        return ApuracaoDeCustos::receitaRecorrenteDeHoje(
            $this->contas->executar(),
            array_map(static fn (PlanoDoCatalogo $p): array => [
                'codigo' => $p->codigo,
                'nome' => $p->nome,
                'cotaGb' => $p->cotaGb,
                'precoCentavos' => $p->precoCentavos,
                'ativo' => $p->ativo,
            ], $this->catalogo->todos()),
        );
    }
}
