---
tipo: novidade
---
## Changelog
- Voto: com a votação aberta e até a assembleia acabar, o item "Editar" da lista de unidades e links corrige o contato da unidade (responsável, e-mail, telefone e CPF), pela rota `voto_assembleia_unidade_corrigir_contato`. Unidade, bloco, situação, fração e aptidão continuam travados no servidor; o link, a hora do último envio e o hash da lista não mudam. Unidade que já votou não troca responsável nem CPF (e-mail e telefone sim). Cada correção grava na trilha (`voto_corri`) quem corrigiu e quais campos mudaram, sem CPF, e-mail nem telefone. Antes da abertura o "Editar" segue igual.

## Para o cliente
- Na votação já aberta, agora dá para corrigir o e-mail, o telefone, o nome do responsável e o CPF de uma unidade pelo botão "Editar" da lista de links, e logo em seguida copiar ou reenviar o link na mesma linha. O link da unidade continua o mesmo.
- Se a unidade já votou, o nome do responsável e o CPF ficam fixos; o e-mail e o telefone ainda podem ser corrigidos.
- Cada correção fica registrada (quem e quais campos), sem guardar os dados em si.
