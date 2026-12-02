---
tipo: novidade
---
## Changelog
- Pix recorrente na assinatura de espaço, parte 3 (spec `docs/specs/contribua-pix-automatico-m12-1.md`, Q3 e Q5): Meu Perfil e o modal de pagamento do Master mostram "Pix recorrente" e a situação da autorização no banco (`AutorizacaoDoPix::rotulo`). O cartão aparece como antes.
- Pix abandonado (Q5): um pedido Pix aguardando, sem pagamento, é cancelado no Asaas e trocado quando o escritório pede outro plano ou o cartão. Se o Asaas não confirmar a falta de pagamento ou não cancelar, o pedido novo não é criado (`PIX_ANTERIOR_NAO_CANCELADO`), para não haver cobrança dupla. Pagamento que chega durante a troca é aplicado e barra o pedido novo.
- Ampliação automática numa assinatura por Pix (Q3): o aviso ao primário conta que a próxima cobrança traz um novo pedido de autorização. `AvisoAoPrimario::avisar` ganhou o texto opcional do corpo.

## Para o cliente
- Em Meu Perfil, quem paga o espaço por Pix recorrente vê a forma de pagamento e se o débito automático já está autorizado no banco.
- Quem gerou o QR do Pix e desistiu pode escolher outro plano ou o cartão: o Pix que ficou para trás é cancelado sozinho, sem cobrança.
- Quando o espaço é ampliado automaticamente numa assinatura por Pix, o aviso explica que a próxima cobrança pede uma nova autorização no aplicativo do banco.
