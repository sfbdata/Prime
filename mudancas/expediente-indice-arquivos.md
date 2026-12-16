---
tipo: alteracao
---
## Changelog
- Busca de arquivos do Expediente: índice de trigramas (GIN, extensão `pg_trgm`) em `pasta_documento.nome_original`, criado sem travar a gravação de documentos. A expressão da busca passa a morar numa função do banco, `nome_de_busca`, usada pela função DQL `NOME_DE_BUSCA` e pelo índice. Migration `Version20261216120000`, fora de transação e repetível.

## Para o cliente
- A busca de arquivos do Expediente responde mais rápido, principalmente em escritórios com muitos documentos e quando você digita uma parte maior do nome.
