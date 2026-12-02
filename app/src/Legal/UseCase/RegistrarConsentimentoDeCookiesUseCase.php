<?php

declare(strict_types=1);

namespace App\Legal\UseCase;

use App\Entity\Auth\User;
use App\Legal\DTO\RegistrarConsentimentoInput;
use App\Legal\Entity\ConsentimentoCookies;
use App\Legal\Enum\EscolhaDeCookies;
use App\Legal\Repository\ConsentimentoCookiesRepository;
use Psr\Clock\ClockInterface;

/**
 * Registra a escolha de cookies de quem usou o aviso ou a janela (spec docs/specs/metricas-e-consentimento-login-v137.md §3).
 * Quem dispara: POST /cookies/consentimento, público (visitante) ou com sessão (guarda o usuário). Sem IP, sem navegador.
 *
 * Escolha fora da regra (não é um dos três nomes, categoria que não é booleano, "aceitou" sem as três ligadas, "recusou" com
 * alguma ligada) não grava e devolve false: o número do Master não pode ser inflado por quem escreve à mão. A versão gravada é
 * sempre a vigente do servidor (hoje 1); a que o navegador manda é ignorada.
 */
final class RegistrarConsentimentoDeCookiesUseCase
{
    public const VERSAO_VIGENTE = 1;

    public function __construct(
        private readonly ConsentimentoCookiesRepository $consentimentos,
        private readonly ClockInterface $clock,
    ) {
    }

    public function executar(RegistrarConsentimentoInput $entrada, ?User $usuario): bool
    {
        $escolha = \is_string($entrada->escolha) ? EscolhaDeCookies::tryFrom($entrada->escolha) : null;
        if ($escolha === null || !\is_bool($entrada->funcionalidade) || !\is_bool($entrada->desempenho) || !\is_bool($entrada->publicidade)) {
            return false;
        }
        $ligadas = [$entrada->funcionalidade, $entrada->desempenho, $entrada->publicidade];
        if (($escolha === EscolhaDeCookies::Aceitou && \in_array(false, $ligadas, true))
            || ($escolha === EscolhaDeCookies::Recusou && \in_array(true, $ligadas, true))) {
            return false;
        }
        // A versão gravada é a vigente do servidor: o número que o navegador manda não prova nada.
        $versao = self::VERSAO_VIGENTE;
        $this->consentimentos->salvar(
            new ConsentimentoCookies($usuario, $versao, $escolha, $entrada->funcionalidade, $entrada->desempenho, $entrada->publicidade, \DateTimeImmutable::createFromInterface($this->clock->now())),
            true,
        );

        return true;
    }
}
