#!/bin/sh
# Backup de um Postgres em container desta VPS, cifrado e fora da VPS (bucket R2 próprio).
#
# Uso:  backup-cifrado-r2.sh <container> <nome> [retencao_dias]
#   ex: backup-cifrado-r2.sh jusprime_db_prod jusprime 14
#       backup-cifrado-r2.sh bluejus_videoconferencia_db bluejus-videoconferencia 14
#
# ── O QUE FAZ ─────────────────────────────────────────────────────────────────
#   1. Gera o dump pelo backup-postgres.sh (pg_dump -Fc dentro do container, conferido com pg_restore --list,
#      guardado em /opt/backups/<nome>). Falhou: para aqui, nada sobe.
#   2. Cifra o dump desta rodada com age, para a chave PÚBLICA de age-destinatario.txt. A chave privada nunca
#      fica na VPS: quem invadir a VPS não abre as cópias do R2. Os dumps locais ficam sem cifra, como o próprio
#      banco, mas só o root os lê (pasta 700, arquivos 600).
#   3. Envia o .age para r2:<bucket>/<nome>/<arquivo>.age com o rclone em container (nada instalado no host além
#      do age) e confere o tamanho que chegou ao R2.
#   4. Apaga o .age local (o dump sem cifra já mora na VPS, ao lado do banco).
#
# ── ARQUIVOS NA VPS (fora do git; passos em docs/runbooks/backup-cifrado-r2.md) ──
#   /opt/bluejus-backup-r2/age-destinatario.txt  chave pública age (age1...). Não é segredo.
#   /opt/bluejus-backup-r2/r2.env                credenciais do token do R2, só deste bucket (modo 600 ou 400).
#   Para outra pasta: variável BLUEJUS_BACKUP_R2_CONFIG.
#
# ── DECISÕES ──────────────────────────────────────────────────────────────────
# * Nenhum segredo passa pela linha de comando: o rclone lê as credenciais do --env-file.
# * Trava POR NOME (flock): o backup-postgres.sh usa um arquivo temporário fixo dentro do container
#   (/tmp/backup-corrente.dump), então duas execuções no mesmo container se pisariam. Containers diferentes
#   (nomes diferentes) podem rodar ao mesmo tempo.
# * O backup-postgres.sh não é alterado: este script só o chama.
# * umask 077 e pasta temporária só do dono: nem o .age fica legível por outro usuário.
#
# Uso no crontab do root (o cron da VPS roda em UTC): ver o runbook.
set -eu

CONTAINER=${1:?uso: backup-cifrado-r2.sh <container> <nome> [retencao_dias]}
NOME=${2:?uso: backup-cifrado-r2.sh <container> <nome> [retencao_dias]}
RETENCAO=${3:-14}

PASTA_CONFIG=${BLUEJUS_BACKUP_R2_CONFIG:-/opt/bluejus-backup-r2}
DESTINATARIO=$PASTA_CONFIG/age-destinatario.txt
R2_ENV=$PASTA_CONFIG/r2.env
BUCKET=${BLUEJUS_BACKUP_R2_BUCKET:-bluejus-db-backups}
BACKUP_POSTGRES=${BLUEJUS_BACKUP_R2_POSTGRES:-/opt/bluejus-infra/backup-postgres.sh}
DESTINO=${BLUEJUS_BACKUP_R2_DESTINO_BASE:-/opt/backups}/$NOME
RCLONE_IMAGEM=rclone/rclone:1.71.2
TRAVA=${BLUEJUS_BACKUP_R2_TRAVA_DIR:-/var/lock}/bluejus-backup-r2-$NOME.lock
# O teste (scripts/testar-backup-cifrado-r2.sh) troca o envio por um falso; em produção é sempre o rclone em container.
ENVIAR=${BLUEJUS_BACKUP_R2_ENVIAR:-enviar_r2}

log() { echo "[backup-cifrado-r2 $NOME $(date +%FT%T)] $*"; }
falhar() { log "ERRO: $*"; exit 1; }

# O nome vira pasta e caminho no bucket: só caracteres seguros.
case "$NOME" in
	*[!A-Za-z0-9._-]*|.*|'') falhar "nome inválido: use só letras, números, ponto, hífen e sublinhado" ;;
esac
case "$RETENCAO" in
	*[!0-9]*|'') falhar "retenção precisa ser um número de dias" ;;
esac

# enviar_r2 <arquivo local> <caminho no bucket>: copia e imprime o tamanho que ficou no R2.
enviar_r2() {
	docker run --rm --env-file "$R2_ENV" -v "$(dirname "$1"):/dados:ro" "$RCLONE_IMAGEM" \
		copyto "/dados/$(basename "$1")" "r2:$BUCKET/$2" --s3-no-check-bucket >&2 || return 1
	docker run --rm --env-file "$R2_ENV" "$RCLONE_IMAGEM" lsf --format s "r2:$BUCKET/$2"
}

command -v age >/dev/null 2>&1 || falhar "age não instalado (apt install age)"
[ -s "$DESTINATARIO" ] || falhar "chave pública ausente: $DESTINATARIO"
grep -q '^age1' "$DESTINATARIO" || falhar "$DESTINATARIO não tem uma chave pública age (age1...)"
if [ "$ENVIAR" = enviar_r2 ]; then
	[ -f "$R2_ENV" ] || falhar "credenciais do R2 ausentes: $R2_ENV"
	case "$(stat -c %a "$R2_ENV")" in
		600|400) ;;
		*) falhar "$R2_ENV precisa do modo 600 ou 400" ;;
	esac
fi

exec 9>"$TRAVA"
flock -n 9 || falhar "outra execução do backup de $NOME está em andamento"

umask 077
"$BACKUP_POSTGRES" "$CONTAINER" "$NOME" "$RETENCAO" || falhar "o dump falhou; nada foi enviado"
# O backup-postgres.sh cria a pasta e o arquivo com as permissões padrão: só o root lê.
chmod 700 "$DESTINO"
chmod 600 "$DESTINO/$NOME"-*.dump

# O dump desta rodada: o nome mais novo (o carimbo AAAAMMDD-HHMMSS ordena) e gravado há menos de 60 minutos.
DUMP=$(find "$DESTINO" -maxdepth 1 -name "$NOME-*.dump" -mmin -60 | sort | tail -n 1)
[ -n "$DUMP" ] || falhar "nenhum dump desta rodada em $DESTINO"

TEMP=$(mktemp -d)
trap 'rm -rf "$TEMP"' EXIT
trap 'exit 1' INT TERM
CIFRADO="$TEMP/$(basename "$DUMP").age"

age -R "$DESTINATARIO" -o "$CIFRADO" "$DUMP" || falhar "age não cifrou"
[ "$(head -c 21 "$CIFRADO")" = "age-encryption.org/v1" ] || falhar "o arquivo cifrado não tem o cabeçalho do age"

ESPERADO=$(stat -c %s "$CIFRADO")
SAIDA=$("$ENVIAR" "$CIFRADO" "$NOME/$(basename "$CIFRADO")") || falhar "o envio ao R2 falhou (detalhe acima)"
RECEBIDO=$(printf '%s' "$SAIDA" | tr -d '[:space:]')
[ "$RECEBIDO" = "$ESPERADO" ] || falhar "o R2 tem $RECEBIDO bytes, o arquivo tem $ESPERADO"

log "OK: r2:$BUCKET/$NOME/$(basename "$CIFRADO") ($ESPERADO bytes, cifrado)"
