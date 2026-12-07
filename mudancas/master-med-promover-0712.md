---
tipo: novidade
---
## Changelog
- Master, aba Permissões, bloco "Masters do sistema": o rodapé "Promover a Master" ganha o select "Produto" ("BlueJus", o padrão, ou "Med BlueJus"), ao lado do select do usuário. Com "Med BlueJus", a promoção dá só o papel `ROLE_MASTER_MED` (nunca `ROLE_SUPER_ADMIN` nem `ROLE_MASTER_PRIMARIO`), com as mesmas guardas de hoje: só o Master primário promove; o usuário existe, tem conta ativa e vínculo ativo com o escritório em que o primário está. Recusas novas: o usuário já é Master Med; o usuário já é Master do BlueJus (já administra o Med); produto fora da lista. Com "Med BlueJus", quem já é Master Med some da lista de usuários.
- A lista "Masters do sistema" mostra também quem é só Master Med, depois dos Masters do BlueJus, com avatar e selo "MASTER MED" nas cores do Med e o texto " · Med BlueJus". A contagem soma essas linhas. Só o Master primário vê a lixeira dessas linhas; ela tira só o `ROLE_MASTER_MED`. Quem é Master do BlueJus e também tem o papel do Med fica na linha de Master, sem lixeira do Med: para tirar só o papel do Med dessa pessoa, use o comando `app:master-med:definir <email> --remover`.
- A mesma rota de remover recebe o produto no POST. Sem produto, ela faz o que fazia (tira `ROLE_SUPER_ADMIN` e recusa quem não é Master do BlueJus). A troca de papéis vai para a auditoria sem escritório, como as promoções de hoje. O comando `app:master-med:definir` continua como reserva.
- Código: enum `App\Master\Enum\ProdutoDoMaster` (o papel de cada produto num lugar só), `PromoverMasterUseCase` e `RemoverMasterUseCase` com o produto nos DTOs, `PainelMasterRepository::mastersMed()` e o campo `masterMed` nos candidatos.

## Para o cliente
- No Painel do Master, quem é o Master principal pode escolher o produto ao promover alguém: o BlueJus ou o Med BlueJus. Quem é promovido ao Med BlueJus passa a cuidar só da central do Med e não recebe os poderes do BlueJus. Essas pessoas aparecem na lista de Masters com o selo "MASTER MED" e podem ser removidas pela lixeira da linha, como os outros Masters.
