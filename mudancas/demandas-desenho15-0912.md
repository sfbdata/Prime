---
tipo: alteracao
---
## Changelog
- Demandas (desenho 15): sem ordenação escolhida, a lista vem pelo número da pasta, do maior para o menor (decisão P2). Urgentes primeiro continua no "Ordenar por" e no cabeçalho Prioridade.
- Demandas: clicar no título volta à ordem padrão com o efeito "Só um instante, estamos buscando em todo o sistema" (1,3 s, o mesmo do Expediente) e o aviso "Lista atualizada · todas as pastas visíveis".
- Busca das Demandas e do Expediente (`PastaRepository::aplicarBusca`): acha a pasta pelo número de qualquer processo vinculado, não só o principal, digitado com ou sem a máscara do CNJ (decisão P3). Vale só para termo com cara de número de processo (dígitos e pontuação, 7 dígitos ou mais): "Vara 1" não vira busca por dígitos.
- Título: só o pedido mais novo escreve na lista (a resposta atrasada não sobrescreve outra busca) e, se o carregamento falhar, a lista de antes volta no lugar do efeito.
- Testes: `DemandasControllerTest` (ordem padrão numérica, busca pelo processo, termo misto, outro escritório, título) e `ExpedienteFiltroPastasControllerTest` (busca por processo secundário).

## Para o cliente
- Nas Demandas, a lista agora começa pelas pastas mais novas (número maior primeiro). Para ver as urgentes no topo, use "Ordenar por" ou clique no cabeçalho Prioridade.
- Ao clicar no título das Demandas, a lista volta ao começo com um aviso de que foi atualizada.
- A busca das Demandas e do Expediente acha a pasta pelo número de qualquer processo ligado a ela, com ou sem pontos e traços.
