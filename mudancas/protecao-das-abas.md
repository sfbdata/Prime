---
tipo: seguranca
---
## Changelog
- A aba que ficou aberta numa conta não grava mais em nome de outra. A página informa de qual conta é em todo envio (cabeçalho `X-Conta-Da-Pagina` ou campo `_conta_da_pagina`), e o `ContaDaPaginaListener` recusa com 409 quando a conta da sessão é outra. Pedido sem a conta da página continua passando.

## Para o cliente
- Se você entrar com outra conta no mesmo navegador, as abas que ficaram abertas na conta anterior não gravam mais nada em nome da conta nova. O sistema avisa "Você trocou de conta" e mostra o botão para recarregar ou ir para o início.
