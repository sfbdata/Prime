---
tipo: correcao
---
## Changelog
- Voto: a ocorrência do eleitor e a mensagem à mesa pelo link travam a pauta antes da unidade, a mesma ordem do voto. Antes a ordem era a contrária (unidade primeiro, e a pauta só no INSERT, pela chave estrangeira): com a mesma unidade votando no mesmo instante, o PostgreSQL recusava um dos dois com deadlock (40P01). As conferências, a ordem delas, as mensagens e os limites (5 ocorrências e 20 mensagens por unidade) não mudam. Ocorrência sem pauta continua travando só a unidade. Provado com duas conexões reais em `OrdemDosBloqueiosDoVotoTest`.

## Para o cliente
- Voto: se o eleitor votar e enviar uma ocorrência ou uma mensagem à mesa no mesmo instante (por exemplo, com o link aberto em dois aparelhos), os dois são gravados. Antes, em um caso raro, um deles podia dar erro e precisar ser enviado de novo.
