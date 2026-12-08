---
tipo: alteracao
---
## Changelog
- Ponto: as batidas recusadas por GPS (`ponto_batida_recusada`) passam a ser guardadas por 12 meses. A tarefa agendada nova `app:ponto:limpar-recusas` roda todo dia à 1h30 e apaga, de todos os escritórios e numa instrução só, as linhas com `ocorrida_em` anterior a 12 meses; a linha com exatamente 12 meses fica. A tarefa registra no log quantas linhas apagou e aparece com nome próprio no aviso de tarefa agendada (pt_BR e en).
- Motivo novo `sem_sede`: a recusa em que o escritório não tem nenhuma sede válida deixa de ser gravada como `fora_do_raio`. As linhas já gravadas ficam como estão (a coluna é texto, sem migration).
- Limite da gravação da recusa: 30 linhas a cada 10 minutos por pessoa (limitador `ponto_batida_recusada`, em `config/packages/ponto_recusas.yaml`). Acima disso a recusa responde igual e a linha não é gravada. O limite é só da linha: a batida nunca é barrada nem atrasada por ele, e a falha do limitador não muda a resposta.
- A resposta do `POST /ponto/batida` não muda (mesmo código, mesmo JSON, mesmos textos). Sem tabela, coluna, migration, tela ou rota nova.

## Para o cliente
- No Ponto, o registro das tentativas de batida que o sistema não aceitou por causa da localização passa a ficar guardado por 12 meses. Depois disso, o BlueJus apaga sozinho, todos os dias de madrugada.
- Esse registro agora também diferencia o caso em que o escritório ainda não tem nenhuma sede com endereço válido cadastrada, o que ajuda a achar a causa do erro mais rápido.
- A tela do Ponto e as mensagens continuam iguais, e ninguém deixa de conseguir bater o ponto por causa dessa mudança.
