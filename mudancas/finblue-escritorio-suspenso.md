---
tipo: seguranca
---
## Changelog
- API para o FinBlue (spec `configuracoes-m8-secoes-e-finblue` §4.1): escritório com a conta suspensa ou excluída pelo Master, ou suspensa a pedido do primário, recebe `403 escritorio_suspenso` em `GET /api/finblue/pastas` e em `POST /api/finblue/vincular` (o código não é gasto). O vínculo continua e volta a responder quando a conta voltar; `POST /api/finblue/desvincular` segue liberado. Sem migration.

## Para o cliente
- Quando a conta de um escritório está suspensa no BlueJus, o FinBlue deixa de receber as pastas desse escritório até a conta voltar. O vínculo entre os dois não se desfaz: reativada a conta, as pastas voltam a aparecer no FinBlue sem precisar de código novo.
