---
tipo: alteracao
---
## Changelog
- Backup e Exportação de Dados, PR 2 de 2 do ZIP no R2 (spec `docs/specs/backup-e-exportacao-de-dados.md`, seção 9): o ZIP pronto vai para `core/backups/` no R2 e sai do disco da VPS. Sem R2, ou se o envio falhar, fica no disco como antes.
- O download continua na mesma rota, só para o dono e com a mesma auditoria, e passa pelo servidor em blocos, com retomada (`Range`).
- Vencimento, falha ao concluir e purga do escritório (LGPD) apagam o ZIP no R2 na hora; o que não sair aparece no resultado da purga.

## Para o cliente
- O arquivo do backup, pedido no Meu Perfil, agora fica num armazenamento próprio até vencer, em 7 dias. Se o download cair no meio, o navegador consegue continuar de onde parou.
