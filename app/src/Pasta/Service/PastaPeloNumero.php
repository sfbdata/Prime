<?php

declare(strict_types=1);

namespace App\Pasta\Service;

use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Pasta\Repository\PastaRepository;

/**
 * Resolve o número da pasta (o NUP que o usuário vê no título, como 1465 ou 10A) para a pasta do escritório,
 * para o endereço `/pasta/numero/{numero}` (pedido do dono de 17/12/2026, M2).
 *
 * O número NÃO é garantido único: só vale como endereço quando aponta para UMA pasta. Regra:
 *  - uma única pasta viva com o número: é ela;
 *  - mais de uma viva: `null` (não escolhe calado; o endereço pelo número não existe e o link por id segue valendo);
 *  - nenhuma viva e UMA só na lixeira: é ela (a lápide abre pelo número igual abre pelo id);
 *  - qualquer outro caso: `null`.
 * Sempre recortado pelo escritório informado: número de outro escritório não acha nada (404 na rota).
 */
final class PastaPeloNumero
{
    /**
     * O que a rota `*_por_numero` aceita no `{numero}`: um segmento só, sem barra (12/2020 não cabe num caminho).
     * As 3 rotas usam esta constante e `enderecoPeloNumero` confere por ela, para a tela nunca pedir à rota um valor
     * que ela recusa (o `path()` lançaria e a tela daria 500).
     */
    public const REQUISITO_DO_NUMERO = '[^/]+';

    public function __construct(private readonly PastaRepository $pastas)
    {
    }

    public function resolver(string $numero, Tenant $tenant): ?Pasta
    {
        if (trim($numero) === '') {
            return null;
        }

        $vivas = $this->pastas->porNupDoEscritorio($numero, $tenant, naLixeira: false);
        if ($vivas !== []) {
            return count($vivas) === 1 ? $vivas[0] : null;
        }

        $naLixeira = $this->pastas->porNupDoEscritorio($numero, $tenant, naLixeira: true);

        return count($naLixeira) === 1 ? $naLixeira[0] : null;
    }

    /**
     * O número da pasta serve de endereço dela? Só quando resolve para ELA mesma (único e vivo, ou a única da lixeira).
     * Devolve o número para o endereço, ou `null` (também quando a rota não aceitaria o número, como "12/2020").
     */
    public function enderecoPeloNumero(Pasta $pasta, Tenant $tenant): ?string
    {
        $nup = $pasta->getNup();
        if ($nup === null || preg_match('#^' . self::REQUISITO_DO_NUMERO . '$#Du', trim($nup)) !== 1) {
            return null; // vazio ou com "/": a pasta segue abrindo só por id
        }
        if (\in_array(trim($nup), ['.', '..'], true)) {
            return null; // o navegador lê "." e ".." como pasta do caminho e trocaria o endereço por outro
        }

        return $this->resolver($nup, $tenant)?->getId() === $pasta->getId() ? trim($nup) : null;
    }
}
