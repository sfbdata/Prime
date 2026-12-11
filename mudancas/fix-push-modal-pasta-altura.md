---
tipo: novidade
---
## Changelog
- Push Processual, modal "Vincular a uma pasta": a caixa fica no máximo da altura da janela (`max-height: calc(100vh - 24px)`, coluna flex), as partes do processo rolam dentro de 3 linhas e a lista de pastas encolhe. O "+ Abrir nova pasta" não sai mais da tela. Só esse modal muda; o do apelido da OAB fica igual.
- Push Processual, tela de uma publicação: botão "Vincular a uma pasta" ao lado do "Voltar", que abre o mesmo modal da lista (`push-publicacoes.js` ficou genérico: sem a lista, liga só o modal). Se a publicação já está numa pasta, o cabeçalho mostra "Pasta N" (com link) e o botão "Desvincular da pasta". Depois de vincular ou desvincular, a própria tela recarrega.

## Para o cliente
- No Push Processual, ao vincular uma publicação a uma pasta, o botão "+ Abrir nova pasta" agora aparece sempre, mesmo quando o processo tem muitas partes. Os nomes longos das partes passam a rolar num espaço de 3 linhas.
- Agora dá para vincular uma publicação a uma pasta direto na tela dela, sem voltar para a lista. Se ela já estiver numa pasta, você vê o número da pasta (clique para abrir) e pode desvincular ali mesmo.
