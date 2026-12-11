---
tipo: seguranca
---
## Changelog
- Push Processual, "Criar meta" da publicação: a meta nasce só em pasta que a pessoa vê pelo cadeado (`CriarMetaDoPrazoDaPublicacaoUseCase` usa `pastaVisivelDaPublicacao`, mesmo critério do #1114 e do #1119), e a data do prazo do teor vem só de pasta visível (cadeado e acesso restrito, `idsDasPastasOcultas`). Antes, com a pasta oculta de menor id, a meta tentava a pasta oculta e a data dela. Quem só vê a pasta continua sem criar meta ("Você não tem permissão para criar meta nesta pasta."). Master e primário: nada muda.

## Para o cliente
- No Push Processual, o botão "Criar meta" de uma publicação agora cria a meta na pasta que você pode ver, com o prazo dessa pasta. Uma pasta trancada para você não é mais usada.
