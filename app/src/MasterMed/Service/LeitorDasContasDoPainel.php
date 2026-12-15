<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\Painel\LeituraDasContasDoPainel;
use App\MasterMed\Entity\MedInscricao;
use App\MasterMed\Enum\TipoDaInscricao;
use App\MasterMed\Repository\MedConsumoDoMesRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedInscricaoRepository;

/**
 * A leitura das contas vivas que o painel do Master Med, o Relatório e as exportações dividem: quatro consultas, sempre
 * as mesmas, com 1 ou com 500 contas. Só leitura; nada clínico, nunca e-mail.
 */
final class LeitorDasContasDoPainel
{
    public function __construct(
        private readonly MedContaRepository $contas,
        private readonly MedInscricaoRepository $inscricoes,
        private readonly MedConsumoDoMesRepository $consumo,
    ) {
    }

    public function ler(): LeituraDasContasDoPainel
    {
        $porConta = [];
        foreach ($this->inscricoes->deContasVivas() as $inscricao) {
            $porConta[(int) $inscricao->getConta()->getId()][] = $inscricao;
        }

        return new LeituraDasContasDoPainel(
            $this->contas->vivas(),
            $porConta,
            $this->consumo->totaisPorContaViva(),
            $this->consumo->armazenamentoMaisRecentePorContaViva(),
        );
    }

    /** @param list<MedInscricao> $inscricoes */
    public static function principal(array $inscricoes): ?MedInscricao
    {
        foreach ($inscricoes as $inscricao) {
            if ($inscricao->getTipo() === TipoDaInscricao::Principal) {
                return $inscricao;
            }
        }

        return null;
    }

    public static function crm(?MedInscricao $inscricao): ?string
    {
        return $inscricao === null ? null : 'CRM/' . $inscricao->getUf() . ' ' . $inscricao->getNumero();
    }

    public static function rqe(?MedInscricao $inscricao): ?string
    {
        $rqe = $inscricao?->getRqe();

        return $rqe === null || trim($rqe) === '' ? null : trim($rqe);
    }
}
