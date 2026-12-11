---
tipo: seguranca
---
## Changelog
- Push Processual, selo de prazo da lista e modal da publicação: o prazo que o teor gerou numa pasta oculta para a pessoa (cadeado e acesso restrito, `AcessoAPasta::idsDasPastasOcultas`) não entra mais. `prazosDoPushPorPublicacao` ganhou o filtro opcional `pr.pasta NOT IN (:ocultas)`; sem ele, a conta de sempre (a meta, o acervo por jurisdição e o Master/primário não mudam). O prazo de pasta que a pessoa vê e o prazo escolhido na própria publicação continuam. No modal, o vínculo ("Pasta N") e o "Abrir pasta" passam a mostrar só a pasta que a pessoa vê pelo cadeado (`pastaVisivelDaPublicacao`, mesmo critério do #1114).

## Para o cliente
- No Push Processual, o selo de prazo de uma publicação não usa mais o prazo de uma pasta trancada para você. Se o prazo está numa pasta que você pode ver, ou se você mesmo escolheu o prazo na publicação, o selo continua aparecendo. Na janela de uma publicação, o número e o botão "Abrir pasta" também mostram só a pasta que você pode ver.
