#!/usr/bin/env bash
# Prova scripts/vps/backup-cifrado-r2.sh e scripts/testar-restauracao-backup-cifrado.sh de ponta a ponta, sem VPS
# e sem R2:
# - age: o da máquina; sem age o teste PULA tudo, com mensagem clara (exit 0);
# - dump: um backup-postgres.sh falso. Com Docker, faz o pg_dump -Fc de verdade de um postgres:15 descartável
#   (aí a restauração também é testada); sem Docker, grava um arquivo qualquer e a parte da restauração é pulada;
# - R2: um envio falso (variável BLUEJUS_BACKUP_R2_ENVIAR) que copia para uma pasta e devolve o tamanho.
# Confere: o arquivo sobe cifrado (cabeçalho do age, sem texto do banco) em <nome>/, decifra com a chave certa,
# chave ausente ou inválida, r2.env com modo errado, envio que falha, tamanho divergente, trava ocupada (só do
# mesmo nome), dump que falha, e nenhum .age sobrando.
#
# Uso: bash scripts/testar-backup-cifrado-r2.sh
set -uo pipefail

RAIZ="$(cd "$(dirname "$0")/.." && pwd)"

if ! command -v age >/dev/null 2>&1 || ! command -v age-keygen >/dev/null 2>&1; then
	echo "PULADO: age/age-keygen não instalados nesta máquina (sudo apt install age). Nada foi testado."
	exit 0
fi

TMP=$(mktemp -d)
DB=bluejus-backup-teste-db-$$
ok=0; falhou=0
COM_DOCKER=0
limpar() { docker rm -f "$DB" >/dev/null 2>&1; rm -rf "$TMP"; }
trap limpar EXIT

verde()   { printf '  \033[32m✓\033[0m %s\n' "$1"; ok=$((ok+1)); }
vermelho(){ printf '  \033[31m✗ %s\033[0m\n' "$1"; falhou=$((falhou+1)); }
confere() { if eval "$2"; then verde "$1"; else vermelho "$1"; fi; }

NOME=teste-jusprime
mkdir -p "$TMP/bin" "$TMP/config" "$TMP/backups/$NOME" "$TMP/backups/outro" "$TMP/r2" "$TMP/tmp" "$TMP/trava"
chmod 600 "$TMP/config" 2>/dev/null; chmod 700 "$TMP/config"
# TMPDIR do teste: prova que o script não deixa .age (nem pasta temporária) para trás.
export TMPDIR="$TMP/tmp"

if command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
	echo "── banco descartável ──"
	if docker run -d --name "$DB" -e POSTGRES_USER=t -e POSTGRES_PASSWORD=t -e POSTGRES_DB=t postgres:15 >/dev/null 2>&1; then
		COM_DOCKER=1
		until docker exec "$DB" psql -U t -d t -c 'SELECT 1' >/dev/null 2>&1; do sleep 1; done
		docker exec "$DB" psql -q -U t -d t -c "CREATE TABLE cliente (id serial PRIMARY KEY, nome text); INSERT INTO cliente (nome) VALUES ('Cliente Sigiloso'), ('Outro'); CREATE SCHEMA voto; CREATE TABLE voto.urna (id int); INSERT INTO voto.urna VALUES (1)" >/dev/null
	else
		echo "  (sem imagem postgres:15 disponível: restauração será PULADA)"
	fi
else
	echo "  (sem Docker: restauração será PULADA)"
fi

# backup-postgres.sh falso: mesmo contrato do real (container, nome, retenção; arquivo <nome>-<carimbo>.dump).
cat > "$TMP/bin/backup-postgres-falso" <<EOF2
#!/bin/sh
[ -n "\${FALHAR_DUMP:-}" ] && exit 1
[ -n "\${FALHAR_DUMP_SEM_ERRO:-}" ] && exit 0
DEST="$TMP/backups/\$2"
mkdir -p "\$DEST"
ARQ="\$DEST/\$2-\$(date +%Y%m%d-%H%M%S).dump"
if [ "$COM_DOCKER" = 1 ]; then
	docker exec "$DB" sh -c 'pg_dump -U t -d t -Fc -f /tmp/b.dump' && docker cp "$DB:/tmp/b.dump" "\$ARQ"
else
	head -c 4000 /dev/urandom > "\$ARQ"; echo "Cliente Sigiloso" >> "\$ARQ"
fi
EOF2
# Envio falso: copia para a "pasta do bucket" e devolve o tamanho (TAMANHO_ERRADO simula envio incompleto).
cat > "$TMP/bin/enviar-falso" <<EOF2
#!/bin/sh
mkdir -p "$TMP/r2/\$(dirname "\$2")" && cp "\$1" "$TMP/r2/\$2" && if [ -n "\${TAMANHO_ERRADO:-}" ]; then echo 1; else stat -c %s "$TMP/r2/\$2"; fi
EOF2
cat > "$TMP/bin/enviar-quebrado" <<'EOF2'
#!/bin/sh
exit 1
EOF2
# Download falso para a restauração: copia o .age mais recente de <nome>/ do "bucket".
cat > "$TMP/bin/baixar-falso" <<EOF2
#!/bin/sh
U=\$(ls "$TMP/r2/\$1" 2>/dev/null | sort | tail -n 1); [ -n "\$U" ] || exit 1
cp "$TMP/r2/\$1/\$U" "\$2/\$U" && echo "\$U"
EOF2
chmod +x "$TMP/bin"/*

(cd "$TMP" && age-keygen -o chave.txt 2>/dev/null)
grep -o 'age1[a-z0-9]*' "$TMP/chave.txt" > "$TMP/config/age-destinatario.txt"
(cd "$TMP" && age-keygen -o outra-chave.txt 2>/dev/null)
printf 'R2_FALSO=1\n' > "$TMP/config/r2.env"; chmod 600 "$TMP/config/r2.env"

backup() {
	local nome=$NOME
	env BLUEJUS_BACKUP_R2_TRAVA_DIR="$TMP/trava" BLUEJUS_BACKUP_R2_CONFIG="$TMP/config" \
		BLUEJUS_BACKUP_R2_POSTGRES="$TMP/bin/backup-postgres-falso" BLUEJUS_BACKUP_R2_DESTINO_BASE="$TMP/backups" \
		BLUEJUS_BACKUP_R2_ENVIAR="$TMP/bin/enviar-falso" "$@" \
		sh "$RAIZ/scripts/vps/backup-cifrado-r2.sh" container-falso "$nome" > "$TMP/saida.txt" 2>&1
}
sem_sobra() { [ -z "$(find "$TMP" "$TMP/backups" -name '*.age' -not -path "$TMP/r2/*" 2>/dev/null)" ] && [ -z "$(ls -A "$TMP/tmp")" ]; }

echo "── backup ──"
backup; rc=$?
confere "sai com 0 e loga o caminho nome/arquivo" '[ $rc = 0 ] && grep -q "OK: r2:bluejus-db-backups/'$NOME'/'$NOME'-.*\.dump\.age" $TMP/saida.txt'
ENVIADO=$(ls "$TMP"/r2/$NOME/*.age 2>/dev/null | head -n 1)
confere "um .age chegou ao bucket, dentro da pasta do nome" '[ -n "$ENVIADO" ]'
confere "cabeçalho do age" '[ "$(head -c 21 "$ENVIADO")" = "age-encryption.org/v1" ]'
confere "sem texto do banco no arquivo cifrado" '! grep -aq "Cliente Sigiloso" "$ENVIADO"'
confere "nenhum .age sobrou (nem na pasta local, nem no temporário)" 'sem_sobra'
confere "dump local só do dono (pasta 700, arquivo 600)" '[ "$(stat -c %a $TMP/backups/$NOME)" = 700 ] && [ "$(stat -c %a "$(ls $TMP/backups/$NOME/*.dump | head -n 1)")" = 600 ]'
confere "decifra com a chave certa" 'age -d -i "$TMP/chave.txt" -o "$TMP/volta.dump" "$ENVIADO" && [ -s "$TMP/volta.dump" ]'
confere "não decifra com outra chave" '! age -d -i "$TMP/outra-chave.txt" -o "$TMP/x.dump" "$ENVIADO" 2>/dev/null'

echo "── configuração ruim para antes do dump ──"
rm -f "$TMP"/backups/$NOME/*.dump; rm -rf "$TMP"/r2/*
mv "$TMP/config/age-destinatario.txt" "$TMP/config/x"
backup; rc=$?
confere "sem chave pública: erro e nenhum dump gerado" '[ $rc != 0 ] && grep -q "chave pública ausente" $TMP/saida.txt && [ -z "$(ls $TMP/backups/$NOME/*.dump 2>/dev/null)" ]'
echo "isto-nao-e-uma-chave" > "$TMP/config/age-destinatario.txt"
backup; rc=$?
confere "chave sem age1: erro antes do dump" '[ $rc != 0 ] && grep -q "não tem uma chave pública age" $TMP/saida.txt'
echo "age1chaveinvalidaquenaoexiste" > "$TMP/config/age-destinatario.txt"
backup; rc=$?
confere "chave age1 inválida: age não cifra, nada enviado, nada sobra" '[ $rc != 0 ] && grep -q "age não cifrou" $TMP/saida.txt && [ -z "$(ls $TMP/r2)" ] && sem_sobra'
mv "$TMP/config/x" "$TMP/config/age-destinatario.txt"
chmod 644 "$TMP/config/r2.env"
backup BLUEJUS_BACKUP_R2_ENVIAR=enviar_r2; rc=$?
confere "r2.env com modo 644: erro antes do dump" '[ $rc != 0 ] && grep -q "precisa do modo 600 ou 400" $TMP/saida.txt'
rm "$TMP/config/r2.env"
backup BLUEJUS_BACKUP_R2_ENVIAR=enviar_r2; rc=$?
confere "envio de verdade sem r2.env: erro antes do dump" '[ $rc != 0 ] && grep -q "credenciais do R2 ausentes" $TMP/saida.txt'
printf 'R2_FALSO=1\n' > "$TMP/config/r2.env"; chmod 400 "$TMP/config/r2.env"
rm -f "$TMP"/backups/$NOME/*.dump
env BLUEJUS_BACKUP_R2_CONFIG="$TMP/config" BLUEJUS_BACKUP_R2_POSTGRES="$TMP/bin/backup-postgres-falso" BLUEJUS_BACKUP_R2_TRAVA_DIR="$TMP/trava" \
	BLUEJUS_BACKUP_R2_DESTINO_BASE="$TMP/backups" sh "$RAIZ/scripts/vps/backup-cifrado-r2.sh" c 'nome/../ruim' > "$TMP/saida.txt" 2>&1; rc=$?
confere "nome inválido é recusado" '[ $rc != 0 ] && grep -q "nome inválido" $TMP/saida.txt'

echo "── falhas param o backup ──"
backup FALHAR_DUMP=1; rc=$?
confere "dump falhou: erro e nada enviado" '[ $rc != 0 ] && grep -q "nada foi enviado" $TMP/saida.txt && [ -z "$(ls $TMP/r2)" ]'
backup BLUEJUS_BACKUP_R2_ENVIAR="$TMP/bin/enviar-falso" TAMANHO_ERRADO=1; rc=$?
confere "tamanho diferente no R2: erro" '[ $rc != 0 ] && grep -q "o R2 tem 1 bytes" $TMP/saida.txt && sem_sobra'
backup BLUEJUS_BACKUP_R2_ENVIAR="$TMP/bin/enviar-quebrado"; rc=$?
confere "envio que falha: erro do envio e nada sobra" '[ $rc != 0 ] && grep -q "o envio ao R2 falhou" $TMP/saida.txt && sem_sobra'
touch -d '2 hours ago' "$TMP"/backups/$NOME/*.dump
backup FALHAR_DUMP_SEM_ERRO=1; rc=$?
confere "só dump antigo na pasta: erro, nada enviado" '[ $rc != 0 ] && grep -q "nenhum dump desta rodada" $TMP/saida.txt'
exec 8>"$TMP/trava/bluejus-backup-r2-$NOME.lock"; flock -n 8
backup; rc=$?
confere "trava do mesmo nome ocupada: erro" '[ $rc != 0 ] && grep -q "outra execução" $TMP/saida.txt'
env BLUEJUS_BACKUP_R2_TRAVA_DIR="$TMP/trava" BLUEJUS_BACKUP_R2_CONFIG="$TMP/config" BLUEJUS_BACKUP_R2_POSTGRES="$TMP/bin/backup-postgres-falso" \
	BLUEJUS_BACKUP_R2_DESTINO_BASE="$TMP/backups" BLUEJUS_BACKUP_R2_ENVIAR="$TMP/bin/enviar-falso" \
	sh "$RAIZ/scripts/vps/backup-cifrado-r2.sh" container-falso outro > "$TMP/saida.txt" 2>&1; rc=$?
confere "trava de OUTRO nome não atrapalha" '[ $rc = 0 ] && [ -n "$(ls $TMP/r2/outro/*.age 2>/dev/null)" ]'
exec 8>&-

echo "── restauração ──"
if [ "$COM_DOCKER" = 1 ]; then
	restaurar() { env BLUEJUS_RESTAURACAO_BAIXAR="$TMP/bin/baixar-falso" sh "$RAIZ/scripts/testar-restauracao-backup-cifrado.sh" "$@" > "$TMP/restauracao.txt" 2>&1; }
	restaurar "$NOME" "$TMP/chave.txt"; rc=$?
	confere "baixa o mais recente, restaura e conta (3 linhas, 2 tabelas)" '[ $rc = 0 ] && grep -q "restauração completa" $TMP/restauracao.txt && grep -q "descartável: 2 3 " $TMP/restauracao.txt'
	restaurar "$NOME" "$TMP/outra-chave.txt"; rc=$?
	confere "chave errada falha" '[ $rc != 0 ] && grep -q "não decifrou" $TMP/restauracao.txt'
	restaurar "nome-que-nao-existe" "$TMP/chave.txt"; rc=$?
	confere "nome sem backup no bucket falha" '[ $rc != 0 ] && grep -q "não achou ou não baixou" $TMP/restauracao.txt'
	confere "restauração não deixou contêiner nem temporário" '[ -z "$(docker ps -aq --filter name=bluejus-restauracao-teste)" ] && [ -z "$(ls -A $TMP/tmp)" ]'
else
	echo "  PULADO: restauração (precisa de Docker e da imagem postgres:15)"
fi

echo
echo "Resultado: $ok ok, $falhou falhou"
[ "$falhou" = 0 ]
