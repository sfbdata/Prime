---
tipo: novidade
---
## Changelog
- Recompensas, pagamento: ao dar baixa num pagamento, o indicador que tem e-mail recebe "Pagamento da sua recompensa BlueJus: R$ X". O e-mail sai depois de gravada a baixa; se falhar, a baixa continua valendo. Repetir a mesma baixa não manda o e-mail de novo.
- Painel do Master, Recompensas, extrato: nova coluna "E-mail enviado" / "Sem e-mail" (em cinza quando o lançamento não gerou e-mail, inclusive os anteriores a esta versão).
- Painel do Master, Recompensas: botões "Avisar saldo que aumentou" e "Avisar sem indicação no mês". O painel mostra quantas pessoas recebem, pede confirmação e manda pela fila de e-mails do Comercial (com a cota diária). Quem se descadastrou da lista de recompensas não recebe.
- Painel do Master, Recompensas: o menu de cada indicador ganha "Enviar extrato por e-mail" (saldo e os 60 lançamentos mais recentes).
- Banco: coluna `email_enviado_em` em `lancamento_de_recompensa` (migration `Version20261201210000`). Avisos em massa e extratos enviados ficam na auditoria da plataforma.

## Para o cliente
- Quem indica o BlueJus passa a receber por e-mail o aviso de cada pagamento de recompensa, avisos do mês sobre o saldo e, quando pedir, o extrato completo.
