<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Ponto\DTO\FalhaDaFacialOutput;
use App\Ponto\DTO\MedicaoDoEscritorioOutput;
use App\Ponto\Repository\MedicaoDaFacialRepository;

/**
 * A taxa de falha da facial por escritório e por pessoa (M19.1, spec facial-sem-fornecedor-m19-1, seção 7; PR 5).
 *
 * Quem: só o Master, em Configurações globais (o controller exige ROLE_SUPER_ADMIN). Para quê: medir antes de ligar a
 * chave `ponto-facial` para os clientes. Os números são os contadores do `ponto_cadastro_facial`: cada passagem pela
 * câmera, no cadastro e na batida, desde a última zeragem. Quem ainda não tentou não aparece. Só leitura.
 */
final class ConsultarMedicaoDaFacialUseCase
{
    public function __construct(
        private readonly MedicaoDaFacialRepository $medicao,
    ) {
    }

    /** @return list<MedicaoDoEscritorioOutput> */
    public function executar(): array
    {
        // Pelo id: dois escritórios podem ter o mesmo nome.
        $nomes = [];
        $pessoas = [];
        foreach ($this->medicao->porPessoa() as $linha) {
            $nomes[$linha['escritorioId']] = $linha['escritorio'];
            $pessoas[$linha['escritorioId']][] = new FalhaDaFacialOutput($linha['pessoa'], $linha['tentativas'], $linha['falhas']);
        }

        return array_map(
            static fn (int $id): MedicaoDoEscritorioOutput => new MedicaoDoEscritorioOutput($nomes[$id], $pessoas[$id]),
            array_keys($nomes),
        );
    }
}
