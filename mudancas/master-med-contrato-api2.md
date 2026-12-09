---
tipo: interno
---
## Changelog
- Spec do Master Med (`docs/specs/master-med.md`): seção nova 7.3 fecha o contrato da API 2 (o BlueJus chama o Med), com o retrato paginado por cursor (`secao`, `depois`, `limite`), o corpo e as respostas das ordens, os `dados` de cada ordem que o Med executa no PR 20 e os nomes das variáveis de segredo do Med. Seção 8 ganha as chaves de `ordem.confirmada` e `ordem.recusada`.

## Para o cliente
- Ficou escrito como o BlueJus vai pedir ao Med BlueJus a lista das contas e mandar as ações do Master (suspender, reativar, reter o site, publicar aviso). A ligação ainda não está ativa.
