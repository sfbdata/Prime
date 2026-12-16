# Configurações: as seções que faltam e o vínculo com o FinBlue (M7, M8)

Pedido do Farlei de 02/12 (bluejus-coordenacao/pedidos-farlei-0212.md, M7 e M8): "No menu configurações falta
implementar recursos importantes, inclusive de sincronização com FinBlue." Continua a spec
`menu-config-guia-m11-m12.md`, que entregou 3 das seções do modal (CONTA, ACESSO GUIADO, MENU SUPERIOR).
Desenho: artefato `3c9fe618...`, `bj-config.js` (modal) e `bj-finblue.js` (selo e janela "Sincronizar com o
FinBlue"). Cópia do `bj-config.js` em `docs/design/menu-config-guia-01-12-26/project/`.

## 1. Inventário das seções que faltam

| Seção do desenho | O que o desenho faz | O que o sistema já tem | Situação |
|---|---|---|---|
| CORES E CONTRASTE | Intensidade (Padrão, Mais viva, Forte) e daltonismo (Desligado, Vermelho e verde, Azul e amarelo), por pessoa, em todas as telas: filtro CSS no `<html>`. Amostra com 6 selos. | Nada. | PR 1 (este). Sem migration: chave `aparencia.cores` em `preferencia_usuario`. |
| NOMES DAS COLUNAS DO EXPEDIENTE | 9 campos (NUP, Cliente, Réu/Parte, Ação, Prioridade, Responsável, Metas, Marcadores, Situação), até 24 letras, em branco = nome padrão. Grava ao digitar. | As 9 colunas e o mostrar/esconder por pessoa (`expediente.colunas`). Renomear não existe. | PR 2. Sem migration: chave nova em `preferencia_usuario`. |
| MÓDULOS DO ESCRITÓRIO | 13 chaves (Demandas, Minhas Metas, Push Processual, Assinatura, Agenda, Trabalho Externo, Ponto Eletrônico, Voto, Cálculo, Service Desk, Cobranças, Kanban, BlueJus IA). Só o usuário primário altera; vale para o escritório inteiro; o módulo desligado some do menu superior e do lateral de todos; os dados ficam guardados. Os demais veem com cadeado. | Liga e desliga **por produto** (`Contratacao`, `CatalogoDeProdutos`), feito pelo **dono** em "Ferramentas do escritório" (Meu Perfil), e o catálogo **global** do Master (Telas e recursos). Nada por módulo, nada pelo primário. | Decisão do Samuel (§3). |
| INTEGRAÇÕES (FinBlue) | Só o primário vê. Vincular por código de uso único, histórico, documentos opcionais. | Nada no BlueJus e nada no FinBlue (§4). | Decisão do Samuel (§4). |
| ATALHOS FLUTUANTES | Mostrar o atalho da Controladoria e o do Assistente de pastas. | Os dois botões flutuantes não existem no sistema (só a bolha da Central). | Pendente com nome: entra quando os dois botões existirem (decisão do Coordenador, 02/12). |
| PRIVACIDADE E COOKIES | Botão "Preferências de cookies". | Fora do pedido M8; já há a tela de cookies no menu do perfil. | Fora deste lote. |

## 2. Cores e contraste (PR 1)

- Chave `aparencia.cores`, valor `{"cor": "padrao"|"viva"|"forte", "dalt": "nao"|"vv"|"aa"}`; sem linha, o padrão.
- Rota `POST /perfil/configuracoes/cores`, corpo `{"cores": {cor?, dalt?}}` (patch parcial) ou `{"cores": null}`
  (volta ao padrão). CSRF `ajax`, 409 sem escritório, 422 no inválido, como as outras rotas do modal.
- O base põe `data-bj-cor` e `data-bj-dalt` no `<html>` só quando diferentes do padrão; `css/cores-e-contraste.css`
  aplica os valores literais do desenho (`saturate(1.35) contrast(1.05)`, `saturate(1.55) contrast(1.1)` e as duas
  matrizes de cor do SVG). "Restaurar padrão" do modal volta também as cores, como no desenho.

## 2.1 Nomes das colunas do Expediente (PR 2)

- Chave `expediente.nomes_colunas`, valor `{coluna: nome}` só com as colunas renomeadas (as 9 do desenho:
  `nup cliente reu acao prio resp metas marc sit`); sem linha, todas com o nome padrão.
- Nome: sem espaço nas pontas, até 24 caracteres (o `maxlength` do desenho), sem quebra de linha nem tabulação.
- Rota `POST /perfil/configuracoes/colunas`, corpo `{"colunas": {coluna: nome}}` (o mapa inteiro: nome em branco
  sai; mapa sem nenhum nome apaga a linha) ou `{"colunas": null}` (volta ao padrão). CSRF `ajax`, 409 sem
  escritório, 422 no inválido. O modal grava meio segundo depois da última tecla e, se fechar antes, grava na hora.
- Onde o nome vale (desenho omisso, padrão do sistema: o mesmo termo em todo lugar da mesma tabela): título da
  coluna na Lista do Expediente e nas Minhas Demandas (mesmo `_lista.html.twig`), menu "Colunas da tabela" e
  cabeçalho do CSV exportado (entre aspas e sem fórmula, como as células). O título troca na hora, sem recarregar.
- A seção só aparece com o Expediente no produto, como "Menu superior". "Restaurar padrão" limpa os nomes também.

## 3. Módulos do escritório: decisão do Samuel

O desenho pede uma regra nova, que convive com duas que já existem:

1. Produto contratado (dono, "Ferramentas do escritório"): decide se o escritório **tem** o pacote.
2. Telas e recursos (Master): liga e desliga para **todos os escritórios**.
3. Novo, Módulos do escritório (primário): esconde um módulo **dentro** do que o escritório tem.

Proposta: a regra nova só esconde (nunca libera o que 1 ou 2 desligaram), e o menu soma as três.

Decisões que precisam do Samuel:
- **Onde gravar.** (a) Tabela nova `modulo_do_escritorio` (tenant, módulo, ligado, por, em), uma linha por
  módulo desligado. (b) Coluna JSON nova em `tenant` (`modulos_desligados`). Recomendação: (a), porque guarda
  quem desligou e quando (o desenho grava "por" e "em") e não mexe na entidade Tenant (risco ALTO).
- **Quem altera.** O desenho diz "usuário primário"; "Ferramentas do escritório" é do dono (titular). Recomendação:
  seguir o desenho (primário), com o Master também podendo.
- **Desligar também bloqueia a rota**, ou só tira do menu? O desenho diz "some do menu superior e do menu lateral
  de todos". Recomendação: tirar do menu e bloquear a rota (senão um link salvo abre a tela escondida).

**Decisão do Samuel (02/12):** aprovado como recomendado: tabela nova `modulo_do_escritorio` (escritório, módulo,
ligado, por, em); altera o primário e o Master; desligado some do menu e bloqueia a rota; a regra só esconde, nunca
libera o que o produto ou o Master desligaram. Do Coordenador: "Restaurar padrão" do primário religa todos os
módulos (como no desenho); a lista mostra só os módulos que o escritório tem.

### 3.1 Como ficou (PR 3)

- Tabela `modulo_do_escritorio` (migration `Version20261202130000`): uma linha por módulo alterado, com
  `ligado`, `alterado_por` e `alterado_em`; entidade Auditável (vai ao registro de auditoria); apagada na purga.
- `CatalogoDeModulos`: os 13 módulos do desenho na ordem dele, com o produto, a tela do Master (quando há) e os
  prefixos do nome da rota que cada um bloqueia (vence o mais longo).
- `ModulosDoEscritorio`: `disponiveis` (produto contratado e tela ligada pelo Master), `estaLigado` (escritório
  da sessão) e `podeAlterar` (primário com vínculo ativo, ou Master).
- `POST /perfil/configuracoes/modulos`: `{"modulo": k, "ligado": bool}` ou `{"modulos": null}` (religa todos).
  403 para quem não é primário nem Master, 422 para módulo que o escritório não tem ou pedido inválido.
- `BloqueioDeModuloDesligado` (`kernel.request`, prioridade 3): rota do módulo desligado dá 403 (página
  `recurso/modulo_desligado.html.twig` ou JSON). Passam o Master e as rotas públicas, de núcleo e de plataforma
  (a cédula do Voto e o link de quem assina de fora continuam abrindo).
- Menu lateral e barra do topo: `modulo_ligado(k)` some com o item; o alerta do ponto e o atalho do ponto na
  presença também. Somem ainda o que chamaria uma rota bloqueada em outras telas: o aviso de lembretes da Agenda
  e o cartão de ponto pendente (globais), o número de eventos da Agenda no painel com link, o botão da IA na pasta
  e nas Minhas Metas e o mini chat da IA na Central.
- BlueJus IA desligada fecha todas as entradas (decisão do Coordenador, 02/12): além de `chat_ia_*` e
  `inteligencia_*`, as rotas `central_ia_*` ficam bloqueadas e a conversa com a IA sai da lista da Central
  (`ListarConversasUseCase`, `$comIa`); o total de não lidas e o polling da Central também a deixam de fora
  (`ObterNovidadesDaCentralUseCase`, `$comIa`). A conversa e as mensagens continuam guardadas e voltam ao religar.
- Ficam fora do bloqueio as abas da ficha do colaborador (Escritório > Usuários): jornada, home office,
  justificativas (rotas `app_*`) e horas pagas (`ponto_horas_pagas_*`, lista `LIVRES` do catálogo). No modal, desligar esconde na hora o item do menu lateral (`[data-modulo]`) e o atalho do topo;
  ligar volta a mostrar na próxima página.

## 4. Vínculo com o FinBlue: o que existe e a proposta

**O que existe hoje (02/12):**
- FinBlue: Node + Express 5 + PostgreSQL 16, dados em `documentos` (JSONB) por `organizacao_id`. **Não há**
  "Controle geral de pastas", nem coleção de pasta jurídica (número, ação, responsável, situação, "aguardando
  contrato"): "pasta" no FinBlue é a de documentos de funcionário. O mais próximo é `contratos` (número, cliente
  em texto, processo). **Não há** API para outro sistema (só sessão com cookie e CSRF) nem cliente HTTP de saída
  além do Google. Nada sobre o BlueJus além do domínio.
- BlueJus: nada sobre o FinBlue.

**Como o desenho funciona:** o primário gera no BlueJus um **código de vínculo de uso único** (vale 10 minutos);
no FinBlue, em "Controle geral de pastas", alguém clica "Sincronizar com o BlueJus" e informa o código. Depois disso
o **FinBlue busca** no BlueJus as pastas abertas ou alteradas (número, cliente, ação, responsável, abertura,
situação); o BlueJus não avisa o FinBlue. A pasta é reconhecida pelo número: a que existe é conferida, a que não
existe nasce "aguardando contrato". Nada é apagado; segredo de justiça e documento sigiloso nunca saem.
Documentos (contrato de honorários, identificação) só se ligados, por referência ou cópia.

**São duas frentes, em dois repositórios:**
1. BlueJus: seção INTEGRAÇÕES no modal (só primário), o selo "Sincronizar com o FinBlue", a troca do código pelo
   token e a rota de leitura das pastas para o FinBlue.
2. FinBlue: a tela "Controle geral de pastas", a coleção de pastas, o botão "Sincronizar com o BlueJus" e a
   busca periódica.

**Decisões técnicas para o Samuel:**
- **Tabela no BlueJus** `integracao_finblue` (uma por escritório): estado (desligado, aguardando, vinculado),
  resumo SHA-256 do código e validade, resumo do token, organização do FinBlue, vinculado em/por, última busca e
  quantas pastas, escolha de documentos. Histórico: tabela `integracao_finblue_evento` (data, texto, quem), ou o
  registro de auditoria que já existe. Uma migration.
- **Credencial:** na troca do código, o BlueJus gera um token aleatório de 32 bytes e devolve **uma vez**; guarda
  só o resumo. O FinBlue guarda o token cifrado (como já faz com segredos no `.env`). Pedido do FinBlue com
  `Authorization: Bearer`. Desvincular apaga o resumo (o token morre na hora).
- **Rota de leitura:** `GET /api/finblue/pastas?desde=<data>` com paginação, só campos de identificação, sem
  segredo de justiça. Fora do login de pessoa, com limite de pedidos por minuto.
- **Endereço:** o FinBlue já roda na mesma VPS (`finblue.bluejus.com.br`); a chamada sai pelo endereço público do
  BlueJus, com HTTPS.
- **Documentos:** ficam para depois do vínculo funcionar (a escolha "referência ou cópia" muda o tamanho do
  trabalho e a guarda de arquivo no FinBlue).

**Decisão do Samuel (02/12):** aprovado como recomendado: tabela `integracao_finblue`, histórico pelo registro de
auditoria que já existe (sem tabela de evento), token de 32 bytes guardado só em resumo, rota paginada, sem segredo
de justiça, com limite por minuto; documentos depois. Lado FinBlue em outra sessão, pelo contrato abaixo.

### 4.1 Contrato da API para o FinBlue (versão 1)

Base: endereço público do BlueJus, só HTTPS. JSON em UTF-8, datas em ISO 8601 com fuso (`2026-12-02T10:15:00-03:00`),
datas sem hora como `2026-12-02`. Nenhuma rota usa cookie nem CSRF. Todo erro responde
`{"erro": "<codigo>", "mensagem": "<texto em português>"}`; o FinBlue decide pelo `erro`, nunca pela `mensagem`.

**1. Trocar o código pelo token**: `POST /api/finblue/vincular`

- Corpo: `{"codigo": "ABCD-2345", "organizacao": {"id": "<id da organização no FinBlue>", "nome": "<nome>"}}`.
- Código: 8 caracteres de `A-Z` e `2-9` (sem 0, 1, I, O), mostrado como `XXXX-XXXX`; o hífen e maiúsculas/minúsculas
  não importam. Gerado pelo primário no BlueJus, vale 10 minutos e uma vez só.
- `200`: `{"token": "<64 caracteres hex>", "escritorio": {"nome": "<nome do escritório>"}}`. O token só aparece
  aqui; o FinBlue guarda cifrado. Vincular de novo (código novo) troca o token e o anterior morre.
- `400 codigo_invalido`: código errado, vencido ou já usado (a resposta não diz qual).
  `400 pedido_invalido`: corpo sem `codigo` ou sem `organizacao.id`.
  `403 escritorio_suspenso`: a conta do escritório do código está suspensa ou excluída pelo Master, ou suspensa a
  pedido do primário; o código não é gasto.
  `429 muitas_tentativas`: mais de 10 pedidos por minuto do mesmo endereço; cabeçalho `Retry-After` em segundos.

**2. Ler as pastas**: `GET /api/finblue/pastas?desde=<data e hora>&cursor=<texto>&limite=<n>`

- Cabeçalho `Authorization: Bearer <token>`. O token diz o escritório; não há outro filtro de escritório.
- `desde` (opcional): só pastas criadas ou alteradas a partir desse instante (inclusive). Sem `desde`, todas.
- `limite` (opcional): 1 a 200, padrão 100. `cursor` (opcional): o `proximo` da página anterior, sem mexer.
- Ordem fixa: `alterada_em` crescente e, no empate, `id` crescente. O cursor carrega essa posição; pasta alterada
  durante a leitura reaparece numa próxima busca, nunca some.
- `200`:

  ```json
  {
    "escritorio": {"nome": "Escritório Exemplo"},
    "consultado_em": "2026-12-02T10:15:00-03:00",
    "pastas": [
      {
        "id": 1234,
        "numero": "2026/0042",
        "nup": "0001234-56.2026.8.07.0001",
        "cliente": "Maria da Silva",
        "clientes": ["Maria da Silva", "João da Silva"],
        "acao": "Ação de cobrança",
        "responsavel": "Dra. Ana Souza",
        "abertura": "2026-11-30",
        "situacao": "ativo",
        "alterada_em": "2026-12-01T16:40:12-03:00"
      }
    ],
    "proximo": "eyJ0IjoiMjAyNi0xMi0wMVQxNjo0MDoxMi0wMzowMCIsImkiOjEyMzR9"
  }
  ```

  - `id`: número interno da pasta no BlueJus, estável; é a chave para o FinBlue reconhecer a mesma pasta. `numero`
    é o que a tela do BlueJus mostra (pode mudar se o escritório mudar a numeração); `nup` pode ser `null`.
  - `cliente`: o cliente principal; `clientes`: todos, na ordem do BlueJus. `acao` e `responsavel` podem ser `null`.
  - `situacao`: `ativo`, `suspenso`, `cancelado` ou `arquivado`. Pasta excluída no BlueJus deixa de vir; o FinBlue
    não apaga nada por isso.
  - `alterada_em`: última alteração da pasta (ou a criação, se nunca alterada).
  - `proximo`: `null` na última página. Para a próxima rodada, o FinBlue guarda o maior `alterada_em` recebido e
    usa como `desde` (repetir pastas é esperado; o `id` resolve).
- Nunca saem: pasta com algum processo em segredo de justiça e pasta trancada com cadeado. Documento nunca sai por
  esta rota; os das chaves ligadas saem pelos itens 4 a 6.
  Esses filtros valem também para o `desde`: a pasta que entra em segredo some das respostas seguintes.
- `401 token_invalido`: sem token, token errado ou vínculo desfeito no BlueJus. O FinBlue mostra "vínculo
  desfeito" e para de buscar até novo código.
  `400 parametro_invalido` (com `"campo": "desde" | "cursor" | "limite"`): valor fora do formato.
  `403 escritorio_suspenso`: conta do escritório fora do ar (mesmos casos do item 1). O vínculo continua; o FinBlue
  mostra a conta suspensa e tenta de novo depois, sem pedir código novo.
  `429 muitas_tentativas`: mais de 60 pedidos por minuto do mesmo token, somando os itens 2, 4 e 5; `Retry-After`
  em segundos.
  Também `429` (em vez do 401) depois de 30 pedidos por minuto com token ausente ou errado do mesmo endereço,
  somando todas as rotas com token; a cota do token certo não é afetada.

**3. Desfazer pelo FinBlue**: `POST /api/finblue/desvincular`

- Cabeçalho `Authorization: Bearer <token>`, sem corpo. `204`: vínculo desfeito, token morto na hora, e o
  BlueJus registra na auditoria. `401 token_invalido` se já estava desfeito (e `429` no limite de token errado
  do item 2). Funciona também com a conta do escritório fora do ar.

**4. Ler os documentos**: `GET /api/finblue/documentos?desde=<data e hora>&cursor=<texto>&limite=<n>`

- Mesmo cabeçalho, mesmos parâmetros e mesmos erros do item 2 (`limite` de 1 a 200, padrão 100).
- `200`: `escritorio`, `consultado_em`, `configuracao` (`{"modo": "referencia" | "copia"}`), `documentos` e `proximo`.
  - Disponível: `id`, `pasta_id`, `tipo` (`contrato_honorarios` ou `identificacao`), `nome`, `mime`, `tamanho`,
    `sha256` (pode ser `null`), `enviado_em`, `alterado_em`, `estado: "disponivel"`.
  - Removido (foi para a lixeira): só `id`, `pasta_id`, `estado: "removido"` e `alterado_em`. Só vem com `desde`.
- `alterado_em` é a maior data entre a edição (ou o envio) e a ida para a lixeira. Ordem: `alterado_em` e `id`.
- Só sai o documento vivo, fora de seção na lixeira, com o tipo certo, da chave ligada, em pasta que também sairia no
  item 2. Tipo certo é a categoria exata Contrato de honorários ou Identificação ou, sem ela, o "Sim" de quem edita a
  pasta à pergunta "Enviar ao FinBlue?" (seção 4.2). Sem certeza do tipo, não sai. Chaves desligadas: lista vazia.
- O que deixa de valer sem ir para a lixeira (chave desligada, cadeado, segredo, pasta excluída, troca de categoria, "Não enviar mais") some
  sem aviso nesta rota; o FinBlue percebe pela falta do `id` no item 5. O que volta a valer sem mudar `alterado_em`
  (chave ligada, cadeado retirado, documento restaurado, "Sim" à pergunta) reaparece no item 5 e na leitura sem `desde`.

**5. Conferir os disponíveis**: `GET /api/finblue/documentos/disponiveis?cursor=<texto>&limite=<n>`

- `limite` de 1 a 1000, padrão 500. `200`: como o item 4, com `ids` (números, em ordem crescente) no lugar de
  `documentos`. É o mesmo conjunto que o item 4 devolve como disponível sem `desde`.

**6. Ler o arquivo**: `GET /api/finblue/documentos/{id}/arquivo`

- As regras do item 4 são reavaliadas na hora do pedido. `200`: o arquivo, como anexo, com `Cache-Control: no-store`.
- `404 documento_indisponivel`: não existe, é de outro escritório, deixou de valer ou o arquivo não foi achado. A
  resposta é a mesma em todos os casos.
- `429 muitas_tentativas`: mais de 30 pedidos por minuto do mesmo token, cota separada da das listas.
- Cada leitura entra na auditoria do escritório com o número do documento e o da pasta, sem nome, tipo nem conteúdo.
  `HEAD` segue as mesmas regras, não entrega o arquivo e não conta como leitura.

Versão: mudança que quebra o FinBlue ganha caminho novo (`/api/finblue/v2/...`); campo novo na resposta não é
quebra, e o FinBlue ignora o que não conhece.

### 4.2 A pergunta "Enviar ao FinBlue?" na aba Documentos

- Quando pergunta: o documento não tem a categoria exata, o nome do arquivo parece contrato de honorários ou identidade
  (`CatalogoDeDocumentos::TIPOS`), o vínculo está ativo com a chave daquele tipo ligada, ninguém respondeu ainda e nada
  na pasta impede o envio (cadeado, segredo, excluída, lixeira). Nome que parece os dois: contrato.
- Quem vê e responde: quem pode EDITAR a pasta. A rota `POST /pasta/documento/{id}/finblue` confere tudo de novo, e o
  tipo que a tela mostrou. Sem resposta, o documento nunca sai.
- "Sim" envia com o tipo mostrado; "Não" não pergunta mais. "Não enviar mais ao FinBlue" troca o "Sim" por "Não".
- Depois da resposta: a categoria exata vale sobre ela; trocar a categoria apaga o "Sim" (o "Não" fica); renomear não
  muda nada; chave desligada para de enviar sem apagar; vínculo novo apaga todas, porque pode ser outra conta do FinBlue;
  a cópia do documento nasce sem resposta.
- Onde fica: `pasta_documento.finblue_enviar`, `finblue_tipo`, `finblue_respondido_por_id` e `finblue_respondido_em`
  (migration `Version20261215140000`). A resposta não muda o `alterado_em` do §4.1: o FinBlue recebe o documento pelo
  `id` novo no item 5.

## Pendente com nome

- Módulos do escritório: entregue no PR 3 (§3.1), migration `Version20261202130000`.
- Módulos, sobra conhecida: o convite do prêmio do Contribua ainda leva ao Trabalho Externo.
- Integrações (FinBlue), lado BlueJus: entregue no PR 4, migration `Version20261202140000`. Conta fora do ar
  responde `403 escritorio_suspenso` (PR 5). Decisões: o código aparece uma vez só (padrão de chave secreta); o selo
  "Sincronizar com o FinBlue" não entra (fora do desenho). Sobra: o limite por endereço depende do proxy confiável no
  servidor (anterior a esta frente, com o Samuel).
- Integrações (FinBlue), lado FinBlue (tela "Controle geral de pastas"): outra sessão, pelo contrato do §4.1.
- Atalhos flutuantes: quando os botões da Controladoria e do Assistente de pastas existirem.
