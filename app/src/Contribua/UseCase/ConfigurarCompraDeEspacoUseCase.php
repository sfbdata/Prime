<?php

declare(strict_types=1);

namespace App\Contribua\UseCase;

use App\Contribua\Repository\ConfiguracaoDoEspacoRepository;

/**
 * Caixa "Compra de espaço" do Master (desenho 05, Financeiro > Pagamentos e atalhos, versão 136): a chave "Liberar as
 * opções de compra automaticamente" e o "Tempo de exibição das opções de compra" (1 a 720 horas). Global, vale para
 * todos os escritórios. A autorização (`ROLE_SUPER_ADMIN`) é do controller que chama; a Trilha grava a mudança
 * (`ConfiguracaoDoEspaco` é auditável).
 */
final class ConfigurarCompraDeEspacoUseCase
{
    public function __construct(
        private readonly ConfiguracaoDoEspacoRepository $configuracoes,
    ) {
    }

    /** `$pixRecorrente` nulo mantém o valor gravado (a chave "Pix recorrente" é opcional no pedido). */
    public function executar(bool $liberacaoAutomatica, int $horasDeExibicao, ?bool $pixRecorrente = null): void
    {
        $configuracao = $this->configuracoes->atual();
        $configuracao->definirCompraDeEspaco($liberacaoAutomatica, $horasDeExibicao);
        if ($pixRecorrente !== null) {
            $configuracao->definirPixRecorrente($pixRecorrente);
        }
        $this->configuracoes->salvar($configuracao, flush: true);
    }
}
