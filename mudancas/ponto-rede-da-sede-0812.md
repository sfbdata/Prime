---
tipo: novidade
---
## Changelog
- Ponto: primeira etapa da batida sem GPS pela rede do escritório (spec `docs/specs/ponto-sem-gps-rede-do-escritorio.md`). A batida aceita pelo GPS dentro de uma sede passa a anotar, na tabela nova `ponto_rede_da_sede` (migration `Version20261208270000`), a rede de onde o pedido veio: escritório, sede, pessoa, dia e a rede embaralhada (HMAC do IP público com o id do escritório). O IP puro nunca é gravado. Uma sede pode ter várias redes.
- Só IP público é anotado: IP privado, de loopback, reservado ou de operadora compartilhada (CGNAT) não anota nada. Não anotam: home office, geolocalização desligada, trabalho externo, batida que só entrou pela margem da precisão, batida vinda da fila sem internet e qualquer recusa.
- A anotação é em transação própria, depois de a batida estar gravada. Se falhar, a falha vai para o log e a batida não é afetada.
- Tarefa agendada nova `app:ponto:limpar-redes`, todo dia à 1h40: apaga as anotações com mais de 14 dias, de todos os escritórios. As linhas também saem com a sede, a pessoa e o escritório, e entram na purga do escritório.
- A resposta do `POST /ponto/batida`, a regra da cerca, a tela e os textos não mudam nesta etapa.

## Para o cliente
- No Ponto, o BlueJus começa a reconhecer a internet do escritório. Cada vez que alguém bate o ponto dentro da sede com a localização funcionando, o sistema anota, de forma protegida, de qual rede a batida veio.
- Isso prepara a próxima melhoria: quando o computador não conseguir informar a localização, a batida feita pela internet do escritório poderá ser aceita.
- A tela e as mensagens do Ponto seguem como estão nesta etapa. O sistema não guarda o endereço da rede em si, só um código que não permite descobri-lo, e apaga as anotações depois de 14 dias.
