#!/bin/sh
# Teste de restauração de um backup cifrado do R2 (scripts/vps/backup-cifrado-r2.sh). Roda no computador do
# Samuel, onde mora a chave privada (NUNCA na VPS). Precisa de age e Docker.
#
#   1. Acha o .age mais recente de <nome> no bucket (ou usa o arquivo .age que você passar) e baixa para uma
#      pasta temporária só do usuário.
#   2. Decifra com a chave privada.
#   3. pg_restore --list: lê o índice inteiro; falha se o dump estiver truncado ou corrompido.
#   4. Restaura num PostgreSQL descartável (sem rede, dados em tmpfs) e mostra uma contagem simples: tabelas e
#      linhas. Nada de produção é tocado. Tudo (dump decifrado e banco) é apagado na saída.
#
# Uso: sh scripts/testar-restauracao-backup-cifrado.sh <nome | arquivo.dump.age> <chave-privada.txt>
#   ex: sh scripts/testar-restauracao-backup-cifrado.sh jusprime ~/cofre/bluejus-backup-age.txt
#
# Para baixar do R2, o computador precisa de um r2.env de LEITURA (token só deste bucket), fora do git:
#   BLUEJUS_RESTAURACAO_R2_ENV (padrão: ~/.config/bluejus-backup-r2/r2.env, modo 600 ou 400)
# Variáveis opcionais: BLUEJUS_BACKUP_R2_BUCKET (padrão bluejus-db-backups), BLUEJUS_RESTAURACAO_BAIXAR
# (comando de download; o teste local troca por um falso).
set -eu

ALVO=${1:?uso: testar-restauracao-backup-cifrado.sh <nome | arquivo.dump.age> <chave-privada.txt>}
CHAVE=${2:?uso: testar-restauracao-backup-cifrado.sh <nome | arquivo.dump.age> <chave-privada.txt>}
BUCKET=${BLUEJUS_BACKUP_R2_BUCKET:-bluejus-db-backups}
R2_ENV=${BLUEJUS_RESTAURACAO_R2_ENV:-$HOME/.config/bluejus-backup-r2/r2.env}
BAIXAR=${BLUEJUS_RESTAURACAO_BAIXAR:-baixar_r2}
RCLONE_IMAGEM=rclone/rclone:1.71.2
# Imagem do pg_restore e do banco descartável. É a 16 de propósito: o pg_restore 16 lê dump gerado pelo PostgreSQL 15
# e pelo 16, mas o 15 NÃO lê o formato de arquivo (1.15) do pg_dump 16, e a Videoconferência roda postgres:16-alpine.
# Trocável por BLUEJUS_RESTAURO_IMAGEM.
IMAGEM=${BLUEJUS_RESTAURO_IMAGEM:-postgres:16}
BANCO=bluejus-restauracao-teste-$$

log() { echo "[restauração] $*"; }
falhar() { log "ERRO: $*"; exit 1; }

# baixar_r2 <nome> <pasta destino>: baixa o .age mais recente (o carimbo no nome ordena) e imprime o nome do arquivo.
baixar_r2() {
	ULTIMO=$(docker run --rm --env-file "$R2_ENV" "$RCLONE_IMAGEM" lsf --files-only "r2:$BUCKET/$1" --s3-no-check-bucket \
		| grep '\.age$' | sort | tail -n 1) || return 1
	[ -n "$ULTIMO" ] || return 1
	docker run --rm --env-file "$R2_ENV" -v "$2:/dados" "$RCLONE_IMAGEM" \
		copyto "r2:$BUCKET/$1/$ULTIMO" "/dados/$ULTIMO" --s3-no-check-bucket >&2 || return 1
	echo "$ULTIMO"
}

command -v age >/dev/null 2>&1 || falhar "age não instalado (sudo apt install age)"
command -v docker >/dev/null 2>&1 || falhar "docker não instalado"
[ -f "$CHAVE" ] || falhar "chave não encontrada: $CHAVE"

umask 077
TEMP=$(mktemp -d)
limpar() {
	docker rm -f "$BANCO" >/dev/null 2>&1 || true
	rm -rf "$TEMP"
}
trap limpar EXIT
trap 'exit 1' INT TERM

if [ -f "$ALVO" ]; then
	cp "$ALVO" "$TEMP/entrada.age"
	log "usando o arquivo local $ALVO"
else
	if [ "$BAIXAR" = baixar_r2 ]; then
		[ -f "$R2_ENV" ] || falhar "credenciais de leitura do R2 ausentes: $R2_ENV"
		case "$(stat -c %a "$R2_ENV")" in
			600|400) ;;
			*) falhar "$R2_ENV precisa do modo 600 ou 400" ;;
		esac
	fi
	NOME_ARQUIVO=$("$BAIXAR" "$ALVO" "$TEMP") || falhar "não achou ou não baixou um .age de '$ALVO' no bucket $BUCKET"
	mv "$TEMP/$NOME_ARQUIVO" "$TEMP/entrada.age"
	log "baixado: $NOME_ARQUIVO"
fi

age -d -i "$CHAVE" -o "$TEMP/banco.dump" "$TEMP/entrada.age" || falhar "não decifrou (chave errada ou arquivo alterado)"
log "decifrado: $(stat -c %s "$TEMP/banco.dump") bytes"

# Root dentro do contêiner lê o dump 600 do dono; a pasta vai somente leitura.
docker run --rm -v "$TEMP:/d:ro" --network none "$IMAGEM" pg_restore --list /d/banco.dump > "$TEMP/indice.txt" \
	|| falhar "pg_restore --list não leu o dump"
TABELAS=$(grep -c ' TABLE DATA ' "$TEMP/indice.txt" || true)
[ "$TABELAS" -gt 0 ] || falhar "o índice do dump não tem dados de tabela"
log "OK: pg_restore --list leu o índice ($TABELAS tabelas com dados)"

docker run -d --name "$BANCO" --network none --tmpfs /var/lib/postgresql/data:rw,mode=1777 \
	-e POSTGRES_USER=teste -e POSTGRES_PASSWORD=teste -e POSTGRES_DB=teste \
	-v "$TEMP:/d:ro" "$IMAGEM" >/dev/null
tentativas=0
until docker exec "$BANCO" pg_isready -U teste -d teste >/dev/null 2>&1; do
	tentativas=$((tentativas + 1))
	[ "$tentativas" -lt 60 ] || falhar "o PostgreSQL descartável não subiu"
	sleep 1
done
# Depois do pg_isready o servidor ainda pode reiniciar uma vez (fim do initdb): espera aceitar consulta.
until docker exec "$BANCO" psql -U teste -d teste -c 'SELECT 1' >/dev/null 2>&1; do sleep 1; done
docker exec "$BANCO" pg_restore -U teste -d teste --no-owner --no-privileges --exit-on-error /d/banco.dump \
	|| falhar "a restauração completa falhou"

# Contagem simples: quantas tabelas de usuário e quantas linhas no total (todas as schemas, inclusive a do Voto).
CONTAGEM=$(docker exec "$BANCO" psql -U teste -d teste -tAF ' ' -c "
SELECT count(*), coalesce(sum((xpath('/row/c/text()', query_to_xml(format('SELECT count(*) AS c FROM %I.%I', schemaname, tablename), false, true, '')))[1]::text::bigint), 0)
FROM pg_tables WHERE schemaname NOT IN ('pg_catalog', 'information_schema')")
log "OK: restauração completa. Tabelas e linhas no banco descartável: $CONTAGEM (tabelas, linhas)"
