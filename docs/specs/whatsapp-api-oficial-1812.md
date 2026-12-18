# WhatsApp pela API oficial da Meta (frente 62)

Risco **ALTO**: dado de cliente de escritório (sigilo profissional), token de terceiro, webhook público multi-escritório e envio
que custa dinheiro ao escritório. Pedido do Farlei (18/12, M1 de `pedidos-farlei-1812.md`): **tudo do desenho**, inclusive
funções, configurações, menus e botão direito. Tabelas aprovadas pelo Samuel em 18/12 (§10 B2).

## Estado da frente (atualizar a cada PR, decisão ou contrato; reler depois de compactação)

- 18/12: spec escrita na branch `whatsapp-spec-1812`, PR #1209. A1 a A18 decididas pelo Coordenador. B1 a B15 decididas (todas)
  pelo Samuel (B4 pelo Farlei); PR 1.1 em andamento (branch `whatsapp-1-1`, migration `Version20261218110000`); 1.2 na sessão Auditoria; 2.1 na bluejus-b3.
- Caminho da conexão: **Tech Provider com Embedded Signup**, aprovado pelo Samuel em 18/12 (B1). O token colado é plano
  B, só no Master.
- Inventário item a item (bluejus-70, `bluejus-coordenacao/inventario-1812-whatsapp.md`): é a lista da conferência ✓/✗ de
  cada PR de tela, com o mapa funcional (`docs/design/whatsapp-17-12-26/mapa-funcional.md`, F01 a F122 e C01 a C33).
- Migrations: nenhuma criada. O número de cada uma vem do Coordenador, uma por vez (§8).

## 1. Fontes

| Fonte | Onde | O que traz |
|---|---|---|
| Desenho "22 - WhatsApp - VS 17.12.26" | `docs/design/whatsapp-17-12-26/` (com `support.js`, `bj-*.js`) | a tela e o comportamento. O desenho manda onde mostra algo |
| Mapa funcional do desenho | `docs/design/whatsapp-17-12-26/mapa-funcional.md` | 120 funções (F), 33 configurações (C), 27 entidades (E), promessas sem lastro |
| Inventário item a item | `bluejus-coordenacao/inventario-1812-whatsapp.md` | marcação com os valores do CSS, JS, papéis ação por ação (8 T2), teclado |
| Inventário do script | `docs/design/whatsapp-17-12-26/inventario-script.md` | CSS, textos, estados, para a conferência ✓/✗ |
| Pesquisa da Cloud API | `bluejus-coordenacao/pesquisa-1812-whatsapp-cloud-api.md` | caminho de conexão, preço, limites, erros do desenho (com fonte da Meta) |
| Segurança e LGPD | `bluejus-coordenacao/seguranca-1812-whatsapp.md` | cifra, webhook, mídia, permissões, IA, choques com o desenho |
| Reúso | `bluejus-coordenacao/reuso-1812-whatsapp.md` | o que já existe, com arquivo:linha |

O que o desenho é: uma aba **WhatsApp** com quatro abas internas. **Atendimento** (central de conversas) é para todos do
módulo. **Envios** (envio em massa), **Conexão** (conexão e conformidade) e **Alerta** (alerta de golpista) são só do
usuário primário. Antes de conectar, só aparece a tela **Conectar WhatsApp**, com os quatro termos.

## 2. Como o escritório conecta o número

### 2.1 Padrão: BlueJus como Tech Provider, com Embedded Signup (aprovado, B1 de 18/12)

- O escritório clica em "Li e aceito. Conectar WhatsApp." (F13), aceita os 4 termos (C02) e abre o Embedded Signup da Meta
  numa janela. Lá ele entra com o Facebook, escolhe ou cria o portfólio e a conta, e confirma o número por SMS ou ligação.
- A janela devolve `code`, `waba_id` e `phone_number_id`. O servidor troca o `code` por um token de negócio
  (`/oauth/access_token`), assina o app nos webhooks da conta (`POST /{waba_id}/subscribed_apps`), registra o número
  (`POST /{phone_number_id}/register`, com o PIN de duas etapas que o escritório escolhe) e grava a conexão cifrada.
- O escritório continua dono da conta e do número e paga a Meta direto, com o próprio cartão, em reais. O BlueJus não
  revende consumo e não precisa de linha de crédito.
- Teto da Meta: 10 escritórios novos por semana; 200 por semana depois da verificação completa do BlueJus.
- O SDK de JavaScript da Meta (`connect.facebook.net`) é script externo, não biblioteca do composer. A política de
  conteúdo da página precisa liberar esse endereço só na tela de conexão.

### 2.2 Plano B: token colado

- Para um escritório grande ou enquanto o App Review não passa: o escritório cria o próprio app na Meta e entrega o token
  permanente de usuário de sistema, o `waba_id` e o `phone_number_id`.
- Recomendação: quem cola é o **Master da plataforma**, numa tela do Master, nunca o escritório. Motivo: são 3 valores
  técnicos que o escritório erraria, e o token não deve passar por e-mail nem por WhatsApp. A conexão gravada é a mesma
  da §2.1 (mesma tabela, `origem = manual`).

## 3. Domínio e arquitetura

- Domínio novo `app/src/Whatsapp/` (`Controller/ UseCase/ Entity/ Repository/ DTO/ Form/`, mais `Meta/`, `Webhook/`,
  `Message/`, `MessageHandler/`, `Armazenamento/`, `Service/`, `Scheduler/`).
- Tabelas no esquema `public`, com prefixo `whatsapp_` e `tenant_id` com FK. Motivo: a purga e o teste
  `PurgaCoberturaSchemaTest` já cobrem o `public`; um esquema próprio (como o `voto`) pediria mexer na purga.
- **Fronteira com a Meta:** interface `ClienteDaMeta` (enviar, baixar mídia, listar modelos, perfil, bloquear, registrar
  número, assinar webhooks, trocar o código), com a implementação em `Symfony HttpClient` (já instalado) e um falso para
  os testes. Nenhum outro código chama `graph.facebook.com`. Versão da Graph API numa constante só.
- **Três travas que se somam** (reúso §3): chave do Master em "Telas e recursos" (`CatalogoDeRecursos`, nasce
  **desligada**), liberação por escritório (molde `LiberacaoDoVotoNoEscritorio`, para o piloto) e o módulo
  `modules.whatsapp.view` (perfil). A rota do webhook fica fora das três: é pública e autenticada pela assinatura.
- **Aba no topo** ao lado de TRABALHO EXTERNO: são 7 pontos (reúso §3), dois deles arquivos quentes
  (`_sidebar.html.twig` e a tradução da moldura). Avisar o Coordenador antes.

### 3.1 Webhook

1. Rota própria `GET|POST /api/webhooks/whatsapp-meta`. **Não** usar `/api/webhooks/whatsapp`: a rota dos gateways
   `/api/webhooks/{codigo}` (`[a-z_]{2,20}`) captura essa palavra.
2. GET: confere `hub_verify_token` com `hash_equals` contra `WHATSAPP_VERIFY_TOKEN` e devolve só o `hub_challenge`.
3. POST: limitador por IP (molde `webhook_cora`, com teto maior; acima dele responde 200 sem gravar). Calcula
   `hash_hmac('sha256', $request->getContent(), META_APP_SECRET)` e compara com `X-Hub-Signature-256` por `hash_equals`
   **antes** de ler o JSON. Assinatura errada: 401 sem corpo.
4. Com a assinatura certa, põe o corpo bruto na fila (`ProcessarAvisoDaMeta`) e responde 200. Meta: mediana abaixo de
   250 ms. Nada de banco além da fila nesse caminho.
5. O handler resolve cada `entry` por conta própria: busca a conexão pelo `phone_number_id` **com consulta explícita**
   (o filtro de tenant não liga sem sessão) e confere o `waba_id`. Número desconhecido ou desconectado: descarta e
   registra só o id do evento, nunca o conteúdo. Um corpo pode trazer dois escritórios.
6. Idempotência: o id de cada mensagem e de cada status entra em `whatsapp_evento_recebido` com UNIQUE e
   `INSERT ... ON CONFLICT DO NOTHING` (molde `NotificacaoRecebida`). A Meta reenvia por até 7 dias.
7. Ordem: a mensagem é ordenada pelo `timestamp` da Meta e, no empate, pela chegada. O status só avança
   (pendente, enviada, entregue, lida); `falha` não volta para `enviada`.
8. Identidade do cliente: guardar o telefone **e** o `user_id` (BSUID) que a Meta passou a mandar em 2026. Sem o telefone,
   o contato é achado pelo BSUID.
9. Teste obrigatório: um corpo com duas entradas de dois escritórios, cada mensagem cai só no seu.

### 3.2 Fila

- Transporte novo `whatsapp` (doctrine, `queue_name=whatsapp`), com retentativa curta para a Graph API. Arquivo quente
  (`messenger.yaml`): avisar o Coordenador. O worker de produção passa a consumir `whatsapp` também (comando para o Samuel).
- Mensagens: `ProcessarAvisoDaMeta` (webhook), `BaixarMidiaDoWhatsapp` (a URL da mídia vale 5 minutos; o `media_id`
  permite pedir outra), `EnviarMensagemDoWhatsapp` (uma por mensagem; grava o `wamid`), `EnviarDestinoDaCampanha`
  (envio em massa com `DelayStamp` crescente e cota móvel de 24 h, molde `CotaDeEnvio` e `EnfileirarEnvioDosLinksUseCase`).
- O envio pela tela grava a mensagem como `pendente` e responde na hora; o status muda quando a Meta confirma.
- Erros da Meta viram texto simples na mensagem (`erro_codigo`): 131047 (fora da janela), 131048 (número restrito),
  131056 (muitas para a mesma pessoa), 130429 (vazão), 131049 (limite de marketing por pessoa).

### 3.3 Cifra e segredos

- `CofreDoWhatsapp`, no molde do `CofreDaSelfie`: XChaCha20-Poly1305, byte de versão da chave e dados associados
  `|escritorio:{id}|whatsapp:{phone_number_id}` (o token de um escritório não abre como de outro). `#[\SensitiveParameter]`
  e `sodium_memzero`. O token nunca entra em DTO, tela, log, trilha ou backup.
- Segredos da plataforma, só em env, registrados no `ConferenteDeSegredos`: `WHATSAPP_CRYPTO_KEY`, `META_APP_ID`,
  `META_APP_SECRET`, `META_CONFIG_ID` (configuração do Embedded Signup) e `WHATSAPP_VERIFY_TOKEN`. Quem grava na VPS é o
  Samuel.
- Desconectar: pede à Meta para tirar a assinatura do app na conta e apaga o token. A conversa fica.
- Texto e mídia das conversas **não** são cifrados na aplicação (recomendação da segurança, por coerência com Pastas e
  Documentos; §10 A12).
- **Código do dia** (F09, C27): HMAC-SHA256 com segredo do servidor sobre `escritorio|data`, convertido para 2 letras sem
  I e O e 3 dígitos. Não fica no navegador nem no banco. A conferência de um código (F120) tem limite de tentativas por
  usuário.

## 4. Tabelas (aprovadas pelo Samuel em 18/12)

Todas com `id` inteiro gerado e `tenant_id` (FK para `tenant`, NOT NULL), salvo onde dito. Datas em `datetime_immutable`,
como o resto do sistema. Cada tabela entra na `ORDEM_DELECAO` da purga no mesmo PR que a cria. "Usuário" é FK para
`user`, nula quando quem fez foi o sistema.

### 4.1 Conexão e configuração (PR 1.1)

**`whatsapp_conexao`**: o número do escritório na Meta. Uma por escritório (o desenho tem um número só).

| Coluna | Tipo | Motivo |
|---|---|---|
| `tenant_id` | int, UNIQUE | um número por escritório |
| `origem` | varchar(12): `cadastro_meta`, `manual` | Embedded Signup ou plano B (§2) |
| `situacao` | varchar(16): `conectando`, `conectada`, `desconectada`, `suspensa` | chip "Conectado" (F04) e a aba Conexão |
| `numero_e164` | varchar(16) | número exibido (C01), só dígitos com o 55 |
| `phone_number_id` | varchar(32), UNIQUE quando não nulo | é por ele que o webhook acha o escritório |
| `waba_id` | varchar(32) | conferido em cada aviso da Meta |
| `token_cifrado` | text, nulo depois de desconectar | token da Meta, cifrado (§3.3) |
| `versao_da_chave` | smallint | troca da `WHATSAPP_CRYPTO_KEY` sem perder os tokens |
| `nome_exibido` | varchar(120) | C06 |
| `nome_em_analise` | varchar(120), nulo | nome pedido à Meta e ainda não aprovado (§10 A5) |
| `foto_chave` | varchar(255), nulo | foto do perfil comercial (C05), no armazenamento por chave |
| `conta_verificada` | bool | selo (F05, C04), vem da Meta |
| `qualidade` | varchar(10), nulo | GREEN, YELLOW, RED, vindo da Meta (aba Conexão) |
| `limite_de_destinatarios` | int, nulo | 250, 2.000...; mostrado no Envios e no Alerta (no desenho, 250 fixo) |
| `aceite_id` | FK `aceite_termo` | os 4 termos (C02), pelo aceite que já existe (§6) |
| `conectada_por_id`, `conectada_em` | usuário, data | aba Conexão |
| `desconectada_por_id`, `desconectada_em` | usuário, data, nulos | F119c |
| `atualizada_em` | data | última leitura da Meta |

**`whatsapp_configuracao`**: horário e mensagens automáticas. Uma por escritório. Fica separada da conexão porque
sobrevive à troca de número.

| Coluna | Tipo | Motivo |
|---|---|---|
| `tenant_id` | int, UNIQUE | uma por escritório |
| `dias` | varchar(12): `seg_sex`, `seg_sab`, `todos` | C07 |
| `hora_inicio`, `hora_fim` | time | C08, C09 (padrão 09:00 e 18:00) |
| `fuso` | varchar(40), padrão `America/Sao_Paulo` | o desenho usa o fuso do navegador; o envio automático precisa do fuso do escritório |
| `boas_vindas_ligada`, `ausencia_ligada` | bool | C10, C11 |
| `boas_vindas_texto`, `ausencia_texto` | text | C10, C11, com as 10 variáveis de C12 |
| `atualizada_por_id`, `atualizada_em` | usuário, data | trilha |
| `liberado_pelo_master` | bool, padrão false | A17: a liberação por escritório (o Master liga) |

### 4.2 Contato, conversa e mensagens (PR 2.1)

**`whatsapp_contato`**: quem fala com o escritório.

| Coluna | Tipo | Motivo |
|---|---|---|
| `telefone_e164` | varchar(16), nulo | busca e envio; UNIQUE (`tenant_id`, `telefone_e164`) |
| `bsuid` | varchar(64), nulo | identificador da Meta quando o telefone não vem; UNIQUE (`tenant_id`, `bsuid`) |
| `nome` | varchar(120), nulo | "Nomear contato" (F53), edição (F77) |
| `nome_no_whatsapp` | varchar(120), nulo | nome do perfil, vindo da Meta; usado quando `nome` é nulo ("Contatos sem nome", F33) |
| `cliente_id` | FK `cliente`, nulo | "Salvar no sistema" e o vínculo com o cadastro |
| `foto_chave` | varchar(255), nulo | F78 (a Meta não manda a foto do cliente; só a escolhida aqui) |
| `observacoes` | text, nulo | F83 |
| `consentimento` | varchar(12): `sem`, `concedido`, `retirado` | situação atual, para filtrar rápido; a prova fica em `whatsapp_consentimento`. Não trava envio nenhum (B14) |
| `bloqueado_em`, `bloqueado_por_id` | data, usuário, nulos | F49 (bloqueio na Meta) |
| `criado_em` | data | "Desde" no painel |

**`whatsapp_consentimento`**: prova de opt-in e de descadastramento. Só acréscimo (molde `FatoDeConsentimento`).
O consentimento é gravado quando existe (coluna da planilha de importar e exportar, PR 3.1) e não trava nada (B14). O
descadastro (`retirado`, "Registrar descadastramento") só tira o contato do envio em massa e nunca trava a conversa
individual; o "SAIR" do cliente é mensagem comum e não grava nada sozinho (B15).

| Coluna | Tipo | Motivo |
|---|---|---|
| `contato_id` | FK | de quem |
| `tipo` | varchar(10): `concedido`, `retirado` | opt-in ou descadastro (F47 do menu, "Registrar descadastramento") |
| `origem` | varchar(20): `declaracao`, `importacao`, `pedido_do_cliente` | "Origem do consentimento" (painel) e a regra da Meta; sem `palavra_chave`, porque o "SAIR" não registra nada sozinho (B15) |
| `texto_da_declaracao` | text, nulo | o que foi declarado na importação (`impDecl`) |
| `importacao_chave` | varchar(255), nulo | a planilha importada, como prova |
| `registrado_por_id` | usuário, nulo | quem registrou; nulo só no que veio de importação sem usuário identificado (o "SAIR" não grava nada, B15) |
| `registrado_em` | data | prova |

**`whatsapp_conversa`**: uma por contato.

| Coluna | Tipo | Motivo |
|---|---|---|
| `contato_id` | FK, UNIQUE | o desenho liga conversa e contato 1 para 1 |
| `pasta_id` | FK `pasta`, nulo | F46, F82 |
| `responsavel_id` | usuário, nulo | assumir, transferir, deixar sem responsável (F44, F45) |
| `atendimento_atual_id` | FK `whatsapp_atendimento`, nulo | protocolo na tela |
| `situacao` | varchar(14): `aberta`, `finalizada` | F47, filtros e KPIs |
| `arquivada`, `fixada` | bool | F48, F42 (fixar vale para o escritório, como no desenho) |
| `lida` | bool | F43; vale para a equipe, como no desenho |
| `ultima_mensagem_em` | data | ordem da lista |
| `ultima_do_cliente_em` | data, nula | janela de 24 h, calculada no servidor |
| `ultima_mensagem_resumo` | varchar(140) | prévia na lista (C16) sem ler a tabela de mensagens |
| `nao_respondida` | bool | "Não respondidas primeiro" (C14) e o KPI |

Índice (`tenant_id`, `arquivada`, `ultima_mensagem_em`).

**`whatsapp_atendimento`**: cada atendimento numerado (o desenho: "cada atendimento recebe um número, citado na pasta e
nos relatórios").

| Coluna | Tipo | Motivo |
|---|---|---|
| `conversa_id` | FK | de qual conversa |
| `ano`, `sequencia` | smallint, int; UNIQUE (`tenant_id`, `ano`, `sequencia`) | protocolo `2026-000123`, numerado com trava por escritório (molde `NumeracaoDeMetas`) |
| `aberto_em`, `assumido_em`, `primeira_resposta_em`, `finalizado_em` | datas | "1ª resposta em" no painel e os KPIs |
| `responsavel_id`, `finalizado_por_id` | usuários, nulos | histórico (F85b) |

**`whatsapp_mensagem`**

| Coluna | Tipo | Motivo |
|---|---|---|
| `conversa_id`, `atendimento_id` | FKs (atendimento nulo) | onde mostrar e em qual protocolo |
| `direcao` | varchar(8): `entrada`, `saida`, `nota` | balão do cliente, nosso, nota interna (E08 `de`) |
| `tipo` | varchar(12): `texto`, `imagem`, `documento`, `audio`, `video`, `figurinha`, `contato`, `localizacao`, `reacao`, `modelo`, `sistema` | o que a Meta manda e o que a tela mostra |
| `texto` | text, nulo | corpo ou legenda |
| `wamid` | varchar(128), nulo; UNIQUE quando não nulo | id da Meta: status e idempotência |
| `situacao` | varchar(10): `pendente`, `enviada`, `entregue`, `lida`, `falha` | carimbo (F61) |
| `erro_codigo`, `erro_texto` | int e varchar(200), nulos | falha explicada |
| `autor_id` | usuário, nulo | quem respondeu (desenho: "quem responde é identificado") |
| `momento` | data | hora da Meta (entrada) ou do envio (saída) |
| `responde_a_id`, `encaminhada_de_id` | FKs para a própria tabela, nulos | contexto e encaminhar (F66, F93) |
| `modelo_id` | FK `whatsapp_modelo`, nulo | mensagem de modelo |
| `contato_compartilhado` | json, nulo | cartão de contato (F63, F91) |
| `importante` | bool | estrela (F67) |
| `de_seguranca` | bool | mensagem com o código do dia (F64) |
| `apagada_em`, `apagada_por_id` | data, usuário, nulos | "Mensagem apagada no sistema" (F68); o texto vira nulo |
| `criada_em` | data | auditoria |

Índice (`conversa_id`, `momento`).

**`whatsapp_anexo`**: arquivo de uma mensagem (a Meta manda um por mensagem).

| Coluna | Tipo | Motivo |
|---|---|---|
| `mensagem_id` | FK | de qual mensagem |
| `media_id_meta` | varchar(64), nulo | pedir de novo a URL se o download falhar |
| `chave` | varchar(255), nulo | armazenamento por chave (`ChavesDeWhatsapp`, prefixo do escritório) |
| `nome_original` | varchar(255) | ficha do arquivo (F86) |
| `mime`, `tamanho_bytes` | varchar(100), bigint | conferidos pelo conteúdo |
| `sha256` | char(64) | exportação e prova |
| `situacao` | varchar(12): `baixando`, `disponivel`, `falha`, `apagado` | a tela mostra o arquivo chegando |
| `apagado_em`, `apagado_por_id` | data, usuário, nulos | apagar arquivo (F86) |

**`whatsapp_evento_recebido`**: idempotência do webhook.

| Coluna | Tipo | Motivo |
|---|---|---|
| `tenant_id` | FK, nulo | nulo quando o número não é de nenhum escritório |
| `id_evento` | varchar(160) | `wamid` ou `wamid:status` |
| `recebido_em` | data | limpeza: apaga depois de 30 dias (a Meta reenvia por até 7) |

UNIQUE (`id_evento`).

**`whatsapp_trilha`**: o "registro definitivo" (auditoria, F08, F119). Só acréscimo, com corrente de hash (molde
`EventoDaTrilha` da Assinatura).

| Coluna | Tipo | Motivo |
|---|---|---|
| `conversa_id` | FK, nulo | filtro por conversa |
| `usuario_id` | usuário, nulo | quem |
| `papel` | varchar(20) | "MASTER · USUÁRIO PRIMÁRIO" ou "COLABORADOR", na hora do fato |
| `categoria` | varchar(10) | as 11 categorias do desenho (C29) |
| `acao` | varchar(40) | código da ação; o texto da tela sai da tradução |
| `dados` | json | ids e números do fato. **Nunca o texto da mensagem** (a purga e a exclusão do contato precisam apagar o conteúdo) |
| `hash_anterior`, `hash` | char(64) | prova de que nada foi alterado |
| `criado_em` | data | quando |

Nenhum UPDATE nem DELETE pelo sistema; só a purga do escritório apaga. Ela entra na `ORDEM_DELECAO`.

### 4.3 Etiquetas e respostas rápidas (PR 2.3)

**`whatsapp_etiqueta`**: `nome` varchar(40), UNIQUE (`tenant_id`, nome sem diferença de maiúscula); `criada_por_id`,
`criada_em`. Motivo: C23, "+ Criar etiqueta", filtro e público de envio.

**`whatsapp_conversa_etiqueta`**: `conversa_id`, `etiqueta_id`, chave dupla. Sem `tenant_id` próprio (sai pela conversa).
Motivo: várias etiquetas por conversa.

**`whatsapp_resposta_rapida`**: `atalho` varchar(30) (UNIQUE por escritório), `titulo` varchar(80), `texto` text;
`atualizada_por_id`, `atualizada_em`. Nasce com as 5 do desenho (C22). Motivo: F38, F94, atalho `/` na caixa.

### 4.4 Modelos aprovados (PR 2.5)

**`whatsapp_modelo`**: cópia dos modelos da conta na Meta, sincronizada. Desde a B8, também os modelos criados no
BlueJus (colunas abaixo da linha `sincronizado_em`).

| Coluna | Tipo | Motivo |
|---|---|---|
| `meta_id` | varchar(32); UNIQUE (`tenant_id`, `meta_id`) | sincronia |
| `nome`, `idioma` | varchar(512), varchar(10) | o envio usa os dois |
| `categoria` | varchar(16): `MARKETING`, `UTILITY`, `AUTHENTICATION` | o desenho escreve "utilidade" para todos; a tela mostra a real |
| `situacao` | varchar(16): `APPROVED`, `PENDING`, `REJECTED`, `PAUSED`, `DISABLED` | só envia aprovado |
| `qualidade` | varchar(10), nulo | GREEN, YELLOW, RED |
| `corpo` | text | prévia (F108) |
| `componentes` | json | variáveis e botões, como a Meta devolve |
| `sincronizado_em` | data | "atualizado há" |
| `meta_id` passa a aceitar nulo | | modelo criado no BlueJus antes de a Meta devolver o id (B8) |
| `exemplos` | json, nulo | valores de exemplo das variáveis `{{1}}`, que a Meta exige no envio (B8) |
| `motivo_da_rejeicao` | varchar(255), nulo | o motivo do webhook `message_template_status_update` (B8) |
| `criado_por_id`, `criado_em`, `atualizado_em` | usuário, datas | quem criou ou editou no BlueJus (B8) |

### 4.5 Exportação e link seguro (PR 2.6)

**`whatsapp_registro_exportado`**: o selo da conversa exportada (F51, F104, E23).

| Coluna | Tipo | Motivo |
|---|---|---|
| `conversa_id`, `atendimento_id` | FKs (atendimento nulo) | o que foi exportado |
| `codigo` | varchar(20), UNIQUE | `WA-2026-xxxxxxxx`, digitado na validação |
| `token_validacao` | char(64), UNIQUE | vai no QR; o código curto sozinho não basta (limite por IP) |
| `sha256` | char(64) | do PDF gerado no servidor |
| `com_notas_internas` | bool | as duas opções do desenho |
| `arquivo_chave` | varchar(255) | o PDF, para baixar de novo |
| `emitido_por_id`, `emitido_em` | usuário, data | prova |

**`whatsapp_link_de_download`**: "Pacote com link seguro" (7 dias).

| Coluna | Tipo | Motivo |
|---|---|---|
| `conversa_id` | FK | de onde |
| `token_hash` | char(64), UNIQUE | o link leva o token; o banco guarda só o hash |
| `anexos` | json | ids dos anexos do pacote |
| `expira_em` | data | 7 dias |
| `criado_por_id`, `criado_em` | usuário, data | trilha |
| `downloads` | int | quantas vezes foi baixado; cada download também vai para a trilha |

### 4.6 Envio em massa e alerta (PR 3.1 e PR 5.2)

**`whatsapp_campanha`**: um envio em massa ou um alerta de golpista.

| Coluna | Tipo | Motivo |
|---|---|---|
| `tipo` | varchar(8): `envio`, `alerta` | as duas abas usam a mesma fila |
| `modelo_id` | FK | fora da janela, só modelo aprovado (§9 O2) |
| `variaveis` | json | o que preenche o modelo (no alerta: o texto e o número do golpista) |
| `publico` | json | filtro escolhido (F106, F122) |
| `situacao` | varchar(12): `rascunho`, `agendada`, `enviando`, `pausada`, `concluida`, `cancelada` | F114, F115 |
| `agendada_para` | data, nula | F112 |
| `criada_por_id`, `criada_em`, `iniciada_em`, `concluida_em` | usuário e datas | trilha e relatório |

**`whatsapp_campanha_destino`**: `campanha_id`, `contato_id` (UNIQUE juntos), `situacao` varchar(12)
(`na_fila`, `enviada`, `entregue`, `lida`, `falha`, `fora`), `motivo_fora` varchar(20) (descadastrado,
bloqueado, sem número: a lista "Fora da lista", F110), `mensagem_id` FK nula. Sem `tenant_id` próprio (sai pela campanha).

**`whatsapp_modelo_de_alerta`** (PR 5.2): `nome` varchar(80), `texto` text, `criado_por_id`, `criado_em`; até 30 por
escritório (C28; no desenho cada usuário guardava no navegador).

### 4.7 O que não vira tabela

| Do desenho | Onde fica | Motivo |
|---|---|---|
| Preferências da central (C13 a C20: som, prévia, ordem, finalizadas, largura, emojis) | navegador, como no desenho | são do aparelho; nada sensível |
| Rascunho por conversa (E20) | navegador, como no desenho | idem; some ao enviar |
| "Digitando" dos colegas (E21) | cache do servidor com validade de 10 s | presença passageira |
| Código do dia (E18) | calculado (§3.3) | sem segredo guardado por escritório |
| Aceite dos 4 termos (E04) | `aceite_termo` que já existe, com origem nova `whatsapp` | reúso §7 |
| Equipe (C24) | usuários ativos do escritório | o desenho tem 5 nomes fixos |
| Compromisso, pasta nova, registro na pasta, cliente | tabelas da Agenda, Pasta e Cliente, pelos casos de uso que já existem | reúso §2 |

## 5. Permissões

| Quem | Pode |
|---|---|
| Todos com `modules.whatsapp.view` | aba Atendimento: ver as conversas que a regra de visibilidade deixa, assumir, responder **depois de assumir**, nota interna, etiquetas, vincular pasta, finalizar, arquivar, descadastrar, transferir, exportar conversa, código do dia, a própria auditoria |
| Usuário primário (`RegraDosPrimarios::ehPrimario`; qualquer primário do escritório, não só o titular: B3 aprovada) | tudo acima, mais: abas Envios, Conexão e Alerta; importar e exportar contatos; bloquear e desbloquear; nome e foto do perfil; desconectar; responder conversa de outro responsável; auditoria da equipe; "Ver como colaborador"; apagar as mensagens e os anexos de um contato a pedido dele (B6); criar, editar e excluir modelos (B8); criar, editar e excluir respostas rápidas (B9; usar, todos) |
| Master da plataforma | ligar a chave, liberar o escritório e o plano B. **Não** lê conversas: vê só estado, número, contagens de mensagens e erros de envio (§10 B5, aprovada) |

- Toda ação do primário é conferida no controller, no caso de uso e no handler da fila (molde `DonoDoEscritorio`). O
  botão some no Twig, e o servidor responde 403 mesmo assim.
- **Regra de visibilidade** (o desenho diz "vê as conversas permitidas pelo seu perfil" e não define): §10 B4,
  aprovada. Vale no repositório das conversas (filtro por usuário) a partir do PR que lista as conversas.
- O desenho chama de "master" quem a lógica trata como primário. Na tela fica o texto do desenho; no código, primário.

## 6. Reúso (o que não se reescreve)

Busca de pasta (`PastaRepository::buscarParaVinculo`), "Registrar na pasta" (`EnviarMensagemPastaUseCase`, com tipo
`whatsapp` novo no `RegistroDoSistemaNaPasta`), "Guardar na pasta" (molde `ArquivoAssinadoNaPasta`), abrir pasta
(`CriarPastaUseCase`), "Incluir na agenda" (`SalvarCompromissoUseCase`), aceite (`RegistrarAceiteTermoUseCase`),
importação com prévia (molde `ImportarCadastroCondominosUseCase::prever/confirmar`), PDF com código (`ChaveDoSelo` e
`ValidacaoPublicaController`), cota de 24 h (`CotaDeEnvio`), fila com ritmo (`EnfileirarEnvioDosLinksUseCase`), som
(`AudioContext` de `lembretes.js`), IA (`DisponibilidadeDeInteligencia` com as 5 portas e `confirmar_acao`). Endereços
exatos em `reuso-1812-whatsapp.md`.

**Telefone:** serviço único `App\Shared\Telefone\NormalizadorDeTelefone` (implementação
`NormalizadorDeTelefoneDoBrasil`, valor `TelefoneE164`, erro `TelefoneInvalidoException`; vem do PR #1210 e vale também
para o fixo e a busca do Cliente: normaliza para E.164 com o 55, aceita 10 ou 11 dígitos com DDD) e a coluna
`telefone_e164`. Achar o cliente pelo número compara só os dígitos dos campos do `Cliente`, pelo mesmo serviço.

## 7. O que a Meta exige e quem faz

| # | Passo | Quem | Quando |
|---|---|---|---|
| 1 | Portfólio empresarial do BlueJus no Meta Business, com a **verificação da empresa** (CNPJ, endereço, site, e-mail do domínio) | Farlei (dono da empresa), com o Samuel | antes de tudo; a verificação é pré-requisito do App Review |
| 2 | Verificar o domínio `bluejus.com.br` no Meta Business (registro TXT no DNS da Hostinger) | Samuel | junto do 1 |
| 3 | Criar o app (tipo Business) e adicionar o produto WhatsApp; anotar App ID e App Secret | Samuel | depois do 1 |
| 4 | Gravar `META_APP_ID`, `META_APP_SECRET`, `META_CONFIG_ID`, `WHATSAPP_VERIFY_TOKEN` e `WHATSAPP_CRYPTO_KEY` na VPS | Samuel (comando pronto no PR 1.2) | antes do PR 1.2 ir ao ar |
| 5 | Cadastrar o webhook `https://bluejus.com.br/api/webhooks/whatsapp-meta` com o verify token e assinar `messages`, `message_template_status_update`, `account_update` e `phone_number_quality_update` | Samuel | depois do PR 2.1 no ar |
| 6 | Criar a configuração do Embedded Signup (dá o `META_CONFIG_ID`) | Samuel | com o 3 |
| 7 | Política de privacidade pública com o WhatsApp (pacote jurídico) e ícone do app | Advogados e Claude (texto); Samuel publica | antes do App Review |
| 8 | **App Review**: acesso avançado a `whatsapp_business_messaging` e `whatsapp_business_management`, com 2 vídeos (mensagem enviada pelo BlueJus chegando no WhatsApp; criação de um modelo) | Samuel grava; Claude prepara o roteiro | depois do PR 2.2 em teste com o número de teste da Meta |
| 9 | Access Verification como Tech Provider e app em modo Live (webhooks de produção só chegam com o app Live) | Samuel | depois do 8 |
| 10 | Escritório: ter um número que não esteja no app WhatsApp comum (ou usar a coexistência), conta no Facebook, meio de pagamento na conta da Meta e PIN de duas etapas | o escritório, guiado pela tela | na conexão |
| 11 | Escritório (opcional): verificar a própria empresa para sair do limite de 250 e pedir a Conta Comercial Oficial | o escritório, no WhatsApp Manager | depois de conectar |
| 12 | Escritório: criar os modelos de mensagem no WhatsApp Manager (§10 B8) | o escritório, guiado pela tela | antes do primeiro envio em massa |

Até o passo 9, o teste é com o número de teste da Meta, no app em modo de desenvolvimento.

## 8. Etapas e PRs

Um PR pequeno por linha. Migration: uma por vez entre os PRs abertos, com o número pedido ao Coordenador na hora. Cada PR
de tela tem a conferência ✓/✗ contra o inventário e diz o que olhar na tela. Cada PR com tabela atualiza a purga, o
coletor de backup (PR 4.1 cria o coletor) e as traduções.

| PR | Etapa (pedido) | Conteúdo | Migration |
|---|---|---|---|
| 1.1 | M1.1 | Domínio, chave do Master desligada, liberação por escritório, módulo e permissão, aba no topo e menu lateral, `CofreDoWhatsapp`, `ClienteDaMeta` (interface e falso), tela **Conectar WhatsApp** (F11 a F13) com o aceite | M1: `whatsapp_conexao`, `whatsapp_configuracao`, permissão |
| 1.2 | M1.1 e M1.4 | Embedded Signup de verdade, plano B no Master, desconectar, aba **Conexão** (C01 a C12: tabela só leitura, horário, automáticas, foto e nome do perfil); sem aviso de opt-in (B14) | nenhuma |
| 2.1 | M1.2 | Webhook, fila `whatsapp`, receber texto, mídia e status, baixar mídia, idempotência, trilha. **Obrigatório (B5):** teste funcional em que a sessão de Master da plataforma recebe 403 na rota de baixar mídia ou anexo, se houver; receber áudio, localização, figurinha e reação (B10) | M2: contato, consentimento, conversa, atendimento, mensagem, anexo, evento recebido, trilha |
| 2.2 | M1.2 | Central: 3 colunas, KPIs, filtros, busca, lista ao vivo, abrir conversa, responder texto na janela, nota interna, carimbos, splash, divisor, atalhos de teclado. **Obrigatório (B5):** teste funcional em que a sessão de Master da plataforma recebe 403 nas rotas de conversa e mensagem; mostrar áudio (play, barra e duração), localização (cartão com alfinete e "Abrir no mapa", sem miniatura), figurinha solta e reação no canto do balão (B10) | nenhuma |
| 2.3 | M1.2 | Atendimento: assumir, transferir, finalizar e reabrir com protocolo, arquivar, fixar, lida, etiquetas, respostas rápidas, menu da engrenagem e **botão direito da conversa**; respostas rápidas criadas, editadas e excluídas no próprio modal só pelo primário, e o atalho `/` na caixa de texto abrindo a lista que filtra ao digitar, para todos (B9) | M3: etiqueta, conversa_etiqueta, resposta_rapida |
| 2.4 | M1.2 | Mensagens: enviar arquivo, vários arquivos em fila, contato, encaminhar, importante, apagar aqui, seleção, emoji, **botão direito da mensagem**, painel Dados do contato, editar contato, pasta (vincular, abrir, registrar, guardar arquivo), agenda, salvar cliente; apagar as mensagens e os anexos de um contato a pedido dele, só o primário, com registro sem texto na trilha (B6); só "Apagar aqui, para a equipe", com teste de que "Apagar no celular do contato" continua fora (B7) | nenhuma |
| 2.5 | M1.2 | Modelos sincronizados e envio de modelo fora da janela (a guarda trava só bloqueado pelo escritório, texto fora da janela, modelo não aprovado e cota: B14 e B15), mensagens automáticas disparando, "Registrar descadastramento" (só tira do envio em massa; o "SAIR" é mensagem comum, sem efeito automático, B15), bloquear e desbloquear; criar, editar e excluir modelo dentro do BlueJus (tela com nome, categoria, idioma, texto com `{{1}}` e prévia; `POST /{WABA}/message_templates`; situação pelo webhook `message_template_status_update`), só o primário (B8; pode virar um 2.5b) | M4: modelo |
| 2.6 | M1.2 | Exportar conversa em PDF com selo e validação pública, pacote com link seguro, modal Auditoria | M5: registro exportado, link de download |
| 2.7 | M1.2 | "Perguntar ao Claude" pela cadeia da IA que já existe, com a versão nova do aceite (pacote jurídico), escopo por usuário (B4) e nunca para o Master (B5) (B12) | nenhuma |
| 2.8 | M1.2 | Ferramentas MCP do WhatsApp (B12): ler, resumir, rascunhar, nota interna, vincular pasta, enviar só com `confirmar_acao`, exportar; pelo MCP que já existe, com escopo e permissão por usuário (B4) e nunca para o Master (B5) | nenhuma |
| 3.1 | M1.3 | Aba **Envios**: público, modelo, prévia, KPIs, fora da lista (só descadastrado, bloqueado e sem número; o descadastro vale só aqui, no envio em massa, B15), teste, agendar, importar e exportar contatos (consentimento como coluna da planilha, gravado e sem travar; a importação não exclui quem vem sem ele, B14), fila com ritmo e cota; sem aviso de opt-in (B14) | M6: campanha, campanha_destino |
| 4.1 | M1.4 | Conformidade: qualidade e limite vindos da Meta (`account_update`, `phone_number_quality_update`, situação dos modelos), coletor de backup, teste de arquitetura que obriga o coletor | nenhuma |
| 5.1 | M1.5 | Código do dia, modal de verificação (F120), detecção do código nas mensagens (F64); texto único da B11 na boas-vindas e no aviso de segurança, com teste de que "não pedimos código" saiu | nenhuma |
| 5.2 | M1.5 | Aba **Alerta** e "Escolher quem recebe" (F121, F122), modelos de alerta | M7: modelo_de_alerta |

As etapas E1 a E7 do inventário cabem aqui: E1 = 1.1 e parte do 2.1 (trilha); E2 = 1.2 e 2.1; E3 = 2.2, 2.3 e 2.5; E4 = 2.4 e 2.6; E5 = 3.1; E6 = 5.1 e 5.2; E7 = 2.7.

Ordem: 1.1 → 1.2 → 2.1 → 2.2 → (2.3, 2.4 e 2.5 em série) → 2.6 → 3.1 → 4.1 → 5.1 → 5.2; o 2.7 depende do pacote jurídico e
pode ir depois. Tudo nasce atrás da chave desligada; publicar só liga para o escritório piloto quando o Samuel e o Farlei
quiserem.

## 9. Correções obrigatórias (não são perguntas)

Achados graves do protótipo. A implementação corrige sempre, e a conferência cita cada um.

| # | No protótipo | O que a implementação faz |
|---|---|---|
| O1 | Papel não é checado: transferir, apagar, exportar, conectar e mudar o nome do perfil valem para todos; o papel "primário" do código é o contrário do texto | tabela da §5, conferida no servidor ação por ação (controller, caso de uso e fila); o botão também some |
| O2 | Texto livre fora da janela de 24 h (alerta, aviso de segurança, encaminhar, nova conversa, envio em massa) | antes de **cada** envio, inclusive na fila, a guarda trava só: contato bloqueado pelo escritório, texto livre fora da janela, modelo não aprovado e cota. O consentimento (B14) e o descadastro (B15) não travam a conversa individual; o descadastro só tira o contato do envio em massa |
| O3 | Código do dia calculado no navegador, sem segredo e igual entre escritórios | HMAC com segredo do servidor, por escritório e por dia (§3.3), com limite de tentativas na conferência |
| O4 | Auditoria no navegador, editável, com teto de 400 linhas | `whatsapp_trilha` no servidor, só acréscimo, com corrente de hash e sem o texto da mensagem |
| O5 | "PDF" que é HTML, hash calculado no navegador, código de 32 bits e endereço de validação inexistente | PDF no servidor, hash guardado, QR com token longo, rota pública com limite por IP que mostra só hash, data e escritório |
| O6 | Fila de envio só na memória (recarregar perde a campanha); "Agendar envio" só mostra texto | campanha e destinos no banco, fila do servidor, agendamento de verdade |
| O7 | Mensagens automáticas configuradas e nunca disparadas | disparam (§10 A, item A9) |

## 10. Decisões

### A. O Coordenador decide pela recomendação (implementação, segurança, regra da Meta)

A1 a A18 decididas pelo Coordenador em 18/12 (A17 e A18 no PR 1.1), como recomendado (registro em `bluejus-coordenacao/decisoes-whatsapp-1812.md`).

| # | Assunto | Recomendação | Origem |
|---|---|---|---|
| A1 | Texto "modelo reabre a janela" | "Inicia a conversa. A janela abre quando o cliente responder." | pesquisa §5 |
| A2 | Limite de arquivo "até 100 MB" | por tipo: imagem 5 MB, áudio e vídeo 16 MB, documento 100 MB | pesquisa §5 |
| A3 | Selo: "nome no lugar do número", verificação "com CNPJ e site" | texto da Conta Comercial Oficial com os requisitos reais, sem prometer o nome no lugar do número | pesquisa §5 |
| A4 | "Cada mensagem é cobrada e conta no limite" | "Modelos são cobrados e contam no limite; respostas dentro de 24 h não contam" | pesquisa §5 |
| A5 | Nome exibido "sobe na próxima sincronização" | vira pedido à Meta, "em análise" até aprovar (`nome_em_analise`) | mapa 5.2 |
| A6 | Dado que a Meta não entrega | foto do contato por iniciais (ou a escolhida aqui), "digitando" só de colega, "Lida pela equipe" como marca interna | inventário 4 |
| A7 | Corte de 250 sem aviso; KPI 250 fixo no Alerta | avisa na tela quantos ficaram de fora e por quê; o número vem da Meta | inventário 5 |
| A8 | Chave "WhatsApp" no Master | criada, desligada por padrão, mais a liberação por escritório | inventário 9 |
| A9 | Quando as automáticas disparam | boas-vindas no primeiro contato de cada atendimento novo; ausência uma vez por atendimento fora do horário, no fuso do escritório | mapa 3.3 |
| A10 | Pré-carregamento na entrada do sistema | consulta leve do que mudou, só para quem tem o módulo | inventário 10 |
| A11 | Lista ao vivo | consulta a cada 5 s, como o Voto; sem biblioteca nova (tempo real seria decisão do Samuel) | reúso §5 |
| A12 | Cifra do texto e da mídia | **não** cifrar agora, como Pastas e Documentos; o token, sim (§3.3) | segurança §3 |
| A13 | Rota do webhook | `/api/webhooks/whatsapp-meta` (a `{codigo}` dos gateways captura `whatsapp`) | §3.1 |
| A14 | Etiqueta criada e equipe fixa | etiqueta fica salva; equipe = usuários ativos do escritório | mapa 3.7, 3.8 |
| A15 | Defeitos pequenos | filtros "Em atendimento" e "Aguardando" com regras diferentes; confirmação para desconectar, descadastrar e apagar arquivo; dica de "Mostrar finalizadas", "Nunca pagamos por chave PIX" e "Alerta de segurança concluída" corrigidos; acentos; travessão como vazio vira "Não informado"; `K.almod`; classe `waIn`; largura da lista no `@media 860px`; busca filtra ao digitar; "Horário e mensagens automáticas" só para o primário | inventário, mapa 5.2 |
| A16 | Preferências e rascunho | ficam no navegador, como no desenho | §4.7 |
| A17 | Onde mora a liberação por escritório | coluna `liberado_pelo_master` em `whatsapp_configuracao` (molde `ConfiguracaoDeInteligencia::liberadaPeloMaster`), sem tabela nova; o Master liga numa aba "WhatsApp" do painel, no molde da aba Voto | §4.1, PR 1.1 |
| A18 | Produto das rotas `whatsapp_` | `'whatsapp_' => ['expediente']` no `CatalogoDeProdutos`, sem produto novo e sem mexer no CHECK da `contratacao`; quem trava é a chave do Master com a liberação. Se o WhatsApp virar plano pago à parte, é decisão comercial do Samuel depois | PR 1.1 |

### B. Vai ao Samuel (regra de negócio, desvio do desenho, tabelas, custo e conta na Meta)

Uma por vez, nesta ordem. Recomendação primeiro.

1. **Conta na Meta e custo.** BlueJus como Tech Provider com Embedded Signup; o escritório paga a Meta direto, em reais,
   e o BlueJus cobra só o serviço. Plano B: token colado pelo Master. Exige a verificação da empresa BlueJus e o App
   Review (§7). **Aprovada pelo Samuel em 18/12:** Tech Provider com Embedded Signup; o plano B do token colado fica só no
   Master.
2. **Tabelas da §4.** Recomendo aprovar como estão: 19 tabelas com prefixo `whatsapp_`, telefone em E.164 numa coluna
   própria com um serviço único de normalização. **Aprovada pelo Samuel em 18/12:** as 19 tabelas como estão.
3. **Quem é o "usuário primário".** Recomendo: o primário do BlueJus (qualquer sócio com perfil de sistema), não só o
   titular. **Aprovada pelo Samuel em 18/12:** as funções "do primário" valem para qualquer usuário primário do
   escritório (`RegraDosPrimarios::ehPrimario`), não só para o titular. Entra no PR 1.1 (permissão).
4. **Quem o colaborador vê.** Recomendo: as conversas sem responsável, as dele e as ligadas a pastas que ele já vê; o
   primário vê todas. **Aprovada pelo Farlei em 18/12:** o colaborador vê as conversas sem responsável, as atribuídas a
   ele e as ligadas a pastas que ele pode ver; o primário vê todas. A regra vale no repositório das conversas (filtro
   por usuário) a partir do PR que lista as conversas.
5. **O Master da plataforma lê conversas?** Recomendo **não**: o acesso dele para em ligar, liberar e o plano B.
   **Aprovada pelo Samuel em 18/12:** o Master não lê as conversas. Vê só o estado, o número, as contagens de mensagens
   e os erros de envio; o acesso dele termina em ligar, liberar e no plano B. A aba do Master (PR 1.1) não tem link nem
   consulta para mensagens.
   Atenção para quem implementa: a `LiberacaoDoWhatsappNoEscritorio` deixa o Master passar, e o `PermissionChecker`
   também (super admin). As rotas de conversa, mensagem e mídia precisam de uma guarda própria que recuse o Master.
6. **Apagar as mensagens de um contato a pedido dele (LGPD).** Recomendo sim, ação do primário, com o prazo de retenção
   por sigilo no pacote jurídico. **Aprovada pelo Samuel em 18/12:** só o primário apaga as mensagens e os anexos de um
   contato, a pedido dele. O conteúdo some (texto e arquivos, inclusive no armazenamento); fica só o registro do
   pedido, de quem apagou e de quando, sem texto, na `whatsapp_trilha`. O prazo de guarda por sigilo profissional segue
   no pacote jurídico, item 4. Entra no PR 2.4.
7. **Tirar "Apagar no celular do contato".** Recomendo sim (a Meta não apaga); fica "Apagar aqui, para a equipe".
   **Aprovada pelo Samuel em 18/12:** sai "Apagar no celular do contato" e fica só "Apagar aqui, para a equipe". O
   PR 2.4 leva um teste de que o texto antigo continua fora da tela.
8. **Modelos.** Recomendo: a lista vem da conta na Meta, e "Criar modelo" abre o WhatsApp Manager, sem tela própria.
   **Decidida pelo Samuel em 18/12, ao contrário da recomendação:** o modelo é criado DENTRO do BlueJus, sem abrir o
   WhatsApp Manager. Tela de criar (nome, categoria, idioma, texto com variáveis `{{1}}`, prévia); envio à Meta por
   `POST /{WABA}/message_templates`; situação pelo webhook `message_template_status_update` (em análise, aprovado,
   rejeitado com motivo); editar e excluir; lista sincronizada. Quem cria, edita e exclui: o primário. Sem desenho:
   usa os componentes do desenho 22 (modal, campos, botões). Colunas novas na `whatsapp_modelo` (M4) aprovadas pelo
   Coordenador. Entra no PR 2.5, ou num 2.5b se o PR ficar grande.
9. **Respostas rápidas editáveis** (criar, editar, excluir no próprio modal, só o primário) e o atalho `/` na caixa de
   texto. Recomendo sim para os dois (o `/` confirmar com o Farlei).
   **Aprovada pelo Samuel em 18/12:** o primário cria, edita e exclui as respostas rápidas no próprio modal. Na caixa
   de texto, o atalho `/` abre a lista, que filtra enquanto a pessoa digita. Todos usam; só o primário edita.
10. **Mostrar áudio, localização, figurinha e reação recebidos** (o desenho não tem tela). Recomendo sim: áudio com
    player, localização como link, figurinha como imagem, reação como marca no balão.
    **Aprovada pelo Samuel em 18/12, "como o WhatsApp mostra no celular":** áudio com botão play, barra de progresso
    e duração; localização num cartão com alfinete, nome ou endereço e "Abrir no mapa" (sem miniatura de mapa, para
    não depender de serviço externo); figurinha como imagem solta, sem balão; reação como emoji no canto de baixo do
    balão. O recebimento entra no PR 2.1, e a exibição, no 2.2.
11. **Texto do código do dia.** A boas-vindas diz "não pedimos código" e o aviso de segurança pede o código. Recomendo:
    "Nunca pedimos senha ou código de banco. O código do dia serve só para você conferir que é o escritório." (confirmar
    com o Farlei).
    **Aprovada pelo Samuel em 18/12:** o texto único, na boas-vindas e no aviso de segurança, é "Nunca pedimos senha
    ou código de banco. O código do dia serve só para você conferir que é o escritório." O PR 5.1 leva um teste de que
    o texto antigo ("não pedimos código") saiu. O padrão da boas-vindas na `whatsapp_configuracao` já nasce com o
    texto novo no PR 1.1.
12. **IA lendo conversas.** "Perguntar ao Claude" e as 9 ferramentas MCP do JS (que a tela não mostra). Recomendo: só
    "Perguntar ao Claude", depois da versão nova do aceite da IA (pacote jurídico); as ferramentas MCP ficam para outra
    frente.
    **Decidida pelo Samuel em 18/12:** implementar TUDO: o "Perguntar ao Claude" e as 9 ferramentas MCP do WhatsApp
    (ler, resumir, rascunhar, nota interna, vincular pasta, enviar só com `confirmar_acao`, exportar). Usa o MCP e a
    cadeia da IA que já existem, com escopo e permissão por usuário (B4) e nunca para o Master (B5). O termo da IA está
    no pacote jurídico e não trava a implementação. PR 2.7 = "Perguntar ao Claude"; PR 2.8 = ferramentas MCP, sem
    migration.
13. **Faixa "Apoio colaborativo da sua base"** (só título, sem regra). Recomendo deixar de fora até o Farlei dizer o que é.
    **Aprovada pelo Samuel em 18/12:** a faixa fica de fora até o Farlei explicar; depois entra em PR próprio.
14. **Consentimento (opt-in) trava o envio?** **Decidida pelo Samuel em 18/12:** não trava envio nenhum, nem o modelo
    fora da janela nem o envio em massa. O escritório trata do interesse do próprio cliente, e a base na LGPD é a
    execução do contrato. O que trava cada envio está na B15. O consentimento fica só onde o desenho 22 mostra, como coluna da planilha de importar e exportar
    contatos (PR 3.1): é gravado na `whatsapp_consentimento` quando vem, e não trava nada. Sem aviso de opt-in ao
    administrador, nem na aba Conexão nem na aba Envios (ajuste do Samuel no mesmo dia), e sem "Registrar consentimento"
    no Editar contato. Desvio do desenho 22, aprovado pelo Samuel: a importação não exclui quem vem sem consentimento, e a
    lista "Fora da lista" não tem o motivo "sem consentimento". Vale nos PRs 2.5 (modelo fora da janela) e 3.1 (Envios).
15. **"SAIR" e descadastro.** **Decidida pelo Samuel em 18/12:** o "SAIR" não faz nada automático; é mensagem comum. O
    cliente tem contrato com o escritório: quem não quer mais contato encerra o contrato ou bloqueia o escritório no
    celular. "Registrar descadastramento" (item do desenho 22) continua, mas só tira o contato do envio em massa (PR
    3.1, "Fora da lista"); nunca trava a conversa individual. A guarda de envio trava só: contato bloqueado pelo
    escritório, texto livre fora da janela de 24 h, modelo não aprovado e cota. Vale nos PRs 2.5 e 3.1 e na correção
    O2.

## 11. Testes

- Unitário: `CofreDoWhatsapp` (outro escritório não abre; versão da chave), assinatura do webhook (corpo bruto; um byte a
  mais recusa), resolução do escritório pelo `phone_number_id`, precedência de status, janela de 24 h, regra de quem pode
  receber envio, código do dia (muda à meia-noite; outro escritório, outro código), variáveis das mensagens automáticas.
- Funcional: webhook com dois escritórios num corpo, reentrega (sem duplicar), assinatura errada (401), número
  desconhecido (descarta); 403 do colaborador nas ações do primário (servidor, não só botão); chave do Master desligada
  (rota fechada); purga apaga tudo `whatsapp_*`; validação pública não mostra conteúdo.
- Telas: arranjo por filho direto (lista, conversa e painel), textos do desenho, o que saiu continua fora ("Apagar no celular do contato", se B7 aprovado; travessão como vazio).
- A Graph API nunca é chamada nos testes: só o falso do `ClienteDaMeta`.

## 12. Para o pacote jurídico

Termos do WhatsApp (os 4 do desenho, versão "Termos BlueJus WhatsApp v1.0"), política de privacidade com a Meta como
suboperadora escolhida pelo escritório, nova versão do aceite da IA para conversas, retenção frente ao sigilo e o RIPD do
módulo. Anotar em `bluejus-coordenacao/pacote-juridico.md`.
