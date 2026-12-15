<?php

declare(strict_types=1);

namespace App\Integracao\UseCase;

use App\Integracao\DTO\PedidoDeVinculoInput;
use App\Integracao\DTO\VinculoComFinblueOutput;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Exception\CodigoDeVinculoInvalidoException;
use App\Integracao\Exception\EscritorioForaDoArException;
use App\Integracao\Repository\DocumentosParaOFinblueRepository;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Service\CodigoDeVinculo;
use App\Integracao\Service\ContaDoEscritorioNoAr;
use App\Integracao\Service\TokenDoFinblue;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Psr\Clock\ClockInterface;

/**
 * O FinBlue troca o código de vínculo pelo token (`POST /api/finblue/vincular`, contrato §4.1, item 1). Quem chama é
 * o servidor do FinBlue, sem pessoa e sem sessão: o escritório é o da linha achada pelo resumo do código.
 *
 * O código vale 10 minutos e uma vez só; errado, vencido ou já usado dão o mesmo `codigo_invalido`. A linha fica
 * travada durante a troca, então duas trocas do mesmo código ao mesmo tempo não geram dois tokens. O token novo
 * (32 bytes) volta uma vez em hex; o banco guarda o resumo, e o token anterior, se havia, morre aqui. A gravação cai
 * na auditoria do próprio escritório (escopo da conta), sem pessoa.
 */
final class VincularPeloFinblueUseCase
{
    public function __construct(
        private readonly IntegracaoFinblueRepository $repository,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDeAuditoria,
        private readonly ClockInterface $relogio,
        private readonly ContaDoEscritorioNoAr $contaNoAr,
        private readonly DocumentosParaOFinblueRepository $documentos,
    ) {
    }

    /**
     * Conta do escritório fora do ar (suspensa, excluída ou suspensa a pedido): 403, e o código não é gasto.
     *
     * @throws CodigoDeVinculoInvalidoException
     * @throws EscritorioForaDoArException
     */
    public function executar(PedidoDeVinculoInput $pedido): VinculoComFinblueOutput
    {
        $codigo = CodigoDeVinculo::normalizar($pedido->codigo) ?? throw new CodigoDeVinculoInvalidoException();
        $resumo = CodigoDeVinculo::resumo($codigo);

        return $this->repository->emTransacao(function () use ($resumo, $pedido): VinculoComFinblueOutput {
            $integracao = $this->integracaoDoCodigo($resumo);
            $this->contaNoAr->exigir($integracao->getTenant());
            $token = TokenDoFinblue::gerar();
            $integracao->vincular(TokenDoFinblue::resumo($token), $pedido->organizacaoId, $pedido->organizacaoNome, $this->relogio->now());
            $this->escopoDeAuditoria->executarComoConta(
                (int) $integracao->getTenant()->getId(),
                fn () => $this->repository->salvar($integracao, flush: true),
            );
            // O código pode ligar outra conta do FinBlue: como as chaves, o "Sim" dado a cada documento não passa para ela.
            $this->documentos->esquecerRespostas($integracao->getTenant());

            return new VinculoComFinblueOutput($token, (string) $integracao->getTenant()->getName());
        });
    }

    /** A integração do código, só se o código confere e ainda vale. */
    private function integracaoDoCodigo(string $resumo): IntegracaoFinblue
    {
        $integracao = $this->repository->porCodigoParaTrocar($resumo);
        if ($integracao === null || !$integracao->codigoConfere($resumo) || !$integracao->codigoValeEm($this->relogio->now())) {
            throw new CodigoDeVinculoInvalidoException();
        }

        return $integracao;
    }
}
