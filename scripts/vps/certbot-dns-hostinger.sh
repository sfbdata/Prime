#!/bin/sh
# Gancho do certbot para o desafio DNS-01 pela API de DNS da Hostinger (certificado curinga
# *.bluejus.com.br do Med BlueJus; vhost em scripts/vps/vhosts/med.conf.https-pendente).
#
# ── POR QUE EXISTE ────────────────────────────────────────────────────────────
# Certificado curinga só sai pelo desafio DNS-01: o Let's Encrypt pede um registro TXT
# `_acme-challenge` na zona. O DNS do bluejus.com.br fica na Hostinger; sem este gancho, a
# renovação a cada 90 dias seria à mão. Feito aqui, com curl, em vez do plugin comunitário
# certbot-dns-hostinger (versão 0.1.x): poucas linhas, lidas no PR, sem pip na VPS.
#
# ── API (docs.hostinger.com/api-reference, spec developers.hostinger.com/openapi/openapi.json) ──
#   incluir: PUT    /api/dns/v1/zones/{zona}  {"overwrite": false, "zone": [...]}
#            overwrite é true por padrão e APAGARIA os TXT que já existem no nome: aqui é sempre false,
#            o que acrescenta o valor e mantém os outros.
#   remover: DELETE /api/dns/v1/zones/{zona}  {"filters": [{"name": ..., "type": "TXT"}]}
#            Apaga todos os TXT de `_acme-challenge`, que só o certbot usa.
#   Autenticação: Authorization: Bearer <token>. Sucesso: 200. Limite: 90 pedidos por minuto.
#
# ── O TOKEN ───────────────────────────────────────────────────────────────────
# A Hostinger não restringe o token a DNS: ele tem as permissões da conta que o criou. Por isso:
# * mora num arquivo só do root (modo 600 ou 400); com outra permissão o gancho se recusa a rodar;
# * nunca vai na linha de comando (o `ps` mostraria): vai ao curl por um arquivo de cabeçalho
#   temporário, modo 600, apagado na saída;
# * nunca é impresso, nem em erro.
#
# ── INSTALAR E EMITIR (Samuel, na VPS, como root) ─────────────────────────────
#   install -m 700 scripts/vps/certbot-dns-hostinger.sh /opt/bluejus-infra/certbot-dns-hostinger.sh
#   install -d -m 700 /opt/bluejus-infra/secrets
#   (cole o token, criado em hPanel > API, no arquivo abaixo, sem mostrar na tela)
#   install -m 600 /dev/null /opt/bluejus-infra/secrets/hostinger-dns-token
#   Primeiro o ensaio (staging, não gasta o limite do Let's Encrypt):
#   certbot certonly --manual --preferred-challenges dns --key-type ecdsa \
#     --manual-auth-hook '/opt/bluejus-infra/certbot-dns-hostinger.sh incluir' \
#     --manual-cleanup-hook '/opt/bluejus-infra/certbot-dns-hostinger.sh remover' \
#     --cert-name curinga.bluejus.com.br -d '*.bluejus.com.br' --dry-run
#   Deu certo: o mesmo comando sem --dry-run. Os ganchos ficam gravados na renovação, e o
#   `certbot renew` do cron das 3h renova sozinho. Conferir: certbot renew --dry-run
#
# Uso (quem chama é o certbot, com CERTBOT_DOMAIN e CERTBOT_VALIDATION no ambiente):
#   certbot-dns-hostinger.sh incluir | remover
set -eu

ACAO=${1:-}
ZONA=${HOSTINGER_ZONA:-bluejus.com.br}
TOKEN_ARQUIVO=${HOSTINGER_TOKEN_ARQUIVO:-/opt/bluejus-infra/secrets/hostinger-dns-token}
API=${HOSTINGER_API:-https://developers.hostinger.com}
# Tempo para os servidores de nome da Hostinger publicarem o TXT antes de o Let's Encrypt consultar.
ESPERA=${HOSTINGER_ESPERA_SEGUNDOS:-120}

log() { echo "[certbot-dns-hostinger $(date +%FT%T)] $*" >&2; }
falhar() { log "ERRO: $*"; exit 1; }

case "$ACAO" in
	incluir|remover) ;;
	*) falhar "uso: $0 incluir|remover" ;;
esac

DOMINIO=${CERTBOT_DOMAIN:-}
[ -n "$DOMINIO" ] || falhar "CERTBOT_DOMAIN vazio (quem chama este gancho é o certbot)"
# Só letras minúsculas, números, ponto e hífen: o nome vai dentro do JSON. `case` confere o texto
# inteiro (um grep casaria linha a linha e deixaria passar uma quebra de linha).
case "$DOMINIO" in
	*[!a-z0-9.-]*) falhar "domínio com caractere inesperado" ;;
esac

# Nome do registro relativo à zona: bluejus.com.br (o curinga chega sem o "*.") vira _acme-challenge;
# med.bluejus.com.br vira _acme-challenge.med.
if [ "$DOMINIO" = "$ZONA" ]; then
	NOME=_acme-challenge
else
	case "$DOMINIO" in
		*."$ZONA") NOME="_acme-challenge.${DOMINIO%."$ZONA"}" ;;
		*) falhar "domínio $DOMINIO fora da zona $ZONA" ;;
	esac
fi

[ -f "$TOKEN_ARQUIVO" ] || falhar "arquivo do token ausente: $TOKEN_ARQUIVO"
MODO=$(stat -c %a "$TOKEN_ARQUIVO")
case "$MODO" in
	600|400) ;;
	*) falhar "o arquivo do token precisa do modo 600 ou 400 (está $MODO): chmod 600 $TOKEN_ARQUIVO" ;;
esac
TOKEN=$(cat "$TOKEN_ARQUIVO")
[ -n "$TOKEN" ] || falhar "arquivo do token vazio"
case "$TOKEN" in
	*[[:space:]]*) falhar "o token tem espaço ou quebra de linha no meio" ;;
esac

umask 077
CABECALHO=$(mktemp)
RESPOSTA=$(mktemp)
trap 'rm -f "$CABECALHO" "$RESPOSTA"' EXIT
# No sh, o trap de sinal não encerra sozinho: sem o exit, o script seguiria sem o arquivo de cabeçalho.
trap 'exit 1' INT TERM
# printf é embutido no shell: o token não aparece na lista de processos.
printf 'Authorization: Bearer %s\n' "$TOKEN" > "$CABECALHO"
unset TOKEN

# Pede à API; tenta de novo em 429, 500 e 502, como a documentação recomenda. Repetir o incluir no
# máximo duplica o mesmo valor, que o remover apaga junto.
pedir() {
	metodo=$1
	corpo=$2
	tentativa=1
	while :; do
		codigo=$(curl -sS -o "$RESPOSTA" -w '%{http_code}' --max-time 30 -X "$metodo" \
			-H @"$CABECALHO" -H 'Content-Type: application/json' -H 'Accept: application/json' \
			--data "$corpo" "$API/api/dns/v1/zones/$ZONA") || codigo=000
		case "$codigo" in
			200) return 0 ;;
			429|500|502|000)
				if [ "$tentativa" -ge 3 ]; then
					falhar "API da Hostinger respondeu $codigo depois de $tentativa tentativas"
				fi
				tentativa=$((tentativa + 1))
				sleep $((tentativa * 5))
				;;
			*) falhar "API da Hostinger respondeu $codigo: $(head -c 300 "$RESPOSTA")" ;;
		esac
	done
}

if [ "$ACAO" = incluir ]; then
	VALOR=${CERTBOT_VALIDATION:-}
	# O valor do desafio é base64url: qualquer outro caractere (aspas, quebra de linha) quebraria o JSON.
	case "$VALOR" in
		''|*[!A-Za-z0-9_-]*) falhar "CERTBOT_VALIDATION vazio ou com caractere inesperado" ;;
	esac
	pedir PUT "{\"overwrite\":false,\"zone\":[{\"name\":\"$NOME\",\"type\":\"TXT\",\"ttl\":300,\"records\":[{\"content\":\"$VALOR\"}]}]}"
	log "TXT $NOME.$ZONA incluído; esperando ${ESPERA}s a publicação"
	sleep "$ESPERA"
else
	pedir DELETE "{\"filters\":[{\"name\":\"$NOME\",\"type\":\"TXT\"}]}"
	log "TXT $NOME.$ZONA removido"
fi
