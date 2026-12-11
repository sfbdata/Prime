# Backup cifrado dos bancos no R2 (BlueJus e Videoconferência)

**Para quem:** Samuel. Todo comando abaixo vai no bloco "Execute manualmente no terminal externo". Um passo por vez.

**O que isto faz:** todo dia, a VPS gera o dump do banco (pelo `backup-postgres.sh`, que já existe e não muda), cifra com
age e copia para o bucket R2 `bluejus-db-backups`, numa pasta por sistema. A chave que abre o arquivo fica só com você,
nunca na VPS. Quem invadir a VPS ou roubar o token do R2 não consegue ler as cópias.

| Sistema | Contêiner | Nome (pasta no bucket) |
|---|---|---|
| BlueJus (o Voto mora no mesmo banco) | `jusprime_db_prod` | `jusprime` |
| Videoconferência | `bluejus_videoconferencia_db` | `bluejus-videoconferencia` |

**Sobre o nome do BlueJus:** hoje o banco do BlueJus não passa pelo `backup-postgres.sh`. Ele tem o `scripts/backup-db.sh`
(cron 02:30, `pg_dump` em `.sql.gz`, 7 cópias em `/var/backups/jusprime`), que **continua como está**. O nome `jusprime`
é novo e vale só para esta rotina. Os dumps dela ficam em `/opt/backups/jusprime` (14 dias).

**Arquivos na VPS (fora do git), em `/opt/bluejus-backup-r2/`:**
- `age-destinatario.txt`: a chave **pública** (não é segredo);
- `r2.env`: as credenciais do token (modo 600).

## 1. Criar o bucket (Cloudflare)

1. Abra https://dash.cloudflare.com e clique em **R2 Object Storage**.
2. Clique em **Create bucket**, escreva `bluejus-db-backups` e clique em **Create bucket**. Não ligue acesso público.

## 2. Lifecycle de 90 dias e trava de 30 dias

1. Abra o bucket `bluejus-db-backups` e clique em **Settings**.
2. Em **Object lifecycle rules**, clique em **Add rule**: nome `apagar-90-dias`, ação de apagar os objetos depois de
   **90 days**, para todos os objetos. Salve.
3. Ainda em **Settings**, em **Bucket lock rules**, clique em **Add rule**: retenção de **30 days** para todos os
   objetos. Assim, nem quem roubar o token consegue apagar as últimas 30 cópias.

Se o nome de algum botão estiver diferente na tela, procure o botão de criar regra na mesma seção.

## 3. Token só deste bucket

1. Volte a **R2 Object Storage** e clique em **Manage API tokens** (às vezes fica no botão **{} API**).
2. Clique em **Create Account API token** (ou **Create API token**).
3. Preencha:
   - **Token name:** `bluejus-db-backups-vps`;
   - **Permissions:** **Object Read & Write** (não escolha **Admin**);
   - **Specify bucket(s):** **Apply to specific buckets only** e só `bluejus-db-backups`.
4. Clique em **Create API Token**. A tela mostra **Access Key ID**, **Secret Access Key** e o endereço do S3
   (`https://<id da conta>.r2.cloudflarestorage.com`) **uma vez só**. Deixe a aba aberta até o passo 5.

## 4. Gerar o par de chaves age (no SEU computador, não na VPS)

```bash
# Execute manualmente no terminal externo (no seu computador)
sudo apt install age
mkdir -p ~/cofre && umask 077 && age-keygen -o ~/cofre/bluejus-backup-age.txt
```

A saída mostra `Public key: age1...`: essa é a chave pública, que vai para a VPS. O arquivo
`~/cofre/bluejus-backup-age.txt` é a **privada**. Guarde em dois lugares fora da VPS (gerenciador de senhas como anexo
ou nota segura, e um pendrive). **Sem ela, nenhuma cópia do R2 abre.** Não apague do computador até conferir que as duas
cópias abrem (o teste de restauração do passo 8 usa este arquivo).

## 5. Pôr a pública e o r2.env na VPS, sem imprimir segredo

```bash
# Execute manualmente no terminal externo (na VPS)
sudo apt install age
sudo install -d -m 700 /opt/bluejus-backup-r2
echo 'age1...' | sudo tee /opt/bluejus-backup-r2/age-destinatario.txt   # a chave PÚBLICA do passo 4
sudo install -m 600 /dev/null /opt/bluejus-backup-r2/r2.env
sudo nano /opt/bluejus-backup-r2/r2.env
```

No editor, cole estas linhas com os valores do passo 3 e salve (Ctrl+O, Enter, Ctrl+X):

```
RCLONE_CONFIG_R2_TYPE=s3
RCLONE_CONFIG_R2_PROVIDER=Cloudflare
RCLONE_CONFIG_R2_ACCESS_KEY_ID=<Access Key ID>
RCLONE_CONFIG_R2_SECRET_ACCESS_KEY=<Secret Access Key>
RCLONE_CONFIG_R2_ENDPOINT=https://<id da conta>.r2.cloudflarestorage.com
```

Confira só os **nomes** das linhas e o modo, sem mostrar valores:

```bash
# Execute manualmente no terminal externo (na VPS)
sudo cut -d= -f1 /opt/bluejus-backup-r2/r2.env
sudo stat -c '%a %U' /opt/bluejus-backup-r2/r2.env /opt/bluejus-backup-r2/age-destinatario.txt
```

Esperado: as 5 linhas `RCLONE_CONFIG_R2_...` e o modo `600 root` no `r2.env`.

## 6. Rodar uma vez à mão para cada sistema

O script só existe na VPS depois que este PR for mergeado e publicado. Confirme que o `backup-postgres.sh` está em
`/opt/bluejus-infra/backup-postgres.sh` e que o script novo está em `/opt/jusprime/scripts/vps/` (ajuste o caminho se
o repositório estiver em outra pasta).

```bash
# Execute manualmente no terminal externo (na VPS)
sudo /opt/jusprime/scripts/vps/backup-cifrado-r2.sh jusprime_db_prod jusprime 14
sudo /opt/jusprime/scripts/vps/backup-cifrado-r2.sh bluejus_videoconferencia_db bluejus-videoconferencia 14
```

Cada uma termina com `OK: r2:bluejus-db-backups/<nome>/<arquivo>.dump.age (N bytes, cifrado)`. No painel da
Cloudflare, abra o bucket: aparecem as pastas `jusprime/` e `bluejus-videoconferencia/` com o `.age`. Se der `ERRO:`,
veja a seção 9.

## 7. Crontab (o cron da VPS roda em UTC: Brasília é UTC menos 3 horas)

Horários já ocupados no cron da VPS (UTC), conferidos em `docs/` e no roteiro do R2:
- 02:15, cópia diária do backup de uploads;
- 02:30, `backup-db.sh` (dump do BlueJus em `.sql.gz`);
- 03:35, dump da Videoconferência (`backup-postgres.sh`).

E as tarefas do próprio sistema (agendador, em horário de Brasília): purga às 00:00, 00:40 e 00:50, espelho às 03:30 e
04:30. Os dois horários escolhidos ficam fora de tudo isso e separados entre si:

| Sistema | Brasília | UTC (o que vai no crontab) |
|---|---|---|
| BlueJus (`jusprime`) | 01:50 | 04:50 |
| Videoconferência | 02:20 | 05:20 |

```bash
# Execute manualmente no terminal externo (na VPS)
sudo crontab -l > ~/crontab-antes-backup-r2.bak
(sudo crontab -l; echo "50 4 * * * /opt/jusprime/scripts/vps/backup-cifrado-r2.sh jusprime_db_prod jusprime 14 >> /var/log/bluejus-backup-r2.log 2>&1"; echo "20 5 * * * /opt/jusprime/scripts/vps/backup-cifrado-r2.sh bluejus_videoconferencia_db bluejus-videoconferencia 14 >> /var/log/bluejus-backup-r2.log 2>&1") | sudo crontab -
sudo crontab -l | grep backup-cifrado-r2
```

Só faça isto depois dos dois `OK:` do passo 6. Na manhã seguinte confira:

```bash
# Execute manualmente no terminal externo (na VPS)
sudo tail -n 4 /var/log/bluejus-backup-r2.log
```

Esperado: duas linhas `OK:` com a data de hoje.

## 8. Teste de restauração (no SEU computador, uma vez agora e depois todo mês)

Precisa de Docker, do `age` e de um arquivo `r2.env` **de leitura** no seu computador (um segundo token do passo 3, com
**Object Read only**, só para `bluejus-db-backups`). Guarde-o fora do git:

```bash
# Execute manualmente no terminal externo (no seu computador)
mkdir -p ~/.config/bluejus-backup-r2 && chmod 700 ~/.config/bluejus-backup-r2
install -m 600 /dev/null ~/.config/bluejus-backup-r2/r2.env
nano ~/.config/bluejus-backup-r2/r2.env    # as mesmas 5 linhas do passo 5, com as chaves do token de leitura
```

Rode, na pasta do repositório do BlueJus, uma vez para cada nome:

```bash
# Execute manualmente no terminal externo (no seu computador)
sh scripts/testar-restauracao-backup-cifrado.sh jusprime ~/cofre/bluejus-backup-age.txt
sh scripts/testar-restauracao-backup-cifrado.sh bluejus-videoconferencia ~/cofre/bluejus-backup-age.txt
```

Ele baixa o `.age` mais novo, decifra, restaura num PostgreSQL descartável (sem rede, nada de produção é tocado) e
termina com `OK: restauração completa. Tabelas e linhas no banco descartável: <tabelas> <linhas>`. Se preferir baixar
pelo painel (abra o bucket, a pasta, o `.age` mais novo, **Download**), passe o arquivo no lugar do nome:
`sh scripts/testar-restauracao-backup-cifrado.sh ~/Downloads/<arquivo>.dump.age ~/cofre/bluejus-backup-age.txt`.
Os números devem ser da ordem do que o sistema tem hoje (um banco com zero linhas é sinal de problema).

## 9. Se falhar

Leia a última linha `ERRO:` em `/var/log/bluejus-backup-r2.log` (ou na tela, na rodada à mão).

| Mensagem | O que fazer |
|---|---|
| `age não instalado` | `sudo apt install age` na VPS |
| `chave pública ausente` ou `não tem uma chave pública age` | refaça o `age-destinatario.txt` do passo 5 (uma linha `age1...`) |
| `credenciais do R2 ausentes` ou `precisa do modo 600 ou 400` | `sudo chmod 600 /opt/bluejus-backup-r2/r2.env` ou refaça o passo 5 |
| `outra execução do backup de <nome> está em andamento` | espere a rodada terminar; se repetir por horas, veja `ps aux \| grep backup` |
| `o dump falhou; nada foi enviado` | a causa está acima, na linha do `backup-postgres.sh` (contêiner parado, disco cheio). Nada sobe de dump quebrado |
| `o envio ao R2 falhou` | token vencido, apagado ou sem permissão; crie outro (passo 3) e refaça o `r2.env`. Confira também se o bucket existe |
| `o R2 tem X bytes, o arquivo tem Y` | envio incompleto: rode de novo à mão. Se repetir, confira a Cloudflare em status.cloudflare.com |
| teste de restauração: `não decifrou` | chave privada errada ou `.age` alterado. Teste com o arquivo mais antigo e com a cópia do pendrive |

Regras que não mudam: o dump em claro de 14 dias continua em `/opt/backups/<nome>` (só root lê), então um dia sem
envio ao R2 não perde dado, mas **corrija no mesmo dia**. Nunca cole o `r2.env` nem a chave privada em conversa, PR ou
terminal compartilhado. Se a chave privada se perder, gere um par novo (passo 4), troque o `age-destinatario.txt`: as
cópias antigas só abrem com a chave antiga.
