---
tipo: alteracao
---
## Changelog
- Busca de arquivos do Expediente: a página passa a ser lida em blocos de pastas (100 e depois 400), já na ordem da lista, e para quando enche. Se os blocos não bastarem, vale a consulta inteira, com o índice. A lista, a ordem, o total e as permissões são os mesmos, com teste comparando os dois caminhos. Sem migration.

## Para o cliente
- A busca de arquivos do Expediente ficou mais rápida quando você digita poucas letras ou um nome muito comum, como "pro" ou "contrato".
