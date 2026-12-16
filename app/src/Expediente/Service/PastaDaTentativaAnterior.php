<?php

declare(strict_types=1);

namespace App\Expediente\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\DTO\CriarPastaDTO;
use App\Pasta\Entity\Pasta;
use App\Pasta\Repository\PastaRepository;
use App\Processo\Service\ValidadorNumeroCnj;

/**
 * "Importar em lote" sem pasta em dobro (M2.1 do Farlei, 16/12/2026).
 *
 * História: o navegador pede a pasta da linha e a resposta não chega (a conexão caiu) ou chega como erro 500. A pasta
 * pode ter nascido assim mesmo, porque a ligação ao Drive e o envio vêm depois de gravar. Quando a pessoa tenta de novo,
 * esta busca acha a pasta que a tentativa anterior deixou, e o lote segue com ela em vez de criar outra.
 *
 * É a da tentativa anterior a pasta viva, deste escritório, criada por ESTA pessoa depois da primeira tentativa, com os
 * mesmos dados lidos da linha, e que o navegador ainda não recebeu (`$confirmadas`): duas linhas com o mesmo cliente no
 * mesmo lote continuam sendo duas pastas (D3 da spec importar-pastas-em-lote.md).
 */
final class PastaDaTentativaAnterior
{
    /** O relógio da tentativa é o do navegador: a folga cobre a demora do pedido novo até chegar aqui. */
    private const FOLGA_EM_SEGUNDOS = 60;
    /** Ninguém retoma um lote depois disso: um valor maior no pedido não alarga a procura. */
    private const LIMITE_EM_SEGUNDOS = 86_400;

    public function __construct(
        private readonly PastaRepository $pastas,
        private readonly ValidadorNumeroCnj $cnj = new ValidadorNumeroCnj(),
    ) {
    }

    /**
     * @param string    $nomeTentado o nome do cliente na primeira tentativa (a pessoa pode ter corrigido a linha depois)
     * @param int       $tentouHa    há quantos segundos foi a primeira tentativa
     * @param list<int> $confirmadas ids das pastas que o navegador já recebeu
     */
    public function procurar(CriarPastaDTO $dto, string $nomeTentado, int $tentouHa, array $confirmadas, User $pessoa, Tenant $escritorio): ?Pasta
    {
        $desde = new \DateTimeImmutable(sprintf('-%d seconds', min(max($tentouHa, 0), self::LIMITE_EM_SEGUNDOS) + self::FOLGA_EM_SEGUNDOS));
        // A entidade guarda os textos aparados e em maiúsculas: a comparação usa a forma dela.
        $modelo = (new Pasta())->setNomeAcao($dto->nomeAcao)->setCodigoOrigem($dto->codigoOrigem);
        $nomes = array_values(array_unique(array_filter(
            array_map(static fn (?string $n): string => mb_strtoupper(trim((string) $n)), [$nomeTentado, $dto->nomeCliente]),
            static fn (string $n): bool => $n !== '',
        )));
        $processo = $this->digitosDoProcesso($dto->processoOrigem);

        foreach ($this->pastas->criadasPelaPessoaDesde($pessoa, $escritorio, $nomes, $desde) as $pasta) {
            // Conferido aqui, e não no SQL: a lista vem do navegador e não tem tamanho certo.
            if (!\in_array($pasta->getId(), $confirmadas, true)
                && $pasta->getNomeAcao() === $modelo->getNomeAcao()
                && $pasta->getCodigoOrigem() === $modelo->getCodigoOrigem()
                && $this->digitosDoProcesso($pasta->getProcessoOrigem()) === $processo) {
                return $pasta;
            }
        }

        return null;
    }

    /** Como a pasta grava: o número que não confere não entra nela. */
    private function digitosDoProcesso(?string $processo): string
    {
        return $processo !== null && $this->cnj->digitoVerificadorConfere($processo) ? (string) preg_replace('/\D+/', '', $processo) : '';
    }
}
