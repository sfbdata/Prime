---
tipo: seguranca
---
## Changelog
- Push Processual, lista de publicações: o número e o link da pasta de cada publicação saem só das pastas que a pessoa vê pelo cadeado (a de menor id entre elas), com o mesmo critério da tela da publicação (#1114, `AcessoAPasta::criterioDeVisivel`). Antes, a lista mostrava a pasta de menor id do processo mesmo quando ela estava trancada para a pessoa. Com o critério, o número mostrado é o da mesma pasta do link. Master e primário: nada muda. Processo só em pastas ocultas: a publicação continua fora da lista, como antes.

## Para o cliente
- No Push Processual, a lista de publicações não mostra mais o número nem o link de uma pasta trancada para você. Quando o processo também está numa pasta que você pode ver, aparece essa pasta.
