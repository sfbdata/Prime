<?php

declare(strict_types=1);

namespace App\Contribua\DTO;

/**
 * As configurações só do Master que saíram da página Contribua para o painel do Master (pedido do Farlei, lote 2,
 * L2-M5, 27/11/2026). Desde 01/12/2026 (M10) moram na seção "Financeiro": o pagamento por cartão (gateway e últimas
 * assinaturas) e os pedidos de espaço na sub-aba "Pagamentos e atalhos"; o modo campanha na sub-aba "Campanhas".
 * A integração bancária se monta sozinha (`contribua_integracao_bancaria()`).
 */
final readonly class ConfiguracoesDoContribuaNoMasterView
{
    /** @param array<string, mixed> $pagamento o mesmo do `MontarPagamentoDoContribuaUseCase` (o parcial lê `pagamento.master`) */
    public function __construct(
        public array $pagamento,
        public PainelDePedidosDeEspacoView $pedidos,
        public ?PainelDaCampanhaView $campanha,
        /** @var array{liberacaoAutomatica: bool, horas: int, pixRecorrente: bool} caixa "Compra de espaço" (versão 136), sub-aba "Pagamentos e atalhos" */
        public array $compraDeEspaco = ['liberacaoAutomatica' => true, 'horas' => 24, 'pixRecorrente' => true],
    ) {
    }
}
