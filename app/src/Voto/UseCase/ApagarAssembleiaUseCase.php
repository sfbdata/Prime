<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Voto\Armazenamento\ChavesDoVoto;
use App\Voto\Entity\Assembleia;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Service\FotosDasCandidaturas;
use App\Voto\Service\SerializacaoDaConfiguracao;
use App\Voto\Service\TransacaoDoVoto;

/**
 * Apaga para sempre a votação que não está ativa (sem pauta aberta, suspensa ou programada para abrir: teste, arquivada, nunca aberta ou encerrada): votos,
 * unidades, candidaturas, edital e ata saem juntos, pelo ON DELETE CASCADE do banco, como na simulação. Quem confirma
 * digita o nome da assembleia ou APAGAR; sem isso nada é apagado. O `audit_log` registra a exclusão (a assembleia é
 * `Auditavel`). As fotos e o edital só saem do armazenamento depois do COMMIT.
 *
 * Todas as pautas são relidas TRAVADAS antes da conferência: uma abertura que está acontecendo agora termina primeiro e
 * a votação recém-aberta não é apagada.
 */
final class ApagarAssembleiaUseCase
{
    public const PALAVRA_DE_CONFIRMACAO = 'APAGAR';

    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly PautaDaAssembleiaRepository $pautas,
        private readonly SerializacaoDaConfiguracao $serializacao,
        private readonly TransacaoDoVoto $transacao,
        private readonly FotosDasCandidaturas $fotos,
    ) {
    }

    public function executar(Tenant $tenant, int $assembleiaId, string $confirmacao): void
    {
        $this->serializacao->executar($tenant, $assembleiaId, function () use ($tenant, $assembleiaId, $confirmacao): void {
            $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
                ?? throw new AssembleiaNaoEncontradaException();
            $arquivos = $this->transacao->executar(function () use ($assembleia, $confirmacao): array {
                foreach ($assembleia->pautasNaOrdemDaTrava() as $pauta) {
                    $this->pautas->buscarTravadaDaAssembleia((int) $pauta->getId(), $assembleia);
                }
                $this->assembleias->reler($assembleia);

                return $this->remover($assembleia, $confirmacao);
            });
            $this->fotos->descartar($arquivos, 'votação apagada');
        });
    }

    /** @return list<ChaveDeArquivo> as chaves dos arquivos que saem do armazenamento depois do COMMIT */
    private function remover(Assembleia $assembleia, string $confirmacao): array
    {
        $assembleia->exigirApagavel();
        $digitado = mb_strtolower(trim($confirmacao));
        if ('' === $digitado || ($digitado !== mb_strtolower(self::PALAVRA_DE_CONFIRMACAO) && $digitado !== mb_strtolower(trim($assembleia->getTitulo())))) {
            throw new OperacaoInvalidaNaAssembleiaException('Para apagar, digite o nome da assembleia ou ' . self::PALAVRA_DE_CONFIRMACAO . '.');
        }
        $arquivos = [];
        foreach ($assembleia->getPautas() as $pauta) {
            $arquivos = [...$arquivos, ...FotosDasCandidaturas::chavesDaPauta($pauta)];
        }
        if ($assembleia->temEdital()) {
            $arquivos[] = ChavesDoVoto::edital($assembleia);
        }
        $this->assembleias->remover($assembleia, flush: true);

        return $arquivos;
    }
}
