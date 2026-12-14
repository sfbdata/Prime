---
tipo: correcao
---
## Changelog
- Backup (ZIP): em escritório com mais de um lote de dados, o pedido ficava preso em `montando` e o ZIP, sem dono, porque os coletores soltam o EntityManager e o `GerarBackupHandler` gravava num pedido destacado. O handler agora recarrega o pedido pelo id (conferindo pessoa e escritório) antes de marcar `pronto` ou `falhou`, e uma falha no aviso do sino não altera o pedido nem perde o ZIP.

## Para o cliente
- O backup do escritório (Meu Perfil, "Backup e Exportação de Dados") volta a ficar pronto para baixar também em escritórios com muitas pastas. Antes, o pedido podia ficar parado em "Em preparo". Se o seu ficou parado, peça um novo backup.
