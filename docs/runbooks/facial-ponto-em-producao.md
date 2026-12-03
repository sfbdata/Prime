# Runbook: ligar o serviço facial do Ponto em produção

O contêiner `facial` (pasta `facial-ponto/`, spec `docs/specs/facial-sem-fornecedor-m19-1.md`, seções 3 e 8) confere a
prova de vida da batida com reconhecimento facial e devolve o vetor do rosto. Não usa fornecedor: os modelos YuNet e
SFace do opencv_zoo estão dentro da imagem. Ele **não grava nada** (nem foto, nem vetor) e não sai para a internet.

Ele já está no `docker-compose.prod.yml`, mas **desligado**: só existe com o profile `facial`. O php e o worker falam
com ele pela rede interna `facial_net`; ele não tem porta publicada.

**Quem executa: o Samuel**, na VPS, na pasta `/opt/jusprime`, um passo por vez. Nenhum script nem o Deploy liga este
serviço.

**Quando**: depois que a versão com o PR 1 (este serviço) e a versão com o PR 2 (cadastro facial e a chave
`PONTO_FACIAL_CHAVE`) estiverem no ar. Antes disso, nada na tela usa o serviço.

Este arquivo **não contém segredo nenhum**. O token e a chave só existem no `.env.prod` da VPS (e a chave, também no
cofre de senhas).

## Como o Deploy convive com este serviço

- O Deploy (`scripts/deploy-prod-tls.sh`) já recria o php e recarrega o nginx a cada versão. Como o `docker-compose.prod.yml`
  já põe o php e o worker na `facial_net`, depois da primeira versão com o PR 1 eles entram na rede sozinhos.
- O `up -d` do Deploy **não sobe nem reconstrói** o `facial` (o profile não está ligado). Quem sobe é o Samuel, com
  `--profile facial`, pelos passos abaixo. E o Deploy também **não o derruba**: o contêiner que já está no ar segue
  rodando entre as versões.
- Por isso, o recarregamento manual do nginx (passo 4) só é preciso quando o Samuel recria o php à mão.

## 0. Antes de começar

A imagem só se constrói em amd64 (os hashes das dependências Python são das versões para Linux x86_64):

```bash
# Execute manualmente no terminal externo (na VPS)
uname -m
df -h /
free -m
```

**Esperado:** `x86_64`; uns 600 MB livres no disco para a imagem; e, na linha `Mem:`, a coluna `available` com 768 ou
mais. O `docker-compose.prod.yml` dá ao facial um teto de 768 MB e 1 CPU (`mem_limit: 768m`, `cpus: 1`). É teto, não
reserva: parado ele usa uns 75 MB.

Se vier `aarch64` (ARM), **pare aqui** e fale com o desenvolvimento.

## 1. Gerar o token, a URL e a chave no `.env.prod` (uma vez só)

O token é a senha que o php manda ao facial; o compose leva o mesmo valor do `.env.prod` aos dois lados. A URL é fixa.
A chave (`PONTO_FACIAL_CHAVE`, usada a partir do PR 2) cifra o cadastro facial de cada pessoa.

```bash
# Execute manualmente no terminal externo (na VPS)
cd /opt/jusprime && cp -p .env.prod ".env.prod.antes-do-facial.$(date +%Y%m%d%H%M%S)"
grep -q '^PONTO_FACIAL_TOKEN=.' .env.prod && echo 'TOKEN JA EXISTE: nao troque sem necessidade' || { sed -i '/^PONTO_FACIAL_TOKEN=/d' .env.prod && printf '\nPONTO_FACIAL_TOKEN=%s\n' "$(openssl rand -hex 32)" >> .env.prod; }
grep -q '^PONTO_FACIAL_URL=.' .env.prod || { sed -i '/^PONTO_FACIAL_URL=/d' .env.prod && printf '\nPONTO_FACIAL_URL=http://facial:8080\n' >> .env.prod; }
grep -q '^PONTO_FACIAL_CHAVE=.' .env.prod && echo 'CHAVE JA EXISTE: nao troque (os cadastros faciais deixam de abrir)' || { sed -i '/^PONTO_FACIAL_CHAVE=/d' .env.prod && printf '\nPONTO_FACIAL_CHAVE=%s\n' "$(openssl rand -hex 32)" >> .env.prod; }
grep -o '^PONTO_FACIAL_[A-Z]*=' .env.prod
```

**Esperado:** `PONTO_FACIAL_TOKEN=`, `PONTO_FACIAL_URL=` e `PONTO_FACIAL_CHAVE=`, uma vez cada (a última linha só
mostra os nomes, nunca o valor).

Guarde a chave no cofre de senhas: abra o `.env.prod` no editor, copie só o valor de `PONTO_FACIAL_CHAVE` para o item
"BlueJus: chave do cadastro facial do Ponto" e feche sem salvar. Sem essa cópia, um `.env.prod` perdido deixa os
cadastros faciais ilegíveis, e cada pessoa precisa cadastrar o rosto de novo (a batida pelo sistema continua valendo).

O token não cifra nada: se o `.env.prod` se perder, gere outro com o mesmo comando. Não precisa de cópia no cofre.

## 2. Construir a imagem do facial

O site segue no ar. A primeira vez leva alguns minutos (baixa o OpenCV e os modelos, conferidos pelo sha256).

```bash
# Execute manualmente no terminal externo (na VPS)
cd /opt/jusprime && docker compose -f docker-compose.prod.yml --env-file .env.prod --profile facial build facial
```

**Esperado:** termina sem erro. Um `checksum` que não confere ou `THESE PACKAGES DO NOT MATCH THE HASHES` derruba o
build de propósito: pare e fale com o desenvolvimento.

## 3. Subir o facial

```bash
# Execute manualmente no terminal externo (na VPS)
cd /opt/jusprime && docker compose -f docker-compose.prod.yml --env-file .env.prod --profile facial up -d --no-deps facial
docker inspect -f '{{.State.Health.Status}}' jusprime_facial_prod
```

O `--no-deps` sobe só o facial e não recria o php, o worker nem o banco. **Esperado:** `healthy` em até 1 minuto
(repita o último comando; com `starting`, espere mais um pouco).

## 4. Recriar o php e o worker e recarregar o nginx

O php e o worker precisam ler a URL e o token novos do `.env.prod`. Há dois caminhos:

- **Esperar o próximo Deploy** (de uma versão nova): ele recria o php e o worker e recarrega o nginx sozinho. Nada a
  fazer aqui.
- **Agora, à mão**: recrie os dois e recarregue o nginx logo depois. Sem o reload, o nginx segue procurando o php
  antigo e o site dá 502.

**Quando rodar à mão:** fora do expediente e sem Deploy em andamento (no GitHub, Actions, Deploy: nenhuma execução
amarela). O site pode responder com erro por até 3 minutos.

```bash
# Execute manualmente no terminal externo (na VPS)
cd /opt/jusprime && docker compose -f docker-compose.prod.yml --env-file .env.prod up -d --no-deps --no-build php worker
docker exec jusprime_nginx_prod nginx -t && docker exec jusprime_nginx_prod nginx -s reload
docker inspect -f '{{.State.Health.Status}}' jusprime_php_prod
```

**Esperado:** `test is successful` no `nginx -t` e, no último comando, `healthy` em até 3 minutos (repita o comando). O
`--no-build` garante a mesma imagem que já está no ar.

Não use `docker compose restart`: ele não relê o `.env.prod`. Não use `debug:container --env-vars` nem `docker inspect`
sem o `-f` dos comandos acima: mostram o token.

## 5. Conferir

A saúde do facial, chamada de dentro do php (o caminho que o sistema usa):

```bash
# Execute manualmente no terminal externo (na VPS)
docker exec jusprime_php_prod sh -c 'curl -sS -w "\n%{http_code}\n" "$PONTO_FACIAL_URL/saude"'
```

**Esperado:** `{"ok":true,"modelos":{...}}` e `200` na linha de baixo.

O token (sem mostrá-lo; o corpo vazio é recusado de propósito):

```bash
# Execute manualmente no terminal externo (na VPS)
docker exec jusprime_php_prod sh -c 'printf "Authorization: Bearer %s\n" "$PONTO_FACIAL_TOKEN" | curl -sS -H @- -H "Content-Type: application/json" --data-binary "{}" -w "\n%{http_code}\n" "$PONTO_FACIAL_URL/analisar"'
```

**Esperado:** `{"erro":"json_invalido"}` e `400`: o token foi aceito. Com `nao_autorizado` e `401`, o php e o facial
estão com tokens diferentes (quase sempre um contêiner que não foi recriado): repita os passos 3 e 4. Com
`nao_configurado` e `503`, o facial subiu sem o token: confira o passo 1 e repita o passo 3.

O nginx (rede de fora) não chega ao facial, e ele não tem porta publicada:

```bash
# Execute manualmente no terminal externo (na VPS)
docker exec jusprime_nginx_prod wget -q -O - -T 3 http://facial:8080/saude
docker port jusprime_facial_prod
```

**Esperado:** no nginx, `wget: bad address 'facial'`; e o `docker port` sem nenhuma linha. Se o nginx mostrar o JSON do
`/saude`, o facial entrou numa rede errada: pare e fale com o desenvolvimento.

Por fim, os segredos (sem mostrar valores):

```bash
# Execute manualmente no terminal externo (na VPS)
cd /opt/jusprime && docker compose -f docker-compose.prod.yml --env-file .env.prod exec -T php php /var/www/app/bin/console app:conferir-segredos --modelo=- --no-interaction < .env.prod.example
```

**Esperado:** nenhuma linha com `PONTO_FACIAL_TOKEN`, nem na lista de problemas nem no aviso. Sem o token, o comando só
avisa `PONTO_FACIAL_TOKEN não está definido` e não falha: é um estado válido.

## 6. A chave `ponto-facial` continua desligada

Subir o serviço não liga nada para os escritórios. A chave `ponto-facial` fica **desligada** no Master até a medição
do PR 5 (taxa de falha por escritório e por pessoa). Ligar a chave é outra decisão, fora deste roteiro.

## 7. Nas versões seguintes

- O Deploy **não reconstrói** o facial. Quando uma versão mudar a pasta `facial-ponto/` (a nota da versão diz), repita
  os passos 2 e 3 depois do Deploy. O php e o worker não precisam ser recriados para isso.
  O passo a passo está em "Atualizar o facial que já está em uso", logo abaixo.
- O rollback automático do Deploy só cobre `php`, `worker` e `scheduler`: o facial fica com a imagem que estava.
- Enquanto o facial estiver fora do ar, a batida segue pelo sistema (nunca se perde) e a tela oferece a batida normal.

### Atualizar o facial que já está em uso

Para a versão que traz a captura guiada ao vivo (rota `/pose`), e para qualquer outra que mude a pasta `facial-ponto/`.

**Quando:** depois que o Deploy da versão terminar (é ele que traz o código novo para a VPS), fora do horário de pico das
batidas. Não há pressa: com a imagem antiga, a câmera segue na captura por tempo.

1. Construa a imagem nova. O facial antigo segue no ar enquanto isso:

   ```bash
   # Execute manualmente no terminal externo (na VPS)
   cd /opt/jusprime && docker compose -f docker-compose.prod.yml --env-file .env.prod --profile facial build facial
   ```

   **Esperado:** termina sem erro. Se falhar, pare aqui: o facial antigo continua funcionando.

2. Troque só o contêiner do facial. Ele fica alguns segundos fora do ar, e a batida feita nesse meio tempo entra pelo
   sistema. O php, o worker e o nginx não são tocados:

   ```bash
   # Execute manualmente no terminal externo (na VPS)
   cd /opt/jusprime && docker compose -f docker-compose.prod.yml --env-file .env.prod --profile facial up -d --no-deps facial
   docker inspect -f '{{.State.Health.Status}}' jusprime_facial_prod
   ```

   **Esperado:** `healthy` em até 1 minuto (repita o último comando; com `starting`, espere mais um pouco).

3. Confira a rota nova, chamada de dentro do php (o corpo vazio é recusado de propósito):

   ```bash
   # Execute manualmente no terminal externo (na VPS)
   docker exec jusprime_php_prod sh -c 'printf "Authorization: Bearer %s\n" "$PONTO_FACIAL_TOKEN" | curl -sS -H @- -H "Content-Type: application/json" --data-binary "{}" -w "\n%{http_code}\n" "$PONTO_FACIAL_URL/pose"'
   ```

   **Esperado:** `{"erro":"json_invalido"}` e `400`. Com `nao_encontrado` e `404`, o contêiner ainda é o da imagem antiga:
   repita os passos 1 e 2. Com `nao_autorizado` e `401`, veja o passo 5 deste roteiro ("Conferir").

4. Na próxima batida normal do escritório BlueJus, com a facial, confira que sai "Identidade confirmada por facial". Não é
   preciso bater um ponto só para testar.

## 8. Como desligar

1. Tire a URL do `.env.prod` (vazia, o sistema esconde a facial e a batida segue pelo sistema):

   ```bash
   # Execute manualmente no terminal externo (na VPS)
   cd /opt/jusprime && sed -i 's/^PONTO_FACIAL_URL=.*/PONTO_FACIAL_URL=/' .env.prod
   grep -o '^PONTO_FACIAL_URL=.' .env.prod
   ```

   **Esperado:** nenhuma linha (a URL ficou vazia).

2. Recrie o php e o worker e recarregue o nginx, como no passo 4 (ou espere o próximo Deploy).

3. Tire o contêiner do facial:

   ```bash
   # Execute manualmente no terminal externo (na VPS)
   cd /opt/jusprime && docker compose -f docker-compose.prod.yml --env-file .env.prod --profile facial rm -s -f facial
   docker ps -a --filter name=jusprime_facial_prod --format '{{.Names}}'
   ```

   **Esperado:** nenhuma linha no segundo comando.

O token e a chave podem ficar no `.env.prod`: sem o contêiner, ninguém usa o token, e a chave continua abrindo os
cadastros quando religar. **Nunca troque a `PONTO_FACIAL_CHAVE`** depois que houver cadastros: eles deixam de abrir.

Para religar: passos 1 (repõe a URL sem trocar o token nem a chave), 2, 3, 4 e 5.

## 9. Dev (máquina do Samuel)

O facial também está no `docker-compose.yml`, com o mesmo profile. A suíte PHP não depende dele. Para testar no
navegador, com o mesmo token nos dois lados:

```bash
# Execute manualmente no terminal externo
cd /home/samuel-bluejus/projetos/bluejus && TOKEN="$(openssl rand -hex 32)" && printf '\nPONTO_FACIAL_TOKEN=%s\n' "$TOKEN" >> .env && printf '\nPONTO_FACIAL_URL=http://facial:8080\nPONTO_FACIAL_TOKEN=%s\n' "$TOKEN" >> app/.env.local && unset TOKEN
docker compose --profile facial up -d facial
docker compose up -d php worker
```

O `.env` da raiz é o que o compose lê para o facial (e repassa o mesmo token ao php e ao worker); o `app/.env.local` é
o que o Symfony do php lê para a URL. A URL fica só no `app/.env.local` de propósito: a suíte PHP roda no mesmo
contêiner e não pode achar que o facial está configurado. Rode o primeiro comando uma vez só.
