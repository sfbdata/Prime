#!/usr/bin/env bash
# Prova o gancho do certbot para a API de DNS da Hostinger (scripts/vps/certbot-dns-hostinger.sh)
# sem tocar na Hostinger: um curl falso no PATH grava o que receberia e responde o código pedido.
# Confere o corpo de cada pedido, que o token nunca vai na linha de comando e as recusas.
#
# Uso: bash scripts/testar-certbot-dns-hostinger.sh
set -uo pipefail

RAIZ="$(cd "$(dirname "$0")/.." && pwd)"
GANCHO="$RAIZ/scripts/vps/certbot-dns-hostinger.sh"
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
ok=0; falhou=0

verde()   { printf '  \033[32m✓\033[0m %s\n' "$1"; ok=$((ok+1)); }
vermelho(){ printf '  \033[31m✗ %s\033[0m\n' "$1"; falhou=$((falhou+1)); }
confere() { if eval "$2"; then verde "$1"; else vermelho "$1"; fi; }

# curl falso: grava os argumentos (um por linha), o arquivo de cabeçalho e o corpo; devolve FAKE_CODIGO.
mkdir -p "$TMP/bin"
cat > "$TMP/bin/curl" <<'EOF'
#!/bin/sh
: > "$FAKE_LOG.args"
saida=""
while [ $# -gt 0 ]; do
	printf '%s\n' "$1" >> "$FAKE_LOG.args"
	case "$1" in
		-o) saida=$2 ;;
		-H) case "$2" in @*) cat "${2#@}" > "$FAKE_LOG.cabecalho" ;; esac ;;
		--data) printf '%s' "$2" > "$FAKE_LOG.corpo" ;;
	esac
	shift
done
echo "chamado" >> "$FAKE_LOG.chamadas"
[ -n "$saida" ] && printf '{"message":"resposta falsa"}' > "$saida"
printf '%s' "${FAKE_CODIGO:-200}"
EOF
chmod +x "$TMP/bin/curl"

TOKEN_ARQ="$TMP/token"  # segredo:permitido (caminho do arquivo falso do teste, não é credencial)
printf 'token-secreto-123\n' > "$TOKEN_ARQ"
chmod 600 "$TOKEN_ARQ"

rodar() {
	# rodar <saida> <acao> [VAR=valor...]
	local nome=$1 acao=$2; shift 2
	rm -f "$TMP/$nome".*
	env PATH="$TMP/bin:$PATH" FAKE_LOG="$TMP/$nome" HOSTINGER_TOKEN_ARQUIVO="$TOKEN_ARQ" \
		HOSTINGER_ESPERA_SEGUNDOS=0 "$@" sh "$GANCHO" "$acao" > "$TMP/$nome.saida" 2>&1
	echo $? > "$TMP/$nome.rc"
}

echo "── incluir no curinga (CERTBOT_DOMAIN = a zona) ──"
rodar a incluir CERTBOT_DOMAIN=bluejus.com.br CERTBOT_VALIDATION=abc_DEF-123
confere "sai com 0" '[ "$(cat $TMP/a.rc)" = 0 ]'
confere "PUT na zona bluejus.com.br" 'grep -qx PUT $TMP/a.args && grep -qx "https://developers.hostinger.com/api/dns/v1/zones/bluejus.com.br" $TMP/a.args'
confere "corpo com overwrite false, _acme-challenge e o valor" \
	'[ "$(cat $TMP/a.corpo)" = "{\"overwrite\":false,\"zone\":[{\"name\":\"_acme-challenge\",\"type\":\"TXT\",\"ttl\":300,\"records\":[{\"content\":\"abc_DEF-123\"}]}]}" ]'
confere "token no arquivo de cabeçalho" 'grep -qx "Authorization: Bearer token-secreto-123" $TMP/a.cabecalho'
confere "token fora da linha de comando" '! grep -q token-secreto $TMP/a.args'
confere "token fora da saída" '! grep -q token-secreto $TMP/a.saida'

echo "── incluir num subdomínio ──"
rodar b incluir CERTBOT_DOMAIN=med.bluejus.com.br CERTBOT_VALIDATION=xyz
confere "nome _acme-challenge.med" 'grep -q "\"name\":\"_acme-challenge.med\"" $TMP/b.corpo'

echo "── remover ──"
rodar c remover CERTBOT_DOMAIN=bluejus.com.br CERTBOT_VALIDATION=abc
confere "sai com 0" '[ "$(cat $TMP/c.rc)" = 0 ]'
confere "DELETE com filtro de nome e tipo" \
	'grep -qx DELETE $TMP/c.args && [ "$(cat $TMP/c.corpo)" = "{\"filters\":[{\"name\":\"_acme-challenge\",\"type\":\"TXT\"}]}" ]'

echo "── recusas (nenhuma chama a API) ──"
rodar d incluir CERTBOT_DOMAIN=bluejus.com.evil CERTBOT_VALIDATION=abc
confere "domínio fora da zona" '[ "$(cat $TMP/d.rc)" != 0 ] && [ ! -f $TMP/d.chamadas ]'
rodar e incluir CERTBOT_DOMAIN=bluejus.com.br 'CERTBOT_VALIDATION=abc","x":"y'
confere "valor com aspas" '[ "$(cat $TMP/e.rc)" != 0 ] && [ ! -f $TMP/e.chamadas ]'
rodar f incluir 'CERTBOT_DOMAIN=a"b.bluejus.com.br' CERTBOT_VALIDATION=abc
confere "domínio com aspas" '[ "$(cat $TMP/f.rc)" != 0 ] && [ ! -f $TMP/f.chamadas ]'
rodar e2 incluir CERTBOT_DOMAIN=bluejus.com.br "CERTBOT_VALIDATION=$(printf 'abc\n"},{"x":"y')"
confere "valor com quebra de linha" '[ "$(cat $TMP/e2.rc)" != 0 ] && [ ! -f $TMP/e2.chamadas ]'
rodar f2 incluir "CERTBOT_DOMAIN=$(printf 'bluejus.com.br\n"x')" CERTBOT_VALIDATION=abc
confere "domínio com quebra de linha" '[ "$(cat $TMP/f2.rc)" != 0 ] && [ ! -f $TMP/f2.chamadas ]'
rodar e3 incluir CERTBOT_DOMAIN=bluejus.com.br
confere "valor vazio" '[ "$(cat $TMP/e3.rc)" != 0 ] && [ ! -f $TMP/e3.chamadas ]'
chmod 644 "$TOKEN_ARQ"
rodar g incluir CERTBOT_DOMAIN=bluejus.com.br CERTBOT_VALIDATION=abc
confere "token legível por outros (644)" '[ "$(cat $TMP/g.rc)" != 0 ] && [ ! -f $TMP/g.chamadas ] && grep -q "modo 600" $TMP/g.saida'
chmod 600 "$TOKEN_ARQ"
rodar h qualquer CERTBOT_DOMAIN=bluejus.com.br
confere "ação desconhecida" '[ "$(cat $TMP/h.rc)" != 0 ] && [ ! -f $TMP/h.chamadas ]'

echo "── erro da API ──"
rodar i incluir CERTBOT_DOMAIN=bluejus.com.br CERTBOT_VALIDATION=abc FAKE_CODIGO=422
confere "422 sai com erro, uma tentativa só" '[ "$(cat $TMP/i.rc)" != 0 ] && [ "$(wc -l < $TMP/i.chamadas)" = 1 ] && grep -q "respondeu 422" $TMP/i.saida'
confere "token fora da mensagem de erro" '! grep -q token-secreto $TMP/i.saida'

echo
echo "Resultado: $ok ok, $falhou falhou"
[ "$falhou" = 0 ]
