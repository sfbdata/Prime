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

## Pendente com nome

- Módulos do escritório: depois da decisão do §3.
- Integrações (FinBlue): depois das decisões do §4; frente do BlueJus e frente do FinBlue.
- Atalhos flutuantes: quando os botões da Controladoria e do Assistente de pastas existirem.
