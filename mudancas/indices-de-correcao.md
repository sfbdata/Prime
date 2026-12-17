---
tipo: novidade
---
## Changelog
- Atualização monetária: o campo "Índice de correção monetária" ganhou IPCA durante todo o período, IPCA-E, IGP-M, IGP-DI e INCC, depois das três opções de sempre, que não mudaram.
- Atualização monetária: perto do selo "Índices até MM/AAAA", a tela mostra, para o índice escolhido, a fonte (IBGE ou FGV, via Banco Central), o último mês disponível e a data da última importação. O PDF cita o índice usado e a fonte.
- Atualização monetária: o cálculo exige só os índices da opção escolhida e dos juros escolhidos. Índice novo ainda não carregado avisa qual falta e não atrapalha quem usa INPC ou IPCA. Mês de deflação entra no cálculo, e data anterior ao início do índice mostra uma mensagem clara.
- Atualização automática dos índices: a tarefa passou a rodar nos dias 1 e 11, para pegar também o IGP-M e o IPCA-E, que saem no fim do mês. Falha numa série não impede as outras.

## Para o cliente
- Na tela de atualização monetária você agora pode corrigir seus valores também pelo IPCA-E, IGP-M, IGP-DI, INCC ou pelo IPCA em todo o período, além das opções que já existiam.
- Ao escolher o índice, a tela mostra de onde ele vem, até que mês está disponível e quando foi atualizado pela última vez. O PDF do cálculo informa o índice usado e a fonte.
- Os índices são atualizados sozinhos duas vezes por mês. Se algum índice novo ainda não tiver sido carregado, a tela avisa e os demais continuam funcionando.
