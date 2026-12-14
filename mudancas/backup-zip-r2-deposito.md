---
tipo: interno
---
## Changelog
- Backup e Exportação de Dados, PR 1 de 2 do ZIP no R2 (spec `docs/specs/backup-e-exportacao-de-dados.md`, seção 9): porta `DepositoDeBackup` e adaptador `DepositoDeBackupR2`, com envio em partes, conferência de tamanho, leitura por intervalo e exclusão conferida, só no prefixo `core/backups/`. Ainda não está ligado: o backup continua no disco.
