---
tipo: novidade
---
## Changelog
- Pix recorrente na assinatura de espaço, parte 2 (spec `docs/specs/contribua-pix-automatico-m12-1.md`, desenho `docs/design/contribua-v136-02-12-26/`): o checkout ganha o rádio "Forma de pagamento" (Pix recorrente ou cartão, cartão escolhido ao abrir), o passo do CPF/CNPJ do pagador e o passo com o QR e "Copiar código Pix". `IniciarAssinaturaUseCase` recebe a forma; Pix devolve `modo: pix` com o QR. Rota nova `GET /contribua/assinatura/{id}/pix` (`contribua_assinatura_pix`) reabre o QR do pedido do próprio escritório.
- Painel Master, Financeiro: chave "Pix recorrente" (nasce ligada), gravada com trilha "Pagamento do espaço". Sem a chave, ou com gateway que não assina por Pix, o checkout fica como antes.
- Assinatura criada fora do Pix que o Asaas não deixou apagar: log crítico e aviso ao Master com o id para cancelar no painel do gateway.
- O cartão não muda: mesmo JSON, mesmo caminho; um pedido Pix não ligado nunca é reaproveitado pelo cartão.

## Para o cliente
- Na compra de espaço do Contribua, dá para escolher pagar por Pix recorrente em vez do cartão: você informa o CPF ou CNPJ de quem paga, lê o QR no aplicativo do banco, paga a primeira mensalidade e autoriza as próximas, que passam a ser debitadas por Pix todo mês. Para parar, cancele em Meu Perfil ou no próprio banco.
- No painel Master há uma chave "Pix recorrente" para ligar ou desligar essa opção para todos os escritórios.
