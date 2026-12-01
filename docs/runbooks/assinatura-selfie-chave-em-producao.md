# Runbook: criar a chave da selfie da Assinatura Reforçada em produção

A assinatura Reforçada guarda a selfie do signatário cifrada com uma chave própria, `ASSINATURA_SELFIE_CHAVE`
(contrato `docs/specs/assinatura-documentos-etapa-7.md`, seção 3): 64 caracteres hexadecimais (32 bytes), nunca o
`APP_SECRET` nem o `ASSINATURA_SEGREDO`. Sem ela, o envio de documento com signatário Reforçada e o "Assinar"
Reforçado recusam com "Assinatura reforçada sem chave configurada. Fale com o suporte.". A assinatura Simples não
precisa dela.

**Quando**: antes de ligar a chave `assinatura` no Master para quem vai usar a Reforçada. Quem faz: o Samuel, na VPS.

Este arquivo **não contém segredo nenhum**. O valor só existe no `.env.prod` da VPS e no cofre de senhas.

## 1. Gerar e gravar (uma vez só)

```bash
# Execute manualmente no terminal externo (na VPS)
cd /opt/jusprime && cp -p .env.prod ".env.prod.antes-da-selfie.$(date +%Y%m%d%H%M%S)"
grep -q '^ASSINATURA_SELFIE_CHAVE=.' .env.prod && echo 'JA EXISTE: nao troque (as selfies gravadas deixam de abrir)' || { sed -i '/^ASSINATURA_SELFIE_CHAVE=/d' .env.prod && printf '\nASSINATURA_SELFIE_CHAVE=%s\n' "$(openssl rand -hex 32)" >> .env.prod; }
grep -o '^ASSINATURA_SELFIE_CHAVE=' .env.prod
```

A última linha só confirma que a variável existe (não imprime o valor).

## 2. Guardar no cofre de senhas

Abra o `.env.prod` no editor, copie só o valor de `ASSINATURA_SELFIE_CHAVE` para o cofre de senhas (item
"BlueJus: chave da selfie da assinatura") e feche sem salvar. **Sem essa cópia, uma VPS nova ou um `.env.prod` perdido
deixa todas as selfies gravadas ilegíveis para sempre**: elas só abrem com a mesma chave.

## 3. Subir com o arquivo novo

```bash
# Execute manualmente no terminal externo (na VPS)
cd /opt/jusprime && PULAR_GIT_PULL=1 ./scripts/deploy-prod-tls.sh
```

O `PULAR_GIT_PULL=1` mantém a versão publicada (sem ele, o script puxa o master). Não use `docker compose restart`:
ele não relê o `.env.prod`. Não use `debug:container --env-vars` para conferir:
imprime a chave em claro.

## 4. Câmera e localização no nginx de produção

O `nginx/conf.d/nginx.prod.conf` manda, nos dois blocos `server` com TLS:

```
add_header Permissions-Policy "geolocation=(self), microphone=(), camera=(self)" always;
```

- **Localização**: liberada (`geolocation=(self)`). Nada a mudar para a Reforçada.
- **Câmera**: liberada só para o próprio site (`camera=(self)`, desde 01/12/2026). Antes era `camera=()`, que fazia o
  navegador recusar a câmera sem perguntar: quebrava a selfie da assinatura da folha do Ponto e a leitura de QR Code
  da aba Validar, que usam a câmera pelo navegador. A selfie da Reforçada usa o campo de arquivo com `capture="user"`
  e não depende disso. O teste `CameraNoNginxDeProducaoArquiteturaTest` impede a volta do `camera=()`.
- O deploy recarrega o nginx (`nginx -t` e reload), então a troca vale na próxima versão publicada. Para conferir,
  abra num celular a assinatura da folha do Ponto e toque em "Abrir a câmera": o navegador pede a permissão.

## 5. Conferir

Com a chave `assinatura` ligada só para o Master, crie um documento de teste com um signatário Reforçada (passo 3,
"Forma de assinatura") e o seu e-mail, envie e abra o link no celular: a tela mostra o aviso da selfie, o botão "Enviar
selfie com documento" e pede a localização. Tire a selfie, permita a localização e assine. No detalhe do documento, o
signatário aparece com "E-mail e código, selfie, localização ..." e a trilha com "Assinado por {nome digitado} ·
E-mail e código, selfie, localização ...".

## 6. Trocar a chave (só se vazar)

As selfies já gravadas só abrem com a chave com que foram cifradas (a versão vai no cabeçalho de cada arquivo e na
trilha, `selfie_chave`). Antes de trocar o valor, o código precisa ganhar a versão nova (`CofreDaSelfie::VERSAO`, com a
chave antiga mantida para abrir as selfies antigas): fale com o desenvolvimento. Trocar só o `.env.prod` deixa as
selfies antigas ilegíveis.

## 7. Dev (máquina do Samuel)

O 8080 lê o `app/.env.local` da pasta principal. Para testar a Reforçada no navegador:

```bash
# Execute manualmente no terminal externo
cd /home/samuel-bluejus/projetos/bluejus/app && grep -q '^ASSINATURA_SELFIE_CHAVE=.' .env.local || printf '\nASSINATURA_SELFIE_CHAVE=%s\n' "$(openssl rand -hex 32)" >> .env.local
```

O navegador só libera a localização em `https` ou em `localhost`/`127.0.0.1`.
