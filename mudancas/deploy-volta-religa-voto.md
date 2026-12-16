---
tipo: correcao
---
## Changelog
- Deploy automático: a volta para a versão anterior agora também guarda e religa o container do Voto (quando rodava antes), depois de religar o BlueJus; falha ao religar o Voto só avisa, sem impedir a volta do BlueJus.
- Deploy automático: antes de recriar os containers na volta, grava o estado do health e as últimas linhas do log do php, do worker e do Voto em arquivo 600 na VPS (o log do Actions mostra só o caminho e o estado).

## Para o cliente
- Quando uma atualização do sistema precisa ser desfeita automaticamente, a votação online (BlueJus Voto) agora volta ao ar junto com o restante, em vez de ficar fora do ar até alguém religá-la à mão.
