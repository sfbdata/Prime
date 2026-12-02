---
tipo: alteracao
---
## Changelog
- Contribua, versão 136 do desenho (08 Contribua e 05 Perfis, `bj-plano.js`): toda liberação das opções de compra de espaço extra (pedido aprovado ou uso em 97%) vale pelas horas de exibição da configuração, contadas de quando foi gravada (`LiberacaoDasOpcoesDeEspaco::origem` e `visiveisAte`; `RetratoDoEspaco::liberadaAte`). Vencido o prazo, os pacotes voltam a ficar recolhidos; a marca dos 97% é gravada uma vez só e não volta sozinha.
- Compra concluída: quando passa a valer um plano pago, `PlanoVigenteDoEscritorio` recolhe as opções (`OrigemDaLiberacao::Fechada`). Plano pago deixa de ver os pacotes sempre; para dobrar de novo, o escritório solicita mais espaço. Cancelar a assinatura continua em Meu Perfil.
- Liberação automática: com a chave ligada, `SolicitarMaisEspacoUseCase` grava o pedido já liberado (sem Master que decida), libera as opções na hora e devolve `liberado: true`; o modal global mostra "Opções liberadas" com "Ver opções". Sem aviso ao Master e sem e-mail. Na trava do escritório, o espaço é relido: clique duplo não grava outro pedido nem reinicia o prazo, e um pedido pendente de antes da chave ligada é o que sai liberado. Desligada, o fluxo antigo segue (o Master analisa cada pedido).
- Painel do Master, Financeiro > Pagamentos e atalhos: caixa "Compra de espaço" com a chave "Liberar as opções de compra automaticamente", a linha fixa "Cartão de crédito" (Sempre ativo) e o campo "Tempo de exibição das opções de compra" (1 a 720 horas). Rota `POST /master/compra-de-espaco` (`ConfigurarCompraDeEspacoUseCase`), auditada. O Pix recorrente do desenho fica para a frente M12.1.
- Migration `Version20261202100000`: colunas `liberacao_automatica` (padrão ligada, decisão do dono, desvio do desenho que nasce desligado) e `horas_de_exibicao` (padrão 24) em `contribua_configuracao`.
- Página Contribua: depois do texto da liberação, "Ficam visíveis até dd/mm/aaaa, hh:mm; depois disso, basta solicitar de novo."

## Para o cliente
- O pedido de mais espaço passa a ser liberado na hora: ao pedir, as opções de espaço extra já aparecem, sem esperar a equipe BlueJus. A equipe pode voltar a analisar cada pedido quando quiser.
- As opções de espaço extra ficam visíveis por 24 horas depois de liberadas, e a página mostra até quando. Depois disso, ou depois de concluir a compra, elas voltam a ficar recolhidas; para ver de novo, basta solicitar mais espaço.
- Quem já tinha as opções liberadas antes desta versão: elas deixam de aparecer na atualização (as liberações antigas já passaram de 24 horas). Basta solicitar de novo.
- Quem já paga um pacote também passa a ver as opções só depois de solicitar. Cancelar a assinatura continua em Meu Perfil.
- Quando o uso passa de 97%, as opções aparecem sozinhas uma vez, pelas mesmas 24 horas, e não voltam sozinhas depois.
