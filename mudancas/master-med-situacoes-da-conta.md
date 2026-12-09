---
tipo: interno
---
## Changelog
- Spec `docs/specs/master-med.md`, seção 8: `situacaoDaConta` passa a listar os valores aceitos (`em_teste`, `ativa`, `suspensa`, `excluida_em_quarentena`, `eliminada`). Na seção das ordens, a conta `eliminada` (PR 22.4a do Med) fica como lápide e recusa toda ordem com motivo `conta_eliminada`. Só documentação, sem código.

## Para o cliente
- Ficou registrado como o painel do BlueJus vai mostrar uma conta do BlueJus Med que já foi apagada de vez a pedido do médico: o nome some, o endereço do site fica reservado e nenhuma ação pode mais ser feita nela.
