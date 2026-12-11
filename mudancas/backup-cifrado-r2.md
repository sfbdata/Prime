---
tipo: seguranca
---
## Changelog
- Backup dos bancos do BlueJus (inclui o Voto) e da Videoconferência: novo `scripts/vps/backup-cifrado-r2.sh` gera o dump pelo `backup-postgres.sh`, cifra com age (chave pública na VPS, privada só com o responsável) e envia ao bucket R2 `bluejus-db-backups`, conferindo cabeçalho e tamanho. Inclui o teste local `scripts/testar-backup-cifrado-r2.sh`, o teste de restauração `scripts/testar-restauracao-backup-cifrado.sh` e o roteiro `docs/runbooks/backup-cifrado-r2.md`. O `backup-postgres.sh` e o `backup-db.sh` não mudam.

## Para o cliente
- Passamos a guardar uma cópia de segurança dos seus dados também fora do nosso servidor, em um local separado e com trava contra exclusão. A cópia é trancada com uma chave que só a equipe responsável tem, então ninguém consegue ler o conteúdo sem ela. Isso reduz o risco de perder informações se o servidor tiver um problema grave. Você não precisa fazer nada.
