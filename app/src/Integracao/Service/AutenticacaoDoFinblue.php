<?php

declare(strict_types=1);

namespace App\Integracao\Service;

use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Repository\IntegracaoFinblueRepository;

/**
 * Quem está chamando a API do FinBlue: a integração dona do token de `Authorization: Bearer <token>`. Sem cabeçalho,
 * fora do formato (64 hex), token desconhecido ou vínculo desfeito, nulo, e a rota responde `401 token_invalido`.
 * A linha é achada pelo resumo SHA-256 e o resumo é conferido de novo com `hash_equals`.
 */
final class AutenticacaoDoFinblue
{
    public function __construct(
        private readonly IntegracaoFinblueRepository $repository,
    ) {
    }

    public function integracaoDoCabecalho(?string $authorization): ?IntegracaoFinblue
    {
        $token = TokenDoFinblue::doCabecalho($authorization);
        if ($token === null) {
            return null;
        }
        $resumo = TokenDoFinblue::resumo($token);
        $integracao = $this->repository->porToken($resumo);

        return $integracao !== null && $integracao->tokenConfere($resumo) ? $integracao : null;
    }
}
