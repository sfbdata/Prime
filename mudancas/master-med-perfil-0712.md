---
tipo: novidade
---
## Changelog
- Perfis: papel global novo `ROLE_MASTER_MED` (Master do Sistema Med BlueJus), separado do Master do BlueJus. Não abre o Painel do Master, não ganha passe livre de permissão e não conta como Master. A regra mora em `RegraDosMasters` (`ehMasterMed`, `podeAdministrarOMed`).
- Perfis: a lista "Perfis do Escritório" ganha as faixas "MASTERS DA PLATAFORMA" e "USUÁRIO BLUEJUS", o símbolo do produto nas linhas de Master e a linha "Master do Sistema Med BlueJus" (selo MASTER MED), que abre a central do Med em outra aba. O Master do BlueJus vê as duas linhas de Master; o Master Med vê só a do Med; os demais não veem nenhuma. A linha do Master passa a se chamar "Master do Sistema BlueJus", com o selo MASTER BLUEJUS, e as linhas de Master ganham o realce lilás do desenho.
- Master: nova página `/master/med` (`master_med_painel`), por enquanto só com o título e um aviso de que ainda não há dados do Med. Abre para o Master do BlueJus e para o Master Med.
- Comando `app:master-med:definir <email> [--remover]` para dar ou tirar o papel de Master Med (só mexe nesse papel; a troca vai para a auditoria).

## Para o cliente
- Na tela Perfis, quem é Master passa a ver os perfis de Master separados dos perfis do escritório, com o novo perfil "Master do Sistema Med BlueJus", que abre a central do Med BlueJus em outra aba. Para os demais usuários, a lista ganha o título "Usuário BlueJus" sobre os perfis do escritório.
