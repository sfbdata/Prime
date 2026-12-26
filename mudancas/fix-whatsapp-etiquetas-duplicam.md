---
tipo: correcao
---
## Changelog
- Central do WhatsApp: a consulta da lista junta as etiquetas (PR 2.3), e a conversa com duas etiquetas vinha em duas linhas. `VisibilidadeDasConversas::idsVisiveis` agora devolve cada conversa uma vez só (a lista de 300 tinha ids repetidos e mostrava menos conversas), e `ConversaDoWhatsappRepository::comONomeOuTelefone` conta conversas distintas no total e corta as primeiras com o Paginator (o total da busca saía em dobro e o grupo vinha pela metade).
- Teste novo `EtiquetasNaoDuplicamNaCentralTest`: 15 conversas com 2 etiquetas cada, conferidas nos ids, na lista, nos KPIs, nos chips das etiquetas e na busca.

## Para o cliente
- Na central do WhatsApp, conversas com mais de uma etiqueta deixam de contar em dobro na busca por nome ou telefone, e a lista volta a mostrar todas as conversas até o limite da tela.
