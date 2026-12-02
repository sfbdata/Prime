<?php

declare(strict_types=1);

namespace App\Integracao\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\DTO\IntegracaoFinblueOutput;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Exception\SemPermissaoNaIntegracaoException;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Service\CodigoDeVinculo;
use App\Integracao\Service\PrimarioDoEscritorio;
use App\Integracao\Service\VisaoDaIntegracaoFinblue;
use Psr\Clock\ClockInterface;

/**
 * O primário clica em "Vincular ao FinBlue": nasce um código de vínculo de uso único, que vale 10 minutos, para ser
 * informado no FinBlue (contrato §4.1, item 1). O código só aparece nesta resposta; o banco guarda o resumo SHA-256.
 * Gerar de novo troca o código (o anterior deixa de valer). A primeira vez cria a linha da integração.
 */
final class GerarCodigoDeVinculoUseCase
{
    /** Tentativas de sortear um código cujo resumo ainda não está em uso (a colisão é rara: 32^8 combinações). */
    private const TENTATIVAS = 5;

    public function __construct(
        private readonly PrimarioDoEscritorio $primario,
        private readonly IntegracaoFinblueRepository $repository,
        private readonly VisaoDaIntegracaoFinblue $visao,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @throws SemPermissaoNaIntegracaoException */
    public function executar(Tenant $tenant, User $usuario): IntegracaoFinblueOutput
    {
        $this->primario->exigir($usuario, $tenant);
        $integracao = $this->repository->doEscritorio($tenant) ?? new IntegracaoFinblue($tenant);
        $codigo = $this->codigoLivre();
        $integracao->gerarCodigo(CodigoDeVinculo::resumo($codigo), $usuario, $this->relogio->now());
        $this->repository->salvar($integracao, flush: true);

        return $this->visao->montar($integracao, $codigo);
    }

    private function codigoLivre(): string
    {
        for ($i = 1; $i < self::TENTATIVAS; ++$i) {
            $codigo = CodigoDeVinculo::gerar();
            if (!$this->repository->existeCodigo(CodigoDeVinculo::resumo($codigo))) {
                return $codigo;
            }
        }

        // A última tentativa vai sem conferir: o índice único do banco recusa a colisão em vez de gravar duas iguais.
        return CodigoDeVinculo::gerar();
    }
}
