---
tipo: novidade
---
## Changelog
- Importar em lote (M1, PR 5b): o código de origem e o processo (CNJ) lidos do nome da pasta do computador agora são
  gravados na pasta. Duas colunas novas e anuláveis em `pasta`: `codigo_origem` e `processo_origem` (migration
  Version20261211100000). Nenhum dado existente muda.
- `expediente_importar_lote_pasta` aceita `codigo_origem` e `processo`. O servidor revalida o processo (20 dígitos e
  dígito verificador do CNJ) e grava mascarado; inválido não grava e a pasta nasce como antes. O processo gravado não
  cria processo na pasta: é só a anotação do que veio no nome.
- `CriarPastaDTO` ganha `codigoOrigem` e `processoOrigem` (nulos por padrão: Nova Pasta, acervo e Drive não mudam).

## Para o cliente
- Ao importar pastas do computador, o sistema passa a guardar o código de origem e o número do processo que estavam
  escritos no nome de cada pasta, em vez de só mostrá-los na prévia. O número do processo só é guardado quando está
  correto; se estiver errado, a pasta é criada do mesmo jeito, sem ele.
