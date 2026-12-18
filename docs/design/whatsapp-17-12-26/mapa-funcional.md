# Mapa funcional: desenho "22 - WhatsApp - VS 17.12.26.dc.html"

Fonte: `/home/samuel-bluejus/projetos/bluejus-coordenacao/desenho-1812-whatsapp/22 - WhatsApp - VS 17.12.26.dc.html` (1639 linhas: CSS 24-236, marcação 237-702, JS 703-1637) e `inventario-script.md`.
Convenções: "master" = papel `master` do protótipo. "colab" = colaborador. Itens com cadeado azul no menu (`mas:true`) só o master vê. Todo `reg(...)` abaixo é uma linha gravada no log de auditoria (seção 3.10). O protótipo NÃO tem toast: o retorno ao usuário é nota interna na conversa, texto de status na tela, `alert`, `confirm` ou `prompt`.
Dependências ausentes na pasta do desenho: `support.js`, `bj-recursos-v3.js` (traz `BJRecursos.master()`), `bj-wa-preload.js` (traz `BJWA.quando()`, hora do cache da caixa), `bj-contas.js` (traz `BJContas`: usuário, conta, dados do escritório), `bj-tema/idioma/plano/dica/monitor/lembretes/compartilhar`. O papel e a identidade vêm delas.

---------------------------------------------------------------------------
## 1. Telas, abas, pranchetas e modos

Pranchetas (`data-screen-label`):
1. **Cabeçalho**: barra azul fixa (64 px) com menu hambúrguer (só tooltip "Menu", sem ação), logo BlueJus (link para Expediente), rótulo "WhatsApp", nome do escritório, botão tela cheia, nome do usuário em maiúsculas e papel.
2. **Navegação do sistema** (faixa branca sob o cabeçalho, não é do módulo): links EXPEDIENTE, DEMANDAS, MINHAS METAS, PUSH PROCESSUAL, ASSINATURA, AGENDA, TRABALHO EXTERNO (pontilhado vermelho). WhatsApp não aparece como item da faixa.
3. **Splash de carregamento** (`carregando`): tela escura cheia com ícone WhatsApp, "BlueJus" alternando com "WhatsApp", barra animada, texto "Conversas já carregadas na entrada do sistema" (cache com menos de 1 h, some em 0,9 s) ou "Carregando as conversas do escritório" (some em 2,4 s). Só aparece com número conectado.
4. **Topo do módulo**: título "WhatsApp", selos de estado (conectado, conta verificada, horário, cache), botão Auditoria/Uso monitorado, botão "Código do dia", e as abas.
5. **Conectar WhatsApp** (`semLigar`): única tela visível enquanto não há número conectado (abas ainda aparecem no topo, mas os conteúdos só renderizam com `cfg.ligado`).
6. **Central de atendimento** (aba Atendimento): 4 KPIs clicáveis em cima; 3 colunas: lista de conversas (largura ajustável 240-560 px, padrão 324), conversa, painel "Dados do contato" (290 px, abre/fecha).
7. **Envio em massa** (aba Envios, só master).
8. **Conexão e conformidade** (aba Conexão, só master).
9. **Alerta de golpista** (aba Alerta, só master).

Abas (`abas`): Atendimento (bi-chat-dots), Envios (bi-megaphone), Conexão (bi-shield-check), Alerta (bi-broadcast). Não master vê só Atendimento.

Modais (todos fecham por clique fora, botão Fechar ou Esc):
- Modal genérico `mdTem` com `s.modal`: `ctt` Enviar um contato; `etq` Etiquetas da conversa; `lote` Enviar vários arquivos; `enc` Encaminhar mensagem; `rap` Respostas rápidas; `trans` Transferir atendimento; `pasta` Vincular a uma pasta; `modelo` Modelos aprovados; `anexo` Anexar arquivo; `exp` Exportar conversa (padrão).
- Modal de arquivo (`arqTem`): ficha do anexo.
- Modal Verificação de segurança do cliente (`segAb`).
- Modal Escolher quem recebe o alerta (`alertaPop`).
- Modal Auditoria e registro de uso (`audAb`).

Menus flutuantes: engrenagem da lista (`cfgAb`), menu ⋮ do cabeçalho da conversa (`kebAb`), menu "+" da caixa de envio (`maisAb`), seletor de emoji (`emoAb`), menu "Modelos" da aba Alerta (`almodAb`), menu de contexto da conversa (botão direito, `cvMenu`), menu de contexto da mensagem (botão direito, `msgMenu`).

Modos: nota interna (`nota`), seleção de mensagens (`selMsgs`), busca (`bus`, troca a lista por resultados agrupados), edição de contato (`edAb`), painel de dados (`info`), "Ver como colaborador" (`verColab`), fila de envio ativa (`fila`).

Responsivo: `max-width:860px` esconde o divisor arrastável; `max-width:1180px` estreita o painel de dados para 262 px; `hover:none` deixa o botão encaminhar da mensagem sempre visível (opacidade .55); `prefers-reduced-motion` encurta animações.

---------------------------------------------------------------------------
## 2. Funções e ações do usuário (por região)

Formato: ID, onde fica, o que faz (função JS), estados e textos.

### 2.1 Cabeçalho e topo

- F01 Tela cheia. Botão no cabeçalho. `requestFullscreen`/`exitFullscreen` (alterna). Tooltip "Tela cheia".
- F02 Menu hambúrguer. Cabeçalho. Sem ação no protótipo (só tooltip "Menu"); pertence ao shell do BlueJus.
- F03 Links da faixa de navegação (7 destinos) e logo. Navegam para outros desenhos.
- F04 Chip "Conectado · {número}". Topo, só com `ligado`. Tooltip: "Número conectado pela API oficial da Meta. Quem responde é identificado no sistema, sem compartilhar o aparelho."
- F05 Selo de conta. "Conta verificada" (tooltip: o cliente vê o nome do escritório no lugar do número, como bancos) ou "Verificação pendente" (tooltip: pedida no Gerenciador de Negócios da Meta, com CNPJ e site). `cfg.verificada`, padrão false.
- F06 Chip de horário. Verde "Atendimento aberto" ou amarelo "Fora do horário", calculado de dias/início/fim da config. Tooltip: "{dias}, das {ini} às {fim}. O expediente está aberto agora." ou "Fora desse período, quem escrever recebe o aviso de ausência, se estiver ligado."
- F07 Texto de cache. "Caixa carregada na entrada do sistema · atualizada às HH:MM". Tooltip: "A caixa é carregada no login e atualizada em segundo plano. Não existe a sincronização com o aparelho que o WhatsApp Web precisa fazer a cada abertura."
- F08 Botão Auditoria (master) / "Uso monitorado" (colab). Abre o modal de auditoria (F119). Tooltip "Ver o que fica registrado do uso da central".
- F09 Botão "Código do dia {AA 999}". Abre o modal de segurança (F120). Visível a todos. Tooltip: "Codigo de verificacao do dia. Muda as 00:00 e serve para o cliente conferir qualquer cobranca feita em nome do escritorio."
- F10 Abas (4). Troca `aba`. Colab vê só Atendimento.

### 2.2 Conectar WhatsApp (`semLigar`)

- F11 Campo "Número que será conectado". Placeholder "+55 61 99999-0000"; padrão do protótipo "+55 61 98256-9322". Mínimo 10 dígitos.
- F12 Quatro caixas de declaração (t1 a t4), todas marcadas por padrão no protótipo:
  1. "Declaro que sou responsável pelo número ou possuo autorização para conectá-lo."
  2. "Estou ciente de que a integração utilizará os serviços oficiais ou provedores autorizados do WhatsApp."
  3. "Comprometo-me a observar as políticas de utilização da Meta e a legislação aplicável."
  4. "Autorizo o tratamento dos dados necessários à prestação do serviço, conforme a política de privacidade."
- F13 Botão "Li e aceito. Conectar WhatsApp." Desabilitado até as 4 marcadas e número com 10+ dígitos. Texto de ajuda ao lado: "Marque as quatro declarações para continuar." / "Informe o número que será conectado." Grava aceite `{por, em, conta, num, versao:'Termos BlueJus WhatsApp v1.0 · 17/12/2026'}`, `ligado:true`, vai para aba Atendimento. `reg('Número conectado: ...')`.
- Textos fixos da tela: três parágrafos (finalidade, Termos da WhatsApp Business Platform/Meta/LGPD, responsabilidade do usuário) e aviso "O aceite registra usuário, data e hora, conta, número e versão dos termos. Ele não substitui as autorizações que cada contato precisa dar para receber mensagens."
- NOTA: o protótipo "conecta" só gravando o número. Não existe fluxo de Embedded Signup, token, WABA ID, phone number ID, código de verificação do número, nem QR.

### 2.3 KPIs e lista de conversas

- F14 Quatro KPIs clicáveis: Conversas abertas (`!fim`), Não respondidas (última mensagem do cliente e `!fim`), Sem responsável (`!resp` e `!fim`), Minhas conversas (`resp===eu` e `!fim`). Clicar filtra; clicar de novo limpa e zera a busca. Tooltip: "Clique para filtrar a lista por {rótulo em minúsculas}" / "Filtro aplicado. Clique para ver todas."
- F15 Faixa "Filtro: Conversas abertas / Não respondidas / Contatos sem nome" (`kpiFil`) com botão X "Limpar filtro".
- F16 Busca. Placeholder "Buscar por nome, telefone ou mensagem". Atalho Ctrl/Cmd+K foca e seleciona. Com texto, a lista vira resultados em 4 grupos com contador: Conversas (nome, ou telefone se 4+ dígitos), Mensagens (trecho recortado em torno do termo, prefixo "Nota: "/"Você: "), Documentos (nome do anexo), Fotos e vídeos (jpg/jpeg/png/webp/mp4/mov). Máx. 14 itens por grupo; considera só conversas visíveis (respeita arquivadas/finalizadas ocultas). Clicar no resultado abre a conversa e marca lida. Vazio: "Nada encontrado para esta busca, em conversas, mensagens, documentos ou fotos."
- F17 Chips de filtro com setas ◀ ▶ (rolagem de 150 px). Chips: Todas, Não lidas, Minhas, Sem responsável, Em atendimento, Aguardando, Finalizadas, mais um chip por etiqueta existente. Contador por chip (não aparece em "Todas" nem se 0). Esc com filtro ativo volta a "Todas". Escondidos durante a busca.
- F18 Item de conversa. Mostra: foto ou iniciais coloridas; ícone amarelo "pessoa com alerta" se sem nome (tooltip "Contato sem nome. Clique na conversa e use o lápis em Dados do contato para nomear."); ícone pulsante "digitando" (tooltip "{quem} está digitando nesta conversa"); alfinete se fixada ("Fixada no topo"); nome; hora (HH:MM hoje, dia da semana até 6 dias, dd/mm depois); prévia opcional ("Rascunho: ...", "Nota: ...", "Você: ...", "Sem mensagens"); tag de situação; primeira etiqueta; bolinha de não lidas.
  - Situação (`situacao`): "Bloqueado" (vermelho), "Finalizada" (cinza), "Sem responsável" (amarelo), "Não respondida" (vermelho), "Em atendimento" (azul), ou "{quem} digitando…" (verde).
  - Ordenação: fixadas primeiro; depois, se "Não respondidas primeiro" ligado, dentro do mesmo dia as com última mensagem do cliente; depois por última mensagem mais recente.
  - Clique: abre, marca lida, carrega rascunho, sai do modo nota.
  - Vazio: "Nenhuma conversa neste filtro."
- F19 Setas ↑/↓ no teclado (fora de campo de texto) navegam entre conversas visíveis, marcando como lida.
- F20 Divisor arrastável (cursor col-resize). Arrastar muda a largura da lista (240 a 560 px), grava `bj-wa-larg`. Duplo clique volta a 324. Tooltip "Arraste para ajustar. Dois cliques voltam ao padrão." `aria-label` "Ajustar a largura da lista".
- F21 Menu da engrenagem "Opções da central" (ver 2.4).
- F22 Menu de contexto da conversa (botão direito no item). Ver 2.5.

### 2.4 Menu da engrenagem (opções da central), 18 itens, ✓ indica ligado

Itens com cadeado azul = só master.
- F23 Auditoria e registro de uso. Abre F119.
- F24 Som de mensagem nova (✓). Alterna `bj-wa-som` (padrão ligado); ao ligar toca o som uma vez. Som sintético: dois tons senoidais 880 Hz e 1245 Hz, 0,16 s cada.
- F25 Simular mensagem recebida. "Apenas para demonstração e treinamento da equipe". Insere "Doutor, acabei de ver a mensagem. Pode me confirmar o horário?" na conversa aberta (ou a primeira), marca não lida, reabre, toca som. Recurso de demonstração: NÃO vai para produção.
- F26 Nova conversa. Dois `prompt`: "Nome do contato:" e "Telefone com DDD:" (padrão "+55 61 "). Se o telefone (só dígitos) já existe, abre a existente (`reg('Conversa já existente aberta: ...')`). Senão cria conversa com você como responsável (`reg('Nova conversa: ...')`).
- F27 Marcar todas como lidas. Sem confirmação.
- F28 Não respondidas primeiro (✓, padrão ligado). Tooltip "Dentro do mesmo dia, sobem as conversas em que a última mensagem é do cliente".
- F29 Mostrar finalizadas (✓, padrão ligado). Tooltip (texto invertido no protótipo): "Esconde da lista o que já foi encerrado".
- F30 Etiquetas da conversa aberta. Abre modal `etq` (F100).
- F31 Mostrar prévia da mensagem (✓, padrão desligado).
- F32 Mostrar arquivadas (✓, padrão desligado, não persiste).
- F33 Contatos sem nome. Alterna filtro `semnome` (nome vazio ou com 8+ dígitos).
- F34 Importar contatos (master). `confirm`: "Importar lista de contatos.\n\nDeclaro que os contatos desta planilha autorizaram receber mensagens do escritório, e que a origem dessa autorização está indicada na coluna própria.\n\nQuem vier sem consentimento entra na central, mas fica fora de qualquer envio." Depois abre seletor de .csv/.txt e vai para aba Envios (ver F85).
- F35 Exportar contatos da central (master). CSV `contatos-whatsapp-AAAA-MM-DD.csv`, colunas: Nome, Telefone, Situação, Responsável, Pasta, Etiquetas, Consentimento, Descadastrado, Bloqueado, Primeiro contato, Mensagens. `reg('Lista exportada: nome (N linhas)')`.
- F36 Exportar elegíveis do envio (master). CSV `envio-elegiveis-AAAA-MM-DD.csv`: Nome, Telefone, Etiquetas, Pasta, Responsável, Consentimento, Última mensagem.
- F37 Exportar excluídos do envio (master). CSV `envio-excluidos-AAAA-MM-DD.csv`: Nome, Telefone, Motivo da exclusão.
- F38 Respostas rápidas. Abre modal `rap` (F94).
- F39 Horário e mensagens automáticas. Vai para aba Conexão (master). Para colab o item existe mas a aba não aparece (inconsistência: o item sem cadeado leva a uma aba que o colab não vê).
- F40 Conexão e conformidade (master). Vai para aba Conexão.
- F41 Ver como colaborador (✓, master). Alterna `bj-wa-vercolab`; recarrega visão de colab, volta à aba Atendimento, fecha auditoria. Recurso de demonstração/teste de perfil.

### 2.5 Menu de contexto da conversa (botão direito no item da lista)

Posição limitada à janela. Clique fora, botão direito fora ou Esc fecha. 10 itens:
- F42 Fixar no topo / Desafixar. Tooltip "Mantém a conversa no alto da lista". Sem limite de fixadas.
- F43 Marcar como lida / Marcar como não lida.
- F44 Assumir o atendimento / Deixar sem responsável. `reg('Assumiu/Liberou o atendimento de ...')`.
- F45 Transferir atendimento. Abre modal `trans` (F87).
- F46 Vincular a uma pasta / Trocar a pasta vinculada. Tooltip "Hoje vinculada à pasta {x}". Abre modal `pasta` (F88).
- F47 Finalizar / Reabrir atendimento. `reg('Encerramento/Reabertura do atendimento de ...')`.
- F48 Arquivar conversa / Desarquivar. `reg('Arquivou/Desarquivou a conversa de ...')`. "Some da lista sem apagar nada".
- F49 Bloquear / Desbloquear contato (master). Ver F69.
- F50 Etiquetas da conversa. Modal `etq` (F100).
- F51 Exportar conversa. Modal `exp` (F104). Tooltip "Documento com selo e código de validação, que fica registrado na auditoria".

### 2.6 Cabeçalho da conversa

- F52 Clicar no nome/foto abre/fecha o painel "Dados do contato". Subtítulo: "{telefone} · {situação} · {responsável}" ou "{quem} está digitando…" (verde pulsante).
- F53 "Nomear contato" (só se sem nome). Abre edição de contato. Tooltip "Dar nome a este contato para a lista ficar organizada".
- F54 Ícone escudo "Verificar código e orientar o cliente contra golpe". Abre F120.
- F55 Ícone "Transferir atendimento". Modal F87.
- F56 Ícone "Vincular a uma pasta". Modal F88.
- F57 Ícone "Finalizar atendimento" (só finaliza, não reabre). `reg('Encerramento do atendimento de ...')`.
- F58 Menu ⋮ "Mais opções", 5 itens: Dados do contato; Marcar como não lida; Finalizar/Reabrir atendimento; Registrar descadastramento (`opt:true`, sem confirmação); Exportar conversa.

### 2.7 Área de mensagens

- F59 Separador de dia ("Hoje", "Ontem", ou "dd de mês de aaaa").
- F60 Balão do cliente (branco, esquerda) e nosso (azul claro, direita, com avatar do autor: foto do perfil comercial, ou iniciais; agrupa avatar quando mesmo autor em sequência). Nota interna: balão amarelo, "Nota interna · {autor}". Mensagem nossa mostra autor em negrito.
- F61 Carimbo de status (ticks): enviada (check cinza, "Enviada"), entregue (duplo cinza, "Entregue"), lida (duplo verde, "Lida"), falha (círculo vermelho, "Não entregue"). Mensagem do cliente mostra duplo verde, tooltip "Lida pela equipe" (aparece sempre; no protótipo não há conceito de "lida pela equipe" por mensagem, só `c.lido`).
- F62 Anexo no balão: botão com ícone por tipo (PDF vermelho, Word azul, Excel/CSV verde, PPT laranja, imagem/vídeo/áudio roxo, zip marrom, link azul, txt cinza), nome e seta de download. Tooltip "{tipo} · clique para abrir". Abre modal de arquivo (F86).
- F63 Cartão de contato recebido (`ctt`): avatar, nome, telefone, botões "Conversar" (tooltip "Abrir ou iniciar a conversa com este contato"; abre a conversa existente pelo telefone ou cria uma nova com você como responsável, `reg('Conversa iniciada com ...')`) e "Salvar no sistema" (tooltip "Registrar o contato na pasta"; só grava nota interna "Contato salvo no sistema: nome, telefone[, na pasta X]." e `reg('Contato salvo: ...')`).
- F64 Verificação automática de código do dia dentro de mensagens do cliente. Regex `2 letras + 3 dígitos` (aceita espaço ou hífen). Etiqueta sob a mensagem: verde "Código confere com o de hoje" / amarelo "Código venceu à meia-noite, peça o de hoje" / vermelho "Código não confere, trate como golpe".
- F65 Botão calendário na mensagem (quando o texto contém data `dd/mm[/aa]` ou "dia dd[/mm]`, com hora opcional "14h"/"14:30"): "Incluir na agenda: {quando}". Só grava nota interna "Compromisso enviado para a Agenda: {quando}. Origem: mensagem de {nome}[, pasta X]." e `reg('Compromisso na agenda: ...')`. Não cria item real na Agenda.
- F66 Botão encaminhar (seta curva, aparece no hover) na mensagem. Abre modal `enc` com essa mensagem.
- F67 Estrela amarela em mensagem marcada importante. Balão amarelo forte em mensagem destacada.
- F68 Mensagem apagada: balão cinza itálico "Mensagem apagada por {quem} em {data hora}". Sem anexo, sem ações (menu de contexto mostra só "Mensagem apagada por {quem}" com a data no tooltip).
- F69 Botão direito na mensagem: menu de contexto (até 10 itens, dependendo do caso):
  1. Responder. Cita o trecho (90 caracteres, entre aspas e quebra de linha) no começo da caixa de texto. Não é resposta nativa da Meta.
  2. (só mensagem nossa) Apagar no celular do contato. Tooltip "A API oficial da Meta não remove mensagem já entregue". `confirm`: "A API oficial do WhatsApp não apaga uma mensagem que já foi entregue ao celular do contato. Isso vale para qualquer sistema que use a integração oficial.\n\nO caminho possível é enviar uma correção, dizendo para desconsiderar a mensagem anterior.\n\nQuer que eu prepare essa correção agora?" Se OK, preenche a caixa com "Peço desconsiderar a mensagem anterior, enviada por engano. Retorno em seguida com a informação correta."
  3. (se a mensagem tem data) Incluir na agenda: {quando}.
  4. (se tem anexo) Baixar {arquivo}. No protótipo só fecha o menu (tooltip "No sistema, o arquivo vem do servidor").
  5. Selecionar mensagens. Entra em modo seleção com essa marcada.
  6. Copiar texto.
  7. Destacar em amarelo / Tirar o destaque. Tooltip "Realça a mensagem na conversa, para a equipe toda".
  8. Marcar como importante / Tirar de importantes. Tooltip "Fica com estrela, para achar depois".
  9. Apagar aqui, para a equipe. `confirm`: "Apagar esta mensagem no BlueJus?\n\nO texto deixa de aparecer na conversa e fica no lugar o registro de quem apagou e quando, para a auditoria.\n\nO que já chegou ao celular do contato não sai por aqui." `reg('Mensagem apagada no sistema · {nome}')`. Limpa estrela e destaque.
  10. Encaminhar para outra conversa. Modal `enc`.
  11. Registrar na pasta {nº} / Vincular a uma pasta. Se há pasta, grava nota interna `Registrado na pasta X: "trecho"[ · arquivo Y]` e `reg('Mensagem registrada na pasta X')`; senão abre modal `pasta`.
- F70 Modo seleção de mensagens. Círculo de seleção à esquerda de cada balão; clicar no balão alterna. Barra azul: "Toque nas mensagens que quer encaminhar" / "N mensagem(ns) selecionada(s)", botões Encaminhar (abre `enc` com lote), Copiar (formato "Autor · data hora\ntexto" separado por linha em branco), Cancelar. Esc sai.
- F71 Rolagem automática: o protótipo não rola para o fim nem tem botão "ir para a última mensagem" (verificar na spec).

### 2.8 Barra de envio

Avisos empilhados acima da caixa (cada um é um estado):
- A1 Trava (`travaTem`): conversa com outro responsável e não finalizada. Texto master: "{resp} está conduzindo este atendimento. Como gestor master você pode responder assim mesmo, e a sua entrada fica registrada no histórico da conversa." Texto colab: "{resp} está conduzindo este atendimento. Fale com a pessoa antes de responder, para o cliente não receber duas respostas." Botão "Assumir conversa" (`resp=eu`, `reg('Assumiu o atendimento de ...')`). Colab fica com a caixa bloqueada ("Envio bloqueado").
- A2 Janela fechada (`janFec`): "A última mensagem do cliente foi há {N} horas. Fora da janela de 24 horas da Meta, só é possível iniciar com um modelo aprovado." Botão "Usar modelo aprovado" (modal `modelo`). Caixa de texto fica bloqueada, exceto em modo nota.
- A3 Ausência (`ausAviso`): "Fora do horário de atendimento. Quem escrever agora recebe automaticamente o aviso de ausência, e a conversa fica na fila para o próximo dia útil." (só aparece se ausência ligada e fora do horário; é informativo, não bloqueia).
- A4 Opt-out/bloqueio (`optTem`): vermelho. Bloqueado: "Contato bloqueado: este número não consegue enviar mensagens ao escritório, e o escritório não envia para ele. Pelo menu da conversa é possível desbloquear." Descadastrado: "Este contato pediu para não receber mensagens. O envio está bloqueado, conforme a política da Meta e a LGPD."
- A5 Barra de seleção (F70).
- A6 Barra de nota interna (amarela): "Nota interna: fica registrada na conversa e não é enviada ao cliente." com X "Sair da nota interna".

Controles:
- F72 Emoji (😊). Painel com busca ("Pesquisar emoji"), 4 abas de categoria (Usados, Rostos, Trabalho, Símbolos), grade de 8 colunas, título "Resultado da busca" ou nome da categoria, vazio "Nenhum emoji para esta busca." Inserção na posição do cursor; recentes: até 24, guardados em `bj-wa-emo`. Cada emoji tem uma palavra-chave de busca em português (ex.: "documento papel", "justiça direito", "prazo alarme"). ~110 emojis jurídicos/trabalho.
- F73 Menu "+" (Mais ações): "Nota interna" / "Voltar à resposta ao cliente"; "Anexar documento ou foto" (modal `anexo`); "Enviar um contato" (modal `ctt`); "Enviar vários arquivos" (modal `lote`); linha separadora; as 5 respostas rápidas como "/atalho · título" (tooltip = texto completo).
- F74 Caixa de texto. Placeholder "Digite uma mensagem" / "Nota interna: fica registrada e não é enviada ao cliente" / "Envio bloqueado". Cresce até 42% da altura (máx. 340 px). Enter envia; Shift+Enter, Ctrl+Enter ou Alt+Enter quebram linha. Digitar grava rascunho por conversa (`bj-wa-rascunhos`; prévia na lista "Rascunho: ..."; apagado ao enviar) e emite "digitando" (no máximo a cada 1,2 s) visto como "{quem} digitando…" por colegas (7 s de validade).
- F75 Botão Enviar / Registrar (em nota). Desabilitado se bloqueado ou vazio. Efeito (`enviarTexto`): grava mensagem `de:'nos'` com `st:'enviado'` e autor; após 0,9 s vira `entregue` (simulado). Define `resp` como você se vazio; reabre se finalizada; marca lida; apaga rascunho. Se master responde conversa de outro: acrescenta nota "Resposta enviada pelo gestor master, com o atendimento sob responsabilidade de {resp}." e `reg('Master respondeu conversa de {resp} · {nome}')`. Não envia se `opt`. Em modo nota: `reg('Nota interna em ...')`.
- Gaps: não há gravação de áudio, câmera, localização, sticker, figurinha, reação a mensagem, enquete, botões/listas interativas, resposta nativa (context).

### 2.9 Painel "Dados do contato" (aside direito)

- F76 Cabeçalho do painel: lápis "Corrigir nome ou telefone" (abre edição), X "Fechar painel".
- F77 Edição de contato: campos Nome e Telefone (placeholders "Nome do contato", "+55 61 90000-0000"), Salvar/Cancelar. Texto: "A correção fica registrada na conversa, com autor e horário, para constar na auditoria." Gera nota "Cadastro do contato corrigido: nome de "A" para "B" e telefone de X para Y." e `reg('Contato corrigido: ...')`. Sem validação de formato e sem checagem de telefone duplicado.
- F78 Foto do contato: botão "Adicionar foto/Trocar foto" (tooltip "Usar uma foto do computador para este contato"). Recorta quadrado central, 96x96 JPEG qualidade .72. `reg('Foto do contato atualizada: ...')`.
- F79 Bloco de identificação: nome, telefone, "Primeiro contato em {data}", "Protocolo {2026-NNNNNN}" (tooltip "Número do atendimento, para citar em e-mail, na pasta e no relatório").
- F80 Responsável (select): "Sem responsável", "{usuário} (você)", Ana Souza, Bruno Lima, Carla Mendes, Diego Rocha, Elisa Prado. `reg('Responsável alterado para X em Y')`.
- F81 Etiquetas: chips "etiqueta ×" (clicar remove; tooltip "Remover etiqueta") e select "Adicionar etiqueta…" com as existentes.
- F82 Pasta do BlueJus: mostra "1361 · Indenizatória" ou botão "Vincular a uma pasta".
- F83 Observações internas: textarea, placeholder "Visível apenas para a equipe", grava ao sair do campo. Vazio de pasta mostra só o botão.
- F84 Mídia, links e docs: contador e grade 3 colunas com os últimos 9 anexos (miniatura se imagem real, senão ícone e extensão em selo). Clicar abre modal de arquivo. Vazio: "Nenhum arquivo nesta conversa."
- F85a Mensagens importantes: contador e últimas 5 (80 caracteres, data hora). Vazio: "Marque uma mensagem como importante pelo botão direito."
- F85b Histórico: 8 linhas calculadas: Primeiro contato; Mensagens (total, recebidas, enviadas); Arquivos (total, documentos, fotos); Notas internas; 1ª resposta em (min/h/dias ou traço); Última mensagem; Situação · responsável; Janela de 24h ("aberta, resposta livre" / "fechada, apenas modelo aprovado").
- F85c Ações (7): Transferir atendimento; Vincular a uma pasta; Exportar conversa; Finalizar/Reabrir atendimento; Arquivar/Desarquivar conversa; Registrar descadastramento (vermelho, só se ainda não descadastrado, sem confirmação e sem desfazer); Bloquear/Desbloquear contato (vermelho, master).

### 2.10 Modais da conversa

- F86 Modal de arquivo: cabeçalho com nome e X; ficha: tipo, "Enviado por {quem}", data e hora, "Pasta {x}" ou "Conversa sem pasta vinculada". Botões: Baixar (gera .txt de exemplo e `reg('Arquivo baixado: ...')`), Copiar nome, Guardar na pasta (sem pasta abre `pasta`; com pasta grava nota "Arquivo X guardado na pasta Y." e `reg('Arquivo guardado na pasta: ...')`), Apagar (SEM confirmação; zera o anexo, nota "Arquivo X apagado da conversa.", `reg('Arquivo apagado: ...')`). Nota rodapé: "A pré-visualização do conteúdo aparece aqui no sistema, com o arquivo vindo do servidor. Apagar remove o arquivo da conversa e deixa registro de quem apagou e quando, para a auditoria." Não há pré-visualização no protótipo.
- F87 Transferir (modal `trans`): subtítulo "A conversa inteira vai junto, com o histórico e as notas internas. A troca fica registrada." Lista Ana, Bruno, Carla, Diego, Elisa. Efeito: `resp` e `reg('Atendimento transferido para X')`. Sem motivo, sem aviso ao destinatário, sem nota na conversa.
- F88 Vincular pasta (modal `pasta`): subtítulo "Buscar entre as pastas do escritório. O vínculo deixa a conversa visível no histórico da pasta." Lista fixa de 4 pastas: 1361 Indenizatória (Francisca Maria de Sousa), 1360 Contrato de locação residencial (Antônio Carlos Restich), 1363 Cumprimento de sentença (Wellington de Sousa Oliveira), 1365 Revisional de alimentos (Simone Moura), cada uma "· em andamento". Sem campo de busca, sem desvincular, sem `reg`.
- F89 Modelos aprovados (modal `modelo`): 3 modelos (F90 seção 3.5). Escolher insere uma mensagem nossa "Modelo enviado: {nome}. No sistema, o texto aprovado é preenchido com os dados do contato." e `reg('Modelo X enviado para Y')`. Subtítulo: "Fora da janela de 24 horas, a Meta só permite iniciar a conversa com um modelo previamente aprovado."
- F90 Anexar arquivo (modal `anexo`): opções "Documento (PDF, DOCX)" ("Até 100 MB, conforme o limite da Meta") e "Imagem" ("JPG ou PNG"). Protótipo só insere "Arquivo enviado." com `documento.pdf`/`imagem.jpg` fictício; não há seletor de arquivo, legenda, nem `reg`.
- F91 Enviar um contato (modal `ctt`): lista de conversas visíveis (nome, telefone, pasta). Insere "Segue o contato:" com cartão. `reg('Contato X enviado para Y')`.
- F92 Enviar vários arquivos (modal `lote`): (a) "Pacote com link seguro (recomendado)": uma mensagem "Enviei os documentos em um pacote único, pelo link seguro abaixo. O acesso vale por 7 dias e registra a data do download. Pacote {protocolo}." com anexo `pacote-{protocolo}.link`; (b) "Enviar um a um, em fila": 3 arquivos fixos (peticao-inicial.pdf, procuracao-assinada.pdf, documentos-pessoais.pdf), "Use para poucos arquivos, até cinco."; (c) "Guardar na pasta os N arquivo(s) recebidos": nota com a lista, exige pasta (senão abre `pasta`). Subtítulo: "A Meta entrega um arquivo por mensagem. Mandar dezenas de arquivos seguidos enche o telefone do cliente e derruba a qualidade do número. Por isso o caminho recomendado é o pacote com link."
- F93 Encaminhar (modal `enc`): lista das demais conversas visíveis. Texto vai como "Encaminhado: {texto}" com o anexo, como mensagem sua, nas duas conversas (a origem não recebe nota no código, apesar do subtítulo dizer "fica registrado nas duas conversas"). Em lote usa timestamps incrementais. `reg('Mensagem encaminhada para X')` / `reg('N mensagens encaminhadas para X')`.
- F94 Respostas rápidas (modal `rap`): lista dos atalhos, clicar insere o texto preenchido na caixa. Sem criar, editar ou apagar.
- F100 Etiquetas (modal `etq`): lista com "✓" nas aplicadas e "N conversa(s) com esta etiqueta"; clicar alterna na conversa; "+ Criar etiqueta" (`prompt('Nome da etiqueta:')`, global, vale para toda a equipe, aplica à conversa). Sem renomear, apagar nem cor.
- F104 Exportar conversa (modal `exp`): "Documento completo" (com notas internas) e "Documento sem notas internas". Gera HTML A4 "Registro de atendimento por WhatsApp": cabeçalho, protocolo, contato, pasta, responsável, número, período, nº de mensagens, emitido por, tabela data/autor/conteúdo (com "Recebida/Enviada/Enviada e entregue/Enviada e lida/Interna"), selo com código `WA-AAAA-xxxxxxxx` (SHA-256 do conteúdo, calculado no navegador) e hash completo, "Confira em www.bluejus.com.br/validar", rodapé jurídico. Baixa `registro-atendimento-{protocolo}.html` e abre nova aba com botão "Imprimir ou salvar em PDF". Acrescenta nota na conversa "Registro de atendimento exportado [com/sem notas internas]. Código de validação X." e `reg('Registro exportado · X')`. Subtítulo diz "Gera um PDF"; o protótipo gera HTML para imprimir.

### 2.11 Verificação de segurança e golpe

- F120 Modal "Verificação de segurança do cliente": mostra o código de hoje em destaque ("Código de hoje · troca às 00:00"), texto explicando o uso e "Não publique o código em grupo nem envie sem o cliente pedir." Campo "Código informado ao cliente" (placeholder "Ex.: KP 482", maiúsculas) e botão "Verificar" (`reg('Codigo de seguranca verificado ... : confere / vencido / nao confere / formato invalido')`). Quatro resultados com título, descrição e "Texto pronto para o cliente": confere (verde), ontem (amarelo), falso (vermelho), formato inválido (cinza). Botões: Enviar nesta conversa (exige conversa aberta; `reg('Orientacao de seguranca enviada para ...')`), Copiar, Avisar meus clientes (só se falso ou ontem; vai à aba Alerta com número e texto zerados). Rodapé: "Enviar aviso ao cliente" (manda o texto padrão do canal único e como conferir cobrança, `reg('Aviso de seguranca enviado para ...')`), "Avisar toda a base (Alerta)" (master) e Fechar. Seção "Como tirar o golpista do ar": 3 passos (denunciar no aparelho com bloquear; formulário de marca registrada do WhatsApp; aviso aos clientes pela aba Alerta).
- F121 Aba Alerta: ver 2.14.

### 2.12 Aba Envios (master)

- F105 Caixa "Antes de disparar, confira" com 6 regras (texto na seção 5).
- F106 Select Público: "Todos os contatos com consentimento" ou "Etiqueta: X" (uma por etiqueta).
- F107 Select Modelo aprovado (3 modelos) e linha "Categoria utilidade. {descrição}" (a categoria é fixa no código).
- F108 Prévia da mensagem: "Olá, {nome}. Aqui é o escritório {escritório}. {frase por modelo}" preenchida com o primeiro contato visível.
- F109 KPIs: Destinatários elegíveis, Fora da lista, Limite em 24h (faixa atual) = 250.
- F110 Lista "Fora da lista" por motivo com contagem: "Contato bloqueado", "Pediu descadastramento", "Sem consentimento registrado", "Conversa arquivada".
- F111 Enviar teste. Tooltip "Manda só para o número do escritório, para conferir o texto antes". Cria/usa conversa "Teste interno · {escritório}" (etiqueta Teste) e insere "TESTE · modelo X: Olá, {primeiro_nome}..."; `reg('Envio de teste do modelo X')`; vai à aba Atendimento. Esconde-se com fila ativa.
- F112 Agendar envio. Tooltip "O servidor dispara no dia e hora marcados, dentro do horário de atendimento". `prompt('Agendar para quando? Use o formato dd/mm/aaaa hh:mm')` (padrão amanhã 09:30). Só mostra texto "Campanha agendada para {q}, com N destinatário(s). O servidor dispara no horário, respeitando o expediente e o limite de 24 horas." e `reg`. Nada é agendado de fato.
- F113 Importar lista de contatos. Texto: "Planilha em CSV com as colunas Nome; Telefone; Etiqueta; Consentimento; Origem do consentimento. Telefone com DDD. Consentimento aceita sim ou não; sem sim, o contato entra na central mas fica fora de qualquer envio." Caixa de declaração: "Declaro que os contatos desta lista autorizaram receber mensagens do escritório, e que a origem dessa autorização está indicada na planilha." (bloqueia "Escolher a planilha" até marcar). Botões "Escolher a planilha" (.csv/.txt), "Baixar modelo da planilha" (`modelo-importacao-whatsapp.csv` com 3 linhas de exemplo). Regras do importador: separador `;` ou `,` pelo cabeçalho; ignora cabeçalho se tem "nome" e "telefone/fone/celular"; telefone com 10 a 13 dígitos; duplicado pelo telefone só dígitos; consentimento = sim, s, true, 1; uma etiqueta por linha; origem vira observação "Consentimento: ...". Resultado: "{N} importado(s) · {N} já existiam · {N} inválido(s) · {N} sem consentimento, fora dos envios." Vazio: "Planilha vazia." Texto de ajuda: "Marque a declaração para liberar a importação." / "Pronto para importar." `reg('Importação: ...')`.
- F114 Botão "Enviar em fila". `confirm`: "Enviar o modelo {X} para {N} contato(s) com consentimento registrado?\n\nCada mensagem entregue é cobrada pela Meta e conta no limite de destinatários únicos em 24 horas." Cria a fila. Desabilitado sem elegíveis. Aviso ao lado: "Serão N destinatários únicos, dentro do limite de 250 em 24 horas, enviados em fila com intervalo. Tudo fica registrado com autor, modelo e horário." / "Nenhum contato elegível neste público. Sem consentimento registrado, não há envio."
- F115 Fila de envio (barra): "Enviando {i+1} de {N} · próxima em {s}s" / "Pausado em {i} de {N}"; botões Pausar/Retomar e Cancelar (vermelho); barra de progresso verde. Intervalo aleatório 1,5 a 5 s entre mensagens. Limite: 250 primeiros elegíveis. Ao fim: "{modelo} concluída: N mensagens enviadas em fila." e `reg('X concluída · N destinatário(s)')`. Pausar: `reg('Campanha pausada em i de N')`. Cancelar: `reg('Campanha cancelada em i de N')`, texto "Campanha cancelada. O que já saiu permanece registrado." Início: `reg('Campanha iniciada: X para N contato(s)')`.

### 2.13 Aba Conexão (master)

- F116 Tabela só leitura (13 linhas): Número conectado; Forma de integração ("WhatsApp Business Platform (API oficial da Meta) ou provedor autorizado"); Aceite dos termos (usuário · data hora); Versão dos termos; Conta; Janela de atendimento; Descadastramento (N contatos); Conta verificada; Protocolo; Perfil em uso (descrição de master/colab); Bloqueios (N números; "A Meta só permite bloquear quem escreveu nas últimas 24 horas, e o limite da lista é de 64 mil números."); Horário de atendimento; Sigilo profissional. Nota: "O aceite não substitui a autorização de cada contato para receber mensagens. Disparo em massa indiscriminado não é oferecido: o módulo foi desenhado para atendimento, e o envio proativo depende de modelo aprovado e de registro da origem do consentimento."
- F117 Horário: ver configurações C01 a C03.
- F118 Boas-vindas e Aviso de ausência: ver C04 a C07.
- F119a Foto do perfil comercial: botão "Enviar foto/Trocar foto". Texto: "É a imagem que o contato vê ao lado do nome do escritório. A mesma foto sobe para o perfil do WhatsApp Business pela API." `reg('Foto do perfil comercial atualizada')`.
- F119b Nome exibido no WhatsApp: mostra o nome (padrão: nome do usuário do BlueJus; o código usa o nome do usuário, não do escritório). Botão "Alterar" (master; tooltip "Só o usuário primário altera o nome público do escritório"; `prompt('Nome que o contato vê no WhatsApp:')`; `reg('Nome do perfil comercial alterado para X')`). Texto: "Mudou aqui, sobe para o perfil comercial na próxima sincronização."
- F119c Desconectar número: botão "Desconectar número". SEM confirmação. `ligado:false`, `reg('Número desconectado')`. Texto: "As conversas e os registros ficam preservados. Só deixa de enviar e receber." Reconectar exige repetir o aceite.

### 2.14 Auditoria (modal) e Alerta (aba)

- F119 Modal Auditoria e registro de uso: aviso por papel (master: "Você é o usuário primário desta central." / colab: "Você é usuário secundário desta central e todas as suas ações são monitoradas." com texto "O registro é definitivo: não pode ser apagado nem alterado por nenhum usuário, inclusive por quem o gerou..."); chips "Meus registros" e (master) "Equipe"; "{quem} · N registros"; 8 KPIs por categoria (Mensagens respondidas, apagadas, Exportações, Arquivos baixados, Encaminhamentos, Importações, Disparos em massa, Bloqueios e baixas); tabela Quando (dd/mm HH:MM), Quem, O que foi feito (ícone por categoria), até 60 linhas; vazio "Nenhum registro ainda."; rodapé master "No sistema, o registro fica no servidor, fora do alcance de quem usa a central, e acompanha a conversa quando ela é juntada à pasta." / colab "Exportar lista de contatos, importar planilha, disparar mensagem em massa e configurar o número são funções do usuário primário. Elas não aparecem no seu menu." Sem filtro por data, sem busca, sem exportar o log, sem paginação além de 60.
- F121 Aba Alerta (master): título "Alerta de golpista aos clientes"; faixa verde "Apoio colaborativo da sua base." (sem texto de corpo, só o título); campos: "Número do golpista" (placeholder "+55 61 90000-0000 (opcional)"; muda o texto padrão e zera edição), "Texto do alerta" (textarea 230 px; botões "Texto padrão" e "Modelos"); menu Modelos: "Salvar este texto como modelo" (`prompt('Nome do modelo:', 'Alerta de golpe')`, até 30, substitui se mesmo nome; `reg('Modelo de alerta salvo: X')`), lista de modelos salvos (clicar usa; lixeira apaga sem confirmar; `reg('Modelo de alerta removido: X')`), vazio "Nenhum modelo salvo ainda."; variáveis `{primeiro_nome}` e `{nome}`; Prévia preenchida com "Marcos Andrade"; KPIs Clientes elegíveis, Fora (sem consentimento ou bloqueados), 250 (Limite em 24h); botão "Escolher destinatários e disparar" (desabilitado sem elegíveis) abre o modal de destinatários (F122); barra de fila (a mesma fila de Envios); faixa "Alerta de segurança concluída: N mensagens enviadas em fila."; nota "O alerta respeita o consentimento, o limite de 250 por 24h e o ritmo automático entre as mensagens, as mesmas regras da aba Envios. Quem respondê-lo cai na fila de atendimento como qualquer cliente."
  - Texto padrão: "⚠️ ATENÇÃO: GOLPE DO FALSO ADVOGADO ... Golpistas estão se passando por advogados do escritório X ... O nosso único WhatsApp é N ... [O número Y foi identificado se passando pelo escritório.] Na dúvida, peça o *código de segurança do dia* e envie aqui... Não faça pagamentos ou transferências, e não clique em links, sem confirmar a autenticidade do contato conosco. Atenciosamente, Equipe X."
- F122 Modal "Escolher quem recebe o alerta": lista com caixas (todos marcados por padrão; só quem tem consentimento), botões "Marcar todos", "Limpar", contador "{sel} de {elegíveis}", aviso "Só quem está marcado recebe. Os demais ficam de fora deste alerta.", Cancelar, "Disparar para N" (desabilitado com 0). Disparo: `reg('Alerta de golpista disparado para N cliente(s)[ · número X]')`, fila com `modelo:'Alerta de segurança'` e texto livre.

### 2.15 Atalhos de teclado (todos)

- Ctrl/Cmd+K: foca e seleciona a busca.
- Esc em cascata: menus de contexto, menu Modelos do alerta, popup de alerta, verificação de segurança, auditoria, modo seleção, menus abertos (+, ⋮, engrenagem), modal genérico, busca, painel de dados, filtro ativo (volta a Todas).
- ↑/↓: navegar conversas (fora de campos de texto e sem Ctrl/Meta/Alt).
- Enter envia; Shift/Ctrl/Alt+Enter nova linha.
- Não há atalho para respostas rápidas por "/" digitado (o "/atalho" só aparece como rótulo no menu "+").

### 2.16 Arrastar, filtros, buscas, exportações, botão direito (resumo)

- Arrastar: apenas o divisor da lista (F20). Não há arrastar-e-soltar de arquivos, nem arrastar conversa.
- Botão direito: conversa (F22/seção 2.5) e mensagem (F69). Clique fora fecha.
- Buscas: lista (F16), emoji (F72), seleção de público por etiqueta.
- Exportações: conversa em HTML/PDF com selo (F104), 3 CSVs (F35 a F37), modelo CSV de importação (F113). Todas gravam no log.

---------------------------------------------------------------------------
## 3. Configurações (todas)

### 3.1 Conexão com a Meta e número (aba Conexão + tela Conectar)
- C01 Número conectado. Texto livre, 10+ dígitos. Padrão do protótipo "+55 61 98256-9322". Real: precisa de phone_number_id, WABA ID, token.
- C02 Aceite dos 4 termos (t1 a t4). Boolean cada. Gera registro de aceite {usuário, data hora, escritório, número, versão "Termos BlueJus WhatsApp v1.0 · 17/12/2026"}.
- C03 Estado `ligado` (conectar/desconectar). Padrão false.
- C04 Conta verificada (`verificada`). Padrão false. Não há tela para alterar: valor vem da Meta.
- C05 Foto do perfil comercial (`foto`): imagem 96x96 JPEG recortada. Padrão: iniciais do escritório em fundo azul.
- C06 Nome exibido no WhatsApp (`nome`): texto livre; padrão nome do usuário do BlueJus (`BJContas.usuario().nome`, ou "Farlei Assis da Rocha"). Só master altera.

### 3.2 Horário de atendimento
- C07 Dias de atendimento: "Segunda a sexta" (1-5, padrão), "Segunda a sábado" (1-6), "Todos os dias" (0-6).
- C08 Início: hora (`type=time`), padrão 09:00.
- C09 Fim: hora, padrão 18:00. Aberto se dia válido e início <= agora < fim. Fuso: do navegador (no real: fuso do escritório). Sem feriados, sem intervalo de almoço, sem horário por dia.

### 3.3 Mensagens automáticas
- C10 Boas-vindas ligadas (`bvOn`), padrão true. Texto padrão: "Olá, {primeiro_nome}! Aqui é o escritório {escritorio}. Recebemos a sua mensagem e em instantes um de nós responde. Para a sua segurança, não pedimos senha, código ou dados bancários por este canal." Regra: "no primeiro contato".
- C11 Aviso de ausência ligado (`ausOn`), padrão true. Texto padrão: "Olá, {primeiro_nome}. Recebemos a sua mensagem fora do horário de atendimento. O expediente é de {horario}. Retornamos no próximo dia útil, e a sua mensagem já está registrada no sistema do escritório."
- C12 Variáveis (10): {nome}, {primeiro_nome}, {telefone}, {escritorio}, {advogado}, {responsavel}, {pasta}, {data}, {hora}, {horario}. Troca é insensível a maiúsculas; chave desconhecida fica como está. Prévia ao vivo ("Prévia:") só da boas-vindas, usando a conversa aberta ou "Marcos Andrade". Nota: "As duas respondem dentro da janela de 24 horas, então não dependem de modelo aprovado. Elas não substituem o atendimento: a conversa continua na fila até alguém assumir."
- ATENÇÃO: no protótipo as mensagens automáticas NUNCA são disparadas (só são configuradas e mostradas na prévia). Falta: frequência (uma vez por conversa/24 h), idempotência, regra de "primeiro contato".

### 3.4 Opções da central (por usuário, na engrenagem)
- C13 Som de mensagem nova: padrão ligado.
- C14 Não respondidas primeiro: padrão ligado.
- C15 Mostrar finalizadas: padrão ligado.
- C16 Mostrar prévia da mensagem: padrão desligado.
- C17 Mostrar arquivadas: padrão desligado (não persiste).
- C18 Largura da lista: 240 a 560 px, padrão 324.
- C19 Emojis recentes: até 24.
- C20 Ver como colaborador (master): padrão desligado.

### 3.5 Modelos aprovados (templates)
- C21 Três modelos fixos no código (`MODELOS`): `atualizacao_processual` ("Modelo aprovado: aviso de movimentação processual. Reabre a janela de atendimento."), `documento_pendente` ("Modelo aprovado: lembrete de documento pendente."), `retorno_atendimento` ("Modelo aprovado: retomada de contato após 24 horas."). Campos usados: nome técnico e descrição. Sem categoria por modelo (a tela escreve "Categoria utilidade" para todos), sem idioma, sem variáveis numeradas, sem botões, sem status de aprovação, sem tela de criar/enviar para aprovação/consultar rejeição. Textos de prévia vivem no código (3 frases).

### 3.6 Respostas rápidas
- C22 Cinco padrão (`RAP0`): `/documentos` Solicitação de documentos, `/recebido` Confirmação de recebimento, `/andamento` Atualização processual, `/reuniao` Agendamento de reunião, `/bemvindo` Boas-vindas ("Aqui é do escritório Farlei Assis da Rocha Sociedade Individual de Advocacia..."). Campos: atalho, título, texto (aceita variáveis). Lê de `bj-wa-rapidas`, mas NADA grava lá: não há tela de criar, editar, excluir. O estado tem `nAtalho/nTit/nTxt` sem uso. Tabela `wa_resposta_rapida` citada no cabeçalho do CSS.

### 3.7 Etiquetas
- C23 Sem catálogo próprio: lista = etiquetas usadas nas conversas + `bj-wa-etiquetas` (criadas pelo "+ Criar etiqueta"). Constante `ETQ` (Cliente, Prospecto, Condomínio, Trabalhista, Financeiro, Urgente) existe e não é usada. Sem cor, sem renomear, sem apagar, sem escopo por usuário. Toda etiqueta vira filtro e público de envio.

### 3.8 Equipe, filas e permissões
- C24 Equipe: lista fixa `EQ` = Ana Souza, Bruno Lima, Carla Mendes, Diego Rocha, Elisa Prado, mais o usuário atual (`EU`, "Farlei A. Rocha"). Alimenta Responsável e Transferir. Não há conceito de fila/equipe/departamento: só "responsável" individual.
- C25 Papéis: `master` (BJRecursos.master()), "primario" (não master), `colab` (simulado por `verColab`). O texto do cabeçalho mostra "MASTER · USUÁRIO PRIMÁRIO", "USUÁRIO PRIMÁRIO" ou "COLABORADOR · ACESSO MONITORADO", mas toda a lógica de permissão testa só `master`.
- C26 Matriz de permissões (inferida do código):
  - Só master: abas Envios, Conexão, Alerta; importar contatos; exportar contatos/elegíveis/excluídos; Conexão e conformidade no menu; Ver como colaborador; Bloquear/Desbloquear; alterar nome do perfil; "Avisar toda a base"; ver auditoria da equipe; responder conversa de outro responsável.
  - Todos: ver auditoria própria; atender; nota; exportar conversa; finalizar; arquivar; descadastrar; transferir; etiquetar; vincular pasta; código do dia.
  - Texto do desenho: "Colaborador: vê as conversas permitidas pelo seu perfil e precisa assumir o atendimento antes de responder". O código mostra todas as conversas ao colab; permissão por perfil/carteira/pasta NÃO está desenhada.

### 3.9 Segurança (código do dia, alerta)
- C27 Código do dia: 2 letras (alfabeto sem I, O) + 3 dígitos (100 a 999); troca às 00:00; vale hoje e (para aviso "venceu") ontem. Gerado por hash FNV-1a de "bluejus|ano|mês|dia|id da conta". Sem configuração.
- C28 Texto do alerta, número do golpista, modelos de alerta (até 30), limite 250.

### 3.10 Auditoria, retenção, notificações
- C29 Log de auditoria: 11 categorias (resp, apag, exp, imp, down, enc, env, bloq, pasta, conf, geral) classificadas por regex do texto. Cada linha: em (timestamp), por, t (texto), tp (categoria), pa (papel). Protótipo guarda só 400 últimas e injeta 12 linhas fictícias de semente.
- C30 Retenção: NÃO há configuração. Menções: "Pacote ... acesso vale por 7 dias". Falta retenção de conversas, mídia, log, LGPD (exclusão/anonimização, direito do titular).
- C31 Notificações: só som local e ícone "digitando". Sem notificação do navegador, e-mail, push, contador no menu do BlueJus, badge em título.
- C32 Formato de exportação: separador `;` com BOM UTF-8; HTML A4 para PDF.
- C33 Pré-carregamento/cache: `BJWA.quando()` indica quando a caixa foi atualizada; splash rápido se menos de 1 h.

---------------------------------------------------------------------------
## 4. Modelo de dados implícito

Tabelas citadas no CSS: `wa_conta, wa_numero, wa_conversa, wa_mensagem, wa_contato, wa_etiqueta, wa_resposta_rapida, wa_aceite, wa_log, wa_optout`. "Multiempresa: toda tabela com org_id e isolamento por linha." Entidades que o desenho exige além dessas estão marcadas (NOVA).

- E01 Escritório/Conta (org_id): nome do escritório (`BJContas.conta().escritorio`, normaliza "...Sociedade de Advogados" para "...Sociedade Individual de Advocacia"), id da conta (`BLUEJUS_CONTA_ID`), dados do escritório. Liga ao Tenant do BlueJus.
- E02 Usuário do BlueJus: nome, papel (master/primário/colab). Usado como autor de mensagem, nota, log, responsável.
- E03 Número WhatsApp (`wa_numero`): num (texto), ligado (bool), verificada (bool), foto, nome exibido, aceite. NOVA: phone_number_id, WABA ID, token/segredo, qualidade, tier de limite, status do número.
- E04 Aceite (`wa_aceite`): {por, em, conta, num, versao}.
- E05 Config (`bj-wa-config`): hDias, hIni, hFim, bvOn, ausOn, msgBv, msgAus + campos de E03.
- E06 Conversa (`wa_conversa`): id, nome, tel, cor (avatar), foto (data URL), etq[] (string), resp (nome string, '' = sem), optin (bool consentimento), origem (texto), pasta (string "1361 · Indenizatória"), obs (texto), desde (data texto dd/mm/aaaa), opt (bool descadastrado), fim (bool finalizada), arq (bool arquivada), bloq (bool), fix (bool fixada), lido (bool/undefined), prot (protocolo, opcional), msgs[]. O contato (E07) está embutido na conversa; relação 1:1 com telefone.
- E07 Contato (`wa_contato`): nome, telefone, foto, consentimento, origem do consentimento, descadastramento, bloqueio. Sem e-mail, CPF, tipo (cliente/prospecto), vínculo com Cliente do BlueJus. NOVA: vínculo com entidade Cliente.
- E08 Mensagem (`wa_mensagem`): de ('cli' | 'nos' | 'nota'), t (texto), ts (epoch ms), st ('enviado'|'entregue'|'lido'|'falha'), aut (autor), anx (nome do arquivo), foto (miniatura), ctt {nome, tel}, fav (bool importante), dest (bool destaque), del {por, em} (apagada no BlueJus), seg (bool: mensagem de segurança). NOVA: wamid da Meta, tipo (texto/mídia/contato/modelo), media_id, template usado, erro de entrega, context (resposta), reações.
- E09 Anexo: nome (extensão define tipo/ícone/cor), miniatura, quem enviou, quando, pasta. NOVA: media_id Meta, mime, tamanho, caminho de armazenamento, hash.
- E10 Cartão de contato (`ctt`): nome, telefone.
- E11 Nota interna: mensagem com `de:'nota'`; também usada como trilha de eventos na conversa (agenda, pasta, correção de cadastro, exportação, resposta de master, arquivo apagado).
- E12 Etiqueta (`wa_etiqueta`): nome (texto), global.
- E13 Resposta rápida (`wa_resposta_rapida`): atalho, tit, txt.
- E14 Modelo Meta (template): r (nome técnico), d (descrição). NOVA: categoria, idioma, corpo com variáveis, botões, status, id Meta.
- E15 Campanha/fila de envio: itens[] (ids de conversa), texto (se livre), modelo (nome), i (posição), pausado, prox (s). NOVA: persistência, agendamento, autor, público, estatísticas (entregue/lido/falha), custo.
- E16 Opt-out/Bloqueio (`wa_optout`): opt (descadastro), bloq (bloqueio pela Meta). NOVA: data, quem registrou, origem (cliente pediu/manual/palavra-chave).
- E17 Log de auditoria (`wa_log`): em, por, t, tp, pa.
- E18 Código do dia: derivado (hash por escritório e data). Sem tabela.
- E19 Modelo de alerta (NOVA): nome, texto (até 30 por usuário/escritório).
- E20 Rascunho: por conversa, texto.
- E21 Presença "digitando" (NOVA): {conv, quem, em} (tempo real entre usuários).
- E22 Protocolo: "2026-" + posição na lista com 6 dígitos (derivado, instável; no real é sequência por escritório e ano).
- E23 Registro exportado (selo): código `WA-AAAA-xxxxxxxx`, hash SHA-256 do conteúdo canônico, protocolo, com ou sem notas, emitido por, quando. NOVA: tabela de validação para `bluejus.com.br/validar`.
- E24 Pasta (BlueJus): "número · título", descrição "cliente · andamento". Liga a conversa a um Caso/Objeto do BlueJus. Hoje 4 pastas fixas.
- E25 Compromisso de agenda (NOVA): texto "dd/mm às HHhMM", origem (conversa, mensagem), pasta. Liga à Agenda do BlueJus.
- E26 Preferências de interface por usuário: som, prévia, ordenação, finalizadas, largura, emojis recentes.
- E27 Ferramentas MCP (`mcpL`, definidas e NÃO exibidas): ler_conversas, ler_conversa, buscar_mensagens, resumir_atendimento (leitura); rascunhar_resposta (rascunho); registrar_nota_interna, vincular_pasta, exportar_registro (escrita); enviar_mensagem (exige confirmação humana pelo `confirmar_acao`).

Ligações com o BlueJus: escritório (tenant), usuário (responsável, autor, equipe), pasta (caso/processo), cliente (contato/consentimento, "Salvar no sistema"), Agenda (compromisso), Expediente (links), Service Desk/MCP (ferramentas), auditoria própria, sistema de votação (citado só em texto de exemplo).

Dados de exemplo (semente, 6 conversas): Marcos Andrade (prospecto, sem responsável, boleto-novembro.pdf, sem consentimento); Helena Prado · Síndica Residencial Jardins (Ana Souza, pasta 1361, nota interna, lista-condominos.xlsx, cartão do zelador); Patrícia Nunes (Farlei, pasta 1363, contracheque-agosto.pdf, cracha-empresa.jpg, mensagem de golpe com código "XR 740"); Rogério Belmonte (Farlei, pasta 1360); Sandra Vilela (Carla Mendes, pasta 1365, finalizada, certidao-inventario.pdf); Tiago Moreira (descadastrado, sem responsável). Log de semente: 12 linhas com 7 pessoas.

---------------------------------------------------------------------------
## 5. Integrações, promessas e dependências da Meta, e o que parece sem lastro

### 5.1 Depende da Meta (Cloud API) ou de BSP
- Janela de 24 h (`janelaAberta` = última mensagem do cliente há menos de 24 h): correto. Fora dela, só modelo aprovado. Modelo reabre a janela só quando o cliente responde.
- Modelos aprovados (categorias marketing, utilidade, autenticação): exigem cadastro, envio, aprovação e variáveis numeradas na Meta. O desenho só tem 3 nomes fixos.
- Status entregue/lido/falha: vem do webhook `statuses` (sent, delivered, read, failed). Lido só chega se o cliente mantém confirmação de leitura ligada. O protótipo simula "entregue" com timer de 0,9 s e nunca produz "lido" nem "falha".
- Webhook de mensagens recebidas, perfil do contato (nome de perfil) e mídia: mídia da Meta precisa ser baixada e guardada pelo BlueJus (links expiram). Limites por tipo de mídia (documento 100 MB, imagem 5 MB, vídeo 16 MB, áudio 16 MB).
- Opt-in: a Meta exige consentimento prévio para mensagens iniciadas pela empresa. O desenho registra bool + origem em texto.
- Envio em massa: limite por "destinatários únicos em 24 h" do portfólio de negócios (texto do desenho: começa em 250 e sobe para 2.000, 10.000, 100.000 e ilimitado; conferir os degraus atuais na documentação da Meta). Qualidade do número e bloqueios pelos clientes derrubam o limite.
- Custo: desenho diz "Cada mensagem entregue é cobrada pela Meta". Cobrança atual é por mensagem de modelo entregue (marketing, utilidade fora da janela, autenticação); resposta dentro da janela é de serviço. Falta no desenho: tela de custo, saldo, forma de pagamento, relatório de gasto por campanha.
- Bloqueio de contato: a Meta tem API de bloqueio, só para quem escreveu nas últimas 24 h, limite 64 mil (o desenho cita isso, correto).
- Perfil comercial: foto e dados do Business Profile sobem por API. Nome exibido segue outro processo (aprovação da Meta).
- Verificação da conta/selo: Business Verification (CNPJ, site) é feita no Gerenciador de Negócios; não garante por si só que o nome apareça no lugar do número (isso exige nome de exibição aprovado, e em alguns casos conta oficial).
- Sem QR code: a Cloud API não pareia aparelho. Não há QR no desenho (confirmado: nenhum QR).

### 5.2 Promessas sem lastro ou incompletas (alertas)
1. Alerta de golpista e qualquer disparo em massa usam TEXTO LIVRE (`F.texto`). Fora da janela de 24 h a Meta só aceita modelo aprovado. O alerta para "toda a base" é inviável como desenhado: precisa de modelo (marketing ou utilidade) aprovado, com as variáveis numeradas, e cobrança por mensagem.
2. Nome exibido no WhatsApp: "Mudou aqui, sobe para o perfil comercial na próxima sincronização" não é atendido pela API (alteração de nome passa por análise da Meta).
3. Selo "conta verificada" mostrando o nome no lugar do número: depende de nome de exibição aprovado, não só de CNPJ e site.
4. "Código do dia" é hash FNV no navegador com chave pública (ano, mês, dia, id da conta): quem souber a fórmula calcula o código de qualquer escritório. No sistema real: segredo do servidor (HMAC), por escritório, com rotação. Hoje todos veem o código no topo, inclusive colab.
5. Selo do PDF: SHA-256 calculado no navegador de quem exporta, sobre dados que o próprio navegador tem; o site `bluejus.com.br/validar` não existe no desenho. A validação real exige o servidor guardar o hash e a tela pública de conferência. O modal diz "Gera um PDF" mas gera HTML.
6. Auditoria "imutável, ninguém apaga": no protótipo é localStorage editável (400 linhas). Exige tabela append-only no servidor, sem UPDATE/DELETE, com hash encadeado se quiserem prova.
7. "Digitando": é presença entre usuários do escritório (via localStorage entre abas). A Cloud API não entrega "cliente digitando" ao sistema. No real: websocket/Mercure.
8. "Lida pela equipe" no balão do cliente: a Meta aceita marcar mensagem como lida (confirmação azul para o cliente); o desenho usa o tick só como indicação interna e não define quando a leitura é enviada à Meta.
9. "Apagar no celular do contato": o desenho admite que a API não apaga (honesto). A Meta não oferece apagar mensagem entregue.
10. Encaminhar e "Nova conversa" não checam janela de 24 h nem opt-in: no real, fora da janela exige modelo. A tela trata contato novo (sem mensagem do cliente) como janela fechada, mostrando "há 0 horas" (bug de texto).
11. Perfil de colaborador "vê as conversas permitidas pelo seu perfil": regra de visibilidade (por carteira, pasta, responsável) não existe no desenho.
12. Fila de envio vive só na memória: recarregar perde a campanha. Real: job no servidor com reprocessamento, limites de taxa e tratamento de falhas (nenhuma tela de falhas, nenhum reenvio, nenhum relatório de campanha com entregue/lido/respondeu).
13. Mensagens automáticas (boas-vindas e ausência) configuradas e nunca disparadas; "primeiro contato" sem definição.
14. Palavras de descadastramento (PARAR, SAIR) não são reconhecidas automaticamente: só registro manual. Meta e LGPD esperam canal fácil de saída.
15. "Salvar no sistema" (cartão de contato), "Incluir na agenda" e "Registrar na pasta" só escrevem uma nota interna: não criam Cliente, compromisso da Agenda nem vínculo real com o histórico da pasta.
16. "Enviar um a um, em fila" manda 3 arquivos fixos e o modal de anexo manda arquivo fictício: o upload e o envio real de mídia não estão desenhados (sem seletor, sem legenda, sem barra de progresso, sem erro de tipo/tamanho).
17. Filtros "Em atendimento" e "Aguardando" têm a mesma regra (resp definido, não finalizada, última mensagem não é do cliente): duplicados.
18. Tooltip de "Mostrar finalizadas" descreve o contrário (diz "Esconde ...").
19. Item de menu "Horário e mensagens automáticas" fica visível ao colab, mas a aba Conexão é só master.
20. Texto diz "usuário primário" e a lógica testa "master": o desenho mistura os dois termos.
21. Chave `Component.K.almod` não existe no objeto `K`: o modelo de alerta grava em `localStorage["undefined"]` (bug do protótipo). Chaves `den`, `oab`, `seq`, `cache` declaradas e sem uso.
22. Apagar arquivo (modal) e Desconectar número e Registrar descadastramento acontecem sem confirmação.
23. Telefone duplicado só é detectado em importação e "Nova conversa"; a edição de contato aceita telefone repetido.
24. A faixa "Apoio colaborativo da sua base" na aba Alerta tem só o título, sem corpo. A palavra "colaborativo" sugere compartilhar números de golpistas entre escritórios, o que não está desenhado (sem entidade nem consentimento).
25. Número do usuário "Farlei A. Rocha" e equipe de 5 nomes são fixos no código (hard-coded).
26. Mensagens de tipo áudio, localização, figurinha, reação, enquete, botões, lista e resposta nativa não têm tela, apesar de serem comuns em WhatsApp de cliente. Áudio recebido é caso real em escritório de advocacia.
27. Limite de 250 também mostrado como valor fixo na aba Alerta (`250` escrito no markup), não vem do estado.

### 5.3 Dependências de outros sistemas
- BlueJus: tenant, usuários e papéis (`BJContas`, `BJRecursos`), pastas, Agenda, clientes, armazenamento de arquivos, auditoria, MCP e `confirmar_acao`, shell de navegação (tema, idioma, plano, dicas).
- Meta: WABA, número, token, webhooks, templates, Business Profile, Block Users, mídia.
- Externo: site de validação do selo (`www.bluejus.com.br/validar`).

---------------------------------------------------------------------------
## 6. O que fica só no navegador (localStorage) e precisa ir para o servidor

| Chave | Conteúdo | Destino sugerido |
|---|---|---|
| `bj-wa-conversas-v5` | todas as conversas, contatos e mensagens | `wa_conversa`, `wa_contato`, `wa_mensagem` (por escritório) |
| `bj-wa-config` | horário, automáticas, número, aceite, foto, nome, verificada | `wa_numero`, `wa_aceite`, config da conta |
| `bj-wa-log` e `bj-wa-logsem` | auditoria (400 linhas) e semente | `wa_log` append-only |
| `bj-wa-rascunhos` | rascunho por conversa | servidor por usuário, ou navegador (decidir) |
| `bj-wa-rapidas` | respostas rápidas (nunca gravado) | `wa_resposta_rapida` + CRUD |
| `bj-wa-etiquetas` | etiquetas criadas | `wa_etiqueta` |
| `bj-wa-denuncias`, `bj-wa-oab`, `bj-wa-seq-den`, `bj-wa-cache` | declaradas, sem uso (cache liga ao preload) | decidir se entram |
| `almod` (grava em `"undefined"`) | modelos de alerta | tabela de modelos de alerta |
| `bj-wa-digitando` | "digitando" entre abas | canal em tempo real |
| `bj-wa-som`, `bj-wa-prev`, `bj-wa-ord`, `bj-wa-verfim`, `bj-wa-larg`, `bj-wa-emo` | preferências do usuário | preferências por usuário (servidor) |
| `bj-wa-vercolab` | simulação de papel (demonstração) | não migrar (permissão real) |

Em memória, sem persistência: fila de envio, filtro, busca, aba, seleção de mensagens, modal, `alertaTxt`/`alertaNum`/`alertaSel`, `envPub`, `envMod`, `impDecl`, `impRes`, `verArq`.
Calculado no navegador e que deve ir ao servidor: código do dia, hash/selo do registro, protocolo, extração de data da mensagem (regex), detecção do código nas mensagens, regra de janela de 24 h, regra de elegibilidade de envio, ordenação e situação da conversa, preenchimento de variáveis, ritmo da fila.

---------------------------------------------------------------------------
## 7. Textos com travessão (traço longo ou médio) no desenho

Nenhum texto visível ao usuário tem travessão, exceto o caractere longo usado como "valor vazio" em 5 pontos (todos no JS do desenho, linhas do arquivo):
1. Linha 1516: valor de "1ª resposta em" quando não há resposta (`resp = '[traço longo]'`) e a linha 1524 "Última mensagem" quando não há mensagens.
2. Linha 1580: tabela de Conexão, "Número conectado" sem número mostra o traço longo.
3. Linha 1582: "Aceite dos termos" sem aceite mostra o traço longo.
4. Linha 1583: "Versão dos termos" sem aceite mostra o traço longo.
Substituir por "Não informado", "Sem resposta" ou "Ainda não" na implementação. O marcador `·` (ponto médio) e o `✓` do menu não são travessão. Nenhum travessão no CSS nem na marcação.
