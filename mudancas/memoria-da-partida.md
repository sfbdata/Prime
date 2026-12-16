---
tipo: correcao
---
## Changelog
- Partida do BlueJus e do Voto em produção: o limite de memória do preparo do cache sobe de 512 MB para 1 GB (o pico medido na v3.41.0 foi de 513 MB e derrubava a partida), e o container do Voto passa de 768 MB para 1280 MB.
- O CI passa a conferir que o preparo cabe em 768 MB, para a falta de folga aparecer no PR e não na publicação.

## Para o cliente
- As atualizações do sistema ficam mais seguras: corrigimos a causa de uma atualização que precisou ser desfeita em 16/12 e deixou o BlueJus em manutenção por alguns minutos.
