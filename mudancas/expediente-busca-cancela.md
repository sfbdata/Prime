---
tipo: correcao
---
## Changelog
- Expediente: a lista de pastas tem um pedido por vez (`AbortController` em `expediente/index.html.twig`). Digitar na busca, filtrar, mudar de página ou abrir outro painel cancela o pedido anterior, e a resposta atrasada não é mais desenhada por cima da nova. Rota, consultas e campos da busca não mudam.
- Documentação: versão de 09/12/2026 do desenho do Expediente, com a seção "Arquivos com esse nome", em `docs/design/expediente-busca-09-12-26/`.

## Para o cliente
- Na busca do Expediente, a lista agora mostra sempre o resultado do que está escrito no campo, mesmo digitando rápido. Antes, com a internet lenta, o resultado de um texto anterior podia aparecer no lugar.
