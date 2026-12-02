---
tipo: novidade
---
## Changelog
- Pix recorrente (Pix Automático do Asaas) na assinatura de espaço, parte 1 (spec `docs/specs/contribua-pix-automatico-m12-1.md`): o `GatewayAsaas` cria o cliente e a assinatura com `billingType` PIX e `pixAutomaticAuthorizationMode` OPTIONAL, lê o QR da cobrança em aberto, consulta a autorização da assinatura e reconsulta nos avisos `PIX_AUTOMATIC_RECURRING_AUTHORIZATION_*`. Se o Asaas criar a assinatura como boleto, ela é apagada na hora. O caminho do cartão não muda.
- Migration `Version20261202160000`: `forma_de_pagamento` (padrão `cartao`) e `autorizacao_pix` em `contribua_assinatura`; `pix_recorrente` (padrão ligado) em `contribua_configuracao`.

## Para o cliente
- O BlueJus passa a saber criar a assinatura de espaço por Pix recorrente no Asaas: você autoriza uma vez no aplicativo do banco e a mensalidade é debitada por Pix todo mês. A opção aparece na tela de pagamento na próxima entrega; as assinaturas no cartão continuam iguais.
