---
tipo: novidade
---
## Changelog
- Painel do Master, seção "Recompensas": novo bloco "Caixa de recompensas" no alto da seção, antes dos números do programa (pedido de 01/12, M10.3). Mostra o saldo do caixa (verde, ou vermelho quando não cobre o que os indicadores têm a receber), o total "a pagar aos indicadores", um aviso de falta e os 6 últimos movimentos (data, descrição e valor, "+" verde na entrada e "−" vermelho na saída).
- "Aporte" abre uma janela com o valor e a origem (padrão "Aporte do Master"). "Repassar receita do mês" mostra o percentual, a receita e o valor, e só grava depois da confirmação; o servidor calcula a receita mensal recorrente das contas ativas (plano, pacote e convênio) e o repasse, e recusa com "Sem receita no mês para repassar." quando dá zero. O campo "Repasse automático" (0 a 100%, padrão 20) fica gravado na configuração global (`indicacao.repassePercent`).
- Dar baixa passa a sair do caixa: o servidor trava o caixa e recusa o pagamento acima do saldo ("Caixa de recompensas insuficiente (saldo R$ X). Faça um aporte antes de pagar."). Cada baixa grava uma saída "Pagamento a <nome>" na mesma transação, para qualquer forma de pagamento.
- Rotas novas (só Master, CSRF): `POST /master/recompensas/caixa/aporte`, `/caixa/receita` e `/caixa/repasse`; o `GET /master/recompensas` traz o `caixa`. Tabela nova `recompensa_caixa_movimento` (migration `Version20261201160000`, aditiva). Aporte, repasse e troca do percentual entram na Trilha de Auditoria da plataforma.

## Para o cliente
- O Master agora acompanha o dinheiro do programa "Indique e ganhe" em um caixa próprio. Ele coloca dinheiro no caixa (aporte) ou repassa uma parte da receita do mês, vê o saldo e os últimos movimentos, e o sistema avisa quando o caixa não cobre o que os indicadores têm a receber. Ao registrar um pagamento de recompensa, o valor sai do caixa. Quem indica amigos continua recebendo do mesmo jeito: essa tela é só do Master.
