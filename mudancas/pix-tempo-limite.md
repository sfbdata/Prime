---
tipo: novidade
---
## Changelog
- Pix recorrente no checkout do Contribua ganha tempo limite de 60 minutos, contados de `criada_em` do pedido (`AssinaturaDeEspaco::pixVenceEm()`, `PrazoDoPix` com relógio injetado). O servidor decide se venceu.
- POST do checkout e GET do QR devolvem `segundosRestantes`; reabrir o QR continua a contagem. Nova rota `POST /contribua/assinatura/{id}/pix/encerrar` (CSRF, só do próprio escritório, 404 nos demais, trava por escritório do iniciar) e novo `EncerrarPixVencidoUseCase`.
- A lógica do Pix abandonado (Q5) foi extraída para `EncerramentoDoPix` e serve também ao vencido: reconsulta antes, cancela só sem pagamento, lê depois do cancelamento; Pix pago nunca é cancelado por prazo.
- A conciliação (`app:contribua:conciliar-assinaturas`) encerra os Pix vencidos, pedido a pedido; falha de um não para os outros. Pedir de novo com Pix vencido encerra e cria outro; dentro do prazo reaproveita o QR.
- Tela: contagem mm:ss com "Tempo limite para conclusão do pagamento", aviso ao zerar e botão "Gerar outro QR". Cartão não muda.

## Para o cliente
- Quando você escolhe pagar por Pix recorrente, a tela mostra quanto tempo falta para pagar (60 minutos), como no checkout do banco.
- Se o tempo acabar sem pagamento, a tela avisa "O tempo para pagar acabou. Nada foi cobrado." e oferece "Gerar outro QR". Só aparece "Nada foi cobrado" depois de o sistema conferir com o banco. Se você pagou no último instante, o pagamento é reconhecido e nada é cancelado.
- Se você fechar a tela, o sistema encerra sozinho o Pix que passou do prazo.
