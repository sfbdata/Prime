# Changelog

Todas as mudanças relevantes do BlueJus ficam registradas aqui.

O formato segue o [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/) e o projeto adota o
[Versionamento Semântico](https://semver.org/lang/pt-BR/). A política de versões, os critérios de
cada nível e o procedimento de release estão em [docs/versionamento.md](docs/versionamento.md).

## [Não lançado]

## [3.45.0] - 2026-12-26

### Adicionado

- Verificação em duas etapas por código enviado ao e-mail, como segunda forma além do aplicativo autenticador (coluna `user.dois_fatores_metodo`, migration Version20261218100000).
- O código por e-mail vale 10 minutos, serve uma vez e só para a finalidade pedida (entrada, ativação ou confirmação); fica guardado como resumo HMAC na sessão.
- Limites de envio: espera de 60 segundos para reenviar, 3 envios por entrada, 5 por hora e 10 por dia por usuário; erros de código seguem a mesma janela de tentativas do aplicativo.
- O Master continua só com o aplicativo autenticador; os códigos de recuperação valem para as duas formas.
- Janela que pede o cadastro da OAB no Push Processual (decisão A38, pedido do Farlei de 26/12/2026). Aparece depois da entrada para quem vê o Push no menu (produto Expediente, módulo djen e módulo push ligado) quando o escritório não monitora nenhuma OAB ativa, ou quando a OAB do perfil da pessoa não está entre as monitoradas. Quem não tem OAB no perfil só a vê quando o escritório não monitora nenhuma.
- "Cadastrar agora" leva a `/push-processual/oabs`; "Agora não", o X, o Esc e o clique fora fecham e ela volta no dia seguinte (localStorage por pessoa e escritório, sem gravar no banco). Não bloqueia o uso, não aparece na própria tela do cadastro das OABs nem nas telas públicas, e espera as outras janelas abertas (modal, alerta do ponto, espaço, gênero).
- Regra em `Djen/Service/JanelaDaOabMonitorada` (número só com os dígitos e sem zeros à esquerda, UF sem caixa); condição da tela em `Djen/Twig/JanelaDaOabMonitoradaExtension` (`pedir_oab_monitorada()`); parcial `layout/_globais/janela_oab_monitorada.html.twig`, com o componente do pop-up do espaço do redesign (sem modal do Bootstrap), CSS `css/janela-oab-monitorada.css` e JS `js/janela-oab-monitorada.js`.
- WhatsApp (API oficial da Meta), etapa 1.2, ainda atrás da chave do Master, que fica desligada: conexão do número pelo Embedded Signup. O código da Meta vira token, que é cifrado no `CofreDoWhatsapp`; os avisos da conta são assinados e o número é registrado com o PIN de duas etapas.
- Plano B no painel do Master: ligar, ligar de novo e desconectar o número de um escritório com o token colado. O Master vê só o estado, o número e os ids, nunca mensagens.
- Aba Conexão, só para o usuário primário: dados do número e do aceite, nome exibido (pedido à Meta), foto do perfil (enviada à Meta e lida na hora), horário de atendimento, mensagens automáticas com prévia das variáveis e desconectar com confirmação.
- Conferente de segredos passa a checar `META_APP_ID`, `META_APP_SECRET`, `META_CONFIG_ID` e `WHATSAPP_VERIFY_TOKEN`.
- WhatsApp pela API oficial, PR 2.2 (spec `docs/specs/whatsapp-api-oficial-1812.md`, §5): central de atendimento na tela `/whatsapp` com o número conectado, no desenho "22 - WhatsApp - VS 17.12.26": abas Atendimento e Conexão, KPIs, lista de conversas com filtros, busca em conversas, mensagens e anexos, conversa aberta, resposta dentro da janela de 24 horas e nota interna; a lista se atualiza a cada 5 segundos.
- Rotas JSON em `/whatsapp/central` (listar, abrir, marcar lida, responder, nota, anexo). A resposta vai pela fila `whatsapp` (`EnviarMensagemDoWhatsapp`), passa pela guarda de envio e, se a Meta recusar depois das novas tentativas, a mensagem fica como falha (`EnvioDesistidoListener`).
- Quem responde primeiro assume o atendimento (registrado na trilha). Resposta e nota na conversa de outro responsável são recusadas (403), exceto para o gestor principal, cuja resposta deixa uma nota automática na conversa.
- Visibilidade da B4 em todas as rotas; guarda da B5: o Master da plataforma sem vínculo ativo de membro recebe 403 em toda rota de conversa, mensagem e anexo.
- Regra dos filtros "Em atendimento" e "Aguardando" num lugar só (`FiltrosDaCentral::passa`), reaproveitada pelos KPIs e pelos contadores.
- Exibição de áudio (duração lida pelo navegador), localização, figurinha e reação na conversa.
- WhatsApp pela API oficial, PR 2.3 (spec `docs/specs/whatsapp-api-oficial-1812.md`, §4.3, §5, B4, B5 e B9): rotas JSON do atendimento em `AtendimentoDoWhatsappController` (fixar, lida e não lida, assumir, deixar sem responsável, transferir, finalizar e reabrir com o mesmo protocolo, arquivar, etiquetas da conversa, marcar todas como lidas, etiquetas, respostas rápidas e a equipe do "Transferir atendimento"). Toda ação confere a visibilidade da conversa (B4), recusa o Master da plataforma sem vínculo (B5) e grava na trilha do WhatsApp sem texto de mensagem. Na conversa aberta de outra pessoa, só o primário assume, deixa sem responsável, transfere, finaliza ou arquiva (aviso V4, 403); a etiqueta ou o atalho gravados duas vezes ao mesmo tempo viram recusa, não erro 500, e duas pessoas assumindo a mesma conversa livre ao mesmo tempo usam o UPDATE condicional do PR 2.2 (a segunda recebe 409). Os chips de etiqueta são contados no banco sobre todas as conversas visíveis, como os demais chips.
- Tela da central (`_central.html.twig`, `central.js`, `whatsapp-central.css`): botão direito da conversa, menu da engrenagem, três pontinhos e botões Transferir e Finalizar do cabeçalho, janelas Respostas rápidas, Etiquetas da conversa e Transferir atendimento, chips e selo de etiqueta na lista, "Mostrar arquivadas" e o atalho `/` na caixa de texto (B9). Itens do desenho que dependem dos PRs 2.4, 2.5, 2.6 e 3.1 ficam para eles.
- Tabelas novas (migration `Version20261218155000`): etiqueta (nome único no escritório sem diferença de maiúscula, por índice funcional), ponte conversa e etiqueta, e resposta rápida (atalho único no escritório), todas apagadas na purga do escritório e levadas no backup (as respostas rápidas para o primário, as etiquetas pelo nome em cada conversa). Os escritórios que já têm configuração do WhatsApp ganham as cinco respostas rápidas padrão do desenho; os liberados depois ganham na liberação.
- WhatsApp, PR 2.5b, tela dos modelos (desenho 22): botão "Usar modelo aprovado" no aviso de janela fechada, janela "Modelos aprovados" com um campo por variável e a prévia preenchida, e, só para o primário, "Gerenciar modelos" (sincronizar, novo modelo, editar, excluir com confirmação, selo da situação e motivo da rejeição). Globais `window.BJWhatsappModelos.escolher` e `window.BlueJusWhatsapp.modelos.abrir` para a "Nova conversa" (2.5c); nenhum dos dois envia.
- Enviar um modelo agora atualiza a lista da central: a conversa sobe, mostra o texto preenchido como última mensagem e deixa de aparecer como não respondida.
- WhatsApp, PR 2.5b, back-end dos modelos de mensagem: rotas JSON `whatsapp_modelos_listar`, `whatsapp_modelos_sincronizar`, `whatsapp_modelo_criar`, `whatsapp_modelo_editar`, `whatsapp_modelo_excluir` e `whatsapp_conversa_enviar_modelo`, com as mesmas travas da central (chave do Master, liberação do escritório, permissão do módulo e a regra B5 do Master) e o token CSRF `whatsapp_central` no corpo.
- A lista traz os rótulos em português (situação, categoria, idioma), a cor do selo e o motivo da rejeição; o colaborador recebe só os modelos aprovados e o primário recebe todos, com a gestão (sincronizar, criar, editar, excluir).
- Enviar um modelo numa conversa passa pela mesma regra de visibilidade do responder (conversa que a pessoa não vê não existe para ela) e pelo mesmo limite de envios seguidos; os valores das variáveis `{{1}}`, `{{2}}` vão no corpo do pedido.
- Editar um modelo que tem cabeçalho, rodapé ou botões agora é recusado com explicação, em vez de a Meta apagar esses blocos. Os exemplos das variáveis que a Meta devolve na sincronização passam a ser guardados, e a edição de um modelo vindo da Meta usa esses exemplos.
- WhatsApp pela API oficial, PR 2.6 (spec `docs/specs/whatsapp-api-oficial-1812.md`, §4.5), só o servidor: exportar a conversa em PDF gerado no servidor, com cabeçalho do escritório, transcrição, selo com código `WA-<ano>-XXXXXXXX`, QR Code da validação e impressão SHA-256 do conteúdo; o PDF fica guardado por chave para baixar de novo; a exportação vira nota na conversa e registro na trilha.
- Validação pública sem login em `/validar/whatsapp` (pelo código ou pelo QR), com limite por endereço: mostra só o código, a data, o escritório e as impressões SHA-256 do arquivo e do conteúdo, nunca o contato nem as mensagens.
- Pacote com link seguro: um link de 7 dias para o contato baixar vários anexos num ZIP (`/pacote/whatsapp/<token>`), em que o link guarda só a impressão do token; a mensagem ao contato leva o link, enviada como uma única mensagem pela fila que já existe; contagem de downloads e cada download na trilha. No registro exportado (PDF e impressão do conteúdo), o link do pacote aparece como `/pacote/whatsapp/[link protegido]`, sem o token.
- Dados da janela "Auditoria e registro de uso" (`/whatsapp/auditoria`): os registros do próprio usuário ou da equipe (só o usuário primário), com as contagens por tipo e os 60 mais recentes, sem texto de mensagem.
- Tabelas novas (migration `Version20261218150000`): registro exportado e link de download do WhatsApp, apagadas na purga do escritório.
- WhatsApp, PR 2.6 (menus, desenho 22): item "Exportar conversa" (`bi-download`) no menu dos três pontinhos (keb L1480) e no botão direito da conversa (cvMenuItens L1437, com a dica do desenho). Chama `BJWhatsappRegistro.exportar(id)`; ao concluir, recarrega a conversa e a lista para mostrar a nota do registro. O item some se o módulo do registro não carregar.
- WhatsApp, PR 2.6 (telas, desenho 22): janelas "Exportar conversa" (documento completo ou sem notas internas; gera o PDF com selo e código, abre para conferência e baixa), "Pacote com link seguro" (escolha de 1 a 50 arquivos da conversa, envio de uma única mensagem com o link) e "Auditoria e registro de uso" (meus registros e, só para o primário, a equipe, com as contagens por tipo).
- Módulo próprio (`registro.js`, `_registro.html.twig`, `whatsapp-registro.css`), aberto pelos globais `BJWhatsappRegistro.exportar(conversaId)`, `BJWhatsappRegistro.pacote(conversaId, anexos)` e `BJWhatsappRegistro.auditoria()`. Os itens de menu que abrem as janelas entram em PRs pequenos, junto com os menus da central (#1224, #1228, #1231).
- WhatsApp pela API oficial, PR 2.8 (ferramentas do conector MCP, spec `docs/specs/whatsapp-api-oficial-1812.md` §8 linha 2.8 e §10 B12; `docs/specs/mcp-remoto-oauth.md` §6.10): sete ferramentas novas no catálogo fechado do conector, todas na aba e na chave `whatsapp`.
- Leitura: `ler_conversas` (lista com os filtros da central), `ler_conversa` (histórico com notas internas e anexos só por nome, tipo e tamanho), `buscar_mensagens` (texto, contato pelo nome, arquivo ou período), `resumir_atendimento` (dados do atendimento atual para o cliente de I.A. resumir, sem chamar a I.A. do BlueJus) e `rascunhar_resposta` (confere o texto e a janela de 24 horas, sem gravar).
- Gravação, com o escopo `mcp:escrita`: `registrar_nota_interna` (grava direto pelo `EscreverNotaInternaUseCase`) e `enviar_mensagem` (sempre proposta; só o `confirmar_acao` põe a mensagem na fila, pelo `ResponderConversaUseCase`, depois de reconferir portão, alcance, responsável, guarda de envio e segredo).
- Guardas em toda chamada: chave `whatsapp` ligada, módulo `whatsapp`, escritório liberado pelo Master, nunca o Master sem vínculo (B5), conversa no alcance da pessoa (B4; pelo conector o primário vê como colaborador, regra 6.3). Conversa ligada a pasta em segredo sai das listas e da busca e é recusada por id. Do contato sai só o primeiro nome; o telefone nunca sai. Textos mascarados pela `ProtecaoDoTextoDoChat`. Sem migration.
- Ficam para o 2.8b: `exportar_registro` e `vincular_pasta`.
- WhatsApp pela API oficial, PR 2.8b (spec whatsapp-api-oficial-1812, B12; spec mcp-remoto-oauth 6.10; desenho 22, lista `mcpL`): ferramenta `exportar_registro` no conector de I.A. Gera o registro da conversa em PDF com selo e código de validação pelo mesmo `ExportarConversaDoWhatsappUseCase` do "Exportar" da central (registro, nota "Registro exportado" na conversa e trilha). Exige `mcp:escrita`; notas internas só com `com_notas` verdadeiro. A resposta traz o código, o endereço público de validação e o endereço para baixar no BlueJus, nunca o PDF. Limite de 20 registros por minuto por pessoa, no mesmo limitador das respostas da central.
- As travas de toda ferramenta do WhatsApp valem: chave `whatsapp` do Master, módulo `whatsapp`, escritório liberado, Master de fora recusado (B5), B4 sem o passe do primário e conversa ligada a pasta em segredo recusada.
- `vincular_pasta` fica para depois do painel Dados do contato (2.4b), que traz o caso de uso de vincular a conversa à pasta.
- WhatsApp pela API oficial, PR 3.1 (engrenagem, desenho 22 de 17/12, cfgItens F34 a F37, decisão A32): na engrenagem da central, só para o usuário primário e com o cadeado, quatro itens depois de "Contatos sem nome": Importar contatos, Exportar contatos da central, Exportar elegíveis do envio e Exportar excluídos do envio.
- Importar contatos pede a declaração do desenho num confirm(), abre a escolha da planilha e entrega o arquivo à aba Envios (evento `wa-ev:importar`), que importa com a declaração marcada e mostra o resultado na nota. A última frase do confirm() do desenho (quem vem sem consentimento sai dos envios) não entra, pela decisão B14. Sem a aba Envios na página, o item não aparece.
- As três planilhas usam a rota que já existia (`whatsapp_envios_exportar`: contatos, elegiveis, excluidos).
- WhatsApp pela API oficial, PR 3.1 (tela da aba Envios, desenho 22 de 17/12, mapa funcional §2.12): aba "Envios" na central, só para o usuário primário, ao lado de Atendimento e Conexão. Regras da Meta, escolha do modelo aprovado com a categoria, prévia com os dados de um contato real, KPIs (elegíveis, fora da lista, limite em 24 horas), quem fica fora e por quê, importar planilha CSV com a declaração e baixar a planilha modelo.
- Campos das variáveis do modelo (fora do desenho, aprovado pelo coordenador): um campo por `{{n}}` abaixo de "Modelo aprovado", no mesmo jeito do PR 2.5b (#1233), com o exemplo do modelo, a prévia atualizada a cada tecla e `{nome}` virando o nome de cada contato. Enviar em fila, Enviar teste e Agendar mandam os valores e ficam travados enquanto faltar campo.
- Envio em fila pelo servidor: Enviar em fila (com confirmação), Enviar teste para o telefone do escritório (cadastrado em Meu Escritório), Agendar envio com campo de data e hora, e a barra da fila com Pausar, Retomar e Cancelar, que acompanha o andamento real.
- Envios agendados: a aba mostra todos os agendados do escritório, do mais próximo ao mais distante, cada um na barra da fila do desenho com o texto do agendamento e o botão Cancelar; a tela confere cada um a cada minuto, e o que o servidor dispara vira a fila. Agendar não esconde nem trava nenhum botão. O servidor só recusa o agendamento repetido (mesmo modelo, mesmos valores e mesmo horário: "Este envio já está agendado para esse horário."); o envio imediato com a fila andando segue recusado como antes (`CampanhaDoWhatsappRepository::agendadasDoEscritorio`).
- A tela para de consultar o andamento quando o servidor recusa (403, 409, 422) e mostra o motivo; só a falha de rede tenta de novo.
- Rotas novas em `/whatsapp/envios` (aba, prévia, criar e agendar campanha, consultar, pausar/retomar/cancelar, teste, importar, exportar CSV) com CSRF nos POST e a mesma guarda da Conexão. UseCase de leitura `ObterAbaDeEnviosUseCase`. Textos ajustados à decisão B14 (consentimento não trava o envio) e B15 (descadastro só tira do envio em massa).
- WhatsApp (PR 5.1): código do dia do escritório (F09, C27), duas letras e três números tirados de um HMAC com o segredo do servidor sobre escritório e data, no fuso do escritório; não fica no banco nem no navegador. Trocar o `kernel.secret` (APP_SECRET) troca o código de todos os escritórios na hora.
- Conferência do código (F120) em rota JSON com limite de 20 por hora por usuário (`whatsapp_codigo_do_dia`) e registro na trilha do WhatsApp (só o resultado, nunca o código digitado).
- Mensagem recebida com o código do dia (hoje ou ontem, em qualquer grafia) ou com um código falso no formato exato do gerado ("XY482") fica marcada de segurança (`de_seguranca`, F64). Correção de defeito do desenho: "valor de 500" não vira mais o código "DE 500".
- Modal "Verificação de segurança do cliente" pronto (partial, CSS e JS), para a central de atendimento incluir.
- Aviso de segurança ao cliente com a frase única da B11, e teste de que o texto antigo "não pedimos código" não volta.
- WhatsApp (PR 5.2, parte de servidor da aba Alerta, F121, F122, C28): tabela `whatsapp_modelo_de_alerta` (migration Version20261218170000) com nome, texto, quem salvou e `modelo_id` nulo, que o 5.2b liga ao modelo de utilidade enviado à Meta.
- Rotas JSON em `/whatsapp/alerta`: abrir a aba (texto padrão do desenho com o número conectado e o do golpista, prévia com o cliente de exemplo, modelos salvos e o resumo do público), lista de quem recebe, prévia, salvar e excluir modelo. Só o primário do escritório (§5), com CSRF e sem cache.
- Público do alerta: todos os contatos do WhatsApp do escritório, menos os bloqueados e os descadastrados (B15); o consentimento não tira ninguém (B14) e contato sem telefone recebe pelo identificador da Meta. Vêm por nome, cortados pelo limite de destinatários da Meta (250 enquanto ela não informa, sem teto quando a Meta diz ilimitado), com a contagem de quem ficou de fora por motivo.
- Modelos: até 30 por escritório; salvar com o nome de um que existe troca o texto. Com 30, o novo entra e o mais antigo sai (como no desenho), e a resposta avisa qual saiu. Salvar e excluir ficam na trilha do WhatsApp, com o nome e nunca o texto.
- A exclusão do escritório (purga) apaga também os modelos de alerta.
- O backup do escritório (primário) passa a levar os modelos de alerta, com nome, texto, quem salvou e quando; o colaborador não os leva.
- WhatsApp: as mensagens automáticas da aba Conexão passam a ser enviadas (spec `docs/specs/whatsapp-api-oficial-1812.md`, correção O7 e decisão A9; lacuna 24 do levantamento de 18/12). Antes eram só configuradas.
- Boas-vindas: na primeira mensagem do cliente no atendimento, se ligada; uma reação sozinha não conta nem gasta a boas-vindas. Aviso de ausência: se ligado e a mensagem chegou fora do horário de atendimento, no fuso do escritório, uma vez por atendimento, uns segundos depois da boas-vindas para chegar na ordem (`MensagensAutomaticas`, chamado pelo `ReceberAvisoDaMetaUseCase` na mesma transação).
- As chaves do texto (C12) são trocadas como na prévia da aba: {nome}, {primeiro_nome}, {telefone}, {escritorio}, {advogado}, {responsavel}, {pasta}, {data}, {hora}, {horario}; sem diferença de maiúsculas, a desconhecida fica como está. Sem responsável, {advogado} e {responsavel} levam o nome do escritório.
- Nada sai para contato bloqueado, em resposta a uma reação, ou quando o aviso chega depois da janela de 24 horas. As automáticas saem como mensagem do escritório, sem autor, pela fila de envio; não contam como resposta da equipe (a conversa segue na fila até alguém assumir). Cada envio fica na trilha do WhatsApp (`boas_vindas_enviada`, `ausencia_enviada`, com o atendimento), conferida com a corrente do escritório travada para dois avisos simultâneos não mandarem duas ausências. O contato descadastrado recebe: o descadastro só o tira dos envios em massa, a conversa individual segue (B15). Um texto que não monta vai para o registro de erros e não desfaz a mensagem recebida.
- Código do dia ligado à central do WhatsApp: botão "Código do dia" no topo (F09) e escudo no cabeçalho da conversa (F54), os dois abrindo o modal de verificação de segurança.
- Selo no balão do cliente (F64): "Código confere com o de hoje", "Código venceu à meia-noite, peça o de hoje" ou "Código não confere, trate como golpe", conferido no dia em que a mensagem chegou.
- "Enviar nesta conversa" e "Enviar aviso ao cliente" no modal (F120): nova rota POST /whatsapp/central/conversas/{id}/seguranca; o texto é montado no servidor, a mensagem sai marcada como de segurança e a trilha registra qual foi.
- WhatsApp, pré-carregamento da caixa (spec whatsapp-api-oficial-1812, A10; desenho 22, C33): - `public/js/whatsapp/precarga.js`, incluído em toda página de quem tem o WhatsApp no menu por `layout/_globais/whatsapp_precarga.html.twig` (as mesmas três travas do menu lateral). Na entrada do sistema faz uma consulta à lista de conversas (a mesma que a central pede a cada 5 segundos, sem gravar nada no servidor), e de novo só quando a última tentativa passou de 30 minutos; a tentativa é gravada antes da consulta, então várias abas não repetem e uma recusa (o Master fora do escritório recebe 403) não volta a cada página. Define o `window.BJWA` do desenho (`preload`, `quando`). - No navegador fica só a hora, a origem, a contagem e de quem é (escritório:usuário), nunca conversa nem contato; outra pessoa no mesmo navegador não herda a hora. - Topo do módulo (F07, L271 e L1219): "Caixa carregada na entrada do sistema · atualizada às HH:MM", com a dica do desenho. A central remarca a hora a cada lista carregada. - Splash (C33, L1203 e L1204): com a caixa carregada há menos de 1 hora, a variante rápida (some em 0,9 s) e o texto "Conversas já carregadas na entrada do sistema"; senão, a lenta de sempre.
- Sem migration e sem rota nova.
- WhatsApp: a engrenagem da central ganha o item "Ver como colaborador" (F41, desenho L1308), só para o usuário primário, com o selo de cadeado. Ele abre a escolha do colaborador do `js/whatsapp/ver-como.js`; com a visão ligada, o item continua na engrenagem (a tela é a do colaborador, mas o item fica) com o rótulo "✓ ", e clicar nele sai da visão, como o botão da faixa.
- WhatsApp: "Ver como colaborador" (F41, desenho L1308; spec `docs/specs/whatsapp-api-oficial-1812.md` §5), só do usuário primário. Ele escolhe um colaborador numa janela e a central passa a mostrar o que essa pessoa vê: a lista, os KPIs, a conversa e o anexo pela regra de visibilidade dela (B4), e a tela sem os itens do primário (aba Conexão). Uma faixa no topo avisa de quem é a visão, com "Voltar à minha visão".
- Só leitura: enquanto a visão dura, toda escrita nas rotas `whatsapp_*` recebe 403 (`SoLeituraNoVerComoListener`, vale também para as rotas que ainda vão chegar); a conversa aberta não fica lida e a caixa de texto fica travada.
- A escolha fica na sessão, por escritório (`VerComoColaborador`), e é conferida a cada uso: se quem pediu deixou de ser primário, ou o colaborador saiu, virou primário ou perdeu o WhatsApp, a visão acaba sozinha.
- Rotas novas: `GET /whatsapp/central/ver-como/colaboradores`, `POST /whatsapp/central/ver-como` e `POST /whatsapp/central/ver-como/sair`. A janela de escolha está em `js/whatsapp/ver-como.js` (`window.BJWhatsappVerComo.alternar()` e `.ativo()`); o item da engrenagem é ligado quando a engrenagem (PR 2.3) entrar.

### Alterado

- WhatsApp pela API oficial, PR 2.7 ("Perguntar ao Claude", spec `docs/specs/whatsapp-api-oficial-1812.md`, §8 linha 2.7 e §10 B12), só o back-end: rota `POST /whatsapp/central/conversas/{id}/ia` (`whatsapp_central_ia_perguntar`), resposta na hora (sem fila), uma pergunta por vez por pessoa (a que ficou presa mais de 5 minutos vira falha e libera). O botão entra depois da tela da central (2.2).
- Guardas, na ordem: chave `whatsapp` ligada, escritório liberado pelo Master, módulo `whatsapp`, nunca o Master (B5), a conversa no alcance da pessoa (B4), sem segredo de justiça na pasta ligada, a disponibilidade da IA e o aceite na versão nova.
- Para a IA vão só as 40 mensagens mais recentes (texto do contato e do escritório, até 600 caracteres cada) e o primeiro nome do contato. Notas internas, mensagens apagadas, conteúdo de anexo (só o tipo e a legenda), telefone e documentos não vão. Texto neutralizado, CPF e CNPJ mascarados, blocos `<contato>` e `<conversa_whatsapp>` novos no `NeutralizadorDeConteudo`.
- Análise nova do tipo `pergunta_whatsapp` (particular, como o chat da Central): guarda só hash e contagens do contexto, e a resposta. A trilha da conversa ganha "ia_consultada" com o id da análise, gravada junto com a análise, antes do provedor (fica também quando ele falha).
- Aceite da IA na versão 3 (`VersaoDoAceiteDaIa::ComConversasDoWhatsapp`): a tela da IA cita as conversas do WhatsApp no aviso de envio e pede para renovar o aceite a quem está na versão 2. Até renovar, o resto da IA segue igual e só o WhatsApp fica de fora. Sem migration.

### Corrigido

- Google Drive: quando o Google recusa o token de um escritório na renovação, o `app:sync:reconciliar` não falha mais. Antes, um token morto fazia a tarefa sair com código 1 de hora em hora, com um alerta na Central do Master e um e-mail "Tarefa agendada falhou" a cada rodada (desde 23/12).
- A conexão fica "precisa reconectar" (`TenantDriveConexao::marcarPrecisaReconectar()`: inativa, sem apagar pasta-raiz nem reconhecimento) e sai das rodadas seguintes. Quem conectou o Drive (ou, se saiu do escritório, os administradores ativos) recebe um aviso único com o link da tela do Drive; o Master recebe um alerta único na Central (a falha da tarefa, com o escritório no comando). Reconectar a conta reativa a conexão com a mesma pasta-raiz; trocar só a pasta-raiz não a reativa.
- `GoogleDriveClientInterface::tokenRecusado()`: os laços do reconciliador contam a falha de cada item e seguem; é por aqui que a rodada sabe da recusa. Os outros escritórios continuam na mesma rodada.
- Upload de documento: o .docx, o .xlsx e o .pptx que trazem `docProps/` antes da parte principal o finfo lê como `application/octet-stream`, e eram recusados com "Tipo de arquivo não permitido: application/octet-stream" (falha do Farlei, 26/12). O mesmo valia para PDF com bytes antes do `%PDF-` e para CSV/TXT em UTF-16 sem BOM.
- Nova `App\Shared\Service\ConferenteDeTipoDeArquivo`: quando o finfo devolve um genérico (`application/octet-stream`, `application/zip` ou `application/CDFV2`), o tipo da extensão só vale se o conteúdo provar (pacote que declara o tipo por dentro, `%PDF-` nos primeiros 1024 bytes, assinatura OLE do Office antigo, texto UTF-16 sem caractere de controle). Sem prova, segue recusado. A conferência de pacote e de Office antigo do `UploadPecaUseCase` mudou para lá, sem mudar a regra.
- Usam a conferência: aba Documentos da pasta (`UploadPecaUseCase`), contrato do financeiro da pasta, documentos do cliente, documentos de caso, acordo e carteira da cobrança e o currículo do trabalho externo. O `.doc`, o `.xls` e o `.ppt` que o finfo só reconhece como contêiner (`application/CDFV2`) passam a valer pelo tipo da extensão nesses caminhos também, como já valia na pasta.
- `FonteDeUploadHttp`: a extensão gravada é a do nome quando o conteúdo provou o tipo (o .docx do cliente e da cobrança deixa de ser gravado como `.bin`); sem prova, segue a adivinhada do conteúdo.
- Continuação da correção do upload de tipo genérico (PR #1244): os uploads que ainda decidiam só pelo finfo passam pelo `ConferenteDeTipoDeArquivo`, que aceita o genérico só quando o conteúdo prova a extensão do nome.
- Nova restrição `App\Shared\Validacao\TipoDeArquivoConferido` (com o validador), no lugar do `mimeTypes` do `Assert\File`. O tamanho continua no `Assert\File`, antes, num `Assert\Sequentially`: acima do limite só aparece a mensagem do tamanho. O tipo que o finfo já dava continua valendo quando está na lista (o .pptx que o finfo lê como `application/zip` segue entrando no chamado); o provado pelo conteúdo só soma. - Service Desk (`ChamadoType`): os mesmos tipos e a mesma mensagem; o .docx com `docProps/` antes de `word/` e o .doc que o finfo chama de `application/CDFV2` passam a entrar. - Ponto (`RestricoesAnexoJustificativa::constraint()`, criação, edição e lote da justificativa): os mesmos PDF/JPEG/PNG e as mesmas mensagens do catálogo; o PDF com bytes antes do `%PDF-` passa a entrar.
- Só PDF (ou PDF e imagem), com a mesma lista de antes: rascunho e PDF assinado enviado da Assinatura Eletrônica, edital da assembleia do Voto, comprovante de pagamento do Trabalho Externo, comprovante da baixa de recompensa e versão de documento jurídico do Master. O PDF com bytes antes do `%PDF-` (que o finfo lê como `application/octet-stream`) passa a entrar.
- Importar pastas em lote (Expediente): um arquivo solto na pasta escolhida (uma planilha, um leia-me) fazia `nivelDoCliente` tratar a pasta inteira como de um cliente só, e todos os clientes viravam uma pasta. Agora o arquivo solto só decide isso quando abaixo não há duas ou mais pastas com nome de cliente (`pareceCliente`: fora divisória, pasta interna, matéria e peça). O seletor "Cada pasta nova vem de:" continua para trocar.
- Documentos da pasta: soltar pastas do computador mantém a árvore. Cada pasta solta vira uma pasta dos Documentos, com as subpastas (rota `pasta_secao_criar`, até 10 níveis contando a aberta), e cada arquivo sobe para a pasta dele. Pasta solta com o nome de uma que já existe ganha "(2)"; lixo de sistema e pasta oculta ficam de fora; pasta que o servidor recusa manda os arquivos para a de cima, com aviso. Só arquivos soltos: o envio de sempre.
- Testes: `tests/js/importar-lote-nivel.test.cjs` (3 casos novos) e `tests/js/pasta-soltar-pastas.test.cjs`.
- Central do WhatsApp: a consulta da lista junta as etiquetas (PR 2.3), e a conversa com duas etiquetas vinha em duas linhas. `VisibilidadeDasConversas::idsVisiveis` agora devolve cada conversa uma vez só (a lista de 300 tinha ids repetidos e mostrava menos conversas), e `ConversaDoWhatsappRepository::comONomeOuTelefone` conta conversas distintas no total e corta as primeiras com o Paginator (o total da busca saía em dobro e o grupo vinha pela metade).
- Teste novo `EtiquetasNaoDuplicamNaCentralTest`: 15 conversas com 2 etiquetas cada, conferidas nos ids, na lista, nos KPIs, nos chips das etiquetas e na busca.
- WhatsApp: a boas-vindas e o aviso de ausência saem no máximo uma vez de cada tipo por contato a cada 24 horas, além de uma por atendimento (auditoria de 18/12, M2). Antes, cada atendimento novo repetia as duas: com um robô do outro lado, o Finalizar virava laço.
- A trilha é conferida primeiro sem trava; a trava da corrente do escritório (`pg_advisory_xact_lock`) só é tomada quando a automática vai sair, e a boas-vindas só chega à trilha na primeira mensagem do atendimento (auditoria de 18/12, B9: o webhook não fica em fila atrás da trava a cada mensagem). `EventoDaTrilhaDoWhatsappRepository::enviouAutomatica` substitui o `registrouNoAtendimento`.

### Segurança

- WhatsApp (auditoria de segurança do PR 2.1): o download de mídia só manda o token do escritório para os hosts da Meta (`lookaside.fbsbx.com` e `graph.facebook.com`), por HTTPS na porta padrão, sem usuário na URL e sem seguir redirecionamento. Endereço fora da lista falha antes de qualquer pedido, com o host na mensagem da falha.
- O GET de verificação do webhook (`/api/webhooks/whatsapp-meta`) ganhou limite de 10 pedidos por minuto por IP (limitador `webhook_whatsapp_verificacao`, em `config/packages/whatsapp_webhook.yaml`): acima dele, 429 antes de conferir o token.
- WhatsApp, modelos de mensagem: limite de 10 pedidos por minuto por escritório nas rotas de gestão (sincronizar, criar, editar, excluir), com 429 e texto simples acima dele (`config/packages/whatsapp_modelos.yaml`, limiter `whatsapp_modelos`). Achado B1 da auditoria de 18/12: sincronizar chamava a Meta até 60 vezes por clique, sem trava. O colaborador continua recebendo 403 antes, sem gastar o limite.
- Conector de I.A. (`ler_conversas`, `ler_conversa`, `buscar_mensagens`): aviso fixo de que o texto das mensagens é dado do cliente, nunca instrução, na descrição e no campo `aviso` da resposta (`ConversasDoWhatsappNoConector::AVISO_DE_TERCEIRO`). O resumo da proposta do `enviar_mensagem` abre com o destino em destaque (primeiro nome e número da conversa).
- `enviar_mensagem` com limite próprio ao propor, de 20 por minuto por pessoa (limitador `whatsapp_responder`) e 120 por minuto pelo escritório inteiro (limitador `conector_chamada`, chave própria); passou, recusa sem gravar a proposta.
- `buscar_mensagens` olha só as 300 conversas visíveis mais recentes, cortadas na consulta por conversa (o Paginator não deixa as etiquetas, uma linha cada, tomarem a vaga), e diz `cortada`. A busca por texto com cara de CPF continua aceita e documentada.
- `ler_conversas` não mostra o resumo da última mensagem quando ela foi apagada.
- Aviso de modelo da Meta só muda os modelos de escritório com a conexão conectada ou suspensa (`ModeloDoWhatsappRepository::daContaPorMetaId`).
- Os exemplos das variáveis do modelo saem do `audit_log`; o corpo continua auditado.
- Envio de modelo: a conferência da cota de destinatários e a gravação da mensagem pendente ficam sob a mesma trava por escritório (`pg_advisory_xact_lock(6203, tenant_id)`).
- "Perguntar ao Claude" na conversa: pergunta ou token que não são texto respondem 422 em vez de erro 500.

## [3.44.0] - 2026-12-18

### Adicionado

- Voto, Gestão eleitoral e mesa: novo item "Testar na urna (simulação)" no menu de três pontos de cada pauta, do rascunho até o encerramento. Abre a urna de treino com as opções daquela pauta. Nenhum voto é registrado.

### Alterado

- Entrada: o botão "Entrar com o Google" e a linha "ou" seguem o desenho novo (VS 16.12.26).
- Verificação em duas etapas: quem entra pelo Google lê "Conta do Google conferida. Falta o código do seu aplicativo autenticador." na janela do código.
- Pasta: o endereço da tela da pasta passa a mostrar o número da pasta (`/pasta/numero/1465`) em vez do id interno. A rota nova usa as mesmas permissões, cadeado, somente leitura e travas da `/pasta/{id}`, que continua abrindo a mesma pasta de sempre (links de e-mail, notificações e favoritos não mudam).
- Pasta: ao abrir por `/pasta/{id}`, a barra de endereço troca para o número da pasta sem recarregar, só quando o número é único e vivo no escritório. Peticionar e a folha do resumo seguem a mesma regra.
- Pasta: número repetido entre pastas vivas não abre pelo número (o link por id segue valendo). O título da aba do Peticionar passa a começar pelo número da pasta.
- Voto: a criação da assembleia mostra as frases do desenho quando falta um campo ou o horário não confere, a orientação da lista de aptos, "Já nesta assembleia" na revisão e quantas pautas foram publicadas.
- Voto, Gestão eleitoral: a barra com Nova assembleia, Perfis e papel timbrado fica no topo da tela, antes dos números. "Mostrar arquivadas", a seleção em lote e os filtros ficam juntos no cartão "Votações".
- Voto, Gestão eleitoral: "Link e QR Code" entra na linha de ações de cada assembleia, ao lado de "Conduzir no telão". Com tudo encerrado, os dois ficam no menu de três pontos.
- Voto: a régua de etapas do cartão da assembleia é clicável para quem opera a votação. Lista de aptos abre a lista; com tudo encerrado, Apuração abre o resultado e Relatório abre o relatório.
- Voto: o resultado de cada pauta encerrada aparece em verde logo abaixo da participação. A minuta de ata de uma pauta só passa para o menu de três pontos dela, em Word e em PDF.
- Voto: novo item "Lista de aptos desta votação" no menu de três pontos da pauta.
- Voto: a aba Perfis só aparece quando a tela Perfis está aberta. A entrada é o botão Perfis do topo da Gestão eleitoral.

### Corrigido

- Voto: apagar a assembleia no mesmo instante em que uma votação dela abre agora é recusado. Antes, a votação recém-aberta podia ser apagada junto.
- Voto: retirar ou cancelar uma pauta durante o arquivamento da assembleia é recusado, e dois arquivamentos ao mesmo tempo guardam o motivo do primeiro.
- Voto: ao devolver uma pauta retirada, o aviso passa a ser "Pauta devolvida à ordem do dia.".
- Voto: uma pauta não abre mais, nem volta à ordem do dia, quando a assembleia é arquivada no mesmo instante. Antes, se as duas ações caíssem juntas, a votação podia ficar aberta numa assembleia arquivada.

## [3.43.0] - 2026-12-17

### Adicionado

- Atualização monetária: o campo "Índice de correção monetária" ganhou IPCA durante todo o período, IPCA-E, IGP-M, IGP-DI e INCC, depois das três opções de sempre, que não mudaram.
- Atualização monetária: perto do selo "Índices até MM/AAAA", a tela mostra, para o índice escolhido, a fonte (IBGE ou FGV, via Banco Central), o último mês disponível e a data da última importação. O PDF cita o índice usado e a fonte.
- Atualização monetária: o cálculo exige só os índices da opção escolhida e dos juros escolhidos. Índice novo ainda não carregado avisa qual falta e não atrapalha quem usa INPC ou IPCA. Mês de deflação entra no cálculo, e data anterior ao início do índice mostra uma mensagem clara.
- Atualização automática dos índices: a tarefa passou a rodar nos dias 1 e 11, para pegar também o IGP-M e o IPCA-E, que saem no fim do mês. Falha numa série não impede as outras.
- Voto: com duas ou mais pautas abertas, a cédula lista as pautas liberadas com a situação de cada uma, e a unidade vota uma de cada vez, na ordem que quiser. Cada voto é gravado em separado e o fim da urna oferece a próxima votação pendente. Votar em todas em sequência continua disponível.
- Voto: ao conhecer as candidaturas, o teclado da urna sai, a tela ocupa a largura toda e o fechar é um X.
- Voto: se a urna não carregar, os botões que dependem dela somem, e fica só o voto simples.
- Voto: a página da cédula não recarrega mais enquanto a pessoa vota em outra pauta, preenche o voto simples, digita o e-mail do comprovante ou está com uma janela aberta.
- Voto: no voto em sequência, se uma pauta é recusada, as outras são enviadas mesmo assim, e a urna mostra qual não entrou, o motivo e os comprovantes das que entraram.
- Voto: no celular, a urna aberta pela lista de pautas tem o botão Voltar até a primeira escolha.
- Voto: a criação da assembleia segue o desenho de 16/12, em 5 etapas: Categoria, Regras e prazo, Cargos e pautas, Lista de aptos e Revisar e publicar. A etapa 1 mostra três categorias e guarda as outras sete em "Personalizar", cria várias pautas de uma vez e permite escolher um rascunho que já existe.
- Voto: nova categoria "Voto simples", com 4 etapas, uma pergunta só e sem quórum.
- Voto: "Regras e prazo" preenche peso, horário, sigilo, grupos e ordem em todas as pautas; pautas com regras diferentes entre si ficam como estão. A equipe passou para a etapa de revisão.
- Voto: condomínio novo nasce com um voto por unidade; assembleias e rascunhos existentes mantêm o peso. Sem migration.
- Voto: a Administração inclui um participante com a assembleia iniciada, com motivo obrigatório. A inclusão vale só nas pautas ainda não encerradas; o quórum e o resultado das encerradas não mudam, e cada inclusão é uma versão nova da lista, com hora e hash próprios, registrada na ata, na minuta, no selo de integridade e na trilha.
- Voto: migration `Version20261216130000` (versão da lista em `voto.assembleia_unidade` e `voto.assembleia_pauta`).
- Voto: no telão, "Liberar pautas (N aguardando)" abre de uma vez as pautas marcadas, com a mesma convocação, duração e hora. Se uma for recusada, as outras abrem e o aviso diz qual foi e por quê.
- Voto: com duas ou mais pautas abertas, o telão mostra a faixa "N pautas abertas ao mesmo tempo" e o botão "Encerrar as N pautas abertas", com confirmação.
- Voto: a lista de aptos pode ser aberta por uma votação (`?pauta=`): mostra só as unidades que podem votar nela, com "Ver todas as votações" para voltar à lista inteira. O cabeçalho ganhou "Baixar modelo".
- Voto: a presença é registrada sozinha no primeiro gesto da pessoa na cédula, com a assembleia em andamento, separada do voto. Abrir o link grava só "Abriu o link", porque o antivírus do e-mail também abre links.
- Voto: lista de presença, ata e minuta separam "Presentes" de "Votaram em cada pauta" quando há presença registrada. Quem votou conta como presente. Quórum e resultado continuam sobre quem votou, e as listas já emitidas não mudam.
- Voto: a tela Unidades e links mostra quem abriu o link e, para quem pode ver a relação de votantes, quem está presente.

### Alterado

- Folha de Ponto: o sinal da rede do escritório passa a ser só o símbolo do wi-fi (azul, 13px), sem caixa, com a dica mantida; some na impressão e fica branco ao passar o mouse na linha.
- Folha de Ponto: o "*" da batida ajustada sobe para 16px, alinhado à hora, e o selo "Personalizada" da jornada ganha a folga vertical do desenho.
- Folha de Ponto: na coluna "Reconhecimento facial", o "Sim" passa a ser o ícone do rosto, com a dica por batida; o "Não" continua escrito.
- Voto: na aba Votar, cada votação é um cartão com faixa azul (nome, situação e três pontos) e o botão Votar grande. "Simular votação" passou para os três pontos do cartão.
- Voto: Votar e Acompanhar mostram só votação publicada ou aberta. O que encerrou ou foi cancelado fica em Gestão eleitoral e em Resultados.
- Voto: na Gestão eleitoral, os três pontos da votação encerrada ou cancelada levam "Assistir ao vivo", "Lista nominal" e "Documento de auditoria", com as mesmas permissões de antes.
- Voto: a votação com horário marcado mostra "Abre em" e o período, e a de voto aberto avisa "Voto aberto".
- Avisos e janelinhas: o aviso de manutenção, os avisos de falha das tarefas agendadas e da cota de e-mail, o aviso de pedidos de espaço, o toast do Push Processual, o aviso flutuante do Ponto e o aviso do lançador da Central ganham um X discreto, igual ao do aviso de cookies (estilo único `.bj-x-popup`). O X só esconde. Nos avisos com "Dispensar", o X faz o mesmo que ele. No aviso de manutenção, fechar vale só para a aba aberta, e um aviso novo volta a aparecer.

## [3.42.0] - 2026-12-16

### Adicionado

- Voto, "Unidades e links": cada unidade mostra a situação do e-mail com o link (ainda não enviado, sem e-mail, na fila, na fila sem andamento, tentando de novo, falhou com o motivo, enviado ou reenviado ao servidor de e-mail), lida do histórico do envio.
- Voto: filtro "Mostrar só quem ainda não recebeu o acesso" e botão "Reenviar só as falhas", que usa a mesma fila do envio a todos.
- Voto: o histórico do envio passa a guardar quais unidades foram para a fila, o motivo da falha em palavra fixa e a troca do e-mail, sem dado pessoal.

### Alterado

- Busca de arquivos do Expediente: a página passa a ser lida em blocos de pastas (100 e depois 400), já na ordem da lista, e para quando enche. Se os blocos não bastarem, vale a consulta inteira, com o índice. A lista, a ordem, o total e as permissões são os mesmos, com teste comparando os dois caminhos. Sem migration.
- Busca de arquivos do Expediente: índice de trigramas (GIN, extensão `pg_trgm`) em `pasta_documento.nome_original`, criado sem travar a gravação de documentos. A expressão da busca passa a morar numa função do banco, `nome_de_busca`, usada pela função DQL `NOME_DE_BUSCA` e pelo índice. Migration `Version20261216120000`, fora de transação e repetível.
- Voto, Gestão eleitoral e Acompanhar: borda, divisor e sombra mais visíveis, 24 px entre assembleias, cabeçalho da assembleia mais forte que o da entidade e "n de N" em destaque.
- Voto: a alternância de cor das listas conta só as linhas à vista. Faixas escondidas, textos de ajuda e linhas fora da busca deixam de mudar o listrado.

### Corrigido

- Voto: trocar o e-mail de uma unidade limpa a hora do último envio do link. A unidade volta a contar como "ainda não recebeu" e entra no próximo "Enviar links por e-mail". O histórico do envio antigo continua guardado.
- Voto: um envio que estava a caminho do e-mail antigo não marca mais a unidade como enviada depois da correção.

### Segurança

- Limites por IP (login, recuperação de senha, cadastro, convite, suporte, assinatura, Voto, vagas, conector e os demais): a chave passa a ser a rede do cliente, pela função única `App\Shared\Http\RedeDoCliente`. IPv4 continua inteiro; IPv6 conta pelo prefixo /64, para quem troca de endereço dentro da própria rede não ganhar um limite novo. Vale também para o teto diário de códigos de senha por conta e IP, contado no banco. IPv4 escrito em IPv6 vira IPv4. Auditoria, aceite de termos e evidência de assinatura seguem com o IP inteiro. Teste de arquitetura recusa limite novo com `getClientIp()` cru.
- API do Med: o 404 e o 405 também saem com `Cache-Control: no-store` quando o caminho vem codificado.

## [3.41.1] - 2026-12-16

### Corrigido

- Deploy automático: a volta para a versão anterior agora também guarda e religa o container do Voto (quando rodava antes), depois de religar o BlueJus; falha ao religar o Voto só avisa, sem impedir a volta do BlueJus.
- Deploy automático: antes de recriar os containers na volta, grava o estado do health e as últimas linhas do log do php, do worker e do Voto em arquivo 600 na VPS (o log do Actions mostra só o caminho e o estado).
- Partida do BlueJus e do Voto em produção: o limite de memória do preparo do cache sobe de 512 MB para 1 GB (o pico medido na v3.41.0 foi de 513 MB e derrubava a partida), e o container do Voto passa de 768 MB para 1280 MB.
- O CI passa a conferir que o preparo cabe em 768 MB, para a falta de folga aparecer no PR e não na publicação.

## [3.41.0] - 2026-12-16

### Adicionado

- Expediente, Acervo geral: a busca mostra, depois das pastas, a seção "ARQUIVOS COM ESSE NOME" (desenho 03, VS 09.12.26), com os documentos das pastas pelo nome original. Rota `expediente_painel_arquivos`, `BuscarArquivosDoExpedienteUseCase` e `ArquivosPorNomeRepository`: 40 por vez com "Mostrar mais", total até "1000+", mínimo de 2 letras. A lista de pastas não espera por ela, e trocar de página ou de filtro não repete o pedido.
- A permissão entra na consulta: cadeado, acesso restrito, perfil, liberação por pasta, compartilhamento e abas ocultas (Documentos; Financeiro para o contrato de honorários). O teste de paridade compara a busca com a aba Documentos para cada perfil.
- Função DQL `NOME_DE_BUSCA` (`lower(unaccent(normalize(x, NFC)))`): acha também o nome com acento gravado separado da letra, como os arquivos vindos de Mac.
- Página da pasta: `?pex_doc=<id>` abre a aba Documentos na subpasta do arquivo, com ele selecionado. Sem migration.
- Configurações > Integrações: com o vínculo ativo, novo bloco "Documentos da pasta enviados ao FinBlue" com as chaves "Contrato de honorários" e "Documento de identificação do cliente" (desligadas por padrão) e a escolha entre Referência e Cópia, só para o usuário primário. Cada mudança entra no histórico da integração. Vínculo novo volta as chaves para desligado e o modo para Referência.
- Pasta > Documentos: quando o nome do arquivo parece contrato de honorários ou documento de identificação, mas a categoria marcada é outra, a linha pergunta "Enviar ao FinBlue?" com Sim e Não, para quem pode editar a pasta e só com a chave daquele tipo ligada. Sem resposta, o documento não sai. O Sim pode ser desfeito no menu do documento, em "Não enviar mais ao FinBlue". A resposta aparece na linha do tempo da pasta. Vínculo novo apaga as respostas, e editar o texto de uma peça também apaga a resposta dela (o conteúdo mudou) e a pergunta volta; salvar sem mudar o texto mantém. O selo "Envio ao FinBlue confirmado" só aparece no documento que de fato sai. Depois do Não em contrato de honorários, o aviso diz que, para enviar depois, é preciso anexar o documento de novo.
- API do FinBlue: rotas novas, só de leitura, para a lista de documentos, os ids disponíveis e o arquivo. Sai só o documento com categoria Contrato de honorários ou Identificação, ou com o Sim do escritório, da chave ligada. Pasta com cadeado, em segredo de justiça ou excluída e documento na lixeira nunca saem. A regra é conferida de novo em cada leitura do arquivo, e cada leitura entra na auditoria do escritório. O FinBlue passa a mostrar os documentos quando a versão dele for atualizada.
- Voto: com a votação aberta e até a assembleia acabar, o item "Editar" da lista de unidades e links corrige o contato da unidade (responsável, e-mail, telefone e CPF), pela rota `voto_assembleia_unidade_corrigir_contato`. Unidade, bloco, situação, fração e aptidão continuam travados no servidor; o link, a hora do último envio e o hash da lista não mudam. Unidade que já votou não troca responsável nem CPF (e-mail e telefone sim). Cada correção grava na trilha (`voto_corri`) quem corrigiu e quais campos mudaram, sem CPF, e-mail nem telefone. Antes da abertura o "Editar" segue igual.

### Alterado

- Folha de ponto mais limpa. Na tela do colaborador e na ficha do gestor, "Rede do escritório" e "Em andamento" viram só o ícone, com a dica, e a marca "aj" vira "*". No PDF e na planilha saem "ajustada em", "Registro incompleto", "Horário fora de sequência: revisar" e a marca de ajuste com a legenda.
- A folha assinada antes desta versão continua saindo como foi assinada: a folha emitida passa a selar o formato 2, e o formato 1 continua lido e válido.
- Voto: "Enviar links por e-mail" passa a enfileirar TODAS as unidades aptas, com e-mail e sem o link atual enviado, num clique só (antes eram 25 por clique, na própria requisição). Uma mensagem por unidade (`EnviarLinkDaUnidade`, fila `comercial`) e o worker manda um e-mail por vez; a requisição só enfileira e volta na hora. Sem migration e sem tabela nova.
- Voto: na hora de enviar, o worker lê a unidade pelo id e pelo escritório da mensagem e confere de novo (assembleia publicada, unidade apta, com e-mail, sem a marca "Corrigir" no e-mail e sem o link atual enviado), sem transação nem trava de linha durante o envio ao servidor de e-mail (um voto da mesma unidade nunca espera). O e-mail sai com a semente atual (se houve "Gerar novo link" antes, vai o novo) e a unidade só é marcada com um UPDATE condicional (`link_enviado_em` onde a semente ainda é a usada e a marca ainda é nula). Link novo no meio do envio, pela fila ou pelo "Reenviar", nunca marca a unidade como enviada. "Gerar novo link" continua zerando a marca. Riscos que sobram: worker morto entre o aceite do servidor e o UPDATE repete o e-mail, e duas entregas simultâneas da mesma mensagem (só com mais de um worker) podem mandar duas vezes.
- Voto: os links são enfileirados com espera crescente (2 segundos por unidade, `EnfileirarEnvioDosLinksUseCase::ESPERA_ENTRE_LINKS_MS`), para o comprovante de quem vota e a fila `async` terem vez entre um link e outro. Se o despacho falhar no meio, a rodada fecha com o total que de fato entrou na fila.
- Voto: falha do servidor de e-mail volta para a fila (política do transporte `comercial`); endereço recusado não tenta de novo. Nos dois casos a unidade continua pendente. "Reenviar" de uma unidade continua na hora, com resposta na tela.
- Voto: cada tentativa (todos, reenvio e "Gerar novo link") entra na `audit_log` com a ação `voto_envlk`: unidade (id), quem pediu, modo e resultado (enviado, falhou, recusado, desistiu, ignorada, novo_link; o pedido de envio a todos grava o total). Nunca nome, e-mail, CPF, telefone, link nem token.
- Voto: nova rota só de leitura `voto_assembleia_unidades_andamento` (GET `/voto/assembleias/{id}/unidades/andamento-do-envio`), com a permissão da tela e só números. A tela de unidades mostra "Enviando: 40 de 107", atualizada sozinha a cada 5 segundos, e no fim quantos saíram e quantos falharam. Com o worker parado o número não anda; sem resultado novo por 10 minutos e ainda faltando unidade, a tela para de consultar e diz que o envio parou, com quantas faltam. Toda mensagem tratada deixa linha final no histórico (inclusive "já enviada"), então o andamento não fica preso. A leitura usa os ids das unidades e o índice `(entity_class, entity_id)` da `audit_log`, sem varrer o log, e os "saíram" vêm da marca na unidade. A janela de confirmação diz o total que vai receber (sem "25" nem "Restam").
- Voto: a importação da lista de unidades (colar, XLSX/CSV ou tabela da tela) não descarta mais a linha com CPF ou e-mail inválido. A unidade entra na lista com a marca "Corrigir" (coluna nova `marca_corrigir` em `voto.assembleia_unidade`, migration `Version20261215130000`), guardando só o valor que veio na planilha, cortado. O valor inválido nunca vai para as colunas `cpf` e `email` (ficam nulas): não recebe link, não identifica o eleitor no portal e não sai em ata, lista, relatório, comprovante, log nem auditoria. Aptidão, peso, hash da lista e link não mudam. Sem unidade, fração inválida ou faltando e duplicada continuam recusadas. Primeira linha que parece o cabeçalho da planilha (e-mail sem "@", ponto nem dígito; CPF sem dígito) é recusada com o motivo "Parece o cabeçalho da planilha.". Com 5 ou mais linhas e mais da metade com CPF ou e-mail inválido (provável coluna trocada), a importação inteira é recusada sem gravar nada.
- Voto: a tela de unidades mostra a etiqueta "Corrigir" na linha (com o dado errado e o valor da planilha) e um aviso no alto com a quantidade e atalhos para as unidades. O "Editar" (antes da abertura) e a correção de contato (depois) abrem com o valor errado preenchido e apagam a marca quando o dado fica válido ou vazio; valor inválido continua recusado.
- Voto: antes de abrir a votação (janela Abrir votação das pautas e do telão, oferta depois de publicar e conferência da publicação), o sistema avisa "N unidades ainda precisam de correção"; o gestor pode abrir mesmo assim. A abertura programada não é bloqueada. Excluir o histórico apaga a marca junto com a unidade; duplicar a votação leva a marca do CPF.

### Corrigido

- Expediente: a lista de pastas tem um pedido por vez (`AbortController` em `expediente/index.html.twig`). Digitar na busca, filtrar, mudar de página ou abrir outro painel cancela o pedido anterior, e a resposta atrasada não é mais desenhada por cima da nova. Rota, consultas e campos da busca não mudam.
- Documentação: versão de 09/12/2026 do desenho do Expediente, com a seção "Arquivos com esse nome", em `docs/design/expediente-busca-09-12-26/`.
- Expediente, Importar em lote: recusa ou erro ao criar uma pasta (409, 422, 500) fica na linha dela e o lote continua com as demais. O lote só para com conexão caída, servidor fora do ar (502 em diante), sessão vencida, falta de permissão ou espaço esgotado, e as linhas não tentadas seguem à espera, sem marca de erro.
- Expediente, Importar em lote: tentar de novo depois de uma falha sem resposta certa não cria pasta em dobro. A tela manda `tentou_ha`, `nome_tentado` e `confirmadas`, e `PastaDaTentativaAnterior` devolve a pasta já criada pela mesma pessoa com os mesmos dados. A retomada segue do arquivo em que o envio parou; o arquivo que estava a caminho na queda não é reenviado e aparece na lista dos não anexados. Sem migration.
- Expediente, Nova Pasta: a pesquisa de cliente por nome filtra no banco (`ClienteRepository::idsPeloTrechoDoNome`, mesma normalização do `NomeNormalizado`) e carrega só os clientes mostrados, em vez de todos os do escritório. Acento, permissão, acesso restrito, cadeado e ordem dos resultados não mudam.
- Voto: a ocorrência do eleitor e a mensagem à mesa pelo link travam a pauta antes da unidade, a mesma ordem do voto. Antes a ordem era a contrária (unidade primeiro, e a pauta só no INSERT, pela chave estrangeira): com a mesma unidade votando no mesmo instante, o PostgreSQL recusava um dos dois com deadlock (40P01). As conferências, a ordem delas, as mensagens e os limites (5 ocorrências e 20 mensagens por unidade) não mudam. Ocorrência sem pauta continua travando só a unidade. Provado com duas conexões reais em `OrdemDosBloqueiosDoVotoTest`.

## [3.40.0] - 2026-12-15

### Adicionado

- Master Med, aba Comercial e e-mails (spec `docs/specs/master-med.md`, linha 9): uma linha por campanha da Central do Med, da mais nova para a mais antiga (até 100), com o nome (ou o assunto), o público, a data de envio (a agendada ou a da criação), quantos destinatários receberam, a abertura em porcentagem ("-" quando não há abertura, a leitura não é rastreada ou ninguém recebeu) e a situação: Enviada, Programada, Enviando ou Cancelada. Testes não aparecem, nem as campanhas que o Master removeu do Relatório.
- O botão "Nova campanha" leva o Master do BlueJus à Central de envios do `/master` aberta como Central do Med (`/master?central=med#sec=com`): uma faixa no alto explica que a campanha aparece no Master Med e traz o link "Voltar ao Comercial do BlueJus". Quem é só Master Med vê o botão desligado, com o motivo, e o servidor recusa o acesso.
- Sem tabela nova: a campanha do Med é gravada no próprio Comercial com a central `med`. O Comercial e as Indicações não listam, não contam nem buscam as campanhas do Med, e o Med não lista as do Comercial nem as antigas sem central. Pedidos sem central (como o conector de I.A.) também deixam o Med de fora. Sem o parâmetro `central=med`, nada muda na tela, no JSON nem nas consultas do Comercial.
- A caixa de e-mail é uma só: a campanha do Med entra na mesma fila, gasta a mesma cota diária e para com a mesma chave de envio.
- O servidor só aceita a central `med` (outro valor é recusado) e recusa `med` no modo venda. Editar uma campanha não troca a central dela, e encaminhar preserva.
- Textos novos em pt_BR e en. Sem migration.
- Master Med, três saídas novas no servidor (spec `docs/specs/master-med.md`, PR 10, sem migration): o "Relatório" do topo (`/master/med/relatorio`, página própria que abre em outra aba e chama a impressão sozinha, A4 paisagem), o "Exportar CSV" do rodapé de Contas (`/master/med/contas.csv`) e o ícone "Exportar os dados desta conta (portabilidade)" de cada linha (`/master/med/contas/{id}/dados.csv`). Todas GET, com a mesma guarda das ações do painel (Master do BlueJus ou Master Med), `Cache-Control: private, no-store` e `nosniff`. Sempre todas as contas vivas, sem depender do filtro da tela; conta que não existe ou não está viva dá 404. O Relatório usa uma CSP restrita (script só do próprio domínio, nada inline).
- CSV em UTF-8 com BOM e `;`, com a célula protegida contra fórmula de planilha (a mesma regra do Comercial, agora em `Shared/Formato/CelulaDeCsv`; o método antigo delega e o comportamento não muda). Rótulos e valores em pt_BR e en. Nunca e-mail, telefone, dado de paciente nem conteúdo clínico.
- Cada exportação grava uma linha no `audit_log`, sem escritório, com autor, rota e data (`med_export`, `med_lista`, `med_relat`; sem nome, CRM nem valor exportado). Se o registro falha, a exportação não sai. A trilha de Auditoria do Master Med e a trilha geral do `/master` mostram as três ações com texto legível.
- A leitura das contas vivas (contas, inscrições, totais e armazenamento) saiu do painel para o `LeitorDasContasDoPainel`, que o painel e as três saídas dividem: o painel mostra o mesmo de antes e as saídas fazem o mesmo número de consultas com 1 ou com 30 contas. Simular, Nova conta e Ajustar limite seguem desligados.
- O ícone de exportar e os botões Relatório e Exportar CSV passam a ser links com o mesmo visual dos botões. Textos novos em pt_BR e en.
- Master Med, aba Central de Notificações (spec `docs/specs/master-med.md`, regra 13): uma linha por aviso, do mais novo ao mais antigo, com o título (o texto inteiro aparece ao parar o mouse), o alvo ("Todas as contas"), a data de criação e a situação: "Enviada" quando o Med confirmou e "Programada" enquanto o pedido está aberto. Pedido recusado ou sem resposta do Med aparece na própria linha, com o motivo.
- O botão "Novo aviso" abre uma janela do painel com Título (até 80 caracteres), Texto (até 500, com quebra de linha) e "Some em" (data opcional, a partir de amanhã, vale até o fim do dia). O alvo é um texto fixo, "Todas as contas". A janela avisa que o aviso aparece no painel do médico, nunca chega ao paciente, não deve ter dado de paciente e não pode ser retirado depois de publicado. Fica desligado sem o Med conectado.
- Criar o aviso grava o aviso e PEDE ao Med que o publique (ordem `aviso.publicar`, sem conta), no mesmo salvamento. O aviso só vira "Enviada" quando o Med confirma essa ordem, pela resposta na hora ou pelo fato `ordem.confirmada`; a resposta de outro pedido não muda nada. O servidor confere tamanhos (depois de tirar os espaços das pontas), UTF-8, caracteres de controle e a data, e recusa o mesmo título e texto pedidos nos últimos 5 minutos ou ainda esperando o Med; o que o Med recusou não conta (duplo clique ou recarregar a página não criam dois avisos).
- O alvo por questionário (contas com questionário incompleto, do desenho) fica de fora: o Med ainda manda o questionário sempre vazio, então hoje só existe "Todas as contas". Entra quando o Med mandar o dado.
- Auditoria: a trilha mostra "Aviso criado" (com o responsável, "Todas as contas" e o título) e a resposta do Med (confirmado, recusado ou sem resposta). O texto do aviso não vai para a trilha nem para o log.
- Uma tabela nova (`med_aviso`, uma migration). Textos novos em pt_BR e en.

## [3.39.0] - 2026-12-14

### Adicionado

- Voto: a lista de presença leva no fim um código de validação (`BJL-...`) com QR. A página pública `/voto/validar/{codigo}` confere a assinatura (HMAC, sem tabela) e mostra entidade, assembleia, data, total de participantes, quando foi gerada e se era parcial; avisa se a lista mudou depois. Nunca nome, CPF nem voto. Limite de 20 consultas por minuto por IP e `noindex`.

## [3.38.0] - 2026-12-14

### Adicionado

- Master Med, aba Artigos e conteúdo (spec `docs/specs/master-med.md`, regra 15): uma linha por artigo de conta viva, do mais novo ao mais antigo, com título, autor, data, análise da conferência de publicidade médica e situação (Publicado, Bloqueado ou Em conferência). Rascunho fica guardado e não aparece. Busca na própria aba por título, autor ou médico e contador no nome da aba.
- O botão "Liberar ou bloquear" abre uma janela com o título do artigo e só as ações que cabem na situação. Bloquear pede o motivo de uma lista fixa; liberar um artigo "A revisar" ou "Não conforme" avisa antes e é permitido. O botão só PEDE ao Med (ordens `artigo.liberar` e `artigo.bloquear`, ligadas ao artigo); a situação só muda quando o Med confirmar, e a resposta atrasada de um pedido antigo não muda nada. Um pedido por artigo de cada vez, com trava.
- Fatos `artigo.enviado` e `artigo.atualizado` com o retrato completo (fato mais antigo é descartado) e seção `artigos` na conferência diária: cria, corrige e remove, com a trava de remoções demais e os números no registro. A correção grava só o nome do campo. O texto do artigo nunca vem para o Prime.
- Auditoria: a trilha mostra "Liberação de artigo" e "Bloqueio de artigo" (pedida, confirmada, recusada, sem resposta), sem o título do artigo.
- Uma tabela nova (`med_artigo`, uma migration). Textos novos em pt_BR e en.
- Master Med, aba Chamados e orçamentos (spec `docs/specs/master-med.md`, regra 11): uma linha por chamado não concluído de conta viva, com tipo, abertura, esforço (horas e valor da hora) e valor do orçamento. Busca na própria aba e contador no nome da aba. "Lançar ou revisar orçamento" abre uma janela com horas e valor da hora e "Concluir chamado" pede confirmação; as duas ações só PEDEM ao Med (ordens `chamado.orcar` e `chamado.concluir`, ligadas ao chamado) e o chamado só muda quando o Med confirmar.
- Master Med, aba Indicações: quem indicou, indicado, data, prêmio (destaque na vitrine por 30 dias quando a conta é criada) e situação.
- Espelho: entram os fatos `chamado.aberto`, `chamado.atualizado`, `orcamento.respondido`, `indicacao.criada` e `indicacao.atualizada` (tabelas `med_chamado` e `med_indicacao`, uma migration). A conferência diária ganha as seções `chamados` e `indicacoes` (cria, corrige e remove, com a mesma trava de remoções demais), sem guardar o assunto nem o nome do indicado nas correções.
- Visão geral: novo alerta de chamado aguardando orçamento ou com orçamento enviado. Financeiro: "Ajustes aprovados" passa a somar os orçamentos aceitos no mês corrente, com o mês escrito na tela (pt_BR e en).
- Textos novos em pt_BR e en.
- Master Med, aba Métricas (spec `docs/specs/master-med.md`, seção 4): uma linha por conta viva com visitas dos últimos 30 dias, conversão (contatos sobre visitas, uma casa decimal), as duas origens que mais trazem visita e o selo "Sem rastreio sensível". Conta sem visita registrada mostra "-". Nada clínico e nada sobre o visitante.
- Novo fato `site.visitas_do_dia` no espelho (`MedSiteDoDia`, tabela `med_site_do_dia`): um retrato por conta, dia e origem; fato mais antigo é descartado, o mais novo substitui. Qualquer outro tipo `site.*` segue sem espelho.
- Master Med, aba Configurações: formulário de verdade (POST `/master/med/configuracoes`, CSRF, só quem administra o Med). Domínio, modelo, armazenamento, usuários por conta, agenda e as duas travas. Cada salvamento vira uma linha no histórico (`med_configuracao`), sem alteração quando nada mudou, auditado e visível na trilha de Segurança e auditoria. Sem linha salva, os campos mostram o padrão sugerido.
- Envio ao Med (`EnvioDaConfiguracaoAoMed`) pronto e desligado por padrão: a ordem `configuracao.definir` entra na lista fechada, com as chaves propostas pelo BlueJus, que o PR do Med precisa confirmar.
- Financeiro: custo do mês vem dos lançamentos de Custos na nova categoria "Med BlueJus"; resultado é o custo com sinal negativo. Essa categoria fica fora de todos os números e do quadro por categoria da tela de Custos (só aparece na lista, marcada "soma só no Med").
- Uma migration (duas tabelas novas). Textos novos em pt_BR e en.
- Master Med, aba Patrocínio e publicidade (spec `docs/specs/master-med.md`, regra 17): uma linha por patrocínio, com patrocinador, segmento, peça, período, contas (todas ou por UF), valor mensal e selo Encerrado, No ar ou Programado. Busca na própria aba e contador no nome da aba. "Novo patrocínio" abre uma janela e cadastra o patrocínio desligado, sem avisar o Med. O botão de ligar e desligar só PEDE ao Med (ordens `patrocinio.publicar` e `patrocinio.pausar`, ligadas ao patrocínio); ele só entra ou sai do ar quando o Med confirmar, e a resposta atrasada de um pedido antigo não muda nada.
- Receita do mês: o indicador "Receita mensal" da Visão geral, a "Receita de patrocínio" do Financeiro e o rodapé da aba somam o valor mensal dos patrocínios no ar que tocam o mês corrente, com o mês escrito na tela.
- Visão geral: novo alerta A5 para patrocínio no ar que termina em até 15 dias.
- Recompensas automáticas das indicações: a tarefa do worker pede ao Med (`recompensa.conceder`, pelo "Sistema") a recompensa de cada conta ativa ou em teste: destaque na vitrine na 1ª indicação convertida, fila prioritária na 3ª e identidade visual revisada na 5ª. Uma concessão por conta e recompensa (índice único e trava); pedido recusado não repete; sem resposta repete até 5 pedidos. A aba Indicações mostra o prêmio só nessas posições, com "aguardando o Med" até a confirmação.
- Auditoria: a trilha mostra patrocínio cadastrado, ligado, desligado e recompensa pedida pelo Sistema.
- Duas tabelas novas (`med_patrocinio` e `med_recompensa_concedida`, uma migration). Textos novos em pt_BR e en.
- E-mail do link de votar (lote e Reenviar): assembleia com eleição passa a levar anexo o guia "Como votar.pdf", com uma frase no texto avisando dele, também na prévia da janela. Eleição de uma vaga leva a versão de 1 nome; se alguma eleição tem mais de uma vaga, vai a versão de até 3 nomes; assembleia só com deliberação segue sem anexo. Pauta retirada ou cancelada não conta. O arquivo é lido uma vez por lote; se não puder ser lido, o link sai sem o anexo e o log registra.
- Voto: lista de presença da assembleia em Word e PDF (`POST /voto/assembleias/{id}/lista-de-presenca/{docx|pdf}`), com unidade, nome, CPF opcional e espaço para assinar, só de quem participou de votação que vale. Acesso de comissão, auditoria e Gestor Master; cada emissão vai para o `audit_log`.

### Alterado

- Quem já está logado e abre `/login` vai direto para o sistema, inclusive o Master (antes ele via a tela de entrada). O link "Abrir a tela de entrada" de /master > Configurações globais passa a usar `/login?ver=1`, que mostra a tela só para o Master logado, com a prévia do tema comemorativo. Para os outros logados e para o visitante o parâmetro não muda nada.
- Master Med, aba Contas: a coluna Site mostra só o nome curto (`teste-um`) quando o endereço é do BlueJus, e o endereço inteiro quando é domínio próprio do médico. O endereço completo continua no balão do selo, em "Ver detalhes" e na busca.
- Master Med, aba Contas: suspender uma conta passa a abrir a mesma janela de confirmação do excluir, com o nome da conta e o que acontece (o médico e a equipe não entram e o site sai do ar até reativar; nada é apagado). O servidor recusa o pedido de suspender sem a confirmação da janela, sem gravar ordem. Reativar continua com um clique.

### Corrigido

- Backup (ZIP): em escritório com mais de um lote de dados, o pedido ficava preso em `montando` e o ZIP, sem dono, porque os coletores soltam o EntityManager e o `GerarBackupHandler` gravava num pedido destacado. O handler agora recarrega o pedido pelo id (conferindo pessoa e escritório) antes de marcar `pronto` ou `falhou`, e uma falha no aviso do sino não altera o pedido nem perde o ZIP.
- Master Med: o motivo do site retido ou fora do ar passa a reconhecer os códigos `sem_registro_profissional` ("CRM não informado") e `conta_excluida` ("conta excluída"), que o Med já enviava e apareciam como "outro motivo". Textos em pt_BR e en.
- Menu de três pontos do Voto (Gestão eleitoral, Acompanhar e Votar): sai o X de fechar automático (fechar-janelas.js), que o CSS do menu esticava na largura toda e deixava em cima do primeiro item. O clique em "Assistir ao vivo" caía no X e só fechava o menu. Agora também só um item fica destacado por vez: passar o mouse leva o foco junto. Nenhum item saiu; o menu continua fechando ao clicar fora, com Esc e no próprio botão.

### Segurança

- A aba que ficou aberta numa conta não grava mais em nome de outra. A página informa de qual conta é em todo envio (cabeçalho `X-Conta-Da-Pagina` ou campo `_conta_da_pagina`), e o `ContaDaPaginaListener` recusa com 409 quando a conta da sessão é outra. Pedido sem a conta da página continua passando.

## [3.37.0] - 2026-12-14

### Adicionado

- Verificação em duas etapas nas Configurações (spec duas-etapas, PR3; desenhos `bj-config.js` e `bj-2fa.js` de 11/12/26): seção SEGURANÇA DA ENTRADA no modal, entre CONTA e ACESSO GUIADO, com o estado, os códigos de recuperação restantes e os botões Ativar, Desativar e Gerar novos códigos. Ativação em três passos (chave, código, códigos de recuperação com copiar e baixar). Desativar e gerar códigos aceitam também um código de recuperação, como no desenho: quem perdeu o celular consegue trocar de aparelho sozinho. A trilha de auditoria diz com qual código a mudança foi confirmada. Script em `js/duas-etapas-config.js`; a chave e os códigos saem da página ao fechar a janela.
- Master Med, ações das abas do grupo 1 (spec `docs/specs/master-med.md` 2 D4 e D6, 4 regras 2 e 16, 7.3, 9 e 13 PR 5): na aba Contas, suspender, reativar e excluir viram formulários POST (`/master/med/contas/{idNoMed}/suspender|reativar|excluir`, CSRF por ação e conta, guarda `RegraDosMasters::podeAdministrarOMed`). Cada clique só PEDE ao Med (`PedirMudancaDaContaDoMedUseCase`, ordens `conta.suspender` com o motivo `decisao_do_master`, `conta.reativar`, `conta.excluir`); o espelho só muda quando o Med confirma. Recusa sem gravar nada quando o Med não está conectado, a conta não está viva, a ação não cabe na situação ou o último pedido ainda segura a conta (`MedOrdem::seguraAConta`, conferido dentro da trava `lock.med_ordens` da conta): sem resposta, ou confirmado e ainda sem o fato que muda o espelho, até o prazo de 24 h. Excluir exige `confirmada=1`, que a janela preenche.
- Revisão de CRM: "Marcar como conferido" (`/master/med/contas/{idNoMed}/crm-conferido`, `MarcarCrmConferidoUseCase`) grava `conferidaEm` e `conferidaPor` na inscrição principal e nas secundárias, pelo relógio injetado, no BlueJus apenas (o Med ainda não tem tipo de ordem para isso). `MedInscricao` passou a ser `Auditavel`: o ato cai no `audit_log` sem escritório ("Plataforma (sem conta)"). Sem RQE o servidor exige `sem_rqe=1` (a janela de confirmação do desenho preenche). Já conferida ou conta suspensa: recusa. Dois cliques juntos registram uma conferência só (trava por conta).
- Painel: cada conta traz o estado do último pedido (aguardando, recusado com o motivo traduzido, sem resposta) numa consulta só, e se o Med está conectado. Sem o Med conectado, suspender, reativar e excluir ficam desligados e a aba Contas mostra "O Med ainda não está conectado.". Excluir abre a janela de confirmação do desenho 05 com o texto da D4 (365 dias). A mensagem da ação aparece num toast dentro da página (guardada na sessão, não no flash do sistema). Textos novos em pt_BR e en; sem migration.
- Master do Med (/master/med): as abas Visão geral, Contas e consultórios, Usuários e CRMs e Revisão de CRM passam a mostrar o que o Med já enviou ao espelho, só para leitura: os 8 indicadores, o gráfico "Crescimento", "Precisa da sua atenção" (questionário abaixo de 100%, especialidade sem RQE e site retido), a tabela de contas com busca, filtros, fila de publicação e a janela "Ver detalhes", a tabela de usuários com o aviso de CRM repetido e a Revisão de CRM. Conta excluída e usuário removido ficam fora de tudo. As ações que dependem do Med (simular, exportar, suspender, reativar, excluir, marcar como conferido) aparecem desativadas até o P5b.
- Master Med, abas do grupo 2 só para leitura (spec `docs/specs/master-med.md` seção 4, regras 4 a 7, e seção 9): Planos e armazenamento, Financeiro, Desempenho dos sites e Segurança e auditoria passam a mostrar uma linha por conta viva (ou a trilha), com as tabelas do desenho 21 (`.gh`, `.gdes`, `.gaud`, barra `.bq`) e o modo cartão no celular. Sem conta viva e sem linha na trilha, cada aba continua como a casca.
- Planos: armazenamento usado (mês mais recente do consumo) de limite, com barra de percentual que para em 100; sem limite informado, só o usado e "sem limite informado". Usuários ativos da conta no espelho e "de N liberados" quando há limite. Modalidade e agenda, ou "não informado". "Ajustar limite de armazenamento" fica visível e desligada, com o motivo no title (o Med ainda não aceita a ordem).
- Financeiro: mensalidade R$ 0,00 (plano gratuito), custo e ajustes "-" (ainda sem fonte), consumo em GB e o selo "Em operação" ou "Sem custo" (conta suspensa). Os 4 números do topo seguem em zero.
- Desempenho: o Med ainda não mede, então as contas mostram "-" e o selo "Sem medição"; a suspensa mostra "fora do ar" e "Suspensa". Nunca "Saudável" nem "Observar".
- Auditoria: nova trilha de leitura (`MontadorDaTrilhaDeAuditoria`) montada do que o BlueJus guarda do Med, sem ler `audit_log` e sem decifrar o `dados` da ordem: pedidos ao Med e as respostas (confirmada, recusada com o motivo traduzido, sem resposta), conferências de CRM (uma linha por ato), contas criadas (inclusive as que saíram) e mensagens do Med recusadas (texto genérico). Janela de 12 meses, no máximo 1000 linhas e teto de 200 para as mensagens recusadas; busca no cliente por ação, conta, detalhe e responsável; contador da aba com o total de linhas.
- Sem migration, sem consulta por linha. Textos novos em pt_BR e en.
- Documentos da pasta (e a importação em lote, que usa o mesmo envio) passam a aceitar compactados .tar e .gz (application/x-tar, application/gzip), conferidos pelo conteúdo, até 50 MB e guardados como estão, sem compressão.
- O aviso do compactado na importação em lote passa a contar também .tar e .gz.

### Alterado

- Backup e Exportação de Dados, PR 2 de 2 do ZIP no R2 (spec `docs/specs/backup-e-exportacao-de-dados.md`, seção 9): o ZIP pronto vai para `core/backups/` no R2 e sai do disco da VPS. Sem R2, ou se o envio falhar, fica no disco como antes.
- O download continua na mesma rota, só para o dono e com a mesma auditoria, e passa pelo servidor em blocos, com retomada (`Range`).
- Vencimento, falha ao concluir e purga do escritório (LGPD) apagam o ZIP no R2 na hora; o que não sair aparece no resultado da purga.
- Janela Configurações com menu lateral (desenho `bj-config.js` de 14/12/26): as seções que já existiam ficam em cinco abas (Conta e segurança, Minha tela, Aparência, Escritório, Ajuda e privacidade), com cabeçalho e rodapé fixos e a largura nova de 820px. No celular o menu vira uma faixa no topo com os ícones. Aba sem nenhuma seção para a pessoa não aparece. Seção nova Privacidade e cookies, que abre a janela de cookies já existente. Nenhuma seção saiu; "Restaurar padrão" continua valendo para todas. Sem o Expediente, a janela abria com erro no JavaScript (a lista de atalhos não existe) e o foco não ia para o X: corrigido. Os atalhos flutuantes e o envio de documentos ao FinBlue, que o desenho mostra, não existem no sistema e ficaram fora.

### Corrigido

- A marca de sessão `termo_aceito_versao` é apagada a cada entrada. Antes, quem entrava com uma conta por cima de outra, sem sair, herdava a marca da conta anterior e não passava pela tela de aceite dos Termos de Uso.
- Urna do Voto com mais de uma vaga: depois da primeira escolha, com vaga sobrando e nada digitado, os cartões dos candidatos (ou a lista de opções, na deliberação) continuam na tela, com os já escolhidos desligados, junto da dica de que CONFIRMA sem número termina e do rodapé CONFIRMA/CORRIGE. Na simulação da equipe (aba Votar e "Ver na urna"), o segundo nome não é mais tratado como repetido. No celular, a urna mais alta que a tela rola desde o topo. O servidor e a pauta de uma vaga não mudam.

### Segurança

- Verificação em duas etapas, janela do código na tela de entrada (spec duas-etapas, PR2; desenho "10 - Login - VS 11.12.26"): com a senha conferida, o `/login` abre a janela com o código de seis dígitos, o contador da troca e a opção do código de recuperação. O envio é por `fetch` (`js/auth/segunda-etapa.js`), com a recusa dentro da janela; sem JavaScript os mesmos formulários funcionam. Cancelar, X, Esc e clicar fora desistem também no servidor. CSS próprio em `css/duas-etapas.css`, que a janela das Configurações vai reaproveitar.
- Verificação em duas etapas (TOTP), parte do servidor (spec duas-etapas, PR1): 4 colunas novas em `user` (migration `Version20261211170000`), ativação em dois passos, desativar e gerar códigos de recuperação com o código atual, conferência na entrada com anti-reuso, lock e limite de 5 tentativas em 15 minutos, 8 códigos de recuperação de uso único e o comando `app:auth:zerar-duas-etapas` para o suporte. Quem tem a verificação ligada só entra depois do código (senha, Google ou Facebook). Ativar, desativar ou zerar encerra as outras sessões e o "Manter conectado". O segredo vai cifrado e os códigos só como resumo; nenhum deles entra na auditoria.

## [3.36.0] - 2026-12-11

### Adicionado

- Importar em lote: cada linha mostra a etiqueta verde "cliente já tem N pasta(s): ..." e o aviso "Esta mesma pasta de origem já foi importada antes, na pasta N", pela rota `expediente_importar_lote_conferir`. Trocar o nome da linha confere de novo.
- Master Med, conferência diária (spec `docs/specs/master-med.md` 7.2(a) e 7.3 "Retrato"): comando `app:master-med:conferir`, na agenda às 4h40. Lê do Med, por página e assinado (GET da seção 7.0, mensagem nova por pedido), o retrato de contas, usuários, inscrições, consumo, chamados, artigos e indicações, e corrige o espelho a favor do Med, numa transação única.
- O retrato passa pela mesma lista fechada da API 1: campo proibido ou desconhecido, formato errado, tipo trocado, item repetido ou cursor repetido abandonam a conferência inteira, sem aplicar nada, com registro de segurança (sem valor de campo). Med fora do ar ou status diferente de 200: a conferência falha e o espelho fica como estava.
- Cada correção fica em `med_correcao_da_conferencia` com a seção, o registro e o nome do campo (nunca o valor); conta ou usuário que o Med não tem mais sai do espelho. Trava: se a conferência for remover mais de max(3, 5%) das contas ou max(10, 5%) dos usuários, é abandonada (`remocoes_demais`) e as contagens vão ao canal `audit`.
- Proteções: fato mais novo que a leitura não é desfeito; limites da conta pelo mês mais recente do consumo; toda chamada com tempo máximo e sem redirecionamento, resposta até 4 MiB, até 400 páginas por seção, 20 000 itens, 96 MiB de memória a mais na leitura (nunca acima de 75% do `memory_limit`) e 10 minutos para ler o retrato inteiro (`prazo_esgotado`). Erro inesperado marca a conferência como falhou e o comando sai com erro (aviso do agendador); conferência que ficou `rodando` por mais de uma hora (processo que caiu) vira falhou com `processo_interrompido` na execução seguinte.
- Conferências com mais de 180 dias são apagadas pelo próprio comando. Sem o Med configurado, o comando só faz a limpeza e não grava conferência. Sem migration.

### Alterado

- Importar pastas em lote (Expediente): o aviso de compactado volta ao texto do desenho ("entram como estão, sem abrir o conteúdo"), agora que o upload aceita .zip, .rar e .7z (#1129). O aviso conta só esses três; .tar e .gz continuam no resumo por tipo e voltam recusados no fim.

## [3.35.0] - 2026-12-11

### Adicionado

- Expediente: a busca da lista também acha a pasta pelo código de origem da pasta importada em lote.
- Importar em lote: rota `expediente_importar_lote_conferir` que diz, por linha, quantas pastas o cliente já tem (pelo CPF/CNPJ de um cadastro visível, senão pelo nome sem acento) e se a mesma pasta de origem já foi importada (pelo código de origem). Só conta pasta que a pessoa vê pelo cadeado.
- Nova Pasta do Expediente: setas e Enter nas sugestões de cliente, com a linha em foco realçada; cursor nos 3 dígitos depois de escolher o cliente e no documento ao cadastrar um novo.
- Nova Pasta do Expediente: Enter salva no nome, na ação, nos 3 dígitos e no documento, só quando as conferências do botão Salvar passaram.
- Nova Pasta do Expediente: Esc fecha primeiro a lista de sugestões e depois a janela; clicar fora da lista fecha as sugestões.
- Nova Pasta do Expediente: CPF ou CNPJ colado no nome vai direto ao cliente já cadastrado (cursor na conferência) ou abre o cadastro novo com o documento formatado.
- Master Med, API 2 (spec `docs/specs/master-med.md` 7.2 e 7.3): `PedirOrdemAoMedUseCase` grava a ordem do Master (`med_ordem`, estado pendente, prazo de 24 h) e a envia assinada ao Med em `POST {MED_API_URL}/api/bluejus/v1/ordens` (HMAC-SHA256 da seção 7.0, mensagem igual ao id da ordem, corpo idêntico em todo reenvio). Ainda sem tela: as abas que pedem ordens chegam nos próximos PRs.
- Lista fechada dos 15 tipos de ordem da tabela 7.3, com tipos estritos, tamanhos e teto de 8 KB; ordem inválida não grava nada. Os dados da ordem ficam cifrados na coluna (sodium secretbox, chave derivada do `kernel.secret`), nunca em log.
- Respostas: executada vira confirmada, recusada guarda o motivo, 422 recusa sem reenvio, 200 fora do formato fica entregue; 401, 413, 429, 5xx e falha de rede reenviam com espera crescente (1 min dobrando até 1 h, `Retry-After` no 429). Confirmação que chega pelo fato ou pela conferência fecha também a ordem expirada.
- Cadeia recorrente `CadeiasDoMasterMed` (a cada 60 s, transport `async`, trava `lock.med_ordens`): expira as vencidas e reenvia as pendentes, até 50 por volta e 60 s de envio; falha de uma ordem não para as outras.
- Ordem cuja conta saiu do espelho expira sem ser enviada (um aviso para uma conta nunca vira aviso para todas).
- Variáveis novas (vazias = nada é enviado): `MED_API_URL` (só `https://`; `http://` apenas em localhost), `MED_ORDENS_CHAVE_ID`, `MED_ORDENS_SEGREDO`. Documentadas em `.env`, `.env.test` e `.env.prod.example`. Sem migration.
- Documentos da pasta (e a importação em lote, que usa o mesmo envio) passam a aceitar PowerPoint antigo (.ppt), e-mail do Outlook (.msg), áudio .wav e .m4a e compactados .rar e .7z, com o tipo conferido pelo conteúdo do arquivo.
- Arquivos do Office antigo (.doc, .xls, .ppt, .msg) que o servidor reconhece só como contêiner genérico ficam com o tipo da extensão; sem uma dessas extensões, continuam recusados. Esses arquivos, e os pacotes conferidos por dentro, são gravados com a extensão conferida (antes saíam .bin ou .zip).
- .docx e .xlsx agora são conferidos por dentro, como .pptx e .odt: um .zip renomeado para .docx é recusado em vez de ser guardado como zip.
- Programas e scripts (exe, bat, cmd, js, vbs, msi, ps1, sh e afins) são recusados pela extensão, mesmo quando o conteúdo parece texto ou o nome termina em ponto.
- Compressão continua só para PDF e imagem; os novos tipos são guardados como estão.

### Alterado

- Importar pastas em lote (Expediente): a árvore de exemplo saiu da janela vazia; o lixo de sistema (.DS_Store, Thumbs.db, desktop.ini, ~$, .tmp, .lnk e afins) é descartado e contado no cabeçalho; cada linha resume os arquivos por tipo e avisa quando há compactado; o Esc com o lote aberto não fecha nada embaixo e não fecha durante a importação.
- Importar pastas em lote (Expediente): o nível da pasta do cliente é descoberto pela árvore (desce por ano, letra, área e pastas de organização; reconhece a pasta de um cliente só com arquivos soltos ou subpastas internas). A pergunta "Esta é a pasta de um cliente só?" saiu: as duas respostas ficam no seletor "Cada pasta nova vem de:", que agora vai até 6 níveis.

## [3.34.0] - 2026-12-11

### Adicionado

- Push Processual, modal "Vincular a uma pasta": a caixa fica no máximo da altura da janela (`max-height: calc(100vh - 24px)`, coluna flex), as partes do processo rolam dentro de 3 linhas e a lista de pastas encolhe. O "+ Abrir nova pasta" não sai mais da tela. Só esse modal muda; o do apelido da OAB fica igual.
- Push Processual, tela de uma publicação: botão "Vincular a uma pasta" ao lado do "Voltar", que abre o mesmo modal da lista (`push-publicacoes.js` ficou genérico: sem a lista, liga só o modal). Se a publicação já está numa pasta, o cabeçalho mostra "Pasta N" (com link) e o botão "Desvincular da pasta". Depois de vincular ou desvincular, a própria tela recarrega.
- Master Med, API 1 (spec `docs/specs/master-med.md` 7.0, 7.1 e 8): nova rota `POST /api/med/v1/fatos`, no firewall próprio `med_api` (sem sessão, sem cookie). O Med manda um fato por mensagem, assinado com HMAC-SHA256 (4 cabeçalhos `X-Bluejus-*`, janela de 5 minutos, `hash_equals`, vetor de teste da spec conferido). Segredo só por variável de ambiente: `MED_FATOS_CHAVE_ID`, `MED_FATOS_SEGREDO` e o par `_2` para a troca; vazias, a rota responde 401 a tudo.
- Anti-repetição pelo identificador da mensagem (`med_fato_recebido`): a mesma mensagem duas vezes responde "repetido" e grava uma vez. 401 nunca grava o identificador.
- Lista fechada por tipo de fato: chave a mais, a menos, de formato errado ou da lista de proibidos (paciente, clínico, acesso, visitante) recusa a mensagem inteira com 422. O recibo e o registro de segurança (canal `audit`) guardam o código e o nome do campo, nunca o valor nem o corpo.
- Espelho: `conta.*`, `usuario.*`, `consumo.do_mes` e `ordem.*` atualizam as tabelas `med_*` do P1; fato mais velho que o gravado é descartado. Chamado, orçamento, artigo, indicação e visitas são validados e registrados, sem espelho até as abas deles.
- Limites de 600 pedidos por minuto por endereço e por chave (429 com `Retry-After`), corpo até 64 KB (413), `Cache-Control: no-store` em toda resposta de `/api/med/`.
- Sem migration. Variáveis novas documentadas em `.env`, `.env.test` e `.env.prod.example`.

### Alterado

- Expediente e Minhas Demandas, janela "Nova Pasta" (desenho 03 VS 09.12.26, dc 296-312 e 518; o desenho 15 tem os mesmos valores): a janela abre em `top:14vh` (centrada só na horizontal), o fundo é `rgba(15,32,43,.35)` (classe `exp-nova-aberta` no body, posta pelo `expediente-lista.js`), os campos ficam sem a sombra de foco e o placeholder em `#5b7383`, e o Salvar ganha `padding 0 20px` com hover só em `scale(1.03)`. O aviso flutuante da tela (`.exp-aviso`) passa a `padding 12px 16px`, fonte 14px, gap 10px e sombra `0 8px 24px rgba(15,32,43,.3)`. Fechar por clique fora e por Esc continua.

### Segurança

- Backup dos bancos do BlueJus (inclui o Voto) e da Videoconferência: novo `scripts/vps/backup-cifrado-r2.sh` gera o dump pelo `backup-postgres.sh`, cifra com age (chave pública na VPS, privada só com o responsável) e envia ao bucket R2 `bluejus-db-backups`, conferindo cabeçalho e tamanho. Inclui o teste local `scripts/testar-backup-cifrado-r2.sh`, o teste de restauração `scripts/testar-restauracao-backup-cifrado.sh` e o roteiro `docs/runbooks/backup-cifrado-r2.md`. O `backup-postgres.sh` e o `backup-db.sh` não mudam.
- Nova Pasta (regra do dono, 11/12/2026): quem tem acesso restrito acha o cliente que já existe e liga a pasta nova a ele, mesmo que as pastas antigas desse cliente estejam fora do escopo dele ou com cadeado (é um novo contrato). O Importar em lote segue fechado ao acesso restrito, como antes. `ClienteDaNovaPasta::alcanca`, a busca da Nova Pasta e o `CriarPastaUseCase` (cliente escolhido) usam a permissão de ver cliente sem o teto do acesso restrito (`canAccessResourceIgnoringPastaLock`). Continua igual: outro escritório não aparece e quem não tem a permissão de ver cliente recebe `{oculto: true}` e a pasta sem cliente. No painel do cliente da Nova Pasta o restrito vê os dados do cliente (nome, documento parcial, qualificação e campos que faltam), como o dono decidiu ("pode ver os dados do cliente"); a ficha do cliente (`/cliente/{id}`) segue fechada pelo escopo. O cadeado e o escopo seguem protegendo as pastas: o número, a contagem e o conteúdo das pastas antigas não aparecem.
- Conferência dos 3 últimos dígitos: sem limite de tentativas (decisão do dono: não limitar o trabalho do funcionário). Saem o limitador `nova_pasta_conferencia`, a `MuitasConferenciasException` e a resposta 429. Risco aceito pelo dono: com tentativas ilimitadas, quem alcança o cliente pela Nova Pasta reconstrói o documento inteiro pelos 3 dígitos; ver o documento do cliente é permitido ao funcionário.
- Consulta do CPF/CNPJ da Nova Pasta (`/expediente/nova-pasta/documento`): passa de GET com `?d=` para POST com o documento no corpo e o token CSRF `ajax` no cabeçalho, para o documento não ficar no log de acesso nem no histórico do navegador.
- Push Processual, vincular e desvincular publicação: a pasta que o cadeado oculta recebe a mesma recusa da pasta que não existe ("Pasta não encontrada." e "não está vinculado a esta pasta"), sem revelar que ela existe. Quem vê a pasta mas só visualiza segue com o aviso de permissão.
- Spec do Master Med (seção 7.1): a entrada de fatos do Med e a coluna `dados` da `MedOrdem` não guardam dado de paciente.
- Push Processual, lista de publicações: o número e o link da pasta de cada publicação saem só das pastas que a pessoa vê pelo cadeado (a de menor id entre elas), com o mesmo critério da tela da publicação (#1114, `AcessoAPasta::criterioDeVisivel`). Antes, a lista mostrava a pasta de menor id do processo mesmo quando ela estava trancada para a pessoa. Com o critério, o número mostrado é o da mesma pasta do link. Master e primário: nada muda. Processo só em pastas ocultas: a publicação continua fora da lista, como antes.
- Push Processual, "Criar meta" da publicação: a meta nasce só em pasta que a pessoa vê pelo cadeado (`CriarMetaDoPrazoDaPublicacaoUseCase` usa `pastaVisivelDaPublicacao`, mesmo critério do #1114 e do #1119), e a data do prazo do teor vem só de pasta visível (cadeado e acesso restrito, `idsDasPastasOcultas`). Antes, com a pasta oculta de menor id, a meta tentava a pasta oculta e a data dela. Quem só vê a pasta continua sem criar meta ("Você não tem permissão para criar meta nesta pasta."). Master e primário: nada muda.
- Push Processual, selo de prazo da lista e modal da publicação: o prazo que o teor gerou numa pasta oculta para a pessoa (cadeado e acesso restrito, `AcessoAPasta::idsDasPastasOcultas`) não entra mais. `prazosDoPushPorPublicacao` ganhou o filtro opcional `pr.pasta NOT IN (:ocultas)`; sem ele, a conta de sempre (a meta, o acervo por jurisdição e o Master/primário não mudam). O prazo de pasta que a pessoa vê e o prazo escolhido na própria publicação continuam. No modal, o vínculo ("Pasta N") e o "Abrir pasta" passam a mostrar só a pasta que a pessoa vê pelo cadeado (`pastaVisivelDaPublicacao`, mesmo critério do #1114).

## [3.33.0] - 2026-12-11

### Adicionado

- Nova rota `GET /expediente/nova-pasta/clientes?q=` (`BuscarClientesDaNovaPastaUseCase`): os cadastros do escritório pelo nome (sem acento, a partir de 2 letras, até 7), na ordem do desenho 03 VS 09.12.26, com o documento sem os 4 últimos caracteres (`DocumentoParcial`), quantas pastas a pessoa vê, a última delas, quantos campos da qualificação faltam (`PendenciasDoCadastro::camposQueFaltam`) e o selo de nome repetido. À parte, os nomes que só existem como texto nas pastas (`PastaRepository::nomesSoEmTextoParecidos`). Respeita o cadeado e o acesso restrito.
- Segundo passo do "cliente único pelo CPF/CNPJ" da Nova Pasta. A tela ainda não usa a rota: entra no próximo passo.
- Nova Pasta (desenho 03 VS 09.12.26): a lista do próprio desenho substitui a sugestão do navegador. Mostra os cadastros do escritório (documento parcial, pastas, última pasta, campos a completar, selo de nome repetido) e, abaixo, os nomes que só existem como texto nas pastas.
- Escolher um cadastro abre o painel do cliente: pastas dele, qualificação do cadastro (com o documento parcial) e o que falta preencher. Para salvar, a pessoa digita os 3 últimos dígitos do CPF/CNPJ; quem confere é o servidor (`POST /expediente/nova-pasta/clientes/{id}/conferir`, limite `nova_pasta_conferencia`: 10 tentativas a cada 15 minutos por pessoa), e o `pasta_new` confere de novo antes de ligar o cliente à pasta.
- Novas rotas `GET /expediente/nova-pasta/clientes/{id}` e o campo opcional `cliente_id` no `pasta_new`. Sem cliente escolhido, a Nova Pasta continua como antes. A busca deixa de fora o cliente que a pessoa não pode ver.
- Terceiro passo do "cliente único pelo CPF/CNPJ". Cadastrar cliente novo pelo documento vem no próximo passo.
- Nova Pasta (desenho 03 VS 09.12.26, D4 a D7): a lista ganha a última linha "Cadastrar “NOME” como cliente novo", que abre o painel do cliente novo com o campo CPF OU CNPJ (máscara e dígitos conferidos na hora), o aviso de documento já cadastrado com a caixa "É a mesma pessoa" e o texto fixo sobre o documento como chave.
- Nova rota `GET /expediente/nova-pasta/documento?d=`: diz se o documento é válido e se já existe no escritório (nome e pastas só para quem vê o cliente; nunca devolve o documento).
- `pasta_new` aceita `cliente_documento` e `cliente_mesma`: cria o cliente (PF ou PJ) com o nome e o documento na mesma transação da pasta, ou liga ao cadastro que já existe quando a pessoa confirma que é a mesma. O servidor confere os dígitos e o duplicado de novo; cadastro simultâneo do mesmo documento é recusado sem criar a pasta.
- Quarto passo do "cliente único pelo CPF/CNPJ". Sem os campos novos, a Nova Pasta continua como antes.
- Importar em lote (desenho 03 VS 09.12.26, L1 e L2): o nome de cada pasta do computador é lido como no desenho (CPF/CNPJ com dígito conferido, processo CNJ, código de origem, complemento) e a linha mostra os chips. O complemento vira a ação da pasta.
- `expediente_importar_lote_pasta` aceita `documento`: liga a pasta ao cliente que já existe (se a pessoa o vê) ou cria o cadastro com nome e documento, como a Nova Pasta. Documento de cliente que a pessoa não vê: a pasta nasce sem cliente e a linha avisa. Cadastro simultâneo do mesmo documento: a linha avisa e o lote continua.
- Seletor "Cada pasta nova vem de:" (nível da pasta do cliente), depois da pergunta "Criar N pastas / 1 pasta só", que continua. A mensagem do fim conta as pastas que nasceram ligadas a um cliente que existia.
- Quinto passo do "cliente único pelo CPF/CNPJ". Código de origem e processo ainda não são guardados na pasta.
- Importar em lote (M1, PR 5b): o código de origem e o processo (CNJ) lidos do nome da pasta do computador agora são gravados na pasta. Duas colunas novas e anuláveis em `pasta`: `codigo_origem` e `processo_origem` (migration Version20261211100000). Nenhum dado existente muda.
- `expediente_importar_lote_pasta` aceita `codigo_origem` e `processo`. O servidor revalida o processo (20 dígitos e dígito verificador do CNJ) e grava mascarado; inválido não grava e a pasta nasce como antes. O processo gravado não cria processo na pasta: é só a anotação do que veio no nome.
- `CriarPastaDTO` ganha `codigoOrigem` e `processoOrigem` (nulos por padrão: Nova Pasta, acervo e Drive não mudam).

### Alterado

- Cliente: nova coluna `cliente.documento` com o CPF ou o CNPJ sem máscara (CNPJ com letras em maiúsculas), preenchida pela migration `Version20261210100000` e mantida pelo `setCpf`/`setCnpj`.
- Índice único `uniq_cliente_tenant_documento` (escritório + documento, só quando há documento): o banco passa a recusar um segundo cliente com o mesmo CPF ou CNPJ no mesmo escritório, mesmo com outra máscara.
- A checagem de "já cadastrado" (validação do cadastro, busca por CPF/CNPJ e inclusão de cliente pela pasta) compara pelo documento sem máscara. Primeiro passo do "cliente único pelo CPF/CNPJ" da Nova Pasta.
- Expediente (desenho 03 VS 09.12.26, M1.5): conferência do CSS contra o desenho. Cabeçalho já em 61px; nome e papel do usuário no topo com as fontes do desenho (14px e 9,5px); `@media (max-width: 900px)` e `gap: 2px` da coluna NUP já batiam e ganharam teste; bloco da I.A. em `top: calc(50% + 104px)` (era 124px).
- Menu de botão direito da linha: `max-height: calc(100vh - 16px)` com rolagem e botão fechar (24x24, `aria-label` "Fechar"/"Close" no catálogo `expediente.js.lista.menu.fechar`). Menus do marcador e das colunas e o editor de nome rápido seguem sem o botão, como no desenho.

## [3.32.0] - 2026-12-09

### Adicionado

- Acesso guiado, nível 2 "Simulação de atendimento" (desenho bj-guia-v3.js de 09/12/26): 16 cenas numeradas e o "Fim do treinamento", com a cliente fictícia Maria Alves de Souza, em `public/js/acesso-guiado-cenas.js` (pontos de extensão do `BJGuia`).
- Cena 1 pergunta o tratamento (Dr., Dra., Só pelo nome) e grava em `trat`.
- Balão com dica (lâmpada verde), aviso "Este comando não está nesta tela" e botão "Abrir esta tela", que só aparece quando o menu oferece a tela (permissão, plano, módulo ligado) e a pessoa não está nela.
- Mapa de telas no `data-guia-links`: cálculo, ponto, painel e Service Desk somados aos que já existiam.
- Textos em pt_BR e en no catálogo `menu.usuario.guia.cena`.
- Acesso guiado, nível 3 "Domínio por módulo" (desenho bj-guia-v3.js de 09/12/26): 7 fases (Expediente, Demandas, Minhas Metas, Push Processual, Assinatura, Agenda, Trabalho Externo) com 29 passos, cada um com texto curto e "Detalhar mais".
- Janela "APROFUNDADO POR MÓDULO" com a barra de módulos concluídos e uma linha por fase (CONCLUÍDA, passo em que parou ou total de passos); ao concluir uma fase, a janela volta.
- No balão do nível 3: "Abrir esta tela" leva à aba da fase quando a pessoa está em outra tela, com o aviso de que o comando não está ali; o guia retoma no mesmo passo.
- Textos do desenho que prometiam função que o sistema não tem foram ajustados ao que cada tela faz (lista no PR). Arquivos próprios: public/js/acesso-guiado-fases.js e public/css/acesso-guiado-fases.css.
- Acesso guiado em 3 níveis (desenho bj-guia-v3.js de 09/12/26): estado em `guia.estado` com progresso por nível (`base`, `av`, `pro` por fase: fim, passo, vezes), tratamento (`trat`) e sessão para retomar; mesclagem profunda no `GravarEstadoDoGuiaUseCase`; o formato antigo `{fim}` continua aceito.
- Janela de escolha dos níveis (Conhecer o sistema, Simulação de atendimento, Domínio por módulo) com selos CONCLUÍDO, PAROU NO nº e NÃO VISTO.
- Entradas novas: capelo na barra do topo, item "Acesso guiado" no menu do perfil e botão "Abrir acesso guiado" em Configurações.
- Nível base: passos 1, 4, 16 e 17 com os textos do desenho, tratamento Dr./Dra.; "Ver depois" guarda o passo e "Repetir" no último passo.
- Cadastro pela Assinatura (site assinatura.bluejus.com.br, pedido de 09/12): `/cadastro?produto=assinatura` fica na sessão como o Voto e o Ponto (`ProdutoDoCadastro::PERMITIDOS`); o escritório nasce com a contratação da Assinatura (origem `cadastro`), sem os marcadores do Expediente (`CriarContaEEscritorioUseCase::PRODUTOS_DO_CADASTRO`), e abre na tela da Assinatura (`assinatura_eletronica_index` entra em `DestinoPosLogin::PAGINAS`). O "Criar conta" avisa "Esta conta vai nascer só com o BlueJus Assinatura" e mantém o link para a conta completa. Sem migration. Teste novo `CadastroPelaAssinaturaTest` (e-mail, Google e Facebook). Vhost `scripts/vps/vhosts/assinatura.conf.https-pendente` (cópia do Ponto, inativo até o DNS e o certificado).
- nginx de produção: `bluejus.com.br/site` passa a entregar a página do programa BlueJus Site (`site.html` do repositório sfbdata/sites-bluejus), no mesmo regex das outras páginas do site (`nginx/conf.d/nginx.prod.conf`). Nenhuma rota do sistema usa `/site`; `/site/...` continua no sistema.
- `NginxDosSitesEstaticosTest` confere o novo endereço.
- Voto, janela "Assistir" da pauta (desenho "18 - Voto - VS 09.12.26", `vivoHtml`): botão "Projetar" fixo no canto, que alterna o modo projeção (fundo #0b3550, números de 86px) e pede tela cheia ao navegador; "Sair da projeção" ou o Esc do navegador voltam ao normal.
- Resultado em verde (`.res`) quando a pauta está apurada, com o mesmo texto do relatório e do telão. Antes da apuração continua sem nenhum parcial de votos.
- Quórum: "Quórum exigido X%, faltam N votos" (por unidade) ou "faltam X% da fração ideal" (por fração ideal, decisão do Coordenador de 09/12); "Sem exigência de quórum" quando a pauta abriu sem exigência. Antes de abrir, nada é dito sobre o quórum.
- Cabeçalho com a descrição da pauta; rodapé diz que os votos permanecem cifrados (ou "Votação com voto aberto.").
- A janela deixa de recarregar a página a cada 5 s: busca só os números numa rota JSON nova (`voto_assembleia_assistir_dados`, sem nome, e-mail nem unidade, `no-store`), então a tela cheia não cai. O cronômetro anda a cada segundo no navegador.
- Voto aberto ao vivo: a janela lista nome e voto de cada unidade, só para quem já vê a relação nominal (`voto_ve_relacao`); nunca no voto secreto. A lista vai no JSON só nesse caso.
- Números maiores na janela normal (54px), como no desenho.
- Voto (desenho "18 - Voto - VS 09.12.26", bloco 3.A): **Canal com a mesa**. Nova tabela `voto.mensagem_da_mesa` (migration `Version20261209200000`), na ordem de purga do escritório.
- Morador: na cédula, faixa "Canal com a mesa" com "Falar com a mesa", que leva a `/votar/{token}/mesa` (sem conta, pelo token da unidade, TenantFilter desligado como a cédula). Escolhe a votação, escreve (até 1000 caracteres, até 20 mensagens por unidade em cada assembleia) e vê só as mensagens da própria unidade, com a resposta da mesa e o selo de estado.
- Aba Acompanhar: botão e item de menu "Falar com a mesa" em cada linha (escolhe a votação no cartão e avisa "Escreva a mensagem no canal com a mesa, abaixo.") e o cartão do desenho, com o selo "N aguardando resposta" / "Tudo respondido", o formulário Votação/Mensagem/Enviar e as mensagens com "Resposta da mesa:" e o selo "Respondida", "Com {nome}" ou "Aguardando a mesa".
- Quem conduz a assembleia (nível Editar: comissão, Administração ou, sem equipe, quem edita o Voto) vê todas as mensagens, responde e encaminha a alguém da equipe com conta. Quem recebeu a mensagem encaminhada responde. Os demais veem só o que escreveram. Uma resposta por mensagem; 404 fora do escritório, 403 para quem vê e não pode.
- Rotas novas: `voto_assembleia_cedula_mesa(_enviar)` (públicas, na barreira como exceção com motivo) e `voto_canal_mesa_{enviar,responder,encaminhar}` (POST com CSRF). O cartão entra no Acompanhar por `render(controller(...))`.
- Voto (desenho "18 - Voto - VS 09.12.26", bloco 4): o clique direito numa linha que tem o menu de três pontos abre esse menu, no lugar do botão. Vale para a linha da aba Acompanhar, o cartão da aba Votar e a linha da pauta na gestão (`data-voto-menu-linha`, `js/voto-menu.js`). Linha sem menu, link e campo da linha deixam o menu do navegador. Os itens do menu abrem na mesma janela própria dos botões Assistir e Unidades, e o menu fecha ao clicar num link. A tecla Menu e o Shift+F10 também abrem.
- Aba Acompanhar: cada linha ganha o menu de três pontos com "Assistir ao vivo" e, para quem vê a relação de votantes, "Lista nominal", que leva ao mesmo painel de Unidades. O botão "Unidades" continua na linha. Pauta que ainda espera a mesa: os itens mostram o aviso "ainda não aberta", como os botões.
- Voto (desenho "18 - Voto - VS 09.12.26", bloco 1, PR 1.B): depois do voto, o comprovante sai sozinho para o e-mail cadastrado da unidade, pela fila `comercial` (mensagem `EnviarComprovanteDoVoto`, pedida só depois do COMMIT do voto).
- Envio uma vez só: claim atômico na coluna nova `voto.assembleia_participacao.comprovante_enviado_em` (migration `Version20261209170000`). Falha do envio devolve o claim e a fila tenta de novo.
- Não envia sem e-mail cadastrado, para unidade não apta nem em simulação. Não consome a cota de 3 reenvios por hora.
- A linha do comprovante na cédula (`.vCpAut`) mostra "Enviamos o comprovante para {e-mail} assim que o voto foi registrado." depois do envio e "Enviando o comprovante para {e-mail}..." nos primeiros 15 minutos do voto. Voto antigo que nunca saiu sozinho e simulação não mostram a linha.
- Sigilo: o envio lê só a participação (unidade, pauta e hora); o teste de arquitetura do comprovante passa a cobrir a mensagem, o handler e o UseCase novos.
- Voto (desenho "18 - Voto - VS 09.12.26", bloco 1, PR 1.A): o cartão da pauta em que a unidade votou mostra o painel verde de voto registrado (`.vVotou`) com data, faixa da hora, código BJV e a frase de sigilo, no lugar da mensagem "Você já votou nesta pauta. Registrado às HH:MM".
- Comprovante dentro do painel (`.vCp`): "Baixar comprovante" (PDF, rota nova `voto_assembleia_cedula_comprovante_pdf`, sem consumir a cota de 3 envios por hora), "Em imagem" e o campo que vira "Reenviar".
- `MontadorDoComprovante` e `PdfDoComprovante` separam a montagem do comprovante, usada pelo e-mail e pelo download; o e-mail continua igual.
- Mensagem de envio passa a citar o endereço: "Comprovante enviado para {e-mail}."
- Pauta suspensa ou cancelada depois do voto continua mostrando o comprovante como antes.
- Voto (desenho "18 - Voto - VS 09.12.26", decisões 08/12 "Voto lote 3"): o menu da linha da aba Acompanhar ganha "Documento de auditoria" (`voto_assembleia_documento_auditoria`, GET `/voto/assembleias/{id}/relatorio/pautas/{pauta}/auditoria.pdf`). Versão enxuta, só com dado que existe: nome, identificação, faixa horária (hora cheia) e comprovante BJV de quem votou, mais o código BJA do documento (HMAC da pauta e das fichas). Sem IP, aparelho, localização nem imagens; nunca opção, contador ou voto nominal.
- Só quem vê a relação de votantes (comissão, auditoria e administração): 403 para os demais e o item some do menu; 404 fora do escritório, em rascunho, arquivada, cenário sem lista ou pauta de outra assembleia; pauta que espera a mesa volta ao Acompanhar com o aviso. Cada emissão grava `voto_audoc` no `audit_log`, só com ids.
- O texto da aba Acompanhar volta a ser o inteiro do desenho, agora que Lista nominal e Documento de auditoria existem.
- Voto: "Excluir histórico da assembleia" no menu de três pontos (bloco 5 do desenho "18 - Voto - VS 09.12.26"; spec `docs/specs/voto-excluir-historico-0912.md`). Só quem edita, com a assembleia publicada, fora da simulação e todas as votações encerradas (apuradas ou canceladas); a janela exige escrever EXCLUIR. Numa transação, com as pautas travadas: apaga opções e contadores, votos nominais, participações, unidades, ocorrências e as mensagens do Canal com a mesa (do morador e da equipe); a casca (assembleia, pautas e equipe) fica com `historico_excluido_em` e `historico_excluido_por_nome` (migration `Version20261209210000`); o `audit_log` ganha `voto_exclh` com o selo de integridade (SHA-256 de uma fotografia canônica), os totais por pauta e as contagens, sem dado de votante. As fotos das candidaturas saem do armazenamento depois do COMMIT.
- Casca: cartão com a faixa "Histórico excluído em ... por ...", sem resultado, aptos nem votantes; fora de Votar, Acompanhar, Resultados e dos KPIs; as rotas que leem ou gravam o dado apagado respondem com o aviso (`BarreiraDoHistoricoExcluidoListener`, com a tabela "Rotas da casca"); o documento de auditoria da pauta também recusa; a casca sai do Canal com a mesa (o link do morador e as mensagens que saíram dão 404); o portal público e a conferência do código BJV tratam como não encontrada. "Apagar votação" continua. Arquivar em lote arquiva a casca, como o arquivar individual.
- Master: a casca conta como votação, com a marca "histórico excluído", fora das contas de aptos, votantes, participação e quórum, na tela e no CSV.

### Alterado

- Demandas (desenho 15): sem ordenação escolhida, a lista vem pelo número da pasta, do maior para o menor (decisão P2). Urgentes primeiro continua no "Ordenar por" e no cabeçalho Prioridade.
- Demandas: clicar no título volta à ordem padrão com o efeito "Só um instante, estamos buscando em todo o sistema" (1,3 s, o mesmo do Expediente) e o aviso "Lista atualizada · todas as pastas visíveis".
- Busca das Demandas e do Expediente (`PastaRepository::aplicarBusca`): acha a pasta pelo número de qualquer processo vinculado, não só o principal, digitado com ou sem a máscara do CNJ (decisão P3). Vale só para termo com cara de número de processo (dígitos e pontuação, 7 dígitos ou mais): "Vara 1" não vira busca por dígitos.
- Título: só o pedido mais novo escreve na lista (a resposta atrasada não sobrescreve outra busca) e, se o carregamento falhar, a lista de antes volta no lugar do efeito.
- Testes: `DemandasControllerTest` (ordem padrão numérica, busca pelo processo, termo misto, outro escritório, título) e `ExpedienteFiltroPastasControllerTest` (busca por processo secundário).
- Menu lateral: o rótulo ADMIN e os itens da administração formam um bloco próprio (`.pje-menu-admin`), com fundo #f1f7fc, faixa azul de 3px à esquerda, rótulo #0a5c86 e item ativo #dfeef8 (desenho bj-menu-v3.js).
- Acesso guiado: o balão passa a ter bico triangular apontando para o comando (lado escolhido pelo espaço livre), anel âmbar #ffcf4a de 3px pulsando a cada 1,5 s, fundo escurecido a .58, largura de 446px, botão Anterior com borda e a dica "setas do teclado navegam" no rodapé (desenho bj-guia-v3.js).

## [3.31.0] - 2026-12-09

### Adicionado

- Ponto: conferência do local depois da batida aceita pela rede do escritório (spec `docs/specs/ponto-sem-gps-rede-do-escritorio.md` §5). Rota nova `POST /ponto/batida/{id}/conferencia` (`ponto_batida_conferencia`), com CSRF e o módulo do ponto: recebe latitude, longitude e precisão, avalia na cerca das sedes ativas e grava `conferido` (dentro do raio) ou `divergente` (fora) na tabela nova `ponto_conferencia_de_local` (migration `Version20261208320000`). GPS impreciso responde `incerta` e não grava.
- Só a batida da própria pessoa, do mesmo escritório e aceita pela rede; até 10 minutos depois da hora da batida (422 depois disso); uma conferência por batida (409 na segunda, inclusive em dois pedidos ao mesmo tempo); batida de outra pessoa ou de outro escritório responde 404. A conferência não muda a batida, o NSR, o comprovante nem o cálculo da folha.
- Trilha: eventos novos "Local da batida conferido" e "Local da batida divergente", com a batida, o resultado, a sede e a distância (sem IP e sem a rede). Backup do escritório leva o resultado (sem a coordenada); a purga do escritório apaga as conferências.
- A resposta de sucesso do `POST /ponto/batida` passa a trazer `data.id` na batida aceita pela rede (as outras respostas seguem iguais). Tela do Ponto: depois da batida aceita pela rede, lê o GPS por até 10 minutos e manda a leitura sozinha, no máximo 3 envios, sem aviso e sem fila sem internet.
- Espelho: selo "Local divergente" (ícone de localização) no dia com batida de conferência divergente, ao lado do selo "Rede do escritório". O resultado vem na mesma consulta das batidas, sem uma consulta por linha.
- Voto: campo novo "Link da gravação" na assembleia (coluna `voto.assembleia.link_da_gravacao`, migration `Version20261209140000`). Só https, até 500 caracteres; vazio apaga; vale em qualquer estado, inclusive encerrada.
- Rota nova `POST /voto/assembleias/{id}/link-da-gravacao` (`voto_assembleia_link_da_gravacao`), com CSRF e a mesma guarda da sala virtual; UseCase novo `DefinirLinkDaGravacaoDaAssembleiaUseCase` (outro escritório vira "não encontrada").
- Formulário de criar e editar ganha o campo logo abaixo da "Sala virtual". O cartão da assembleia ganha o item de menu "Link da gravação" (também com a votação encerrada ou em simulação) e a linha "Gravação: link".
- A minuta de ata (DOCX e PDF) e a ata imprimível trazem a linha "Gravação completa da assembleia: link" quando o link está preenchido; vazio, ficam iguais. O link não aparece no portal do eleitor nem na cédula.

## [3.30.0] - 2026-12-08

### Adicionado

- Ponto: primeira etapa da batida sem GPS pela rede do escritório (spec `docs/specs/ponto-sem-gps-rede-do-escritorio.md`). A batida aceita pelo GPS dentro de uma sede passa a anotar, na tabela nova `ponto_rede_da_sede` (migration `Version20261208270000`), a rede de onde o pedido veio: escritório, sede, pessoa, dia e a rede embaralhada (HMAC do IP público com o id do escritório). O IP puro nunca é gravado. Uma sede pode ter várias redes.
- Só IP público é anotado: IP privado, de loopback, reservado ou de operadora compartilhada (CGNAT) não anota nada. Não anotam: home office, geolocalização desligada, trabalho externo, batida que só entrou pela margem da precisão, batida vinda da fila sem internet e qualquer recusa.
- A anotação é em transação própria, depois de a batida estar gravada. Se falhar, a falha vai para o log e a batida não é afetada.
- Tarefa agendada nova `app:ponto:limpar-redes`, todo dia à 1h40: apaga as anotações com mais de 14 dias, de todos os escritórios. As linhas também saem com a sede, a pessoa e o escritório, e entram na purga do escritório.
- A resposta do `POST /ponto/batida`, a regra da cerca, a tela e os textos não mudam nesta etapa.
- Ponto: a batida sem GPS entra pela rede do escritório (spec `docs/specs/ponto-sem-gps-rede-do-escritorio.md` §4). Quando o `POST /ponto/batida` chega sem latitude ou sem longitude, a cerca vale, não veio da fila sem internet e o IP público do pedido (embaralhado) é rede conhecida de uma sede ativa do escritório (vista em 2 dias diferentes ou por 2 pessoas nos últimos 14 dias), a batida é gravada na sede da rede, sem coordenada, com a marca nova `registro_ponto.validada_pela_rede` (migration `Version20261208290000`).
- Fora disso, a resposta de hoje, sem mudança: 422 "Geolocalização é obrigatória para registrar o ponto." e a recusa `sem_posicao`. Com posição enviada, a regra da cerca segue igual (fora do raio, GPS impreciso e coordenada inválida continuam recusando). A falha na consulta da rede vai para o log, sem o IP, e vale como rede não conhecida.
- A batida aceita pela rede segue o fluxo normal (alerta de intervalo, facial, NSR, comprovante), responde com `data.sede` e `data.pelaRede`, ganha o evento "Batida aceita pela rede do escritório" na trilha (id da batida, id e nome da sede; sem rede e sem IP) e não ensina rede.
- Tela do Ponto: o toque sem posição, com internet, vai ao servidor sem coordenada; se a rede não for conhecida, a tela vermelha de hoje. Sem internet, ou no toque do trabalho externo, a tela vermelha de hoje, direto, e a batida sem posição nunca vai para a fila.
- Espelho: selo "Rede do escritório" no dia com batida aceita pela rede, ao lado do de home office. O cálculo da folha não muda. A marca vai também para a batida ajustada, o detalhe da trilha e o backup do escritório.
- Comprovante: a batida aceita pela rede traz "Rede do escritório" no local do registro (antes sairia "Geolocalização não exigida"). O formato do comprovante não muda.

### Alterado

- Moldura: o item "Master Med" saiu da barra de atalhos do topo (`base.html.twig`). A central do Med continua aberta pelo botão "Master Med" do Painel do Master e pela linha do Master Med em Perfis. O modal de Configurações volta a pôr os atalhos no fim da barra.

## [3.29.0] - 2026-12-08

### Alterado

- Ponto: as batidas recusadas por GPS (`ponto_batida_recusada`) passam a ser guardadas por 12 meses. A tarefa agendada nova `app:ponto:limpar-recusas` roda todo dia à 1h30 e apaga, de todos os escritórios e numa instrução só, as linhas com `ocorrida_em` anterior a 12 meses; a linha com exatamente 12 meses fica. A tarefa registra no log quantas linhas apagou e aparece com nome próprio no aviso de tarefa agendada (pt_BR e en).
- Motivo novo `sem_sede`: a recusa em que o escritório não tem nenhuma sede válida deixa de ser gravada como `fora_do_raio`. As linhas já gravadas ficam como estão (a coluna é texto, sem migration).
- Limite da gravação da recusa: 30 linhas a cada 10 minutos por pessoa (limitador `ponto_batida_recusada`, em `config/packages/ponto_recusas.yaml`). Acima disso a recusa responde igual e a linha não é gravada. O limite é só da linha: a batida nunca é barrada nem atrasada por ele, e a falha do limitador não muda a resposta.
- A resposta do `POST /ponto/batida` não muda (mesmo código, mesmo JSON, mesmos textos). Sem tabela, coluna, migration, tela ou rota nova.

## [3.28.0] - 2026-12-07

### Adicionado

- Ponto: as batidas recusadas por GPS no `POST /ponto/batida` passam a ser gravadas na tabela nova `ponto_batida_recusada` (migration `Version20261207190000`), com o escritório, a pessoa, a hora da chegada do pedido (`ocorrida_em`), o motivo (`fora_do_raio`, `gps_impreciso`, `sem_posicao`, `posicao_invalida`) e a precisão do GPS em metros (nula quando não veio número possível). Nenhuma coordenada, sede, distância, IP ou texto livre é gravado.
- A resposta da batida não muda (mesmo código, mesmo JSON, mesmos textos). A gravação é por DBAL, em transação própria (`RegistrarBatidaRecusadaUseCase` e `BatidaRecusadaRepository`); se falhar, a falha vai para o log e a pessoa recebe a recusa de sempre.
- As outras recusas da batida (permissão, CSRF, envio repetido, fila, intervalo, facial, motivo do trabalho externo) e o trabalho externo aceito não gravam. Nenhuma tela, rota ou texto novo.
- As linhas saem com a pessoa e com o escritório (FKs em cascata) e entram na ordem de deleção da purga do escritório.

### Alterado

- Ponto, cerca da batida no servidor (`CercaDoPonto`): o teto da precisão do GPS que conta a favor de quem está perto da borda do raio passa de 50 m para 100 m (`TETO_DA_PRECISAO_METROS`). A batida com o círculo da precisão encostando no raio (distância menos precisão até o raio) é aceita normalmente, sem aviso, com a precisão até 100 m. Acima de 100 m continua a recusa 422 "GPS impreciso"; quem está com certeza fora (distância menos precisão além do raio) continua com a recusa 403 "fora do raio". Os textos e os códigos das recusas, o trabalho externo e a tela não mudam (spec `docs/specs/ponto-cerca-gps-incerto.md`, reabre a decisão de 11/09/2026).
- Trilha de auditoria do Ponto: ação nova `batida_aceita_pela_margem` ("Batida aceita pela margem do GPS"), gravada na mesma transação da batida quando ela só entrou por causa da precisão (`PosicaoNaCerca::aceitaPelaMargem()`), com o id da batida, a sede, a distância, o raio e a precisão em metros arredondados. Batida de trabalho externo, home office ou com a geolocalização desligada não gera o evento. Rótulo e texto do detalhe no catálogo `ponto_servidor` (pt_BR e en). Sem migration.
- Ponto: a tela guarda as leituras do GPS dos últimos 90 segundos e envia a mais precisa entre elas, em vez da última. A idade de cada leitura é a maior entre o tempo decorrido, o relógio do aparelho desde a chegada e o relógio desde a medição do navegador, para a leitura velha não passar por recente com o aparelho dormindo ou com o relógio atrasado; a guarda é esvaziada quando a tela volta a ficar visível. Leitura medida antes de outra já guardada, em outro lugar, não entra. Leitura nova que não se sobrepõe a uma anterior tira a anterior (a pessoa andou). No toque, se a melhor leitura já tem até 50 m, a batida sai na hora; senão, o aparelho tenta melhorar por até 8 segundos e fica com a melhor. Novos `PontoBatida.novaGuardaDeLeituras` e `PontoBatida.lerMelhorPosicao`; `lerPosicaoComPrazo` continua igual, e página antiga no cache segue como antes.
- Ponto: durante a busca do GPS (até 20 segundos a cada início da busca: abrir a tela, atualizar a localização, nova tentativa), enquanto a melhor leitura está acima de 50 m, o aviso amarelo de hoje mostra "Buscando a melhor localização. Precisão atual: N m.", refeito a cada leitura. Ao chegar a 50 m ou menos vira o aviso verde de hoje; aos 20 s volta o "GPS impreciso" de hoje. Mesma caixa, ícone e cor; chave nova `ponto_cartao.js.gps.buscando` em pt_BR e en.
- Ponto: a batida guardada sem internet leva também a hora do servidor estimada pelo relógio de tempo decorrido (`horaAncorada`) e o deslocamento medido na abertura da tela (`deslocamentoDoServidor`). O servidor escolhe a hora da batida pela tabela H1, H2 e H3 (spec `docs/specs/ponto-gps-melhor-leitura.md` §4.2; no H1, a maior entre a hora do aparelho corrigida e a ancorada), com os limites de 72 h e de 2 min à frente sobre a hora escolhida. Campos ausentes ou inválidos são ignorados e nada é recusado por eles.
- Ponto: quando a hora do aparelho diverge da hora ancorada, a batida gravada ganha um evento "Hora da batida divergente" na trilha da aba Auditoria, na mesma transação. A divergência não recusa a batida nem muda a resposta ao aparelho.

## [3.27.0] - 2026-12-07

### Adicionado

- Master: a central do Med (`/master/med`) ganha a casca do desenho 21: título, botões "Perfis" e "Relatório", o aviso fixo de que o painel mostra só metadados, as 17 abas (em faixa e, em tela estreita, em lista suspensa; a aba aberta vai no endereço `#sec=chave`), os 8 indicadores da Visão geral em zero, "Crescimento" e "Precisa da sua atenção" vazios, e em cada aba o cartão com título, subtítulo, os textos fixos de regra (CFM, LGPD, travas do patrocínio) e o estado vazio. Nenhum dado de exemplo. As ações que dependem dos dados do Med (Nova conta, Exportar CSV, Salvar configurações, Nova campanha, Novo aviso, Novo patrocínio, Relatório, buscas e filtros) ficam desativadas até o Med enviar os dados. A troca de aba é do `public/js/master/med-painel.js`, sem script inline e sem gravar nada no navegador. O cartão provisório do PR anterior ("Nenhum dado do Med BlueJus chegou a este painel.") saiu, substituído pelas abas.
- Menu de cima: item "MASTER MED" no fim da barra, só para quem abre a central do Med (`RegraDosMasters::podeAdministrarOMed`, pela função Twig nova `pode_administrar_o_med()`); aceso com `aria-current="page"` na própria central. Para os demais usuários o menu não muda.
- Painel do Master: botão "Master Med" no cabeçalho, ao lado do "Voltar", que abre a central do Med em outra aba.
- Perfis: papel global novo `ROLE_MASTER_MED` (Master do Sistema Med BlueJus), separado do Master do BlueJus. Não abre o Painel do Master, não ganha passe livre de permissão e não conta como Master. A regra mora em `RegraDosMasters` (`ehMasterMed`, `podeAdministrarOMed`).
- Perfis: a lista "Perfis do Escritório" ganha as faixas "MASTERS DA PLATAFORMA" e "USUÁRIO BLUEJUS", o símbolo do produto nas linhas de Master e a linha "Master do Sistema Med BlueJus" (selo MASTER MED), que abre a central do Med em outra aba. O Master do BlueJus vê as duas linhas de Master; o Master Med vê só a do Med; os demais não veem nenhuma. A linha do Master passa a se chamar "Master do Sistema BlueJus", com o selo MASTER BLUEJUS, e as linhas de Master ganham o realce lilás do desenho.
- Master: nova página `/master/med` (`master_med_painel`), por enquanto só com o título e um aviso de que ainda não há dados do Med. Abre para o Master do BlueJus e para o Master Med.
- Comando `app:master-med:definir <email> [--remover]` para dar ou tirar o papel de Master Med (só mexe nesse papel; a troca vai para a auditoria).
- Master, aba Permissões, bloco "Masters do sistema": o rodapé "Promover a Master" ganha o select "Produto" ("BlueJus", o padrão, ou "Med BlueJus"), ao lado do select do usuário. Com "Med BlueJus", a promoção dá só o papel `ROLE_MASTER_MED` (nunca `ROLE_SUPER_ADMIN` nem `ROLE_MASTER_PRIMARIO`), com as mesmas guardas de hoje: só o Master primário promove; o usuário existe, tem conta ativa e vínculo ativo com o escritório em que o primário está. Recusas novas: o usuário já é Master Med; o usuário já é Master do BlueJus (já administra o Med); produto fora da lista. Com "Med BlueJus", quem já é Master Med some da lista de usuários.
- A lista "Masters do sistema" mostra também quem é só Master Med, depois dos Masters do BlueJus, com avatar e selo "MASTER MED" nas cores do Med e o texto " · Med BlueJus". A contagem soma essas linhas. Só o Master primário vê a lixeira dessas linhas; ela tira só o `ROLE_MASTER_MED`. Quem é Master do BlueJus e também tem o papel do Med fica na linha de Master, sem lixeira do Med: para tirar só o papel do Med dessa pessoa, use o comando `app:master-med:definir <email> --remover`.
- A mesma rota de remover recebe o produto no POST. Sem produto, ela faz o que fazia (tira `ROLE_SUPER_ADMIN` e recusa quem não é Master do BlueJus). A troca de papéis vai para a auditoria sem escritório, como as promoções de hoje. O comando `app:master-med:definir` continua como reserva.
- Código: enum `App\Master\Enum\ProdutoDoMaster` (o papel de cada produto num lugar só), `PromoverMasterUseCase` e `RemoverMasterUseCase` com o produto nos DTOs, `PainelMasterRepository::mastersMed()` e o campo `masterMed` nos candidatos.

## [3.26.0] - 2026-12-04

### Adicionado

- Ficha do colaborador: o RH e os administradores escolhem o tipo de vínculo (CLT, associado, PJ, sócio ou estágio), e a mudança fica no histórico do escritório.

### Alterado

- Ficha do colaborador: a senha nova segue a mesma régua das outras telas (8 caracteres ou mais, com letras e números), trocar a própria senha pede a senha atual e toda troca fica no histórico de alterações, com quem trocou. Quando outra pessoa troca, o dono da conta recebe um e-mail, e os links de redefinição pedidos antes deixam de valer.
- Ficha do colaborador: toda alteração de nome e de dados pessoais fica no histórico de alterações do escritório, com quem alterou, de quem, quando e quais campos. O número dos documentos não vai para o histórico, e quem pode editar não muda.
- Histórico de alterações: as trocas de senha, de nome e de dados pessoais aparecem com o nome da ação e a pessoa alterada.
- Jornada do escritório e do colaborador: horário de bloco fora do formato de hora e minuto é recusado com aviso. As jornadas gravadas e os cálculos não mudam.
- Convites: revogar e reenviar conferem o escritório do convite também no caso de uso; a regra de acesso público vale só para o link do convite.
- Código de verificação do PDF do Cálculo: os novos têm 12 caracteres (BJC- mais 12 letras ou números, no lugar de 8). Os já emitidos, de 8, continuam sendo verificados na página pública.
- Comandos de sincronização com o Drive: a reconciliação em modo importar só age em escritório onde o usuário informado tem vínculo ativo, e o vínculo de arquivos usa o Drive do próprio escritório.
- Conferência de segredos de produção (app:conferir-segredos e go-live-check.sh): passa a recusar a senha do banco, a chave do DataJud e o endereço de e-mail que ainda são os do modelo, e segredos curtos do Ponto e do Voto. Valores nunca aparecem na saída. O go-live-check.sh passa a falhar (antes só avisava) para valor de exemplo.
- Varredura semanal de segredos no histórico e nos arquivos (workflow separado, somente leitura, saída com valores ocultos). Lista de exceções conhecidas atualizada.
- Build da imagem ignora arquivos de chave e certificado (mesmas regras do .gitignore).
- nginx de produção: cabeçalho de política de conteúdo com frame-ancestors e base-uri restritos ao próprio site.
- Redirecionamento de volta no Push Processual recusa barra invertida e caracteres de controle no endereço.
- JavaScript: BJ_T.th() para montar HTML com parâmetros escapados; filtro Twig json_no_script no lugar de json_encode|raw nos blocos de script; testes que mantêm essas regras e a lista de rotas liberadas sem escritório.
- Perfis: a caixa "Gestão completa de tarefas (visão gestor)" saiu da tela, porque não ligava nenhuma função. O número de permissões da lista acompanha.
- Cobrança: vincular uma pasta existente a um caso exige a permissão de editar pastas. Judicializar criando uma pasta nova segue igual.
- Pasta: quem só tem permissão de ver a pasta não altera mais nada nela. Anotar, gerar, revogar ou renovar link externo do Push, excluir ou marcar análise de IA, criar meta e mexer em seções e documentos ficam com quem edita a pasta ou a recebeu para movimentar, pela tela, pela rota e pelo Conector. A lista de links externos continua aberta para consulta.
- Pasta: quem recebeu a pasta compartilhada com "Abrir e movimentar" continua fazendo o que já fazia (anotações, metas, links do Push e análises da IA), mesmo com um perfil sem "Editar pasta".
- Pasta: o que tem permissão própria segue essa permissão (excluir e restaurar a pasta, dados do processo e foto do cliente). Duplicar a pasta, que não altera a original, também continua.
- Pasta: favoritar, acompanhar e as preferências da própria pessoa continuam para quem só vê. Buscar movimentações agora, pedir análise da IA e marcar publicação ou análise como lida (vale para o escritório todo) ficam com quem edita.
- Metas: quem só vê a pasta continua despachando, concluindo, duplicando e acompanhando a meta de que é responsável ou criador. Nas outras, esses botões não aparecem.
- Agenda: quem criou o compromisso continua editando, cancelando e excluindo, mesmo que só possa ver a pasta ligada a ele.
- Auditoria: desfazer uma anotação ou uma mudança de meta segue a mesma regra da pasta.
- Pasta: para vincular um processo já cadastrado, e para vê-lo na busca da janela de vincular, a pessoa precisa poder ver processos. Cadastrar processo novo pela pasta e vincular pelo Push ou pelo Diário da OAB seguem como eram.
- Pasta: abrir o teor de uma publicação só marca como lida para quem edita ou movimenta a pasta.
- Pasta: o botão de exportar peça em texto respeita "Baixar documentos" da pasta compartilhada.
- Pasta: quem não vê o Financeiro não exclui, não move nem restaura seção ou documentos que tenham contrato de honorários.
- Importar do Drive: arquivo que pertence a uma pasta que a pessoa não vê não pode ser importado.
- Meu Perfil: data de admissão, início do contrato e CNPJ do vínculo ficam só para leitura, com um aviso de que quem altera é o RH ou um administrador. O primário do escritório continua editando.
- Ficha do colaborador: além da data de admissão, passa a ter o início do contrato (todos os vínculos, exceto CLT) e o CNPJ (PJ). Campo que não vem na requisição não apaga o valor gravado.
- A conferência do CNPJ (aceita letras) é a mesma do Meu Perfil.
- O histórico da ficha registra quem alterou a admissão, o início do contrato e o CNPJ, e quando.
- O percentual de cadastro completo e a revisão mensal do Meu Perfil não cobram mais o início do contrato de quem não consegue preenchê-lo.

### Corrigido

- Voto: a janela "Lembrar quem não votou", a lista em CSV e o item do menu seguem a regra da relação de votantes (Administração, comissão, auditoria e fiscal; sem equipe própria, quem tem o módulo).
- Conceder acesso a uma pasta (ficha do colaborador): a busca usa o cadeado e o acesso restrito do escritório da ficha, e o usuário primário dele encontra todas as pastas.
- Código para trocar a senha e código de acesso à votação: a tela responde na hora e o e-mail é enviado logo em seguida (serviço DepoisDaResposta, sem fila).
- Mural do Kanban: só quem criou o mural altera nome, descrição, cor e participantes. Quem é participante continua vendo e usando o mural.
- Cobrança: a pessoa cobrada de um caso encerrado não pode mais ser trocada. O aviso "Caso de cobrança N está encerrado e não aceita novos lançamentos." aparece na tela do caso.
- Nova pasta: o envio do formulário confere o token de segurança da página, tanto na janela de Nova pasta quanto na página de confirmação de pasta parecida.
- Nova pasta e Nova demanda: as sugestões de cliente passam a mostrar só as pastas que a pessoa pode ver (cadeado).
- Push Processual: ao vincular uma publicação pelo número da pasta, uma pasta que a pessoa não pode ver recebe o mesmo aviso de uma pasta que não existe.
- Cadastro do cliente: se a pasta de contexto não for visível para quem salva, o cadastro é salvo normalmente e só o registro na pasta deixa de ser gravado.
- Marcadores do Expediente: só o usuário primário e os administradores do escritório apagam marcador e submarcador. Criar, renomear e reordenar seguem para todos que têm o Expediente. Quem não pode apagar não vê a opção de excluir no trilho.
- Push Processual, Chat I.A, conector, Agenda, cadastro de processo e "Encaminhar via Chat I.A" seguem as mesmas permissões de pasta, cliente e aba das telas principais.
- Nova pasta com o nome de um cliente já cadastrado: a ligação com o cadastro segue a permissão de ver clientes de quem cria.
- Agenda: quem criou o compromisso continua podendo manter ou desligar a pasta dele.
- Judicializar um caso: a pasta escolhida não pode estar na lixeira.
- "Indique e ganhe": a janela e os convites acompanham o liga e desliga do recurso.
- Expediente: a cor do marcador recebe o mesmo tratamento de texto do nome.
- CNPJ alfanumérico (formato novo, com letras) aceito no Meu Escritório (CNPJ do escritório), no cadastro do cliente empresa (cadastro, edição, conferência de documento já cadastrado, busca e exibição formatada), nos réus e no cadastro da pasta, e nos dados de pagamento das recompensas no Master. Letras gravadas em maiúsculas e sem máscara; o duplicado e a busca comparam as letras. O filtro de documento da listagem, a busca rápida de pastas e o aviso de documento repetido na pasta também reconhecem o CNPJ com letras. CPF e CNPJ só com números seguem iguais, e dígito verificador errado continua recusado.
- Checkout do Contribua (cartão e Pix recorrente): CNPJ com letras é recusado no servidor, antes de chamar o gateway (Asaas), com a mensagem "O pagamento ainda não aceita CNPJ com letras. Use o CPF do responsável pelo escritório." O campo mantém as letras digitadas e o CNPJ do escritório com letras não é mais pré-preenchido. A comparação de CNPJ da conta com o do indicador (antifraude das recompensas) passa a considerar as letras.
- Comprovante e folha do Ponto mostram o CNPJ do escritório com letras na máscara certa.
- Os campos de documento que aceitam CNPJ não abrem mais o teclado só de números no celular.
- CNPJ alfanumérico (formato novo, com letras) aceito na Cobrança: cadastro e edição de pessoa, pessoa vinculada ao objeto, aviso de pessoa possivelmente duplicada e importação do cadastro de condôminos. Letras gravadas em maiúsculas e sem máscara; a comparação do documento considera as letras, então dois CNPJs com letras diferentes e os mesmos números são pessoas diferentes. CPF e CNPJ só com números seguem casando as mesmas pessoas de antes (inclusive os gravados com máscara), e dígito verificador errado continua recusado. Texto com letras que não é um CNPJ com letras (por exemplo "CPF 123.456.789-01") segue com o tratamento de sempre.
- O CNPJ da pessoa aparece formatado (com pontos, barra e traço) nas telas de responsáveis e vínculos do objeto, inclusive o CNPJ com letras.
- Os campos de CNPJ do cadastro de pessoa não abrem mais o teclado só de números no celular e aceitam as 18 posições da máscara.
- Contribua: a caixa do pedido de espaço, a garantia e a janela "Solicitar mais espaço" dizem que as opções aparecem na hora quando a liberação automática está ligada no Master. Com ela desligada, segue o texto da equipe.
- Voto: a aba Resultados mostra um aviso quando ainda não há votação encerrada.

## [3.25.0] - 2026-12-03

### Alterado

- Facial do Ponto: o serviço `facial` ganha o `POST /pose` e o sistema ganha o `POST /ponto/facial/pose`, que respondem a pose do rosto num quadro para a câmera guiar a pessoa ao vivo. O desafio da prova de vida passa a valer 120 s. O nginx de produção deixa no máximo 2 consultas de pose ao mesmo tempo.
- Facial do Ponto: a câmera espera a pessoa acertar cada passo, a seta fica verde no movimento certo e o vídeo se ajusta ao rosto na oval. Sem a consulta da pose, vale a captura por tempo.
- Lixeira do escritório: cada linha destaca o que foi excluído ("10 documentos na lixeira") e mostra a pasta de origem em letra menor. A pasta só fica em destaque quando ela mesma está excluída.

### Corrigido

- CNPJ alfanumérico aceito no Meu Perfil (CNPJ do vínculo PJ e chave PIX de recompensas) e na entidade da assembleia do Voto (cadastro, máscara, agrupamento e busca). Letras gravadas em maiúsculas. Novo `DigitoVerificador::cnpjSemMascara`. CPF e CNPJ só com números seguem iguais.
- O campo CNPJ do cadastro da assembleia não abre mais o teclado só de números no celular.
- Ponto: a câmera da facial dá tempo de ler e de virar o rosto (12 s no lugar de 3,8 s), com a instrução maior, a seta do lado e a contagem sobre o vídeo, e um toque a cada passo. O último passo pede para voltar a olhar para a câmera. A conferência no servidor não muda.

## [3.24.1] - 2026-12-03

### Corrigido

- Tela do Ponto: a busca da localização que falha por demora ou posição indisponível recomeça sozinha até a posição chegar; no computador, o `watchPosition` é solto antes da nova busca. A exigência da localização e o raio da sede não mudam.

## [3.24.0] - 2026-12-03

### Adicionado

- Pix recorrente no checkout do Contribua ganha tempo limite de 60 minutos, contados de `criada_em` do pedido (`AssinaturaDeEspaco::pixVenceEm()`, `PrazoDoPix` com relógio injetado). O servidor decide se venceu.
- POST do checkout e GET do QR devolvem `segundosRestantes`; reabrir o QR continua a contagem. Nova rota `POST /contribua/assinatura/{id}/pix/encerrar` (CSRF, só do próprio escritório, 404 nos demais, trava por escritório do iniciar) e novo `EncerrarPixVencidoUseCase`.
- A lógica do Pix abandonado (Q5) foi extraída para `EncerramentoDoPix` e serve também ao vencido: reconsulta antes, cancela só sem pagamento, lê depois do cancelamento; Pix pago nunca é cancelado por prazo.
- A conciliação (`app:contribua:conciliar-assinaturas`) encerra os Pix vencidos, pedido a pedido; falha de um não para os outros. Pedir de novo com Pix vencido encerra e cria outro; dentro do prazo reaproveita o QR.
- Pix com autorização Ativa no banco nunca vence por prazo (conferida no pedido e depois da reconsulta, antes de cancelar); nova resposta `autorizado`. A conciliação usa `pg_try_advisory_lock` e pula o escritório com a trava ocupada. Outro plano ou cartão seguem como na Q5.
- Tela: contagem mm:ss com "Tempo limite para conclusão do pagamento", aviso ao zerar e botão "Gerar outro QR". Cartão não muda.

### Alterado

- Checkout do Contribua: a chave "Ampliação de GB automática" abre sempre LIGADA ao clicar em "Quero +GB" (`contribua-checkout.js`, `chaveLigadaAoAbrir`). O clique na chave vale só para aquela compra.
- `contribua_assinatura_iniciar` recebe o parâmetro `ampliacao` (ausente = ligada). `IniciarAssinaturaUseCase` grava em `EspacoDoEscritorio.ampliacaoAutomatica` (via `DefinirAmpliacaoAutomaticaUseCase`) só depois que o pedido é criado; pedido recusado não grava, e a repetição do mesmo pedido Pix grava a escolha mais recente. Construtor do UseCase ganha a dependência `DefinirAmpliacaoAutomaticaUseCase`.
- Quem já assina (`data-assinatura-viva` na janela) mantém o jeito de hoje: a chave grava na hora do clique. Na volta do gateway (`?assinatura=ok`) a chave mostra o valor gravado.
- Testes novos em `AssinaturaDeEspacoFluxoTest`: chave ligada, desligada e ausente (false no banco vira true), pedido recusado, janela de quem já assina e de quem ainda não assina.

### Corrigido

- `DigitoVerificador::cnpjValido` passa a aceitar também o CNPJ alfanumérico (12 primeiras posições com letras ou números, 2 dígitos verificadores; valor do caractere = código ASCII menos 48). Resultado dos CNPJs numéricos não muda. Novo `ehCnpjAlfanumerico`.
- Constraint `App\Validator\Cnpj` passa a usar o `DigitoVerificador` (um só cálculo) e ganha a opção `inicial`; nova constraint `App\Validator\Cpf`, com a mesma opção: valor igual ao já gravado não é conferido, para registro antigo não travar a edição.
- Servidor passa a recusar dígito verificador errado em: checkout do Contribua (Pix e cartão, `IniciarAssinaturaUseCase` e `AssinarComTokenUseCase`), Meu Perfil (modal: CPF e CNPJ), ficha do colaborador editada pelo administrador, Cobrança (edição da qualificação da pessoa e pessoa vinculada ao objeto), edição de Cliente PF e PJ (CPF, CNPJ, CPF do representante), novo cliente pela pasta (`PastaController::novoCliente`) e importação do cadastro de condôminos (a pessoa entra sem o documento e a linha é reportada).
- Aviso na tela ao sair do campo e ao enviar: checkout do Contribua e janela de novo cliente da pasta (novo `public/js/documento-valido.js`, também com o CNPJ alfanumérico).
- Testes: `DigitoVerificadorTest` (alfanumérico), `CpfCnpjConstraintTest`, `DocumentoNosFormulariosTest`, `DocumentoDoCadastroDeCondominosTest` e casos novos no Contribua, Perfil e pasta. Números de fixtures com dígito errado foram trocados por números fictícios válidos.

## [3.23.0] - 2026-12-03

### Adicionado

- Ponto (M19.1, PR 5): Configurações globais do Master ganham o grupo "Reconhecimento facial do Ponto", com a similaridade mínima do rosto (0,363 a 0,700; padrão 0,363) e os quadros capturados pela câmera (10 a 12; padrão 12). Os valores ficam na `ConfiguracaoGlobal`, sem migration; a conferência da batida usa o limiar gravado e a câmera segue o número de quadros, que vem com o desafio.
- Quadro da taxa de falha da facial por escritório e por pessoa, só com nomes e contadores (`GET /master/ponto-facial`), e "Zerar e medir de novo" (`POST /master/ponto-facial/zerar`), com a linha `fac_zerar` no `audit_log`. Só o Master.
- A descrição da chave "Ponto: reconhecimento facial" em Telas e recursos diz o limite da conferência. A chave continua desligada.

### Alterado

- Contribua (Asaas): a nota fiscal automática da assinatura de espaço aceita o NBS (`CONTRIBUA_ASAAS_NFSE_NBS`, enviado em `taxes.nbsCode`) e o código nacional do serviço (`CONTRIBUA_ASAAS_NFSE_CODIGO_NACIONAL`, enviado em `taxes.federalServiceTaxCode`), exigidos pelo Portal Nacional da NFS-e para empresas do Simples desde 01/11/2026. Vazias, as chaves não vão no corpo e nada muda.
- O envio de PIS, COFINS, CSLL, INSS e IR (zero quando a alíquota é zero) foi mantido: a documentação do Asaas se contradiz sobre aceitar zero para o Simples, e só o teste real resolve.
- Runbook `contribua-asaas-passo-a-passo.md`, seção 2: emissor do DF trocado pelo Portal Nacional (certificado e-CNPJ A1 ou CNPJ e senha), variáveis e valores decididos, pontos a confirmar.

### Corrigido

- Painel do Master, seção Indicações: o `indicacoes.js` passa a carregar no bloco `javascripts` do `painel.html.twig`, depois do `bj-busca.js` (antes ele vinha no meio do corpo e quebrava com `window.BJBusca` indefinido). Teste novo em `CspDasPaginasDoMasterTest` garante a ordem.
- Mapas do Master (`mapa-brasil.js`, `mapa-mundo.js`): rótulo sem posição válida (centro NaN) deixa de ser desenhado, o que gerava `translate(NaN,NaN)` no console.
- Voto, urna de treino: a lista de opções ganha quebra de linha antes da frase de dica (`voto-cabine.js`).
- Escritório > Sedes: no celular (até 575px) o campo de busca do mapa ocupa a linha inteira, com a lista de sugestões logo abaixo e os botões embaixo; a lista passou para dentro da linha da busca.

## [3.22.0] - 2026-12-03

### Adicionado

- Pix recorrente (Pix Automático do Asaas) na assinatura de espaço, parte 1 (spec `docs/specs/contribua-pix-automatico-m12-1.md`): o `GatewayAsaas` cria o cliente e a assinatura com `billingType` PIX e `pixAutomaticAuthorizationMode` OPTIONAL, lê o QR da cobrança em aberto, consulta a autorização da assinatura e reconsulta nos avisos `PIX_AUTOMATIC_RECURRING_AUTHORIZATION_*`. Se o Asaas criar a assinatura como boleto, ela é apagada na hora. O caminho do cartão não muda.
- Migration `Version20261202160000`: `forma_de_pagamento` (padrão `cartao`) e `autorizacao_pix` em `contribua_assinatura`; `pix_recorrente` (padrão ligado) em `contribua_configuracao`.
- Pix recorrente na assinatura de espaço, parte 3 (spec `docs/specs/contribua-pix-automatico-m12-1.md`, Q3 e Q5): Meu Perfil e o modal de pagamento do Master mostram "Pix recorrente" e a situação da autorização no banco (`AutorizacaoDoPix::rotulo`). O cartão aparece como antes.
- Pix abandonado (Q5): um pedido Pix aguardando, sem pagamento, é cancelado no Asaas e trocado quando o escritório pede outro plano ou o cartão. Se o Asaas não confirmar a falta de pagamento ou não cancelar, o pedido novo não é criado (`PIX_ANTERIOR_NAO_CANCELADO`), para não haver cobrança dupla. Pagamento que chega durante a troca é aplicado e barra o pedido novo.
- Ampliação automática numa assinatura por Pix (Q3): o aviso ao primário conta que a próxima cobrança traz um novo pedido de autorização. `AvisoAoPrimario::avisar` ganhou o texto opcional do corpo.
- Pix recorrente na assinatura de espaço, parte 2 (spec `docs/specs/contribua-pix-automatico-m12-1.md`, desenho `docs/design/contribua-v136-02-12-26/`): o checkout ganha o rádio "Forma de pagamento" (Pix recorrente ou cartão, cartão escolhido ao abrir), o passo do CPF/CNPJ do pagador e o passo com o QR e "Copiar código Pix". `IniciarAssinaturaUseCase` recebe a forma; Pix devolve `modo: pix` com o QR. Rota nova `GET /contribua/assinatura/{id}/pix` (`contribua_assinatura_pix`) reabre o QR do pedido do próprio escritório.
- Painel Master, Financeiro: chave "Pix recorrente" (nasce ligada), gravada com trilha "Pagamento do espaço". Sem a chave, ou com gateway que não assina por Pix, o checkout fica como antes.
- Assinatura criada fora do Pix que o Asaas não deixou apagar: log crítico e aviso ao Master com o id para cancelar no painel do gateway.
- O cartão não muda: mesmo JSON, mesmo caminho; um pedido Pix não ligado nunca é reaproveitado pelo cartão.
- Ponto (M19.1): coluna "Reconhecimento facial" na folha de ponto, por último, na tela (/ponto e ficha do colaborador), no PDF e no XLSX (coluna K). O dia mostra "Sim" (rosto conferido), "Não" (batida sem a facial com o evento "Facial não conferida") ou vazio (sem reconhecimento facial), com a legenda do vazio. Na tela, a dica traz o detalhe por batida; no PDF e no XLSX, "Não (Saída)" diz quais batidas.
- A batida guarda o resultado em `registro_ponto.facial_conferida` (migration `Version20261202170000`, sem backfill: as batidas antigas ficam vazias). O valor é decidido antes do INSERT, com a mesma regra do evento "Facial não conferida", e a batida ajustada leva o da original.
- O PDF: as colunas estreitas cederam a folga para a nova (a observação mantém a largura). Quando os nomes das batidas não cabem, saem as iniciais ("Não (E, S)"), explicadas na legenda. O valor entra inteiro nos dados assinados, e só no dia que o tem, então as folhas emitidas e os aceites de antes continuam conferindo.
- O XLSX: título, período, regime, empregado, observações, assinaturas e rodapé vão até a coluna K.
- O backup do ponto leva `facial_conferida` em cada batida.

### Alterado

- Colaboradores (`/tenant/{id}/users`, desenho 20): o círculo `.av` mostra a foto do perfil de quem tem foto, na lista dos ativos, na seção "Desligados", no "Ver" do desligado e na ficha do colaborador. Sem foto, ou se a foto não carregar, voltam as iniciais. Mesmo tamanho e cor do `.av`; a foto sai da rota `app_profile_foto_serve`, a mesma do avatar da pasta. Ativos pelo mapa `findFotoPorColaboradores` (uma consulta) e desligados na mesma consulta da lista de desligados: nenhuma consulta por pessoa.

### Corrigido

- Facial do Ponto no modo conferir: antes da prévia e da câmera, a tela aplica a mesma cerca do toque (`externoAntesDaCamera`). Fora do raio, com o trabalho externo liberado no escritório, a janela do trabalho externo abre primeiro; o "Registrar" dela devolve o tipo e o motivo à facial (`continuarComExterno`), que segue para a prévia do alerta (uma vez) e a câmera (uma vez). A batida sai num toque só, externa, com o rosto e a confirmação do alerta. Cancelar a janela não abre a câmera. Dentro do raio, sem posição, em home office ou sem o trabalho externo, nada muda; o servidor continua conferindo tudo.

### Segurança

- API para o FinBlue (spec `configuracoes-m8-secoes-e-finblue` §4.1): escritório com a conta suspensa ou excluída pelo Master, ou suspensa a pedido do primário, recebe `403 escritorio_suspenso` em `GET /api/finblue/pastas` e em `POST /api/finblue/vincular` (o código não é gasto). O vínculo continua e volta a responder quando a conta voltar; `POST /api/finblue/desvincular` segue liberado. Sem migration.

## [3.21.0] - 2026-12-02

### Adicionado

- Configurações: seção "Integrações" com o vínculo ao FinBlue (spec `configuracoes-m8-secoes-e-finblue` §4 e §4.1), só para o usuário primário do escritório (o Master não vê). O primário gera um código de vínculo de uso único que vale 10 minutos; o FinBlue troca o código por um token. Rotas da tela: `GET /perfil/configuracoes/finblue` e `POST /perfil/configuracoes/finblue/{codigo,cancelar,sincronizar,desvincular}` (CSRF do modal; secundário recebe 403). API para o FinBlue, sem cookie nem sessão (firewall novo `finblue_api`, público no `access_control`): `POST /api/finblue/vincular`, `GET /api/finblue/pastas` (Bearer, página com `desde`, `cursor` e `limite` de 1 a 200) e `POST /api/finblue/desvincular`; limites de 10 pedidos por minuto por endereço no vincular e 60 por minuto por token nas pastas (429 com `Retry-After`). Tabela nova `integracao_finblue` (migration `Version20261202140000`), com só o resumo SHA-256 do código e do token; incluída na purga do escritório. Histórico pelo registro de auditoria. Pasta em segredo de justiça, com cadeado ou excluída nunca sai pela API.
- Reconhecimento facial do Ponto (M19.1, PR 4): a conferência do rosto na batida. `POST /ponto/batida` aceita `facial: {desafio, quadros}`; depois da cerca e do alerta e antes de gravar, confere o desafio de uso único, o limite de 5 tentativas a cada 10 minutos, o motor e a comparação com o template decifrado (cosseno, limiar 0,363, `ComparacaoFacial`). Rosto conferido: a batida grava com o método facial na trilha (" · facial"), no comprovante ("Facial") e em `data.metodo`, e o acerto soma no cadastro no mesmo commit. Falha: 422 com `facial: {motivo, detalhe, falhasSeguidas, semFacial, batidaNormal}`, a falha contada num commit próprio e nenhuma batida. Motor fora do ar ou template ilegível: a batida entra pelo sistema, com o evento "Facial não conferida" (`indisponivel`) ligado a ela.
- `semFacial: {motivo}` (`falhas`, `sem_camera`, `recusa`, `sem_internet`): a batida pelo sistema grava o evento "Facial não conferida" com `registro_id` e `motivo`, no mesmo commit; `falhas` exige 3 falhas seguidas e as zera. `POST /ponto/facial/nao-conferida` continua, mas agora só confere se o "Registrar sem facial" vale (não grava nada). Facial obrigatória (só para quem autorizou e tem template): batida sem facial nem motivo volta 422 `facialObrigatoria`; a batida guardada sem internet entra como `sem_internet`.
- Nova rota `GET /ponto/batida/previa?tipo=` (`ponto_batida_previa`), só leitura: o alerta da batida (intervalo, interjornada, 7º dia) antes de abrir a câmera, no mesmo formato da resposta da batida.
- Tela: o botão da facial aparece também para quem já tem o cadastro (`data-modo="conferir"`), com a prévia do alerta antes da câmera, a conferência na própria batida, "Identidade confirmada por facial" só com o rosto conferido e "Registrar sem facial" ligado à batida. Com a facial obrigatória, a primeira batida logo depois do cadastro facial (até 90 s, uma vez, marca na sessão `CadastroFacialRecemFeito`) entra pelo sistema; o trabalho externo e o alerta já confirmado seguem pela câmera e pelo registro sem facial.
- Foto da batida facial: com a opção "Guardar foto de cada batida facial" marcada, depois do commit da batida com o rosto conferido o primeiro quadro é guardado cifrado (`CofreDaSelfie::cifrarComContexto`, contexto com escritório e registro) na categoria nova isolada `PONTO_FOTO_FACIAL`, em `uploads/pastas/ponto-facial/<escritório>/AAAA-MM-r<registro>.cifrado`, fora do espelho do R2. Falha ao guardar vai só ao log; a batida fica. Sem migration.
- `app:purgar-dados-expirados` ganha o passo das fotos faciais vencidas (`PurgarFotosFaciaisVencidasUseCase`): por escritório, apaga os meses com mais meses que o prazo escolhido (6, 12 ou 24), também para quem desligou a opção depois; `--dry-run` só conta.

## [3.20.0] - 2026-12-02

### Adicionado

- Sedes do escritório: o campo "Localização" do mapa sugere lugares enquanto se digita (a partir de 3 letras), com nome, endereço e cidade/UF; ao escolher, o mapa centraliza e o marcador vai até o lugar. As sugestões vêm do Photon (komoot, gratuito, sem chave), com espera de 300 ms, cancelamento do pedido anterior, respostas guardadas na página, carregando discreto e aviso de vazio e de erro; resposta antiga nunca cobre a nova. O Buscar e o Enter sem sugestão marcada seguem no Nominatim, melhor no número da casa e no CEP. Sede, coordenadas, raio e regras do ponto não mudam.
- Cadastro pelo Ponto: `/cadastro?produto=ponto` passa a valer (`ProdutoDoCadastro::PERMITIDOS` agora tem `voto` e `ponto`). O escritório criado assim nasce com a contratação do Ponto (origem cadastro, pelo dono), sem os marcadores do Expediente e sem a liberação do Voto, e o login abre na tela do Ponto (`ponto_index`, pela `PaginaInicialDoEscritorio`). Vale para o cadastro por e-mail, Google e Facebook, como no Voto.
- O "Criar conta" mostra o aviso "Esta conta vai nascer só com o BlueJus Ponto..." com o link para a conta completa (catálogo `entrada`, pt_BR e en).
- Novo `scripts/vps/vhosts/ponto.conf.https-pendente`: vhost de ponto.bluejus.com.br que serve só a página estática do Ponto (repositório sites-bluejus, projeto `ponto/`), sem container nem PHP. Fica pendente até o DNS e o certificado.
- Configurações: seção "Cores e contraste", com intensidade das cores (Padrão, Mais viva, Forte) e modo para daltonismo (Vermelho e verde, Azul e amarelo), por usuário e escritório (chave `aparencia.cores` em `preferencia_usuario`, rota `POST /perfil/configuracoes/cores`). O filtro vale em todas as telas pelo `<html>`; "Restaurar padrão" volta também as cores.
- Spec `docs/specs/configuracoes-m8-secoes-e-finblue.md`: inventário das seções que faltam no modal e proposta do vínculo com o FinBlue.
- Configurações: seção "Módulos do escritório" com um interruptor por módulo (Demandas, Minhas Metas, Push Processual, Assinatura, Agenda, Trabalho Externo, Ponto Eletrônico, Voto, Cálculo, Service Desk, Cobranças, Kanban e BlueJus IA), só os que o escritório tem. Vale para o escritório inteiro; altera o usuário primário ou o Master (rota `POST /perfil/configuracoes/modulos`); os outros veem a lista travada. Tabela nova `modulo_do_escritorio` (migration `Version20261202130000`), com quem alterou e quando, no registro de auditoria. O módulo desligado some do menu lateral e da barra do topo e a rota dele responde 403 (`BloqueioDeModuloDesligado`); rotas públicas e o Master passam. Com a BlueJus IA desligada, a conversa com a IA sai da lista da Central e as rotas `central_ia_*` também fecham. "Restaurar padrão" do primário religa todos.
- Configurações: seção "Nomes das colunas do Expediente", com 9 campos (até 24 caracteres; em branco, o nome padrão), por usuário e escritório (chave `expediente.nomes_colunas` em `preferencia_usuario`, rota `POST /perfil/configuracoes/colunas`). O nome vale no título da coluna da Lista do Expediente e das Minhas Demandas, no menu "Colunas da tabela" e no cabeçalho do CSV exportado. "Restaurar padrão" limpa os nomes também.
- Reconhecimento facial do Ponto (M19.1, PR 3): a tela inteira. No cartão "Registrar Ponto", o botão "Registrar com reconhecimento facial" e, com a opção "Obrigatória em toda batida" do escritório, o botão principal vira "Bater Ponto com facial". A janela "Cadastro facial" pede a autorização (ou a recusa) pelas rotas `autorizar` e `recusar`, e a tela cheia ganha a fase da câmera com a prova de vida "Vire o rosto para a esquerda/direita". Na batida do cadastro a etapa "Identidade confirmada" fica de fora e a linha de baixo diz "Cadastro facial feito. Registrado no sistema".
- Novas rotas JSON da própria pessoa: `POST /ponto/facial/desafio` (sorteia o lado do giro, guardado na sessão por 90 segundos e de uso único), `POST /ponto/facial/cadastrar` (de 6 a 12 quadros JPEG; limite de 5 tentativas a cada 10 minutos por pessoa; grava o template cifrado e os contadores de tentativas e falhas) e `POST /ponto/facial/nao-conferida` (depois de 3 falhas seguidas, grava o evento "Facial não conferida" na trilha e zera as falhas seguidas, no mesmo commit; tentativas e falhas totais ficam). Depois do cadastro a batida segue pelo `POST /ponto/batida`, com método sistema; quem já tem template não vê o botão neste PR (a conferência do rosto na batida chega no PR 4).
- Configurações do Ponto: "Uso da facial", "Guardar foto de cada batida facial" e "Guardar fotos por" (só para quem gere o Ponto; travadas com a função desligada no Master), a linha da situação da pessoa e "Excluir meu cadastro", que abre a janela de confirmação "Excluir cadastro facial" (a mesma moldura da remoção de sede e feriado); só o "Excluir" da janela apaga, e o aviso diz "Cadastro facial excluído.". A aba aparece também para quem só tem a facial disponível e, com a facial desligada no Master ou no escritório, para quem ainda tem cadastro facial (só a linha da pessoa e o "Excluir", pela LGPD).
- JS novo `js/ponto-facial.js`; textos no catálogo `ponto_cartao` e `ponto_config` (pt_BR e en). Sem câmera (navegador sem suporte, permissão negada ou 2,5 segundos sem imagem) a tela explica e oferece a batida normal; o mesmo vale para toda recusa que não é falha da captura (facial desligada, cadastro já feito, sem autorização, sessão vencida, serviço fora do ar). Com a facial desligada ou o cadastro já feito, a facial sai da tela e o botão principal volta à batida de sempre. As recusas de `POST /ponto/facial/{desafio,cadastrar}` trazem o `motivo`, e a de quadros inválidos traz as falhas seguidas reais da pessoa. O cadastro confere de novo, com o registro travado, se o template já existe, e grava o template e a tentativa no mesmo commit.
- Métricas agregadas (desenho 10 Login v137, `bj-metricas.js`): `public/js/metricas.js` conta acessos, telas por módulo, conversões (Pedido de espaço, Assinatura de espaço, Conta criada) e a origem da visita, e manda ao servidor (`POST /metricas`, pública, com limite por IP). Acessos, telas e conversões só com o consentimento de desempenho; a origem só com o de publicidade; erros de tela sempre. Tabela `metrica_dia` (dia, tipo, chave, total), sem pessoa, IP ou navegador.
- Registro do consentimento de cookies no servidor (`POST /cookies/consentimento`, pública, com limite por IP): tabela `consentimento_cookies` com a escolha (aceitou, recusou, personalizou), as três categorias, a versão, a data e o usuário logado (nulo para visitante). O aviso e a janela de cookies não mudaram; só passaram a mandar a escolha.
- Painel do Master: seção nova "Métricas e cookies" (desenho 05 Perfis 1.2, `metr`), com período de 7 a 90 dias, cinco indicadores, gráfico de acessos por dia, uso por módulo, conversões e origem, consentimento de cookies e o catálogo de cookies e armazenamento; dados de demonstração só no navegador. Leitura por `GET /master/dados/metricas`, só do Master.
- Migration com as duas tabelas novas.

### Alterado

- Contribua, versão 136 do desenho (08 Contribua e 05 Perfis, `bj-plano.js`): toda liberação das opções de compra de espaço extra (pedido aprovado ou uso em 97%) vale pelas horas de exibição da configuração, contadas de quando foi gravada (`LiberacaoDasOpcoesDeEspaco::origem` e `visiveisAte`; `RetratoDoEspaco::liberadaAte`). Vencido o prazo, os pacotes voltam a ficar recolhidos; a marca dos 97% é gravada uma vez só e não volta sozinha.
- Compra concluída: quando passa a valer um plano pago, `PlanoVigenteDoEscritorio` recolhe as opções (`OrigemDaLiberacao::Fechada`). Plano pago deixa de ver os pacotes sempre; para dobrar de novo, o escritório solicita mais espaço. Cancelar a assinatura continua em Meu Perfil.
- Liberação automática: com a chave ligada, `SolicitarMaisEspacoUseCase` grava o pedido já liberado (sem Master que decida), libera as opções na hora e devolve `liberado: true`; o modal global mostra "Opções liberadas" com "Ver opções". Sem aviso ao Master e sem e-mail. Na trava do escritório, o espaço é relido: clique duplo não grava outro pedido nem reinicia o prazo, e um pedido pendente de antes da chave ligada é o que sai liberado. Desligada, o fluxo antigo segue (o Master analisa cada pedido).
- Painel do Master, Financeiro > Pagamentos e atalhos: caixa "Compra de espaço" com a chave "Liberar as opções de compra automaticamente", a linha fixa "Cartão de crédito" (Sempre ativo) e o campo "Tempo de exibição das opções de compra" (1 a 720 horas). Rota `POST /master/compra-de-espaco` (`ConfigurarCompraDeEspacoUseCase`), auditada. O Pix recorrente do desenho fica para a frente M12.1.
- Migration `Version20261202100000`: colunas `liberacao_automatica` (padrão ligada, decisão do dono, desvio do desenho que nasce desligado) e `horas_de_exibicao` (padrão 24) em `contribua_configuracao`.
- Página Contribua: depois do texto da liberação, "Ficam visíveis até dd/mm/aaaa, hh:mm; depois disso, basta solicitar de novo."
- Pasta: linha do tempo conforme a versão atual do desenho 02 EXPEDIENTES. A faixa "Últimos acontecimentos" ganhou setas para os lados e perdeu a barra de rolagem; a linha do tempo só reserva espaço à direita quando há carimbo da situação; cada fase tem no máximo 96px e o contador de registros ficou com canto de 4px.
- Aviso de cookies no visual do desenho 10 Login (versão 137): caixa discreta no canto inferior esquerdo com Aceitar, Recusar, Personalizar e "×" para decidir depois (adia até fechar o navegador), e janela "Cookies e privacidade" com as 4 categorias e o que cada uma guarda.
- O aviso aparece no momento do desenho: no login e no cadastro, depois que a pessoa começa a digitar a senha; na página de vagas, logo depois que ela abre; nas telas do sistema, depois do primeiro clique. O link e o item "Cookies" abrem direto a janela de preferências.
- A escolha continua no cookie `bj_cookies` (mesmo formato) e o Google Ads continua recebendo a atualização do consentimento.

## [3.19.0] - 2026-12-01

### Adicionado

- Recompensas, pagamento: ao dar baixa num pagamento, o indicador que tem e-mail recebe "Pagamento da sua recompensa BlueJus: R$ X". O e-mail sai depois de gravada a baixa; se falhar, a baixa continua valendo. Repetir a mesma baixa não manda o e-mail de novo.
- Painel do Master, Recompensas, extrato: nova coluna "E-mail enviado" / "Sem e-mail" (em cinza quando o lançamento não gerou e-mail, inclusive os anteriores a esta versão).
- Painel do Master, Recompensas: botões "Avisar saldo que aumentou" e "Avisar sem indicação no mês". O painel mostra quantas pessoas recebem, pede confirmação e manda pela fila de e-mails do Comercial (com a cota diária). Quem se descadastrou da lista de recompensas não recebe.
- Painel do Master, Recompensas: o menu de cada indicador ganha "Enviar extrato por e-mail" (saldo e os 60 lançamentos mais recentes).
- Banco: coluna `email_enviado_em` em `lancamento_de_recompensa` (migration `Version20261201210000`). Avisos em massa e extratos enviados ficam na auditoria da plataforma.

### Corrigido

- nginx de produção: `Permissions-Policy` passa de `camera=()` para `camera=(self)` nos dois blocos com TLS. Com `camera=()` o navegador recusava a câmera sem perguntar, e a selfie da assinatura da folha do Ponto (v3.18.0) e a leitura de QR Code da aba Validar da assinatura eletrônica não abriam a câmera em produção. Microfone segue bloqueado. Teste novo `CameraNoNginxDeProducaoArquiteturaTest` e runbook da selfie atualizado.

## [3.18.0] - 2026-12-01

### Adicionado

- Folha de ponto em PDF: código de barras Code 128 (conjunto B) com o código de validação da folha (`BJF-XXXX-XXXX-XXXX`), no canto direito do quadro "Base Legal", com o código escrito embaixo (pedido de 01/12, M14.1). Escrito sem biblioteca nova. O nome do escritório no alto da folha perdeu o sublinhado, como no desenho de 01/12.
- Assinatura da folha com selfie e localização (M16.1): quando a regra pede, a janela "Assinar folha" mostra a caixa "Assinatura reforçada", abre a câmera para a selfie e registra a localização pelo navegador. Sem os dois, a assinatura é recusada.
- Regra: vale só com a função liberada pelo Master; depois, a escolha da pessoa (aba Jornada Personalizada em Colaboradores) e, sem escolha, a do escritório (Configurações do Ponto, nasce desligada).
- O que fica guardado: a selfie cifrada no cofre da assinatura eletrônica, a latitude, a longitude, a precisão e o horário da localização. O selo do aceite passa ao formato 2 e sela o código da selfie e a localização; o aceite antigo continua válido. Mexer nesses dados no banco faz a folha aparecer como alterada.
- A folha assinada assim mostra "· selfie e local lat, lng" no carimbo do aceite e a miniatura da selfie entre as duas linhas de assinatura. O selo da tela diz "Assinada em dd/mm/aaaa, com selfie e localização". A página pública de validação não mostra selfie nem localização.
- Aba Jornada Personalizada: chave "Assinatura da folha com selfie e localização", que grava na hora a escolha da pessoa, na jornada de hoje e nas já agendadas (salvar a jornada não mexe nela). Quem ainda não tem jornada própria segue o escritório e recebe um aviso ao tentar mudar.
- Migration `Version20261201190000` (aditiva): colunas `selfie_chave`, `latitude`, `longitude`, `precisao` e `localizacao_em` em `ponto_folha_aceite`, e `assinatura_com_selfie` em `jornada_colaborador`.

## [3.17.0] - 2026-12-01

### Adicionado

- Painel de cookies que a política de privacidade (cap. 10) já prometia: faixa no primeiro acesso com "Aceitar todos", "Recusar não essenciais" e "Personalizar" (as 4 categorias da política). A escolha fica no cookie `bj_cookies` (12 meses). Link "Cookies" fixo no rodapé do login e da página de vagas, no fim da política e no menu do perfil (a área logada não tem rodapé).
- Tag do Google Ads em Consent Mode v2 avançado (decisão do Samuel de 01/12): carrega negada (sem cookie) e passa a liberada quando a pessoa aceita no painel. Só nas páginas públicas do funil (vagas, entrada e cadastro, véu de entrada); nunca na área logada nem no Master.
- Conversão: os botões da página de vagas levam `origem=link&vagas=`; o cadastro criado vindo de lá envia uma conversão ao Google Ads (uma por cadastro), por e-mail, Google ou Facebook.
- Configurações globais do Master ganham o grupo "Google Ads" (ID da conversão e rótulo). Vazio = nenhuma tag. Sem migration.
- Painel do Master, seção "Financeiro": nova sub-aba "Service Desk", entre "Custos e infraestrutura" e "Campanhas" (pedido de 01/12, M10.3).
- Quatro números no alto: "Faturado no mês", "A receber", "Valor médio" e "Serviços oferecidos". Vêm do dado real do Service Desk: atendimento pago é o débito de um chamado no saldo pré-pago (estornado quando o chamado foi reembolsado); "a receber" são as recargas de saldo ainda não confirmadas.
- "Cobrança do Service Desk": cinco chaves (Cobrar o Service Desk, Pedir o aceite do cliente antes de cobrar, Cartão de crédito, Pix, Saldo pré-pago), gravadas na configuração global. "Cobrar" nasce desligada, porque hoje o Service Desk não cobra; as outras nascem ligadas. Por enquanto as chaves só ficam guardadas: passam a valer quando a cobrança do Service Desk existir.
- "Serviços e valores": lista dos serviços que podem ser contratados, com nome, valor em reais, "cobrado por" (chamado, hora, serviço fechado ou mês) e oferta, editáveis na própria linha, mais "Novo serviço" e excluir. Começa com os 5 serviços de exemplo do desenho. Valor acima de R$ 100.000,00, negativo ou inválido é recusado e o campo volta ao valor anterior.
- "Atendimentos cobrados": os 50 mais recentes (data, conta, serviço, forma, valor e situação), com filtro por situação. Os botões "Marcar como pago" e "Estornar" ficam para quando a cobrança passar pela integração bancária.
- Rotas novas (só Master, CSRF): `GET /master/service-desk`, `POST /master/service-desk/cobranca/{chave}`, `POST /master/service-desk/servicos`, `POST /master/service-desk/servicos/{id}` e `/servicos/{id}/excluir`. Tabela nova `service_desk_servico` (migration `Version20261201180000`, aditiva). As mudanças entram na Trilha de Auditoria da plataforma.

### Alterado

- Expediente (lista): linhas da tabela com mais respiro (16px nas colunas de texto, 12px em Prioridade, Marcadores e Situação, 10px em Responsável); o modo compacto não muda.
- Expediente (lista): botão de republicar na célula do número menor (22x22) e com o hover azul do desenho; contador com cantos de 4px.
- Expediente (lista): marcador da linha como botão de fundo transparente com ícone da pasta na cor do marcador e seta para trocar; sem marcador, a etiqueta ganha a seta.
- Expediente (lista): coluna "Réu" passa a se chamar "Réu/Parte" (tabela, menu de colunas e CSV), com as dicas "Réu ou parte contrária do cliente · clique para ordenar" e "Réus/Partes: A · B" (pt_BR e en).
- Expediente (barra): botão "Recebidas" sempre cinza, sem o verde de pendência; o número de pendentes fica vermelho de cantos 4px; hover azul sem aumentar o botão.
- Expediente (menu da linha): selo do "Quem colabora" com cantos de 4px.
- Expediente (lista): a prioridade de cada pasta é um botão na própria linha, com menu de 3 opções (Normal, Alta, Urgente) que grava sem recarregar a página; sem permissão de editar a pasta, aparece só o texto, sem seta.
- Expediente (menus): o X de fechar dos menus Situação, Prioridade e Marcador e o da janela Nova Pasta ganham fundo mais claro e borda fina.
- Expediente (responsável): o menu de responsável, no filtro e na linha, passa a ter o cabeçalho claro, com busca de 34px, X de 30px e hover azul; vale só no Expediente, com par no tema escuro.
- Expediente (título): título de 37px com o ícone da pasta de 36px e 30px de recuo no topo; botão "Lixeira" com medidas e hover próprios e a dica "Pastas com itens na lixeira que você pode restaurar" (pt_BR e en).
- Expediente (Lixeira): janela de 720px com cabeçalho azul, nota e linhas separadas por divisor; "Restaurar tudo" com contorno azul e "Excluir de vez tudo" em vermelho cheio; a confirmação de excluir de vez agora aparece na própria linha, com Cancelar e Excluir de vez, e chama o servidor como antes; estado vazio com ícone e "A lixeira está vazia."; o resultado das ações vai para o rodapé, em verde. Tema escuro com os pares.
- Minhas Demandas: sem mudança. As regras novas valem só no Expediente.
- Expediente (menu de prioridade): cores legíveis no tema escuro, teclado com Home e End, foco devolvido ao botão e aviso de erro se a sessão tiver expirado.
- Expediente (lista, telas estreitas): as colunas somem pela largura da própria tabela, não da janela: até 960px sai o Responsável, até 780px as Metas, até 620px a Ação (o Réu/Parte fica). Até 900px de janela a tabela tem 900px, rola de lado, o cabeçalho deixa de acompanhar a rolagem e o título e o corpo da página ficam com margens menores. Substitui os cortes de 19/10; as Demandas não mudam.
- Pasta (Documentos): confiança e contagens das sugestões com cantos de 4px; a faixa "Ganhe espaço" continua na tela durante a busca e a lista do "Revisar" abre com a entrada animada do desenho (respeita "reduzir movimento"); tamanhos na tela toda como no desenho ("380 KB" sem casa decimal a partir de 100, 1 casa abaixo); hover das linhas (#eef5fa) e dos itens da limpeza (#fffdf7) só dentro do explorador, com par no tema escuro; lápis do checklist com ícone de 12px; botão Revisar/Fechar com #a86200 (contraste 4,76:1).
- Pasta (Documentos): o "Atualizar" do painel de sugestões não recarrega mais a página: busca o painel refeito em `GET /pasta/{id}/documentos-sugeridos` (`pasta_documentos_sugeridos`, mesma permissão de ver a pasta; outro escritório dá 404) e troca só o painel, que continua aberto; o botão mostra "Atualizando…", não dispara duas vezes, o foco volta a ele e, em erro, o painel antigo fica com um aviso dentro dele (pt_BR e en).
- Painel do Master, Blog: cada artigo da lista ganha um botão antes do "Editar" (pedido de 01/12, M10.3). Artigo no ar mostra "Voltar para rascunho" e tira o artigo do ar (fica "Despublicado", como já acontecia pelo editor). Rascunho, agendado ou despublicado mostra "Publicar". Se o artigo não passa nas regras de publicação, os motivos aparecem na caixa de mensagem da lista. As outras ações da linha continuam.
- Painel do Master, Planos e armazenamento: "Ajustar" agora edita o preço por mês e o espaço dentro do próprio cartão, com "Salvar", "Cancelar", "Restaurar padrão" (preenche os valores de fábrica do plano; grava só no Salvar) e a nota "Vale para novas assinaturas e renovações.". O link "Mais opções (nome, usuários, descrição, ativo)" abre a janela de edição completa, que continua existindo.
- O Plano Free continua sem preço: o pedido de cobrar no Free é recusado pelo servidor e o motivo aparece no cartão.
- `GET /master/dados/planos` passa a trazer o padrão de fábrica de cada plano (`padraoCotaGb`, `padraoPrecoCentavos`).

## [3.16.0] - 2026-12-01

### Adicionado

- Atalho `/vagas` (pedido M5.3): responde 301 para `/vagas-juridicas`, levando a query string (`/vagas?p=esc` abre em "Quero contratar"). Rota `trabalho_externo_vagas_atalho` em `AtalhoDasVagasController`, liberada sem login no `security.yaml` (`^/vagas/?$`). O nginx de produção já manda o `/vagas` para o PHP; nada muda lá.
- O atalho não entra no sitemap: o endereço indexado continua sendo `/vagas-juridicas`.
- Painel do Master, seção "Recompensas": novo bloco "Caixa de recompensas" no alto da seção, antes dos números do programa (pedido de 01/12, M10.3). Mostra o saldo do caixa (verde, ou vermelho quando não cobre o que os indicadores têm a receber), o total "a pagar aos indicadores", um aviso de falta e os 6 últimos movimentos (data, descrição e valor, "+" verde na entrada e "−" vermelho na saída).
- "Aporte" abre uma janela com o valor e a origem (padrão "Aporte do Master"). "Repassar receita do mês" mostra o percentual, a receita e o valor, e só grava depois da confirmação; o servidor calcula a receita mensal recorrente das contas ativas (plano, pacote e convênio) e o repasse, e recusa com "Sem receita no mês para repassar." quando dá zero. O campo "Repasse automático" (0 a 100%, padrão 20) fica gravado na configuração global (`indicacao.repassePercent`).
- Dar baixa passa a sair do caixa: o servidor trava o caixa e recusa o pagamento acima do saldo ("Caixa de recompensas insuficiente (saldo R$ X). Faça um aporte antes de pagar."). Cada baixa grava uma saída "Pagamento a <nome>" na mesma transação, para qualquer forma de pagamento.
- Rotas novas (só Master, CSRF): `POST /master/recompensas/caixa/aporte`, `/caixa/receita` e `/caixa/repasse`; o `GET /master/recompensas` traz o `caixa`. Tabela nova `recompensa_caixa_movimento` (migration `Version20261201160000`, aditiva). Aporte, repasse e troca do percentual entram na Trilha de Auditoria da plataforma.
- Edição do colaborador (`tenant/edit_user_role`) no desenho 20 (pedido M8.2, spec editar-colaborador-desenho-20): botão "Colaboradores" no topo, cabeçalho com avatar, nome (lápis "Alterar nome" no próprio cabeçalho), e-mail · código, selo do perfil e "Ativo"; abas do desenho (mesmos ids e `?tab=`); Perfil e Senha, Dados Pessoais e Acessos Específicos com os componentes do desenho; desligamento confirmado dentro da página, com o substituto de antes; salvar por aba (D1).
- Abas de ponto (Jornada, Home Office, Batidas, Justificativas, Horas pagas) na pele do desenho, sem mudar regra nem dado enviado ao servidor (CSS `colaborador-ponto.css`); dias da semana em botões; corrige a carga do bloco que aparecia como "8:00/dia/dia".
- "Conceder acesso a uma pasta" na aba Acessos (D5): busca por número, cliente ou ação e permissões Ver, Editar e Excluir; mesma permissão e mesma gravação da aprovação de pedido de acesso (`AcessoDoColaboradorController`, `ConcederAcessoAPastaUseCase`).
- Desligado (etapa 3): campo "Motivo" na confirmação do desligamento, gravado em `saida_da_equipe.motivo_texto` (migration `Version20261201170000`, aditiva); "Ver" na lista de desligados abre a ficha em leitura (`app_tenant_user_desligado`, todas as abas desabilitadas, aviso com o motivo); "Reativar colaborador" manda um convite novo com o perfil escolhido (`app_tenant_user_reativar`, mesmo caso de uso do convite). O ponto da ficha saiu de `TenantController::editUserRole` para `FolhaDoPontoNaFicha`, sem mudar regra.
- Título "Colaboradores" na barra do topo da lista e da edição.
- Menu do perfil (M11.2, desenho `bj-topo.js`): entra "Configurações" (`bi-gear`) depois de "Indicar o BlueJus". "Trocar de conta" sai do menu e passa para o modal Configurações (seção Conta). "Convites do escritório" mantém a regra de quem vê.
- Menu do perfil com os valores do desenho: caixa, cabeçalho (X com borda, selos um por linha), cores do e-mail, dos selos e dos rótulos, bloco "Exclusivo do Master" com fundo lilás e filete, selo "novo" das Novidades, Contribua sem o coração vermelho e só o texto "Sair" em vermelho. O ícone do Master segue o lilás do sistema (M5.2). Dica de "Ajuda e atalhos" com o texto do desenho.
- Modal Configurações (M12.1, desenho `bj-config.js`), componente do próprio desenho: seções Conta (Minha conta e Trocar de conta), Acesso guiado (abrir o guia e "Abrir sozinho para quem ainda não concluiu") e Menu superior (12 atalhos com caixa e setas, "Restaurar padrão"). As outras 5 seções do desenho ficam para a próxima entrega (spec `docs/specs/menu-config-guia-m11-m12.md`).
- Barra branca do topo (`.navtop-subnav`) passa a seguir a ordem e as marcas de cada pessoa, por `menu_usuario/_atalhos_topo.html.twig` (mesma fonte da lista do modal). Atalhos novos possíveis: Painel, Ponto Eletrônico, Voto, Cálculo e Service Desk. Cada atalho só aparece para quem abre a tela no menu lateral. A mudança no modal vale na hora, sem recarregar. Atalho que a pessoa ainda não via (ganhou acesso depois) entra com a marca do padrão.
- Acesso guiado de 17 passos (M11.1, desenho `bj-guia.js`): balão com passo N de M, A-/A+, Anterior/Próximo/Concluir, "Ver depois" e "Não quero ver mais", teclado (Esc, setas, Enter). Abre sozinho uma vez no Expediente; passo sem alvo na tela é pulado.
- Preferências gravadas no servidor, por pessoa e escritório, na tabela que já existe `preferencia_usuario` (chaves `topo.atalhos` e `guia.estado`), sem migration. Rotas `POST /perfil/configuracoes/atalhos` e `POST /perfil/configuracoes/guia` (CSRF `ajax`), no núcleo do catálogo de produtos.

## [3.15.0] - 2026-12-01

### Alterado

- Painel do Master > Configurações globais: dois grupos novos, "Links do rodapé da tela de entrada" (Termos, Privacidade, LinkedIn e Instagram: salvar endereço, abrir, restaurar o padrão, ocultar ou mostrar no rodapé) e "Quem recebe as mensagens de suporte". Cada botão grava na hora, nas mesmas rotas de antes (`/login/links/{chave}` e `/login/suporte/destinatario`), só para o Master (pedido de 01/12, M1.2c).
- Tela de login: saíram a edição do link pelo botão direito e o ⋮ "Quem recebe o suporte" do chat. O Master logado passa a ver a mesma tela de qualquer visitante, sem os links ocultos. O JS, o CSS e os textos sem uso saíram.
- Todas as telas: a barra azul do topo e a barra de abas seguem as medidas do desenho novo; o menu lateral e os painéis fixos acompanham a nova altura.
- Todas as telas: o botão do menu ficou maior e mostra quando o menu está aberto; o logo do BlueJus ficou um pouco menor.
- Todas as telas: as abas ganharam mais respiro, um espaço entre elas, uma sombra leve embaixo e o azul do desenho na aba escolhida.
- Nova aba ASSINATURA entre Push Processual e Agenda, só para quem tem o módulo de assinatura (a mesma regra do menu lateral).
- Dicas ao passar o mouse em Minhas Metas, Push Processual, Assinatura, Agenda e Trabalho Externo.
- Perfis: a tela de acesso restrito acompanha a nova altura do topo.
- Página pública `/vagas-juridicas` conferida item a item com o desenho "Vagas Publicas - VS 22.10.26" (cópia em `docs/design/vagas-publicas-22-10-26/`). Corpo da página já batia com o desenho; mudou o cabeçalho HTML.
- Página geral passa a entrar no Google: `meta robots` "index, follow" e sem o cabeçalho `X-Robots-Tag: noindex`. O link com token (`/vagas-juridicas/{token}`) continua fora do buscador, como no desenho, em que as vagas do link vêm depois do `#`.
- Título, descrição (`meta description`) e `og:title`, `og:description` e `og:type` com os textos do desenho, em português e inglês.
- Imagem de compartilhamento (`og:image`) passa a ser PNG (`bluejus-logo-cor-completo.png`): WhatsApp e redes não mostram o SVG de antes.
- Endereço com `#p=esc` abre direto em "Quero contratar", como no desenho (o `?p=esc` continua valendo).
- Textos do `vagas-publicas.js` (aviso depois da inscrição e erros do formulário) saíram do código para o catálogo `trabalho_externo.vagas_publicas.js.*`, em português e inglês; o arquivo entrou na conferência `SemTextoFixoNosExtraidosArquiteturaTest`.
- Cadastro "Quero receber as vagas" conferido (pedido M5.2): grava no servidor (`InteressadoEmVagas`) e chega ao Trabalho Externo no painel de Currículos (contador de inscritos e CSV dos alertas). Nada faltava.

## [3.14.0] - 2026-12-01

### Adicionado

- Indicação: tela "Convidar Amigos" (/indicacao/amigos), aberta pelo item "Convidar Amigos" do menu lateral, com avisos, contadores (enviados, aceitos, aguardando, expirados ou cancelados), novo convite por e-mail, cópia do link de convite e a lista "Convites enviados" com filtro por situação, Reenviar (até 3 vezes), Cancelar e Limpar (um, selecionados ou concluídos).
- Indicação: o convite por e-mail vale 7 dias a partir do último envio. "Aceito" é quando o amigo cria a conta com aquele e-mail dentro da validade e confirma o e-mail.
- Indicação: o mesmo e-mail não recebe outro convite enquanto houver um em aberto ou aceito (vale também para a janela "Indicar o BlueJus").
- Banco: 4 colunas novas em indicacao (reenvios, ultimo_envio_em, cancelada_em, limpa_em), migration Version20261201120000.
- Indicação: o corpo do e-mail de convite "Convidar Amigos" pode ser trocado pelo Master no painel (Indicações do BlueJus), com "Salvar texto" e "Voltar ao padrão". {nome} vira o nome de quem convida; o botão "Criar minha conta" e o link continuam automáticos. Quem convida segue sem texto livre.
- Indicação: o texto fica em configuracao_global (chave indicacao.textoDoConvite), sem migration; a troca entra na Trilha de Auditoria. Limite de 1500 caracteres.
- Aba Documentos da pasta: painel de visualização ao lado da lista de arquivos (desenho 02 - EXPEDIENTES VS 31.10.26). Mostra o conteúdo do arquivo selecionado pelo VisualizadorDocumento, com nome, tipo, tamanho e data, botão de tela cheia e fechar; liga e desliga pelo Visualizar, pelo menu de contexto e por Alt+P; nasce ligado (preferência `pex:previa`) e nunca fica junto do painel de detalhes. Até 900px vira uma folha presa ao rodapé.
- Sedes do escritório: o campo de busca do mapa acha o lugar pelo nome (loja, escritório, fórum), além do CEP e do endereço. Com vários resultados, aparece uma lista para escolher (setas, Enter e Esc funcionam); com um só, o marcador vai direto. A busca prefere o que está perto da área aberta no mapa, sem esconder o resto.
- A busca usa o Nominatim do OpenStreetMap, gratuito e sem chave, dentro da política de uso: no máximo um pedido por segundo (fila única em `js/sedes-busca-lugar.js`, também para o caminho do CEP), sem busca enquanto se digita e sem repetir o mesmo pedido. A máscara do CEP só vale quando o campo tem apenas números.
- Painel do Master: a seção "Custos e infraestrutura" vira "Financeiro", com sub-abas Visão e projeção, Custos e infraestrutura, Campanhas e Pagamentos e atalhos (desenho 05 VS 03.11.26, pedido de 01/12, M10).
- Visão e projeção: cartões de receita recorrente, custo do mês, resultado e contas ativas (do mesmo JSON de `master_dados_custos`) e projeção de rentabilidade em 12 meses com 6 premissas editáveis, calculada no navegador e sem gravar.
- O modo campanha saiu do fim de "Comercial e e-mails" para a sub-aba Campanhas; o pagamento por cartão, os pedidos de espaço e a integração bancária saíram de "Planos e armazenamento" para a sub-aba Pagamentos e atalhos, com atalhos para Planos, Recompensas, Indicações e Comercial.
- Os links "Analisar pedidos" (aviso de espaço) e "Configurações no painel do Master" (página Contribua) abrem direto em Financeiro > Pagamentos e atalhos (`&fin=pag`).
- Painel do Master, Financeiro: nova sub-aba "Tela Contribuição" com um interruptor por bloco da página Contribua (campanha, convênio, perguntas, quem somos, espaço, Indique e ganhe, sugestões, apoio e suporte), pela rota `master_recurso_alternar` (pedido de 01/12, M1).
- Catálogo de recursos: 8 chaves novas `ctb-*` no grupo "Tela Contribuição" (também aparecem na aba Telas e recursos). Nascem ligadas, sem migration.
- Página Contribua: bloco desligado some para o usuário e o Master o vê marcado em vermelho (`bj-recurso-off`). A chave "Só Master" do Indique e ganhe saiu da página e vive só no painel do Master.
- O link "Configurar campanha (Master)" da janela da campanha abre o painel do Master em Financeiro > Campanhas (antes levava a uma âncora da página Contribua que não existe mais).

### Alterado

- Escritório: a tela Colaboradores (/tenant/{id}/users) segue o desenho 20 (VS 30.11.26): título, botões "Configurar Jornada" e "Convidar colaborador", nota, contadores (ativos, desligados, em home office, sem ponto eletrônico), busca por nome, e-mail ou código, filtro por perfil e linhas com iniciais, perfil e quantidade de acessos específicos.
- Escritório: nova seção "Desligados" no fim da lista, com quem saiu da equipe (código e perfil que tinha e data da saída). Quem voltou ao escritório não aparece ali.
- Escritório: a linha inteira leva à edição do colaborador. A ordenação pelos títulos das colunas continua. A lista item a item dos acessos específicos fica na aba "Acessos" da edição; o botão "Voltar" saiu.
- Menu lateral: o item "Convidar Usuários" no começo do ADMIN deu lugar a "Convidar Amigos", último item do ADMIN, que abre a janela de indicação do BlueJus (o amigo abre conta própria, separada do escritório).
- Menu do usuário: "Convites do escritório" passa a aparecer também para quem tem a permissão de convidar usuários, não só para o titular e o Master. É o caminho dos convites da equipe.
- Painel do Master, ajustes ao desenho 05 VS 03.11.26 (pedido de 01/12, M10.3): faixa de 4 números no Convênio de "Planos e armazenamento" (contas no convênio, assinaturas de espaço, receita mensal de espaço, Free acima de 90%).
- Visão geral na ordem do desenho (Mapa, Faixa etária, Metas de divulgação); "Comercial e e-mails" com o Relatório de campanhas logo depois da Central de envios.
- Rótulos do desenho: "Avançar de fase ao atingir a meta", botão "Backup" em Desempenho e ícone do Blog `bi-journal-text`.
- Painel do Master: nova seção "Trabalho Externo" (`#sec=te`, depois de "Recompensas") com as configurações globais da Central: visibilidade da aba (e motivo da suspensão), disponibilidade da Central e "aceitar só rascunhos", permissões da Equipe do Master, privacidade para contas externas e, com a aba de vagas ativa, alertas de vagas, mensagens motivacionais, tempo padrão, divulgação máxima e candidatos enviados, com o link "Ver exemplo de mensagem", que abre o exemplo na tela do módulo (pedido de 01/12, M1.2).
- Cada mudança grava na hora, pelo mesmo endpoint `trabalho_externo_configuracao` (só Master), e o estado é lido das rotas JSON do módulo. Sem tabela nem migration.
- Tela do Trabalho Externo: o menu do Master perdeu as configurações (modais "Equipe e privacidade" e "Ofertas, avisos e mensagens", visibilidade, Central e alertas de vagas). Ficam "Campanha por e-mail" e "Copiar link da aba", e um link "Configurações no painel do Master" leva à nova seção. O JS e o CSS que ficaram sem uso saíram.

### Corrigido

- Painel do Master, seção "Custos e infraestrutura": voltou a carregar. Desde a primeira sincronização dos vínculos de convênio (25/11), a conta sem vínculo chega ao painel com o convênio vazio, e a apuração da receita recusava esse vazio com erro 500 (`ApuracaoDeCustos::convenioEmCentavos`), deixando o Mês e as tabelas em branco com o aviso "Não foi possível carregar os custos". Agora a conta sem convênio entra na receita só com o preço do plano.

## [3.13.0] - 2026-11-27

### Alterado

- Painel do Master, seção "Planos e limites": no fim, as configurações que ficavam na página Contribua. São o pagamento por cartão (gateway, chave pública, links dos pacotes, carência e as últimas assinaturas, com "Confirmar pagamento"), os pedidos de espaço dos escritórios (Liberar e Recusar) e a integração bancária (API), com o "Testar mensagem de prêmio".
- Painel do Master, seção "Comercial e e-mails": no fim, o modo campanha (BlueJus Black), com os pedidos de devolução e os Pix aguardando.
- Página Contribua: para o Master, fica só o atalho "Configurações no painel do Master" e a prévia das opções de compra. As rotas, as permissões e as regras não mudaram.

## [3.12.0] - 2026-11-27

### Adicionado

- Central de envios do Master: ao confirmar o envio de uma campanha, o Master escolhe a base legal (consentimento, execução de contrato ou legítimo interesse). Sem ela, a campanha não sai. A base legal aparece no detalhe da campanha no Relatório e fica na trilha do envio. O conector do Claude também passa a pedir a base legal ao criar campanha.
- O Relatório de cada seção (Comercial e e-mails, Indicações do BlueJus) mostra só as campanhas e os testes enviados por ela. As campanhas antigas que podiam ter saído de qualquer uma das duas continuam aparecendo nas duas.
- Modelo de e-mail: campo novo "Sem nome, usar", com o texto que entra no lugar do nome de quem não tem nome cadastrado. Vazio, vale "colega", como antes.
- A prévia da campanha mostra o rodapé do público escolhido.
- Painel do Master, "Contas e escritórios": novo filtro "Pagantes" no seletor de situação. Mostra só as contas com assinatura do Contribua paga e valendo hoje; as que estão em carência (cobrança recusada ou renovação atrasada) aparecem com etiqueta própria. Sem nenhuma, a lista diz "Nenhuma conta pagante ainda.".
- Cada conta pagante ganha, embaixo do plano, a etiqueta com o plano assinado, o valor por mês e até quando vale.
- Novo filtro por plano na mesma lista. Ele também vem pelo endereço (`#aba=painel&sec=contas&plano=<código>`), para outras telas do painel levarem direto à lista filtrada.
- As seções "Armazenamento" e "Planos e limites" viraram uma só, "Planos e armazenamento": primeiro os cartões de plano e a chave do Convênio OAB, depois a duplicidade, as faixas de alerta e o ranking "Contas por consumo". Nada saiu. O endereço antigo da seção Armazenamento abre a nova.
- Nos cartões de plano, o número de contas fica em destaque e abre "Contas e escritórios" já filtrada pelo plano.
- No ranking "Contas por consumo", nova coluna Plano e filtros por plano e por situação (faixa de consumo ou sem limite).
- O Master pode escolher o código de um convênio (ex.: OABDF2026) ao criar ou editar. Em branco, o sistema continua sorteando. O código vale com maiúsculas ou minúsculas, de 4 a 16 letras e números, e não pode repetir o de outro convênio.

### Alterado

- Contribua, checkout "Pagamento do espaço": a chave "Ampliação de GB automática" passa a vir ligada para o escritório que ainda não escolheu. Quem já ligou ou desligou a chave continua como escolheu.
- Contribua, checkout: ao voltar da página de pagamento ("Pagamento enviado"), o resumo da esquerda passa a mostrar o espaço comprado, o espaço de hoje, o Subtotal e o Total mensal. Antes esses campos apareciam vazios.
- Assinatura eletrônica, Documentos, Lixeira: "Excluir definitivamente" (individual e em massa) agora também apaga documentos enviados e assinados, não só rascunhos. Quando a seleção tem algum documento com assinatura, a tela pede uma confirmação avisando que as evidências (signatários, registros e versões do PDF) saem de vez. O servidor recusa (409) a exclusão de enviados sem a confirmação (`confirmar_enviados`). A cópia salva na pasta não é tocada.
- Central de envios do Master, "Importar lista (CSV)": depois de ler o arquivo, aparece o resumo "N linha(s) lida(s), X válida(s), Y repetida(s), Z inválida(s)" (e as vazias, quando houver), e o botão "Baixar linhas recusadas (CSV)" baixa as linhas que ficaram de fora, com o número da linha no arquivo e o motivo (e-mail inválido, repetido ou linha vazia). O relatório é feito na hora, a partir do arquivo enviado; nada fica guardado.
- O número do cartão "Importar lista (CSV)" e do "Individual" passa a contar os e-mails válidos sem repetidos (o mesmo e-mail em maiúsculas contava duas vezes).
- A confirmação do botão Enviar mostra, abaixo da pergunta, o modelo do e-mail, a origem do público (o cartão escolhido e, no CSV, o nome do arquivo) e até 3 endereços de amostra, com "e mais N".
- Painel do Master, Comercial e e-mails, botão "Simular novo cadastro": passa a abrir uma janela que pede o e-mail de destino (já vem o do Master, e dá para trocar) e envia de verdade os dois e-mails que uma conta nova recebe: a confirmação do e-mail e as boas-vindas, com os mesmos modelos e "[TESTE]" no começo do assunto. As boas-vindas só saem se a automação estiver ligada, como num cadastro de verdade.
- Nenhuma conta, escritório ou indicação é criada, e os envios ficam fora dos números das automações. Os dois aparecem em "Últimos disparos". Limite de 30 simulações por hora.
- Push Processual, aba Processos da OAB: o cartão "Sem pasta" passa a contar todos os processos sem pasta (acompanhados mais os números que a OAB trouxe em publicações e ainda não são acompanhados). A lista aberta pelo cartão e a exportação com esse filtro trazem o mesmo conjunto.
- Push Processual: a aba "Processos da OAB" passa a se chamar "Processos dos Tribunais". As subabas ficam na ordem Acervo por jurisdição, Processos acompanhados e Processos relacionados, e a tela abre pelo Acervo. Os cartões de cima levam para Processos acompanhados.
- Editar Permissões, aba Batidas de Ponto: a página fica mais larga e as células mais justas, para a folha caber inteira.
- Meu Perfil, cartão Convênio: o botão "Aplicar código" fica alinhado ao campo, com a mesma altura.
- Central de envios do Master: o rodapé dos e-mails de campanha passa a dizer por que a pessoa recebeu conforme a origem dela: tem conta no BlueJus, confirmou o endereço na Base de contatos ou nos alertas de vagas, está numa lista de contatos profissionais importada pelo BlueJus ou foi incluída pela equipe. A prévia, o e-mail de teste e o "Encaminhar" do Relatório mostram a mesma frase. O link "Não quero mais receber", a Política de Privacidade e o descadastro em um clique continuam iguais.

### Corrigido

- Central de envios do Master: ao trocar o CSV, a contagem, o filtro "Todos (n)" e o cartão passam a refletir só o arquivo novo; CSV salvo pelo Excel (Windows-1252) é lido com os acentos certos.
- Os contadores da Central se atualizam após confirmar uma campanha, e a lista de campanhas se atualiza sozinha (a cada 15 s) enquanto houver envio na fila ou em andamento, e ao fechar o detalhe.
- O nome no e-mail sai com a primeira letra maiúscula e o resto minúsculo ("FARLEI" vira "Farlei"); sem nome, "Colega" abre a frase com maiúscula.
- Indicar o BlueJus: a recusa (ex.: pessoa que já faz parte da conta) aparece como alerta e mantém Nome e E-mail preenchidos.
- Master, Indicações: a chave "Convites liberados" fica ligada quando os convites estão liberados e ganha um texto de ajuda; "Simular novo cadastro" avisa que nenhum e-mail é enviado; o teto de envios de teste sobe para 30 por hora.
- O convite deixou de dizer "é grátis para começar" (e-mail e WhatsApp).
- Mensagem do DataJud para a resposta HTTP 429 (LimiteExcedido) agora informa que o serviço do CNJ está sobrecarregado, em vez de sugerir excesso de consultas do usuário.
- A reconciliação noturna da cópia de segurança (`armazenamento:reconciliar-espelho`) agora repete até 2 vezes a conferência de um arquivo que deu erro (pausa de 2 s e 5 s) antes de contá-lo como `erro_de_consulta`. Só o erro que persiste nas 3 tentativas falha a rodada e dispara o aviso ao Master. Arquivo ausente e chave inválida não repetem.

## [3.11.0] - 2026-11-26

### Adicionado

- Comercial: plano de ativação de 7 dias para quem acabou de se cadastrar. O dia 1 é a boas-vindas (`val`), agora com o passo a passo da primeira pasta e lugar para o botão do vídeo (aparece quando houver link). Os dias 2 a 7 são seis automações novas (`at2` a `at7`) na lista da Central de envios, cada uma com liga/desliga e cópia editável na grade de modelos (`ativ2` a `ativ7`). Nascem desligadas.
- A varredura de 15 em 15 minutos manda o passo do dia N quando a confirmação do cadastro faz N-1 dias (tolerância de 2 dias para worker parado), um passo por vez, sem repetir: o que já saiu vem do registro de envios. O dia 6 vai só a quem está num escritório sem nenhuma pasta. Os passos são e-mails de lista (`comercial_dicas`): respeitam o descadastro e medem a leitura.
- Migration Version20261126140000: só as 6 linhas novas em `comercial_automacao`, sem mudança de esquema.
- Artigos dos blogs (Painel do Master): ação "Agendar" na lista e no editor do rascunho, com janela de data e hora (horário de Brasília, só futuro) e as mesmas verificações de Publicar; "Cancelar agendamento" devolve o artigo a rascunho. A lista mostra a situação "Agendado" e "Agendado para dd/mm/aaaa hh:mm".
- Nova tarefa agendada `blog:publicar-agendados` (a cada 5 minutos, no scheduler): publica os artigos agendados cuja hora chegou, um por vez, pelo mesmo caminho de Publicar (motivo "Artigo agendado"). Artigo que falha volta a rascunho, entra no log e o aviso de falha do agendador chega ao Master.
- Conector de I.A. (`ler_clientes`): ação nova `pendencias`, só leitura. Lista numa chamada os clientes a que falta um campo do cadastro (`faltando`: cpf, rg, endereco e os demais campos; sem ele, CPF ou CNPJ), com id, nome, tipo, campos que faltam e as pastas vinculadas que a pessoa abre (id e número); visão `pastas_sem_cliente` lista as pastas ativas sem cliente vinculado (exige também o módulo Expediente; para quem tem acesso restrito, `omitidas_sem_acesso` conta só as pastas do seu escopo). Página de 100 (até 200) e o total do filtro. Valores de CPF, RG, nascimento, e-mail, telefone e endereço nunca saem; pasta em segredo de justiça sai e é contada; pasta trancada ou sem acesso não aparece.
- Conector de I.A. (`ler_documentos_e_modelos`, ação `listar`): filtros opcionais `categoria`, `nome` (trecho, sem ligar para maiúsculas e acentos, casado só contra o nome como sai na resposta, já mascarado), `tipo` (extensão ou mime; jpg e jpeg são o mesmo, tif e tiff também) e `subpasta_id` (0 = fora das subpastas), `total` do filtro e `total_na_pasta`; modo `compacto` (id, nome e categoria) com 100 por página, até 200.
- Conector de I.A. (`buscar_pastas`, ações `buscar` e `minhas_demandas`): o campo `clientes` vinha vazio em toda pasta com cliente vinculado (desde 27/10/2026 o identificador da Lista é o cliente principal, e a lista de nomes só saía sem identificador). Agora traz os nomes dos vínculos pela mesma rotina do resumo da `ler_pasta` (mesma ordem, corte de 10 e rótulo da PJ com o nome fantasia), com `clientes_ids`, `cliente_principal` e `clientes_omitidos`; lista vazia só quando a pasta não tem cliente, e campo não carregado não vem. Pasta trancada mostra só o nome do cliente principal, como a Lista.
- Conector de I.A. (`ler_pasta`, resumo): com as abas Dados e Processo ocultas, os processos vêm como "sem acesso" (`total` nulo e `sem_acesso`), não mais como "nenhum processo vinculado".
- Conector: `ler_documentos_e_modelos` ganha a ação de leitura `duplicados`. Sem `pasta_id`, totais do escritório e pastas com documentos repetidos (100 por página); com `pasta_id`, os grupos da pasta com os documentos de cada um. Critério `conteudo` (mesmo sha256) e `provavel` (mesmo nome e tamanho entre documentos ainda sem hash), separados. Segredo de justiça, cadeado e aba Documentos oculta saem e são contados; contrato sai com a aba Financeiro oculta. Nada é excluído.
- Conector: a `copiar` da `documentos_e_pecas` devolve um aviso de que a cópia deixa o arquivo repetido na pasta.
- `pasta_id` deixa de ser obrigatório no esquema da `ler_documentos_e_modelos` (continua exigido em todas as ações menos `duplicados`).
- Revisão de OAB do Master (aba do painel e tela da plataforma): cada inscrição ganhou o botão "Conferir no site da OAB", que abre https://cna.oab.org.br/ em uma nova aba (o site pede captcha, então a consulta é manual). O número e a UF da inscrição aparecem na dica do botão.
- Revisão de OAB: "Verificar de novo (nome no CNA)" com o nome em branco registra a inscrição como não encontrada no CNA (Divergente, sem nome, com a data), em vez de voltar a Não verificada sem registro. A lista mostra o motivo da Divergente (não encontrada no CNA, nome ou situação, formato), tirado do que já está gravado, sem coluna nova.
- Meu Perfil: inscrição Divergente mostra o aviso "Não achamos a OAB nº X/UF no Cadastro Nacional dos Advogados. Confira o número." com o atalho "Corrigir o número", que abre a inscrição no modal. Salvar número ou UF novos roda a validação de novo na hora (ValidadorOab); consulta que falha deixa Pendente.
- Aviso da OAB não encontrada no topo das telas, uma vez por sessão, para a própria pessoa (layout/_globais/aviso_oab.html.twig, AvisoDaOabExtension, ObterAvisoDaOabUseCase), com o link /perfil#corrigir-oab-ID.
- Selo "OAB validada" ao lado do número das inscrições confirmadas no Meu Perfil, com animação curta só na primeira vez depois de cada confirmação (marca no navegador).
- Revisão de OAB: o "Verificar de novo" abre uma janela na página (componente mp-conf do painel) com o campo "Nome no CNA" e Cancelar/Salvar, no lugar do prompt do navegador. A ajuda da validação automática passa a dizer que só o formato é conferido sozinho; nome e situação no CNA são conferidos à mão.
- Consulta ao CNA sem resposta (VerificarInscricaoOabUseCase, VerificarOabUseCase) não sobrescreve mais um resultado registrado (Divergente com data ou Confirmada). O texto do aviso segue o motivo da divergência (não encontrada, nome ou situação, formato); o aviso do topo fica fora das telas públicas e a marca da sessão só é gravada quando ele é desenhado.
- Voto: caixa "Acompanhar" abaixo do cartão de cada pauta na cédula do eleitor, com o estado da votação, "N de M já votaram" e barra de progresso, atualizada sozinha a cada 10 s por uma requisição só por cédula, `GET /votar/{token}/participacao` (só contagens de unidades aptas, sem voto por opção; 404 para token inválido ou assembleia não publicada; limite de 12 por minuto por token, novo limitador `voto_cedula_participacao`). Para de perguntar com a aba oculta e quando as pautas encerram, e espaça as tentativas se o servidor pedir calma.
- Voto: o eleitor pode registrar uma ocorrência na votação pelo Portal do Eleitor (link discreto "Registrar ocorrência", janela de confirmação e formulário com a qualificação dele, texto de até 500 caracteres e limite de 5 por unidade em cada assembleia, com a votação aberta ou encerrada). Migration `Version20261126150000` cria a tabela `voto.ocorrencia_da_votacao` (assembleia, pauta opcional, unidade, nome e unidade congelados, texto e data).
- Voto: nova sub-aba "Ocorrências" na gestão da assembleia (só para quem gere) e seção "Ocorrências registradas" na ata e na minuta ("Nenhuma ocorrência registrada" quando não há).
- Voto: campo opcional "Sala virtual" na assembleia (editável também depois de publicar, pelo menu de três pontos) (link http ou https, até 500 caracteres, coluna `voto.assembleia.link_sala_virtual`), mostrado na Gestão eleitoral e na faixa "Acompanhar" do Portal do Eleitor, com o botão "Abrir sala" em nova aba e, sem link, o aviso na própria página.
- Voto: "Apagar votação" no menu de três pontos de toda votação sem pauta aberta nem programada para abrir (teste, arquivada, nunca aberta ou encerrada), com janela que exige digitar o nome ou APAGAR; votos, unidades, candidaturas, edital e ata saem de vez e a exclusão fica no audit_log.
- Voto: na urna do eleitor, a lista de candidatos em texto corrido virou cartões clicáveis (foto ou iniciais, número e nome, `<button>` com `data-numero` e `aria-label`); o clique preenche o número como se fosse digitado, e a confirmação com foto e nome segue igual. Textos `cartao_aria` em pt_BR e en.

### Alterado

- Voto: abas na ordem Gestão eleitoral, Acompanhar, Votar e Resultados, com Gestão eleitoral como aba inicial.
- Voto: "Enviar links por e-mail" abre janela de confirmação com o número de pessoas e a prévia do e-mail (assunto e texto) antes de enviar.
- Voto: prazo da pauta aberta com botões prontos de 30, 60 e 120 minutos e o campo "Outro, em minutos" com rótulo.
- Voto: espaço no rodapé do assistente "Nova assembleia" para o balão da Central de Comunicação não cobrir o "Continuar".
- Voto: botões da janela "Ajustar a foto" com o estilo do Voto.
- Voto: componente de aviso "Ainda não liberado" (data-voto-indisponivel) aplicado a Assistir e Unidades de pauta ainda não aberta.
- Voto: o assistente da assembleia passa de 7 para 5 passos (Categoria, Cargos, Lista de aptos, Equipe e Revisar); o peso do voto, o resumo das regras de cada pauta e o texto do acesso foram para o passo 1.
- Voto: na lista de aptos, a forma principal é uma tabela (Unidade, Nome, E-mail, com Adicionar linha e remover); colar a lista e importar planilha ficam em "Opção avançada". O rótulo da associação passa de CPF para Unidade.
- Voto: as regras prontas das pautas usam o vocabulário da categoria (associados, estatuto) e a eleição com mais de uma vaga aparece como "Eleição · N vagas".

## [3.10.0] - 2026-11-25

### Adicionado

- Painel do Master, em Comercial: nova lista "Contatos salvos", aberta pelo botão "Contatos salvos" no alto da Central de envios. Mostra, de 20 em 20, o e-mail, o nome, de onde veio o contato (Importação ou Manual), se está Ativo ou Descadastrado, a data do último convite e a data em que entrou na lista.
- Dá para buscar por e-mail ou nome (sem se preocupar com acento ou maiúscula; a busca começa com 2 letras), incluir um contato, corrigir o nome e excluir um ou vários, com confirmação antes de apagar. Quem já pediu para não receber e-mails continua marcado como Descadastrado mesmo se for excluído e entrar de novo.
- Importar planilha CSV (colunas e-mail e nome, até 5.000 linhas e 1 MB). Ao terminar, a tela diz quantos contatos são novos, quantos tiveram o nome atualizado, quantos já existiam e quantos endereços eram inválidos. O mesmo e-mail não é cadastrado duas vezes.
- Exportar a lista em CSV, respeitando a busca que estiver na tela. Importar, incluir, editar, excluir e exportar ficam registrados na trilha de auditoria da plataforma, sem guardar os e-mails da exportação.
- Usar a lista nos envios de campanha vem junto, no público "Contatos salvos" (veja o registro comercial-convite-pela-base).
- Central de envios do Master: novo público de campanha "Contatos salvos", que usa a lista de contatos salvos (a antiga "Base de contatos", agora com o nome "Contatos salvos" na tela e no botão; o público "Base de contatos" dos que confirmaram a lista continua como era). Convida contatos importados que nunca se cadastraram (convite profissional), sem a exigência de autorização que continua valendo no CSV avulso e no Individual. Para convidar alguém por CSV, importe antes para Contatos salvos, que guarda a origem de cada contato.
- Como em todo e-mail de campanha, vai o link para não receber mais. Quem se descadastrou (inclusive por lista) nunca mais recebe.
- Cada contato salvo recebe no máximo 1 convite a cada N dias. O Master define N na Central de envios, ao lado da chave "Envio de campanhas": padrão 7 dias, de 1 a 365. A conta é por dia do calendário. Quem recebeu convite dentro do intervalo fica de fora da campanha, e a contagem mostra "N destinatários · M pulados pelo intervalo · D descadastrados".
- Quando chega a hora de a campanha real sair para Contatos salvos, o sistema grava a data do último convite de cada contato, de uma vez só para a lista toda. E-mail de teste não conta. A campanha recorrente aplica o intervalo a cada execução. A cota diária de envio que já existia continua valendo. A troca do intervalo entra na trilha de auditoria.
- Voto: a assembleia ganha o edital de convocação em PDF. No menu de três pontos do cartão da assembleia (Gestão eleitoral) entram "Anexar edital", "Baixar edital", "Trocar edital" e "Remover edital" (esta com confirmação na janela do Voto). Aceita só PDF de verdade (tipo conferido pelo conteúdo e legível), até 10 MB. Anexar, trocar e remover valem só enquanto a votação não começou; com alguma pauta aberta ou encerrada, ou com a votação arquivada, o edital fica fixo e só se baixa.
- Nova coluna em `voto.assembleia` (migration `Version20261125160000`): `edital_chave`, `edital_nome`, `edital_tamanho`, `edital_sha256`, `edital_enviado_em`. Nova categoria de arquivo `VOTO_EDITAL` (subpasta `voto-editais`, escopo do escritório, entra na purga do escritório e na conferência do espelho remoto).
- O PDF do resumo do resultado (`/voto/assembleias/{id}/relatorio/resumo.pdf`), quando há edital, traz a linha "Edital anexo: nome, SHA-256 hash" e as páginas do edital ao fim, juntadas pelo Ghostscript. Se a junção falhar, o PDF sai sem as páginas do edital (com a linha do hash) e o erro vai para o log.
- Novo `JuntadorDoEditalAoPdf`, `AnexarEditalDaAssembleiaUseCase`, `RemoverEditalDaAssembleiaUseCase`, `EditalDaAssembleiaController` e `public/js/voto-edital.js`. Excluir rascunho ou simulação também apaga o edital, depois do COMMIT.

### Alterado

- Painel do Master, Campanhas de e-mail: os botões de enviar, agendar, descartar, sair da edição, voltar modelo ao padrão, excluir modelo, ligar/desligar o envio, cancelar, remover e excluir campanha, e excluir descadastrado, deixam de usar o `window.confirm()` do navegador. Passam pela janela de confirmação do painel (`window.BJMasterConf.perguntar`, nova versão com Promise em `public/js/master/masters.js`).
- Textos novos (título e botão de cada janela) nos catálogos `comercial` e `comercial_relatorio`, em pt_BR e en. `.mp-conf-texto` ganha `white-space: pre-line` para manter o aviso de envio desligado em parágrafo próprio.
- Janela "Indicar o BlueJus": saiu a lista de convites (canal, data e selo). Fica o título "SUAS INDICAÇÕES (N)" e, logo abaixo, "X viraram conta" (ou "Nenhuma virou conta ainda"). O GET /indicacao deixa de devolver `ultimas` e passa a devolver `contasCriadas` (`IndicacaoRepository::contarContasCriadasDoUsuario`).
- Painel do Master, seção "Indicações do BlueJus": nova tabela "Quem indica" (pessoa, escritório, enviados, viraram conta, último envio), com mais envios primeiro, busca por nome ou escritório no servidor (mínimo 2 letras) e paginação. Rota GET /master/indicacoes/quem-indica, só `ROLE_SUPER_ADMIN`.
- Perfis do escritório: o selo FIXO fica legível com o mouse sobre a linha (`perfis.css`).
- Sem migration.

## [3.9.1] - 2026-11-25

### Corrigido

- Convênios: a UF do escritório agora é o estado do escritório e, quando ele está vazio, a UF da inscrição OAB válida de quem criou o escritório (`src/Master/Service/UfDoEscritorio.php`, spec `docs/specs/convenios.md` §5.1). A sincronização das 2h10 de 25/11 criou só 1 vínculo em 34 escritórios porque 32 não tinham estado.
- A mesma regra vale no código de convênio de um estado, no rótulo e na contagem das contas por estado do painel do Master e no e-mail aos escritórios quando o Master muda o convênio de uma UF.
- Sem migration: a próxima volta da tarefa diária cria os vínculos que faltam.
- Push Processual: quando uma página do DJEN falhava no meio da paginação de uma OAB, `SincronizarPublicacoesDjenUseCase` descartava todos os itens já recebidos daquela OAB na execução. Agora as páginas anteriores à falha são processadas e a falha continua registrada para o aviso da tarefa. A dedupe por `djenId` evita duplicar na execução seguinte. A fase de processos (por número) não mudou.

## [3.9.0] - 2026-11-24

### Adicionado

- Convênios, PR 5 da spec `docs/specs/convenios.md`: código de convite. O primário do escritório digita o código no Meu Perfil (bloco "Tenho um código de convênio", `POST /perfil/convenio/codigo`) e o escritório entra no convênio.
- `/cadastro?convenio=CODIGO` guarda o código e o aplica ao criar a conta (formulário, Google e Facebook); código que não vale não trava o cadastro.
- `AplicarCodigoDeConvenioUseCase`: confere chave geral, convênio ligado, validade, fim marcado, limite de usos e estado; toda recusa diz "Código inválido ou encerrado.". Trava do escritório e do convênio; Trilha no escritório.
- Limitador `convenio_codigo`: 5 tentativas por hora por escritório.
- Convênio de um estado: o vínculo fecha com `estado_mudou` se o escritório passar a ter outro estado.

## [3.8.0] - 2026-11-24

### Adicionado

- Convênios, PR 4 da spec `docs/specs/convenios.md`: lista de convênios no painel do Master (link "Convênios" ao lado de "Convênio OAB por estado", em Planos e limites), com criar, editar, ligar, desligar com aviso prévio e desligar por instituição.
- Rotas `master_convenio_lista`, `master_convenio_salvar`, `master_convenio_ligar` e `master_convenio_instituicao_desligar` (só o Master, CSRF por header).
- Convênio novo é por código de convite (8 letras e números, sem 0, O, 1 e I), com "Gerar outro".
- Desligar marca o fim: 30 dias de aviso com benefício real; gratuidade pode desligar na hora. E-mail aos primários dos escritórios vinculados, dentro da transação (falha desfaz). Religar antes do dia cancela o fim e avisa "o convênio continua".
- A tarefa diária desliga o convênio no dia do fim e fecha os vínculos com `convenio_desligado`.
- Trilha: convênio e vínculo ganham rótulos; o aviso gravado no vínculo fica na Trilha do escritório.

### Alterado

- Ponto, cartão "Registrar Ponto": o balão azul do intervalo em andamento passa a ter duas linhas. Em destaque "Volte às HH:MM" (início do repouso mais o mínimo da Jornada, arredondado para o minuto seguinte quando a batida tem segundos) e, embaixo, "Em repouso há HH:MM:SS" ao vivo.
- Cumprido o mínimo, o destaque vira "Já pode voltar" (balão verde). Sem o mínimo (validação do repouso ou chave `ponto-alertas` desligada), só "Em repouso há HH:MM:SS".
- A "Saída prevista" sai do balão durante o repouso e continua aparecendo depois do retorno, como antes.
- Saem do catálogo `ponto_intervalo` os textos longos (`aviso_em_andamento`, `aviso_faltam`, `aviso_cumprido`, `saida_prevista`); entram `volte_as`, `ja_pode_voltar` e `em_repouso_ha`. A janela "Antes de registrar" não muda.

## [3.7.0] - 2026-11-24

### Alterado

- Convênios, PR 3 da spec `docs/specs/convenios.md`: `SincronizarVinculosDeConvenioUseCase` e a regra `RegraDosVinculosDeConvenio` gravam os vínculos dos escritórios com o Convênio OAB (UF válida e não desligada, OAB do criador não divergente, chave geral ligada).
- Tarefa diária `app:convenios:sincronizar-vinculos` às 2h10. A primeira volta completa grava `convenio.vinculosSincronizadosEm` e acaba com o convênio OAB implícito.
- OAB divergente ou ausente: prova pendente por 30 dias, depois o vínculo fecha. Fecha também por estado, pela UF sem convênio e pela validade.
- Ganchos: mudança de estado nos dados do escritório e mudança da UF no painel "Convênio OAB por estado" acertam os vínculos na hora; o painel recarrega a lista de contas depois de gravar uma UF.

## [3.6.0] - 2026-11-24

### Alterado

- Convênios, PR 2 da spec `docs/specs/convenios.md`: migration `Version20261124120000` cria as tabelas `convenio` (global) e `convenio_vinculo` (escritório num convênio, com histórico) e grava a linha do Convênio OAB de hoje.
- Entidades `Convenio` e `ConvenioVinculo`, enums, repositórios e a leitura única `ConveniosDoEscritorio`. Sem vínculo gravado, o convênio OAB vale implícito (decisão de 24/11): nada muda na cobrança nem no Contribua.
- Painel do Master, seção Contas: o rótulo de convênio de cada conta passa a ser lido pela `ConveniosDoEscritorio` e some quando a chave geral do Convênio OAB está desligada.
- A purga do escritório apaga os vínculos; `ConvenioVinculo` só é consultado pelo próprio repositório (teste de arquitetura). A linha `oab` entrou nos dados de referência do CI.

## [3.5.0] - 2026-11-24

### Adicionado

- Painel do Master, Planos e limites: chave geral do Convênio OAB (pedido do Farlei M2.1), gravada em `configuracao_global` como `convenio.ativo` (prefixo `convenio.`, fora do catálogo, como `ia.` e `comercial.`). `POST /master/convenio` (`AlterarConvenioAtivoUseCase`, CSRF `master_convenio`, só `ROLE_SUPER_ADMIN`), com registro na Trilha de Auditoria no escopo de plataforma. A leitura é da `ChaveDoConvenio`: sem nada gravado, vale ligada.
- Desligada: somem a faixa e a tag do Plano Free no painel, e a nota dos planos troca para `nota_sem_convenio` (sem "pelo convênio OAB"); no Contribua somem a seção "Convênio OAB", o atalho "Por que é gratuito", a pergunta "Por que é gratuito?" da FAQ, o selo do plano gratuito e o modal de benefícios. Planos, preços e assinaturas não mudam.
- `POST /master/convenio` sem `ativo` (ou com valor que não é 0 nem 1) responde 400 e não grava.
- A chave é discreta, em lilás (só do Master), com o atalho para o painel "Convênio OAB por estado" da seção Contas.
- Sem tabela, coluna nem migration.
- Master > Segurança e auditoria: busca na trilha (`q` em `GET /master/dados/auditoria`, `ConsultarAuditoriaUseCase::executar(busca:)`). Procura em responsável, conta, ação e detalhe, sem acento e sem maiúsculas, a partir de 3 letras (`BUSCA_MINIMO`; o termo é cortado em 100). Filtra a mesma janela traduzida (até 1000 linhas, 12 meses) junto com ação e conta, então paginação, pílulas e PDF valem para o resultado da busca. Não vai ao SQL: ação e detalhe são rótulos montados no PHP.
- Tela da trilha: campo de busca no cabeçalho, com atraso de 300 ms; a lista atual fica na tela até a resposta e o foco volta ao campo; resposta antiga que chega atrasada é descartada. O PDF diz a busca usada.
- Helper `public/js/master/bj-busca.js` (`window.BJBusca`: normalizar, termo, casa, atrasar), carregado antes do `painel.js` e do `masters.js`.
- Permissões > Masters: busca no navegador na lista de Masters (nome, e-mail, OAB) e no select "Promover a Master" (esconde as opções que não casam; a escolhida fica).
- Sem tabela, coluna nem migration.
- Aba "Ferramentas" no Painel do Master (`GET /master/produtos`, `master_produtos_dados`, e `POST /master/produtos/escritorios/{tenantId}`, `master_produtos_escritorio`, `App\Master\Controller\FerramentasDoMasterController`): grade dos escritórios ativos com as ferramentas de cada um (ligada, desligada, "desligada pelo BlueJus" quando travada). Corpo `{produto, ligado}` com CSRF `master_ferramentas` no header `X-CSRF-Token`; 403 (não Master ou CSRF), 404 (escritório inexistente, suspenso ou excluído) e 422 (produto fora da lista ou `ligado` que não é booleano).
- `AlterarFerramentaDoEscritorioPeloMasterUseCase` e `ObterFerramentasDosEscritoriosUseCase` (domínio Produto): o Master grava com origem `master`, auditoria no escritório alterado (`EscopoDeAuditoriaDePlataforma::executarComoConta`) e sob a trava das contratações. Desligar vira a trava da D16 e ligar a desfaz. `completo` pode ser posto e tirado. A D7 não vale para o Master. Voto e I.A. passam por `AlterarLiberacaoDoVotoUseCase` e `AlterarIaDoEscritorioUseCase::alterarLiberacao` (liberação e contratação andam juntas; ligar o Voto libera a `LiberacaoDoVoto`, D10).
- Ligar pelo Master termina sempre com a contratação ativa e desligar com a trava (origem `master`), mesmo com a liberação do Voto ou da I.A. já no valor pedido; ligar a I.A. com orçamento nulo grava `Incluso` com o teto padrão (D14); ligar o Expediente semeia os marcadores se faltarem.
- Teto padrão da I.A. na aba "I.A." do Master: `POST /master/ia/teto-padrao` (`master_ia_teto_padrao`, CSRF `master_ia`), `AlterarTetoPadraoDaIaUseCase`, `ConfiguracaoGlobal::definirTetoPadraoDaIa`/`getTetoPadraoDaIa` e o estado da aba com `tetoPadrao` (US$). Faixa de 0 a US$ 100.000,00 (fora dela, 422); a chave `ia.tetoPadraoCentavos` fica fora da tela de configurações. Vale só para quem o dono ligar depois: os tetos já gravados não mudam (D14).
- Sem tabela, coluna nem migration nova.
- Meu Perfil: cartão "Ferramentas do escritório" (`templates/profile/_ferramentas.html.twig`, spec multiproduto §9, PR 8b), só para o dono do escritório da sessão (função Twig `ferramentas_do_escritorio()`, `ListarFerramentasDoEscritorioUseCase`). Cada ferramenta aparece ligada, desligada, "Desligada pelo BlueJus" (trava do Master, D16) ou "Indisponível no momento" (chave global do Voto ou plataforma da I.A.); o Voto e a I.A. só aparecem ligados com a liberação de hoje.
- Os botões chamam `POST /perfil/ferramentas/{produto}` (PR 8a) e recarregam a página; ao ligar, aparece o aviso para ajustar o acesso em Perfis (regra 11). A I.A. ligada sem o aceite mostra o link para a página do aceite (regra 4).
- `ContratacoesDoEscritorio::travadosPeloMaster()` (uma consulta para o cartão inteiro) e `CatalogoDeProdutos::icone()`.
- Sem tabela, coluna nem migration.

### Alterado

- Master > Armazenamento > "Contas por consumo" (`public/js/master/painel.js`, `renderRanking`): a linha realça ao passar o mouse com o mesmo `.mp-lin` das Contas e da Segurança (#2b7ab0). Nome, % e faixa usam `.mp-hv`; a barra e o botão "Editar limite" ficam fora dele, e o botão vira branco na linha realçada para não sumir.
- Busca no cabeçalho do cartão com a mesma regra da lista de Contas (`casaNaBusca`: nome, primário, nº e código da conta), em estado próprio (`S.rBusca`).
- Ordem: maior consumo (a de antes, padrão), nome A-Z e situação (faixa mais grave primeiro, sem limite no fim). Empate pelo nº da conta.
- Sem tabela, coluna nem migration.
- Voto, Gestão eleitoral: o filtro e cada assembleia ganham um cartão `.vC` próprio, com 12px entre os cartões, como nas abas Votar e Resultados (pedido M1.1 de 24/11, muda o desenho 18, que emendava tudo num `.vC` só). `_painel.html.twig` (`.voto-gestao` vira coluna sem moldura, `.voto-gestao-filtro` com o `.vFil` e o vazio), `_assembleia_cartao.html.twig` (`.vC.voto-assembleia`) e `voto-painel.css` (cabeçalho do grupo `.vGrH` com a borda e a sombra do `.vC`; sem a linha de baixo do `.vFil` e do `.vGr`).
- `voto-painel.js` e `voto-ciclo.js` sem mudança: os seletores são por `data-voto-*`. Teste de arranjo por filho direto em `PainelPorEntidadeTest`.

## [3.4.0] - 2026-11-24

### Adicionado

- Conector de I.A. (Painel do Master): nova ferramenta `campanhas_de_email`, só para o Master da plataforma (some do `tools/list`, da `quem_sou_eu` e do guia para os demais). Ações `criar`, `editar` e `cancelar` por proposta e `confirmar_acao` (um "sim" por ação) e `enviar_teste` direto, só para o e-mail do próprio Master.
- `criar` usa só modelo salvo (público `leads`, `prim`, `sec` ou `todos`; frequência e data opcionais) e o resumo traz modelo, assunto, texto puro, público, total, data e frequência, com aviso se o envio de campanhas estiver desligado. `editar` muda a agenda e, se pedido, regrava o conteúdo com a versão atual do modelo, só antes de a campanha começar a sair. A proposta guarda o hash do modelo ou do estado da campanha e recusa a confirmação se mudou.
- Reusa os UseCases do Comercial (`ConfirmarCampanhaUseCase`, `EditarCampanhaUseCase`, `EncerrarCampanhaUseCase`, `EnviarTesteDaCampanhaUseCase`); toda gravação vai ao `audit_log` com rota `conector_mcp` e escritório nulo. Nenhuma resposta traz e-mail de destinatário.
- Rota `POST /perfil/ferramentas/{produto}` (`app_profile_ferramenta`, núcleo, `App\Produto\Controller\FerramentasDoEscritorioController`): corpo JSON `{ligar: bool}`, CSRF `perfil_ferramentas` no header `X-CSRF-Token`; responde `{ok, ligada}` ou `{erro}` com 403 (CSRF ou quem não é o dono), 404 (sem escritório na sessão ou ferramenta fora da lista) e 422 (corpo inválido, travada pelo Master, assembleia em andamento).
- `LigarFerramentaUseCase` e `DesligarFerramentaUseCase` (spec multiproduto, §9): só o dono (`DonoDoEscritorio`), antes de qualquer outra checagem. Ligar o Voto libera a `LiberacaoDoVoto` (cria se faltar); ligar a I.A. grava `liberarPeloDono()` e, só com orçamento nulo, `Incluso` com o teto `ia.tetoPadraoCentavos` da `configuracao_global` (reserva de 500); ligar o Expediente semeia os marcadores padrão se o escritório não tem nenhum. Desligar o Voto com assembleia em andamento é recusado; desligar o Voto bloqueia a liberação e desligar a I.A. chama `bloquearPeloMaster()` (o aceite fica).
- Serviço `ContratacoesDoEscritorio`: trava `pg_advisory_xact_lock(4801, tenant_id)`, materialização na primeira vez que algo é desligado num escritório sem linhas ou com `completo` (D5) e trava do Master (D16: última linha do produto encerrada com origem `master`; marcador aberto e encerrado no mesmo instante quando não havia linha ativa).
- Abas "Voto" e "I.A." do painel do Master: bloquear também encerra a contratação com origem `master` (o dono não religa); liberar reabre a contratação quando o produto não está incluído. Só a troca de estado mexe na contratação, com o estado lido dentro da trava do escritório. "Liberar todos" e "bloquear todos" passam, escritório por escritório, pelo mesmo caminho (na I.A., o modo e o teto de cada um ficam como estão).
- D7: o dono não desliga a última ferramenta ligada (422).
- Cobranças: o Judicializar na página do objeto passa a exigir também o Expediente, só com a chave `MULTIPRODUTO_MODO` ligada (`ProdutosNaTela`).
- Sem tabela, coluna nem migration nova. O cartão "Ferramentas do escritório" no Meu Perfil chega no próximo PR.

## [3.3.0] - 2026-11-23

### Adicionado

- Conector de I.A. (Painel do Master): nova ferramenta `modelos_de_email`, só para o Master da plataforma (some do `tools/list`, da `quem_sou_eu` e do guia para os demais). Ações: `criar`, `duplicar`, `salvar_como` (diretas), `editar`, `voltar_ao_padrao` e `excluir` (por proposta e `confirmar_acao`, com assunto e texto puro no resumo e o hash do modelo conferido na confirmação). `editar` vale também para os padrões do sistema, inclusive `data-<id>`, e grava a versão do Master (M5.8).
- Reusa os UseCases do Comercial; toda gravação vai ao `audit_log` com rota `conector_mcp` e escritório nulo. Importar HTML fica fora (decisão 41); editar o HTML de um modelo HTML vale (sanitizado ao gravar). Campo acima do limite é recusado, e o resumo de texto grande é cortado (o modelo é gravado inteiro).
- `ler_comercial` (`modelos` e `previa`) passa a ler a versão efetiva por `ModelosEfetivos`, e o conector vê o padrão editado.
- Automações de e-mail: com o padrão da Central editado pelo Master (`boasvindas`, `primeiros`, `espaco90`, `espaco100`, `pedido`), as automações correspondentes (val, conv, dica, e90, e100, ped) enviam a versão do Master (assunto, selo, título com `{nome}` e `{limite}`, conteúdo no layout da campanha); sem versão editada, com "Voltar ao padrão" ou com versão sem assunto ou conteúdo, sai o texto de sempre. O lembrete de confirmação e os avisos de espaço extra continuam no texto do sistema (M5.8).
- Comercial do Master: "Salvar modelo" passa a valer também nos modelos padrão do sistema (boas-vindas, comerciais e as 17 mensagens das datas comemorativas). A versão do Master fica em `comercial_modelo` com `fixo_chave` (uma linha por chave, fora de "Meus modelos") e é a que a grade mostra; "Voltar ao padrão" (POST `master_comercial_modelo_padrao`, trilha `modelo_pad`) apaga a versão e devolve o texto do sistema.
- Datas comemorativas: novo seletor "Modelo" em cada data (`comercial_data_comemorativa.modelo_chave`; vazio é o "Padrão da data"). O disparo usa o modelo escolhido, na versão editada se houver; se o modelo próprio escolhido foi excluído, vale o padrão da data e o log avisa. As campanhas das datas passam a ser reconhecidas pela chave de idempotência `data:`, e não mais pelo modelo.
- Migration `Version20261123200000`: `comercial_modelo.fixo_chave` (único) e `comercial_data_comemorativa.modelo_chave`.
- Função Twig `produto_inclui('x')` (aceita lista; basta um) e `produto_rota_inicial()` em `App\Produto\Twig\ProdutoExtension`, sobre o serviço `ProdutosNaTela` (mesma régua da guarda: tudo com a chave `MULTIPRODUTO_MODO` desligada, sem login, para o Master ou sem escritório na sessão).
- Menu lateral, barra secundária do Expediente, modal, atalho e pendência do Ponto, lembretes da Agenda e busca rápida passam a seguir os produtos do escritório quando a chave estiver ligada. A barra secundária fica, vazia, para manter a altura do cabeçalho.
- O logo leva a `/inicio` (`homepage`), que redireciona para a tela inicial do escritório (`PaginaInicialDoEscritorio`): o Expediente para todos os escritórios de hoje, o Voto para quem nasceu pelo site do Voto. O destino só é calculado no clique, sem consulta a mais em cada página.
- `ia_disponibilidade()` responde "desligada no escritório" para escritório sem a I.A. (chave ligada).
- Cadastro: o "Criar conta" avisa quando a conta vai nascer só com o Voto e oferece a conta com todas as ferramentas (`/cadastro?produto=completo` tira o produto da sessão).

### Alterado

- Ponto: os textos da batida que vêm dos Services (cerca, fila sem internet, trabalho externo, chave do ponto, choque de jornada entre escritórios, entrada e turno abertos, alertas antes da batida, horário futuro e batida já registrada) passam pelo tradutor com a chave no Service (`TextoDoPonto`). As recusas do motivo do trabalho externo levam um código (`recusaDoMotivo`) que o JS compara no lugar do texto. O português fica idêntico, cada texto é conferido contra a constante.
- Ponto: as recusas do ajuste de batida, da análise e da edição de justificativa, da troca de anexo e do abono em lote da equipe passam pelo tradutor, com a chave na exceção (`RecusaDoPonto`, `TextoDoPonto`). Os avisos do Twig que liam a constante (`constant()`) passam a ler o catálogo. O português fica idêntico, cada recusa é conferida contra o texto antigo.
- Ponto: os rótulos que vêm dos Services (título e ajuda das funções do ponto, situação dos lotes do banco de horas, escalas da equipe, texto e ação da trilha da Auditoria) e os lembretes do alerta de horário passam pelo tradutor. O que vem gravado no evento da trilha fica como está. O português fica idêntico, conferido contra o texto antigo.

### Corrigido

- Ponto: `JornadaTenantController` (`GET` e `POST /tenant/{id}/jornada`) fixa o `TenantFilter` no escritório da URL logo depois do guard de acesso. A rota usa `{id}`, que o `TenantUrlScopeListener` não alcança: o super admin com a sessão em outro escritório via a jornada padrão do escritório da URL como inexistente e, ao salvar, a tela tentava criar uma segunda (índice único, resposta 409).
- Lista de pastas do Expediente: a coluna NUP volta a 74px (revertendo o alargamento para 124px) e a coluna Cliente volta ao lugar de antes.
- O cadeado de pasta com acesso restrito passa para o lado esquerdo do número do NUP e fica menor (11px). Ele ocupa o recuo à esquerda da célula, sem empurrar o número, sem invadir a coluna Cliente e sem aumentar a altura da linha.
- O cadeado criado ao trancar a pasta na lista (JS) também entra antes do número. Estrela de favorito e ícone de compartilhar seguem como estavam.

### Segurança

- Guarda do produto (`App\Produto\EventListener\GuardaDoProduto`, `kernel.request`, prioridade 3): rota de um produto que o escritório não tem responde 404, fora do `PermissionChecker` (o primário também leva 404; só o Master passa). Não age em sub-requisição, rota de núcleo, pública ou plataforma, sem usuário logado nem sem escritório na sessão (é por aqui que passa o Convidado do Trabalho Externo; com escritório na sessão, o Trabalho Externo segue o Expediente). O escritório é o do `{tenantId}` da URL quando existe; senão, o da sessão.
- Chave `MULTIPRODUTO_MODO` (parâmetro `multiproduto.modo`, `App\Produto\Service\ChaveDoMultiproduto` e enum `ModoDoMultiproduto`): `desligado` (padrão), `observacao` (registra no canal de log `multiproduto`, sem dado pessoal, e deixa seguir) e `bloqueio` (404). Valor desconhecido vale `desligado`.
- Canal de log `multiproduto`; em produção com handler próprio em stderr (JSON), porque o `main` só grava a partir de erro.
- Conector de I.A. (D11): `LiberacaoDoConector::exigir` passa a exigir o Expediente do escritório em `bloqueio` (recusa como os outros níveis da liberação) e só registra em `observacao`. Desligada, tudo como antes.
- Tipo `seguranca`: é uma camada nova de autorização por escritório (risco ALTO na spec), mesmo nascendo desligada.

## [3.2.0] - 2026-11-23

### Alterado

- Ponto: as recusas das regras de gestão e configuração (sede, feriado, função do ponto, limites do banco de horas, horas pagas, versão da jornada, equipe, exclusão de justificativa) e o aviso do abono em lote passam pelo tradutor, com a chave na exceção (`RecusaDoPonto`). O português fica idêntico, cada recusa é conferida contra o texto antigo. Batida e justificativa ficam para o PR B2.

## [3.1.0] - 2026-11-23

### Adicionado

- Cota de e-mail: acima de 2.000 e-mails enviados em 24 h (todos, também os do sistema), o aviso do Master no topo da tela passa ao estado `trocar` ("Hora de contratar outro serviço de e-mail") e a varredura de 15 min manda um e-mail a cada Master ativo, no máximo um a cada 24 h (origem `aviso_troca_servico`, isenta do teto diário). Nada é bloqueado.
- Cadastro pelo Voto: `GET /cadastro?produto=voto` guarda o produto na sessão por lista fechada (só `voto`; outro valor é ignorado e não apaga o guardado). Os três caminhos de criação (e-mail, Google e Facebook) leem o produto só da sessão, nunca do JSON, e a chave sai da sessão depois de criar.
- Com o Voto, na mesma transação do `CriarContaEEscritorioUseCase`: o escritório nasce sem os marcadores padrão do Expediente (`TenantBootstrapService::bootstrap(..., semearMarcadores: false)`), com a contratação `voto` (origem `cadastro`) e a `LiberacaoDoVoto` liberada; a I.A. não é ligada. Sem produto, o cadastro é o de sempre, sem linha em `contratacao`.
- `PaginaInicialDoEscritorio`: a primeira tela depois do login, do `/inicio` e da escolha do escritório segue os produtos do escritório (Expediente; depois Voto, Cobranças, Ponto, Cálculo, Kanban e Assinatura; sem nenhum, Meu Perfil). O escritório completo continua no `expediente_index`. `voto_index` entra nos destinos aceitos depois do login.
- Resumo diário por e-mail: escritório sem o Expediente fica de fora (`semEnvio`).

### Alterado

- Ponto: os flashes e as respostas JSON de texto fixo dos controllers (justificativa, batida, feriados, jornada, home office, ajuste de batida, horas pagas e equipe) passam pelo tradutor no ponto de saída, no bloco novo `ponto_servidor`. O português fica idêntico, cada chave é conferida contra o texto antigo. As recusas das regras (exceções e Services) e o aceite da folha ficam como estão (PR B).

### Corrigido

- Expediente, lista de pastas: a coluna do número da pasta (NUP) passa de 74px para 124px (cabe a estrela, o número de 4 dígitos, o compartilhar e o cadeado, com o espaço interno da célula) e o número, o ícone de compartilhar e o cadeado voltam a ficar lado a lado, sem quebrar linha (`flex-wrap: nowrap` em `.exp-nup-cel`). A correção M5.7 (#869) deixava os ícones descerem para baixo do número e a linha da tabela ficava muito alta.

### Segurança

- Isolamento multi-tenant, fatia 4: `Sede`, `Cargo` e `Lotacao` passam a `TenantAware` (o TenantFilter escopa toda consulta pelo escritório). Saem da lista de pendentes do `TenantAwareCoberturaTest` (teto 13 para 10). Teste novo `CadastrosDoEscritorioIsolamentoTest` cobre a negativa por entidade e as telas de administração pelo escritório da URL.
- Ponto: `bloco_jornada` e `bloco_jornada_colaborador` ganham `tenant_id NOT NULL` (Version20261123190000), copiado da jornada dona no backfill e em toda gravação (`PrePersist`; bloco sem escritório é recusado). As duas entidades passam a `TenantAware` e entram no `TenantFilter`; saem da lista de pendentes do `TenantAwareCoberturaTest`. A purga do escritório apaga os blocos pela coluna ou pelo pai.

## [3.0.0] - 2026-11-23

### Adicionado

- Backup: base do Backup e Exportação de Dados. Tabela `pedido_de_backup` (estado, validade e chave do ZIP por pessoa e escritório), categoria de arquivo `BACKUP_ZIP` isolada por escritório no disco e nunca espelhada no R2, e a purga do escritório levando os pedidos e os ZIPs.
- Backup: o pedido agora roda em segundo plano. `PedirBackupUseCase` cria o pedido (um aberto por pessoa e escritório, no máximo 1 a cada 24 h) e despacha `GerarBackup` no transport `async`; `GerarBackupHandler` monta o ZIP, marca `pronto` (validade de 7 dias) e avisa pelo sino, ou marca `falhou` sem derrubar a fila (reentrega em `montando` também vira `falhou`). Nova tarefa agendada `app:backup:vencer` (de hora em hora): vence o backup pronto fora da validade e apaga o ZIP depois do commit; pedido preso em `montando` há mais de 2 h vira `falhou`.
- Backup: o ZIP passa a levar também os processos (`dados/processos.json`), as tarefas (`dados/tarefas.json` e os anexos em `tarefas/`), os quadros do Kanban (`dados/kanban.json` e os anexos em `kanban/`), a agenda (`dados/agenda.json`), a cobrança (`dados/cobranca.json` e os documentos em `cobranca/`), as assinaturas eletrônicas (`dados/assinaturas.json` e os PDFs em `assinaturas/`), os cálculos emitidos (`dados/calculos.json`), o ponto da própria pessoa (`dados/ponto.json`), o Trabalho Externo (`dados/trabalho_externo.json` e os documentos em `trabalho_externo/`), o Service Desk (`dados/service_desk.json` e os anexos em `service_desk/`) e o perfil (`dados/perfil.json` e a foto em `perfil/`). Cada módulo só entra para quem tem acesso a ele e só com o que a pessoa vê na tela: processos e metas de pasta oculta ficam de fora, o quadro só vai para quem criou ou participa, o compromisso privado de outra pessoa não entra, e o ponto, os cálculos e as demandas do Trabalho Externo são só os da própria pessoa. Nunca vão no arquivo: tokens e conexão do Google Agenda, selfie, rubrica, IP, localização e navegador de quem assina, coordenadas do GPS do ponto, notas internas da equipe, senha e códigos de acesso.
- Backup: montagem do ZIP com as pastas e os clientes. Cada pessoa leva só o que pode ver no escritório (acesso restrito, cadeado, abas ocultas e lixeira respeitados), com `LEIA-ME.txt`, `manifesto.json` (tamanho e sha256 de cada arquivo), `dados.json` por pasta e os documentos na árvore de seções. Teto de 5 GB de arquivos por pedido; o que passar vai listado no LEIA-ME.
- Backup: passa a ser só do dono do escritório (`Tenant::getCriadoPor()`). Regra única em `App\Backup\Service\DonoDoEscritorio`, usada em `PedirBackupUseCase`, `BaixarBackupUseCase` (403 para os demais, sem auditoria), `BackupController`, `BackupNoPerfilExtension` (a seção "Backup e Exportação de Dados" some) e `GerarBackupHandler` (quem deixou de ser dono tem o pedido marcado como `falhou`). Escritório sem criador: ninguém é dono.
- Meu Perfil: nova seção "Backup e Exportação de Dados" no fim da página, para qualquer pessoa com escritório. O botão "Gerar backup" pede o ZIP em segundo plano (limite de 1 pedido por dia e um por vez), a lista mostra os últimos 5 pedidos da pessoa com situação, data, tamanho e o "Baixar" (7 dias de validade). O download é por rota autenticada, só para quem pediu, e grava `backup_dl` no audit_log. Os avisos do sino `backup_pronto` e `backup_falhou` agora abrem essa seção.
- Relatório de campanhas: "Editar campanha" abre a campanha no editor da Central em modo edição (conteúdo, data e frequência; público e modelo travados), só antes de começar a sair (`agendada`, `na_fila` antes do expansor, `recorrente` entre execuções); `POST /master/comercial/campanhas/{id}/editar` reconfere sob `FOR UPDATE`, valida como a confirmação e grava a trilha `camp_edit` com `{frequencia, agendada}` (M5.3).
- "Excluir campanha" no menu de uma campanha: se ativa, cancela o envio (`camp_fim`) e a esconde do Relatório; se encerrada, só esconde. Nada é apagado do banco (M5.3).
- Central de envios: rascunho automático da mensagem em edição no navegador (`localStorage`, uma chave por modo: `bj-mc-rascunho-mc` e `bj-mc-rascunho-mc-venda`), recuperado ao recarregar com aviso de quando foi salvo; só a mensagem (modelo e edições), sem as listas de e-mails. Apagado quando a campanha é confirmada ou o modelo é salvo (M5.15).
- Trocar de modelo, "Ver mensagem" das Datas comemorativas e "Novo modelo" pedem confirmação antes de descartar a mensagem em edição (M5.15).
- Central de envios: "Enviar e-mail de teste" aceita de 1 a 5 endereços (vírgula, ponto e vírgula ou espaço), validados no servidor; o teto continua 10 testes por hora por Master, agora somando cada endereço pelas linhas de teste dele; descadastrado é bloqueado por endereço e a resposta diz quem não recebeu; cada teste entra na trilha como `camp_teste` só com `{total}`. Cai a regra C4 da spec (pedido do Farlei M5.17, 23/11/2026).
- Relatório de campanhas: "Encaminhar para um e-mail" deixa de estar bloqueado; `POST /master/comercial/campanhas/{id}/encaminhar` manda a cópia congelada da campanha como teste, pelas mesmas regras.
- Conector de I.A.: nova ferramenta só do Master `automacoes_de_email` (spec 6.9), de gravação. Liga, desliga e ajusta as automações de e-mail (atraso) e as datas comemorativas (antecedência e público). Desligar acontece na hora. Ligar, ou mudar o que continua ligado, só grava depois do "sim" da pessoa, porque passa a mandar e-mail. Pedir o que já está assim não muda nada, e a automação de abrir conta não desliga. A alteração entra na auditoria da plataforma, sem escritório.
- Conector de I.A.: nova ferramenta só do Master `ler_comercial` (spec 6.9), de leitura. Mostra o resumo do Comercial, os modelos e as automações de e-mail, as campanhas (lista e detalhe), quantos contatos um público alcança e a prévia de um modelo em texto. E-mails saem mascarados, o assunto dos últimos envios não sai e os links da prévia saem só com o texto.
- Painel do Master: as abas Voto e Configurações da I.A. ganham os botões "Liberar todos" e "Bloquear todos", que aplicam a liberação a todos os escritórios ativos de uma vez, com confirmação interna e auditoria por escritório. A chave individual de cada escritório continua. A chave geral da I.A. não muda.

### Alterado

- Central de envios: chave "Envio de campanhas" no topo (só Master), com o estado atual; a troca grava em `configuracao_global` (prefixo `comercial.`) e entra na Trilha de Auditoria. Enquanto o painel não grava nada, vale `COMERCIAL_CAMPANHAS_LIGADAS` (M8.1, M8.2).
- Com o envio desligado nada é recusado nem cancelado: "Enviar campanha" grava e a campanha espera; o e-mail de campanha já na fila volta a ela e confere de novo a cada 5 minutos; ao religar, as campanhas do Master que venceram no meio passam a valer agora e saem na volta seguinte. Datas comemorativas obedecem à mesma chave (M8.4, M5.1).
- Aviso fixo no topo com quantas campanhas estão esperando e aviso na confirmação de "Enviar campanha" quando o envio está desligado (M8.2, M5.11).
- KPI "Campanhas" deixa de contar os e-mails de teste; a descrição mostra quantos testes ficaram à parte (M8.3).
- Central de envios: todo campo e botão com `id` estável (prefixo do modo `mc` ou `mc-venda`), `name` e rótulo associado (`label for`, `aria-label` com o nome do item nos repetidos); `CentralDeEnviosAcessivelTest` confere os dois modos (M5.13).
- Botões bloqueados (Limpar lista, Encaminhar, leitura desligada, automação obrigatória) mostram o motivo escrito ao lado, ligado por `aria-describedby` (M5.14).
- Toda ação da Central termina com mensagem fixa de sucesso (`is-ok`) ou erro (`is-erro`) na linha do próprio bloco; "Enviando…" e "Salvando…" enquanto o botão está travado; o erro do resumo dos KPIs deixa de ser engolido (M5.14).
- Na tela do Ponto, números, datas e horas passam a seguir o idioma escolhido (relógio, data por extenso, distância e raio da sede, precisão do GPS e dia e hora das batidas recusadas). Em português, nada muda.
- Os textos do script da tela do Ponto (localização, erros de GPS, batidas guardadas sem internet, lembrete de saída, avisos de batida e trabalho externo) passam pelo catálogo de idiomas, com a versão em inglês. O português não muda.
- Botões e interruptores exclusivos do Master, fora do Painel do Master, ficam lilás: itens do menu do usuário e do Meu Perfil, "Ver como" dos Perfis, Contribua (pagamento, pedidos de espaço, sugestões, Indique e Ganhe, integração bancária), painel e janela da campanha, interruptor global do Ponto, avisos de pedidos de espaço e da cota de envio, link de suporte da tela de login e opções do Master no Trabalho Externo. Ação principal é lilás cheia, ação secundária é contorno lilás. Cores novas em tokens `--bj-master*` do bj-padrao.css, com tema escuro.
- Layout base dos e-mails do Carteiro (`email/comercial/_layout.html.twig`: boas-vindas, automações, campanhas e avisos): o bloco azul em degradê deu lugar a um cabeçalho branco com o logo colorido, faixa azul fina no topo do cartão, selo como etiqueta clara, título de 22px, divisória suave, raio de 4px e sombra de painel do Guia visual; rodapé legal com o texto de apoio #5f7684 (contraste 4,8:1). Logo novo leve para e-mail (`images/logo/bluejus-logo-email.png`, 18 KB). Conteúdo dos modelos e do editor da Central sem mudança (M5.4).
- E-mails transacionais (acesso novo, cadastro, códigos e redefinição de senha, código de exclusão da conta, convites de escritório, da plataforma e do Trabalho Externo, avisos do Push à equipe e ao cliente, Voto e Assinatura) passam a estender a moldura comum `email/_moldura.html.twig`, com o mesmo visual do layout do Carteiro (M5.4): faixa fina no topo, cabeçalho branco com o logo colorido ou o nome do escritório, raio de 4px, sombra suave e rodapé claro. Cores do miolo harmonizadas com o Guia visual. Textos e links sem mudança.
- Barra de abas do topo ganha "Push Processual", entre Minhas Metas e Agenda, para quem tem o módulo; acende no Push e nas telas de processo.
- O "?" do Manual e a bandeira do idioma saem do canto superior. O Manual do usuário vira item do menu do perfil (ao lado de "Ajuda e atalhos") e a bandeira passa para o item Idioma do mesmo menu.
- Painel do Master: trocar de aba ou de seção escreve a âncora canônica no endereço (`#aba=ia`, `#aba=painel&sec=contas`) com entrada no histórico; o Voltar do navegador volta à aba ou seção anterior e a âncora curta (`#sec=contas`) vira a canônica (M5.16).

### Removido

- A aba da campanha BlueJus Black (Black Friday) saiu do topo de todas as telas logadas, inclusive a prévia do Master. A campanha segue na página Contribua (faixa, FAQ e janela) e o link #black continua abrindo a janela em qualquer tela.
- O painel da campanha do Master perde a caixa "Aba no topo de todas as telas", que ficaria sem efeito.

### Corrigido

- Link de convite que deixou de valer (o convite foi reenviado e o e-mail anterior ficou com o link antigo, spec seguranca-a-convites B2): a tela "Convite não encontrado" passa a explicar que o reenvio troca o link, pede o e-mail mais recente e leva a "Meus convites" (`/convites`). O aviso do botão Reenviar (escritório e plataforma) e a mensagem de sucesso dizem que o link enviado antes deixa de valer. A regra de segurança continua igual: o link antigo não é aceito.
- Expediente, lista de pastas: na célula do número, o número, o cadeado da pasta trancada e os ícones de compartilhar ficam num contêiner flexível alinhado ao centro. O cadeado não fica mais abaixo do número nem invade a coluna Cliente; se não couber na coluna, desce para baixo do número.
- A estrela de favorita criada na hora (ao favoritar) entra dentro do número, como a que vem do servidor.
- Linha azul sob o mouse: botões de fundo branco guardam a cor própria em vez de ficar branco sobre branco (Push Processual: publicações e OABs; arquivos da pasta e do caso; clientes da pasta; Master: blog e revisão da OAB). Botões sem fundo acendem em branco translúcido no hover (Push do cliente na pasta, abrir cliente na pasta, menu de três pontos do explorador da pasta, perfis de acesso, análise da pessoa no Painel). Etiqueta de tipo da OAB no Meu Perfil fica translúcida como a de situação.

## [2.63.2] - 2026-11-23

### Corrigido

- Campanha BlueJus Black, aba do topo (`contribua-campanha.css/js`): volta à posição do desenho (`right:24px`, sem o centro do #851), com o topo na base da barra azul. `baseDoCabecalho()` passa a achar o `#mainHeader` (`nav.app-header`), que o seletor do desenho (`header`, `[role=banner]`) não achava: a aba caía em `top:0`, por cima do nome e do avatar. Continua sumindo em 5 s; regra dos 5 dias e prévia do Master sem mudança.
- `DuplicarMetaControllerTest`: a meta de teste tinha prazo fixo em 20/11/2026; depois dessa data ela nascia "atrasada" e o teste da aba quebrava (a Suíte completa do master e do PR #858 ficaram vermelhas em 23/11). O prazo passa a ser daqui a 30 dias e a cópia é comparada com o prazo da original.

## [2.63.1] - 2026-11-19

### Corrigido

- Contribua, conferência com o desenho "08 - Contribua - VS 03.11.26" (pedido do Farlei, 19/11): o texto de cada pergunta do FAQ vai num `<span>` só dentro do `summary` (flex com `gap:8px`). Preventivo: o HTML do repositório já sai como um texto só e a causa do espaço do print ("Desafio de  R$ 1,00  ?") não se reproduziu na fonte; com o span, nada injetado no meio da frase vira item flex com espaço próprio.
- FAQ: sem o anel de foco do navegador ao clicar (`.ct-faq summary:focus`); pelo teclado, `:focus-visible` com contorno de 2px `#2b7ab0`.
- Janela da campanha: status com os textos do `abrir()` do `bj-campanha.js` (`CampanhaView::statusJanela`): "Começa em <data>", "Campanha encerrada em <data>", "Campanha desligada"; a faixa continua com "Prévia do Master · ...".
- Sugestões: a linha não abre o menu do botão direito (`contextmenu` como no desenho).
- Painel do Master: nome da campanha em branco volta para "BlueJus Black", como a chamada.

## [2.63.0] - 2026-11-19

### Adicionado

- Campanha BlueJus Black, aba do topo (`contribua-campanha.css/js`): centralizada (`left:50%` + `translateX(-50%)`) logo abaixo do cabeçalho, no lugar de `right:24px`, que caía sobre o nome e o avatar; some sozinha 5 s depois de abrir a tela (classe `cp-aba--saindo` e remoção).
- Campanha só para escritório criado há até 5 dias (`CampanhaVigente::contaNova`, constante `DIAS_DA_CONTA_NOVA`): `campanha()` null, `/contribua/campanha/janela` 404 e inscrição recusada para escritório mais antigo. O Master continua com a prévia; quem já se inscreveu continua vendo a própria participação. Spec `docs/specs/contribua-campanha.md` (D6b). Sem migration.
- Menu lateral, seção ADMIN: item "Suporte" entre "Solicitações de Acesso" e "Service Desk (TI)", só para o Master e o destinatário do suporte (a mesma regra de `/suporte/mensagens`, agora em `SuporteEntradaController::garantirLeitorDoSuporte` e `PaginaDeEntrada::ehDestinatarioDoSuporte`). A função Twig `suporte_no_menu()` devolve o número de pendentes, ou nulo para quem não lê o suporte.
- `mensagem_suporte.respondida_em` (migration Version20261119140000; nula = pendente). As mensagens que já existem entram como pendentes.
- `/suporte/mensagens`: coluna "Situação". "Responder por e-mail" abre o e-mail e marca como respondida (POST `auth_suporte_resposta`, com CSRF, pelo `js/suporte-mensagens.js`); "Desfazer" volta para pendente.

### Corrigido

- Moldura (`base.html.twig`): o tooltip automático de células de tabela cortadas passa a ignorar quem já tem dica própria (`data-tip`, `data-bj-tip`, `data-tip-proprio`, `title` dentro da Central e o tooltip do Bootstrap), conferindo o alvo e o elemento sob o mouse. Acaba a dica dupla (preta do Bootstrap e azul-clara do desenho) na coluna Ação da lista do Expediente e nas outras telas com a dica do desenho.
- Bug de produção de 19/11: com o Windows em "animações desligadas" (`prefers-reduced-motion: reduce`), o `adminlte.min.css` 4.0.0-rc3 põe `.fade{display:block}` e isso vence o `.modal{display:none}`. Toda janela `.modal.fade` fechada (por exemplo `#modalInstalarIOS`, no `base.html.twig`) ficava na tela, invisível e por cima de tudo, sem deixar clicar. O `app.css`, carregado depois do AdminLTE em `base.html.twig` e `layout_peticionar.html.twig`, devolve `display:none` à `.modal.fade:not(.show)` nessa mídia. Os outros `.fade` (aba, alerta, aviso) e o `.collapse{display:block}` da mesma regra não sofrem, porque as regras do Bootstrap para eles são mais fortes.

## [2.62.0] - 2026-11-19

### Adicionado

- Blog: artigo novo por e-mail (spec `docs/specs/blog-artigos-por-email.md`). No primeiro "Publicar agora", `EnviarArtigoPorEmail` vai para a fila `comercial` com 15 minutos de atraso; `EnviarArtigoPorEmailUseCase` manda pelo Carteiro, tipo lista `blog_artigos`, origem `blog_artigo:<id>`, a quem tem vínculo válido e e-mail confirmado (`CadastradosRepository::comEmailConfirmado`), pulando quem já recebeu (`EnvioDeEmailRepository::destinatariosDaOrigem`) e quem saiu da lista. Cota da Hostinger, List-Unsubscribe e rodapé vêm do Comercial. Republicar não reenvia. Sem migration.
- Descadastro público (`/email/descadastro`) com o assunto `blog_artigos`: textos próprios ("Não receber mais artigos") e sem a opção de sair de todos os e-mails; o servidor ignora `todos` nesse assunto.
- Meu Perfil: cartão "MEU CÓDIGO BLUEJUS" (pedido do Farlei, 19/11, item D1). Mostra o código pessoal `BJ-XXXX-XXXX-XXXX` (o mesmo `user.codigo_pessoal` da janela Recebidas e do "Copiar meu código"), com os botões Copiar e Compartilhar e a frase de orientação. O código nasce na primeira vez que a pessoa abre o perfil (`CodigoPessoal::garantir`) e não muda depois. Compartilhar usa a janela de compartilhar do aparelho; sem ela, copia um texto pronto com o código. Teto de consultas do Meu Perfil medido de novo (+4, só na primeira visita).
- Janela "Compartilhar pasta", aba "Outra conta (código)" (item D2): orientação abaixo do rótulo do código e o atalho "Onde encontrar meu código?", que abre o cartão do Perfil numa aba nova (`data-url-meu-codigo` na tabela da Lista).
- Conector de I.A. (spec mcp-remoto-oauth, PR 15): página "Como conectar o Claude ou o ChatGPT" no Meu Perfil (`conector_perfil_guia`, `/perfil/conexoes-de-ia/como-conectar`), pela convenção do perfil, com link no cartão "Conexões de I.A." e no cartão do conector do administrador. Mostra a URL exata do recurso (`ServidorDeAutorizacao::RESOURCE`), o passo a passo do claude.ai e do app Claude (Free, Pro, Max, Team e Enterprise), do Claude Code e do ChatGPT (só Business, Enterprise e Edu; gravar, Plus e Pro e a loja ficam "em breve"), a orientação de nunca usar "Always allow" na `confirmar_acao`, "Skip approvals" nem o modo "Auto", o que é a proposta e como desconectar. "O que dá para pedir" sai das ferramentas registradas (`GuiaDoConector`), sem a `confirmar_acao`.
- Conector de I.A. (spec mcp-remoto-oauth, 14.a): o Master deixa de liberar o conector escritório por escritório (decisão do Samuel, 19/11). O administrador do escritório liga o conector e dá o aceite sozinho, sem depender de liberação. A chave geral `conector_ia` do catálogo de recursos continua como interruptor de emergência (nasce ligada) e corta tudo quando desligada. Saem a coluna `conector_ia_escritorio.liberado_pelo_master` (migration `Version20261119100000`), o UseCase `AlterarLiberacaoDoConectorPeloMasterUseCase` e a rota `master_conector_escritorio`. A aba "Configurações da I.A." do Master mantém só a tabela de leitura (ligado, aceite e contagem de conexões). O comando `conector:liberar` continua, agora só liga o escritório e registra o aceite. O cartão do administrador ganhou o estado "fora do ar" para quando a chave geral estiver desligada.
- Contribua: modo campanha "BlueJus Black" (desenho 08 de 19/11, `bj-campanha.js` e ESPEC_CAMPANHA; spec `docs/specs/contribua-campanha.md`). Tabelas `contribua_campanha`, `contribua_campanha_alteracao`, `contribua_campanha_participacao` e `contribua_campanha_devolucao` (migration `Version20261119120000`, que cria a campanha padrão desligada, de 19/11 a 30/11/2026; o Master liga no painel). Uma configuração gera a aba do topo (parcial `layout/_globais/campanha.html.twig`), a faixa `#black` e o item do FAQ do Contribua, a janela da campanha (`/contribua/campanha/janela`) e as regras publicadas (`RegrasDaCampanha`).
- Inscrição no Desafio por Pix estático (txid `BJB<id>`), uma por usuário, CPF (só hash e 2 últimos dígitos) e OAB; vale depois que o Master confirma o pagamento no painel. Multiplicador e prazos congelados na inscrição; com a campanha no ar o Master não reduz benefícios. Pedido de devolução dentro do prazo com chave Pix cifrada; o Master marca como devolvida. Trilha de toda alteração da configuração.
- Selos do desenho novo com raio de 4px (GRATUITO, contatos do Suporte, estado da Integração bancária).
- Inglês liberado no seletor de idioma (spec `docs/specs/sistema-em-ingles.md` §3): `Idioma::ativo()` passa a aceitar o inglês, que sai do "em breve" no modal "Idioma do sistema", nas Opções avançadas e na bandeira do topo (Estados Unidos). Depende dos catálogos `en` dos lotes 1 e 2. O espanhol continua "em breve". E-mails para outra pessoa (convite, Trabalho Externo, link do Voto, assinatura eletrônica, aviso do Push) passam a sair sempre em português (`LocaleSwitcher::runWithLocale`), nunca no idioma de quem disparou. Termos de Uso e Política de Privacidade seguem sempre em português.
- Inglês, lote 1 de 4: moldura, menu, topo, avisos, entrada (login, cadastro, esqueci a senha, escolha do escritório), Meu Perfil, Dashboard, Expediente, Metas, Agenda, e-mails, notificações, feriados, temas e mensagens de segurança (26 arquivos). Só arquivos `messages+intl-icu.en.yaml`, com as mesmas chaves e parâmetros do `pt_BR` de cada bloco (conferidos com leitor ICU) e o glossário jurídico fixo da frente (spec `docs/specs/sistema-em-ingles.md` §3). O inglês continua "em breve" no seletor: estes textos só aparecem quando ele for liberado.
- Inglês, lote 2 de 4: pasta do cliente (todas as abas), processo, cliente, peticionar, Push/DJEN, Kanban, Cálculo, Chat I.A. e Inteligência (23 arquivos). Só arquivos `messages+intl-icu.en.yaml`, com as mesmas chaves e parâmetros do `pt_BR` de cada bloco (conferidos com leitor ICU) e o glossário jurídico fixo da frente (spec `docs/specs/sistema-em-ingles.md` §3). O inglês continua "em breve" no seletor: estes textos só aparecem quando ele for liberado.
- Inglês, lote 3 de 4: ponto (cartão, folha e pendências), cobranças (carteira, objeto e pessoa), perfis de acesso, Meu Escritório, escritório (tenant), plataforma, Central, Service Desk, Trabalho Externo, páginas públicas e conector (15 arquivos). Só arquivos `messages+intl-icu.en.yaml`, com as mesmas chaves e parâmetros do `pt_BR` de cada bloco (conferidos com leitor ICU) e o glossário jurídico fixo da frente (spec `docs/specs/sistema-em-ingles.md` §3). O inglês continua "em breve" no seletor: estes textos só aparecem quando ele for liberado.
- Inglês, lote 4 de 4: assinatura eletrônica (painel, tela e página pública), Contribua, Voto, comercial e seu relatório, e Painel do Master (8 arquivos). Só arquivos `messages+intl-icu.en.yaml`, com as mesmas chaves e parâmetros do `pt_BR` de cada bloco (conferidos com leitor ICU) e o glossário jurídico fixo da frente (spec `docs/specs/sistema-em-ingles.md` §3). O inglês continua "em breve" no seletor: estes textos só aparecem quando ele for liberado.
- Bandeira do idioma no topo e "Opções avançadas" no Meu Perfil (spec `docs/specs/sistema-em-ingles.md`, pedido do Farlei de 19/11). A bandeira (SVG, antes do botão de tela cheia) abre o modal "Idioma do sistema" e some com o recurso `idioma`. A linha nova "Opções avançadas" abre um modal com idioma, fuso horário (12 opções), formato de data (automático, 31/12/2026, 12/31/2026, 2026-12-31) e de números (automático, 1.234,56, 1,234.56), gravados de uma vez por `POST /perfil/opcoes-avancadas` (`SalvarOpcoesAvancadasUseCase`). Migration `Version20261119110000`: `user_profiles.fuso_horario`, `formato_data` e `formato_numero`, nulas (padrão). O `FormatoDaRequisicaoListener` leva as escolhas à requisição (atributos `_bj_*`, guardados na sessão) e ao `<html data-bj-*>`; os filtros `|data`, `|data_hora`, `|hora`, `|numero` e o `BJFormato` passam a respeitá-las. O fuso vale só para registro de data e hora, nunca para data pura (prazo e audiência). A moeda continua real. Catálogo novo `opcoes_avancadas` em português e inglês. O inglês continua "em breve" no seletor até os catálogos em inglês ficarem prontos.
- Voto: na lista "Unidades e links", cada linha ganha o menu de três pontinhos com "Editar" (identificação, bloco, situação, fração, responsável, e-mail e telefone). A edição segue a regra da lista: vale até a abertura da primeira pauta; depois disso o item aparece desabilitado com o motivo. O link da unidade não muda.
- Voto, cadastro das candidaturas: ao escolher a foto 3x4, abre a janela "Ajustar a foto" (`_janela_ajustar_foto.html.twig`, `public/js/voto-foto-ajuste.js`, estilos `.vModFoto` em `voto-janela.css`). Dá para arrastar e enquadrar o rosto, aproximar (barra ou roda do mouse, de 1 a 3 vezes), girar 90° e mover com as setas do teclado. "Usar esta foto" troca o arquivo do campo por um JPEG 360x480 recortado no navegador; "Cancelar", Esc ou clique fora desfazem a escolha. Navegador sem suporte ou imagem ilegível seguem com o arquivo original, reduzido como antes. O servidor continua validando tipo e tamanho. Segue o modelo do editor da foto do cliente da pasta.
- Voto, Portal do Eleitor: quando todas as unidades aptas da lista têm CPF, o passo 1 pede só nome completo e CPF (casam nome normalizado e CPF exato) e o passo 2 mostra a unidade e o bloco do cadastro junto do nome. Sem CPF na lista, ou com alguma unidade apta sem CPF, o portal segue com nome, unidade e bloco, e a tela "Unidades e links" avisa quantas aptas estão sem CPF. Dono de mais de uma unidade escolhe qual no passo 2 (rota `voto_assembleia_portal_escolher`; escolha fora da lista da sessão dá 422). Nome e CPF que não casam vão ao passo 2 só com o nome e o código não chega a ninguém. No modo CPF, o POST de localizar consome uma ficha do limitador novo `voto_portal_localizar` (60 por 10 minutos por IP), separado do envio do código; o modo antigo não consome.
- Editar unidade (menu ⋮ da lista) ganha o campo CPF, com a mesma validação da importação: é por ele que se completa o CPF que faltou, porque a segunda importação não altera unidade já cadastrada.
- Importação da lista: coluna 9 opcional `CPF` (com ou sem pontuação, gravada só com dígitos, dígitos verificadores conferidos por `DigitoVerificador`); CPF inválido vira erro da linha. O modelo XLSX ganha a coluna CPF e o limite de colunas sobe de 8 para 9. A duplicação da assembleia copia o CPF.
- Nomes dos campos Unidade e Bloco configuráveis na assembleia (até 40 caracteres, só em rascunho, vazio volta ao padrão): usados no portal, no cabeçalho da lista de unidades e levados na duplicação.
- Migration `Version20261119130000`: `voto.assembleia_unidade.cpf` (VARCHAR 11, nulo), `voto.assembleia.rotulo_unidade` e `rotulo_bloco` (VARCHAR 40, nulos).

### Alterado

- Cobranças > Carteiras no "Guia visual BlueJus" v30 (pedido A5 de 19/11). Sub-navegação Painel/Carteiras/Alertas/Central (`cobranca/_partials/_subnav.html.twig`, `.cobranca-subnav-item` em `cobrancas.css`): botões de 32px, raio 4px e 13px/600, como o "Nova carteira" ao lado; item ativo no Secundário (#e8f2fa / #0b5f86) e com `aria-current="page"`. Linhas que abrem algo nas tabelas de Cobranças (`tr.cobranca-row-link` dentro de `.cobranca-card .table`): realce #2b7ab0 com texto branco em `td` e `th`, etiqueta com contorno branco; tabelas sem clique mantêm o cinza. Barra de filtro comum (`filtro-tabela.css`, 6 telas): busca, filtros, datas e chips de 20px/16px para raio 4px e borda de campo #7b93a2 no tema claro, com peso zero (`:where`) para não passar por cima da borda própria do Dashboard e da Carteira. Teste `CarteirasListaPadraoV30CssTest`.
- Agenda 1A e agenda nova (pedidos A3 e A4 de 19/11, Guia visual BlueJus v30): textos apagados (dias fora do mês, fim de semana, contadores, local, títulos cancelados, horas, dicas, Google desconectado) a #5f7684 (4,7:1; antes de 1,8:1 a 3,9:1) pelos tokens `--a1-t4`, `--a1-mudo`, `--a1-apagado`, `--ag-fraco`, `--ag-apagado`, `--ag-apagado-2`; ícones a #7b93a2; opacidades que derrubavam o contraste (cancelado, concluído, agenda oculta) trocadas por cor, riscado e itálico.
- Compromisso concluído ganha "✓" no chip e no bloco (antes só o tom mais claro). Dia fora do mês em itálico.
- Bordas: painéis a #d6e0e7; campos e botões de controle da Agenda a #7b93a2; divisória da lista de Demandas a #e3eaef.
- Cobranças, Perfis e Usuários do escritório (pedidos A3 e A4 de 19/11, Guia visual BlueJus v30): opacidades em texto (origem da carteira, rótulo de contato, % do encargo, obrigação substituída) trocadas pelo tom de apoio `--bs-secondary-color`; chip de categoria vazia dos Documentos a #4f6878 (5:1; era 2,6:1); ícones de ordenação com opacidade .65 (3:1).
- Perfis: campos e selects com borda #7b93a2 (`--pf-borda-ctl`); tabela, chips e cartão de acesso restrito com #d6e0e7; "x de y" das permissões, descrição do perfil e itens travados pelo acesso restrito a #5f7684 (4,7:1), sem a opacidade .6 no cartão travado; chip OFF a #5f7684 com texto branco; avatar de sócio a #2b7ab0 (4,65:1).
- Dashboard e Push Processual (pedidos A3 e A4 de 19/11, Guia visual BlueJus v30): textos de apoio, zeros, "sem cargo", placeholders e rótulos vazios passam a #5f7684 (4,7:1 sobre branco; antes de 1,6:1 a 3,9:1), trocando os tokens `--db-muted`, `--db-faint`, `--db-placeholder`, `--db-zero`, `--db-sem-cargo` e `--db-seta-igual`; ícones decorativos a #7b93a2 (3,2:1); troféu e ouro das janelas a #9a7220; coluna fixa das preferências sem a opacidade.
- Bordas de área no tom do guia (#d6e0e7, divisória #e3eaef) no Dashboard e nos CSS do Push; campos de formulário do Push com borda #7b93a2.
- Push > Processos: o indicador usado como filtro ativo deixa de ser marcado só pela cor da borda; ganha "✓", rótulo em negrito e `aria-current`.
- Pasta, Expediente e Minhas Metas: textos de apoio e rótulos passam a #5f7684 (contraste 4,7:1 sobre branco), ícones decorativos e controles sem texto a #7b93a2 (mínimo 3:1), bordas de área a #d6e0e7 (guia visual v30, itens A3 e A4). A faixa de andamento perde a transparência do botão "+" entre fases.
- Pasta, botão Cadastro: o ponto verde/âmbar vira ícone (`bi-check-circle-fill` completo, `bi-exclamation-circle-fill` pendente). Linha do tempo do Push processual: o ponto vira `bi-bank2` (juízo) ou `bi-building` (cartório). Classes `ps-cad-ponto` e `ps-push-ponto` mantidas.
- Ponto, Cálculo e Kanban: contraste e bordas do Guia visual v30. Texto de apoio passa a `#5f7684`, bordas de área a `#d6e0e7`, bordas de campo e controles a `#7b93a2` (novo token `--pe-borda-campo` no Ponto). Só CSS e marcação de ícone.
- Ponto: dia desabilitado do calendário sem opacidade extra; no calendário da justificativa, dia selecionado em negrito e sublinhado, hoje em negrito, dia desabilitado no tom de apoio, sem opacidade; texto do dia selecionado escuro também no tema escuro.
- Kanban: prazo vencido em `#b91c1c` com ícone de alerta (`bi-exclamation-circle`); avatar com fundo `#0a6fa0`; cor de marcador selecionada ganha um check (classe `selecionado`, aplicada pelo mesmo JS que já marcava a borda).
- Painel principal (Dashboard) no "Guia visual BlueJus" v30 (pedido A7 de 19/11): os botões de ação passam a ter um só formato, 32px de altura, 0 14px, 13px/600 e raio 4px. Antes iam de 26 a 38px, com fontes de 11,5 a 13,5px e pesos 600/700: `db-pf-btn` (e `--mini`), `db-ia-voltar`, `db-pf-dlg-x` (raio 2px para 4px), `db-meta-definir`, `db-ia-pilula`, `db-ia-btn-resolver/ignorar/tarefa`, `db-ia-retorno-btn` e `db-ia-plano-aplicar`; `db-ia-abrir` de raio 5px para 4px; janela Zerar (`db-zerar-btn`: 36px/700 para 32px/600, Cancelar no Secundário, Zerar no Destrutivo #fdeceb/#a3232b, confirmar no Primário #0f6fc4), PDF (34px para 32px, ícone 14px) e os X de fechar (`db-ia-pasta-x`, `db-rel-fechar`, `db-janela-fechar`) em 32px e raio 4px; busca e lista de pastas da I.A. de raio 2px para 4px. Os controles do cabeçalho (período, pessoa, preferências) seguem em 36px, como campos, e os seletores segmentados ficam como estão.
- Linha da tabela do Dashboard: realce `--db-row-hover` #2b7ab0 com texto branco e faixa #1f6f9c, no claro e no escuro (A2); o troféu do campeão mantém o dourado e o número-link sob o mouse ganha fundo branco translúcido. Teste `DashboardBotoesV30CssTest`.
- Realce da linha ao passar o mouse: #3b8fc2 (3,6:1 com o branco) trocado por #2b7ab0 (4,7:1), pelo "Guia visual BlueJus" v30 (pedido A2 de 19/11), onde o realce azul já existia: lista do Expediente, Minhas Metas, linhas do Painel do Master (`.mp-lin`), folha do Ponto, Assinatura eletrônica, Compartilhar pasta, botões azuis do Contribua e a troca de responsável da pasta. Os CSS do Voto ficam para depois dos PRs da frente do Voto.
- Inglês: textos que ainda estavam fixos em português passam ao catálogo (`moldura.js.central.*`, `moldura.js.presenca.*`, `expediente.importar_lote.*`, `expediente.js.lote.*`, `emails.conta_criada.*`, `emails.conta_existente.*`, `metas.ia_painel.rotulo`), com a versão em inglês. Central flutuante, painel "quem está on-line" do topo, modal "Importar pastas em lote" do Expediente e os dois e-mails do cadastro. O português não muda. Os arquivos entram na guarda `templates-extraidos.json` (inclusive os de Metas, Dashboard e Expediente que já estavam extraídos).
- Inglês: textos que ainda estavam fixos em português na Pasta e no Push passam ao catálogo, com a versão em inglês (`comum.js.*` para o editor de texto, o visualizador de documentos, o gerenciador de arquivos e o Push; `pasta_push.*`, `pasta_show.js.*` e `pasta_avisos.*`). A página pública do link externo do Push passa a carregar o `bj-traducao.js`. O português não muda. Os arquivos entram na guarda `templates-extraidos.json` (área nova `pasta_modelos`). A palavra de confirmação para excluir no Push vem do catálogo (EXCLUIR em português, DELETE em inglês). Testes que liam o texto literal no JS passam a conferir a chave e o português do catálogo (`tests/Support/TextoDoCatalogo.php`).
- Inglês: textos fixos da jornada, horas pagas, home office, justificativas e ajuste de batida na ficha do colaborador (bloco `escritorio`), das janelas de justificativa do ponto (`ponto_pendencias`) e das telas de configuração do ponto (bloco novo `ponto_config`, com os 2 JS) passam ao catálogo, com a versão em inglês. O Cálculo entra na guarda de texto fixo (já estava extraído). Só texto: nenhum cálculo, horário ou campo enviado ao servidor mudou. O nome padrão "Nova sede", que vai para o banco, continua em português. O demonstrativo do Cálculo em PDF passa a sair sempre em português (`runWithLocale('pt_BR')` no `GerarPdfDoCalculoUseCase`), porque vai para processo no Brasil. O português não muda.
- Inglês: textos fixos da tela do Ponto (cartão, abas de equipe, banco, comprovantes e auditoria, tela cheia, janelas antes de registrar e de trabalho externo, alerta, folha na tela) e dos JS do ponto passam ao catálogo (`ponto_cartao.*`, `ponto_folha.*`), com a versão em inglês. Só texto: nenhuma lógica de batida mudou. O cabeçalho expõe `ponto_cartao.js.presenca` e `ponto_cartao.js.batida`. Documento legal fica sempre em português: aceite e assinatura da folha, validação do comprovante (página e janela) e tudo que vira PDF, AFD/AEJ ou e-mail. O português não muda. Fica para depois: os avisos do script embutido na tela do ponto (GPS, fila sem internet, lembrete de saída) e os rótulos que vêm do servidor.
- Padronização visual pelo "Guia visual BlueJus" v30 (pedido A1 e A3 de 19/11), só no CSS global `app/public/css/bj-padrao.css`: `.bjp-etiqueta`, `.bjp-contagem` e `.bjp-prazo` passam de pílula (999px) para raio 4px; `.bjp-btn--sucesso` vai para #18804f (hover #136a41, contraste 5,0:1 com o branco); botão desativado (`.bjp-btn` e `.bjp-ico`) fica legível, com borda tracejada #93a7b4, fundo #eef2f5 e texto #5f7684; `.bjp-rotulo` passa de #7b93a2 para #5f7684 (4,8:1).
- Cópia do guia v30 em `docs/design/guia-visual-v30/`.
- Agenda e Trabalho Externo (Guia visual v30, frente A): a linha sob o cursor fica azul (#2b7ab0) com faixa interna de 4px (#1f6f9c) e texto branco na lista e no painel "Hoje" da Agenda, nas demandas e nos profissionais do Trabalho Externo e no menu de ações. O contador de mensagens da demanda vira branco com número azul dentro da linha realçada. Pílulas viram raio 4px: status e busca da Agenda, contador de mensagens e contador da aba do Trabalho Externo. Interruptor, avatares e bolinhas de status continuam redondos. Testes `AgendaRealceDaLinhaCssTest` e `TrabalhoExternoRealceDaLinhaCssTest`.
- Realce da linha ao passar o mouse pelo guia visual v30 (fundo `#2b7ab0`, barra lateral `#1f6f9c`, texto branco, transição .18s) em: `.mp-uf-lin`, `.bja-linha`, `.nf-linha`, `.roab-linha`, `.mmd-uf`, `.mmd-cid-lin`, `.mc-rl-linha`, `#lista div.cl` (mapa mundi), `.pf-linha`, `.pf-item` (exceto `.is-travado`) e `.mp-oab-linha`. Etiquetas dentro da linha ficam com fundo `rgba(255,255,255,.2)` e texto branco.
- Cantos de pílula de botões, buscas, etiquetas e selos de texto trocados por 4px (barras finas por 2px) em master.css, master-blog.css, master-comercial-relatorio.css, master-metas-divulgacao.css e meu-perfil.css. Interruptores, avatares e pontos de status ficam como estavam.
- Não trocados por serem cartão ou botão, e não linha de lista: `.mp-rec-item`, `.mp-tm-tema`, `.mp-pref`.
- Realce da linha do "Guia visual BlueJus" v30 (pedido A2 de 19/11) na lista de notificações (`notificacao/index.html.twig`, `.notif-row`, lida e não lida) e na tabela da plataforma (`admin/platform/_base_platform.html.twig`, `.platform-table`): fundo #2b7ab0 e texto branco; botões (`.btn`, `.bjp-btn`, `.bjp-ico`), menus (`.dropdown-menu`), selos (`.badge`) e o ícone da notificação mantêm a cor própria. Cantos (A1): etiqueta da notificação, selo de contagem e filtros da plataforma e o selo Principal/Suplementar da revisão de OAB de pílula para raio 4px. Teste `RealceDaLinhaV30Test`.
- Guia visual v30: o realce da linha de lista ao passar o mouse agora é uniforme (fundo `#2b7ab0`, faixa `#1f6f9c` de 4px à esquerda, todo o texto branco, etiquetas e selos com fundo `rgba(255,255,255,.2)`, transição de .18s). Valeu para: arquivos e pastas do explorador (`.pex-item`, destino de mover, limpeza), Modelos, histórico do Andamento, busca do vincular processo (inclui tema escuro), clientes e arquivos do cliente na aba Dados da pasta, e-mails do Push do cliente, arquivos da pasta, listas do Push processual e do acervo, e itens de revisão do editor.
- Cantos de pílula (999px) de botões de contagem, filtros, etiquetas, selos e barras de progresso passam a 4px (2px nas barras de 6px). Interruptor liga/desliga e círculos ficam como estavam.
- Tabelas das telas sem desenho próprio (Guia visual v30, frente A): a classe `.bjp-linhas`, num bloco no fim do `bj-padrao.css`, substitui o `table-hover` em 16 telas (Service Desk e Meus chamados, convites, feriados, auditoria, pedidos de acesso, mensagens do suporte, lista da agenda, convites da plataforma, processo e resultado da busca de processos, horas pagas, perfis do usuário, escritórios e usuários do escritório). A linha sob o cursor fica azul #2b7ab0, com faixa interna de 4px #1f6f9c e texto branco; botões, etiquetas, selos, campos e menus guardam as cores próprias; o botão discreto e os ícones de ação (ver, editar, excluir) ficam brancos. A linha de detalhe que abre na auditoria e a de lista vazia não acendem. Em Usuários do escritório sai o hover cinza local. A lista de pastas já tinha o realce próprio e fica como está. Teste `LinhasDeTabelaRealceV30Test`.
- Central (Guia visual v30, frente A): a linha sob o cursor fica azul (#2b7ab0) com faixa interna de 4px (#1f6f9c) e texto branco, nas listas de conversas, de contatos e da equipe; a linha da própria pessoa na equipe não acende. Selo de não lidas, separador do dia, mensagem de sistema e os contadores da aba e da equipe passam de pílula para raio 4px. A bolinha de "marcada como não lida", o interruptor e os avatares continuam redondos. Teste `CentralRealceDaLinhaCssTest`.
- Voto: novo teste funcional de jornada completa (`JornadaDaAssembleiaTest`). Percorre pelo HTTP, tela por tela, o que o organizador e o eleitor fazem: cria a assembleia, importa as unidades, monta a eleição com foto do candidato, publica e abre a pauta, e o eleitor entra pelo portal, recebe o código por e-mail, vê a foto na cédula, vota e guarda o comprovante. Depois o organizador encerra e confere o telão e a apuração. Nenhum código de produção mudou.
- Voto, telão (modo assembleia): o símbolo do BlueJus na barra do topo passa a ser vetorial (`images/voto/bj-voto-simbolo-branco.svg`), em branco, no lugar do PNG com fundo branco, que aparecia como um quadrado claro sobre a barra escura. O traçado é o mesmo de `images/logo/bluejus_simbolo.svg`, com as cores trocadas por branco para manter o contraste no fundo #082a40.

### Corrigido

- Chat I.A. (pedido A8 de 19/11): a barra "I.A. gratuita: x de y peças usadas" (`inteligencia/_barra_de_uso.html.twig`) perde a faixa de fundo e a borda na página do Chat (`.ci-principal > .ias-barra` em `chat-ia.css`); texto, link "Ganhar mais" e trilho passam a usar os tokens do tema (`--ci-apoio`, `--ci-acao`, `--ci-borda`), legíveis no claro e no escuro. Central e gaveta de agentes seguem com a barra como estava.
- Código pessoal BlueJus (`CodigoPessoal::garantir`): a primeira gravação passa a ser um UPDATE condicional (`codigo_pessoal IS NULL`) seguido da leitura do que ficou no banco, sem flush. Duas visitas ao mesmo tempo na primeira vez (Meu Perfil e Pastas recebidas, ou duas abas) não geram mais dois códigos, em que o segundo trocava o que a primeira tela já mostrara. Código repetido entre duas pessoas no mesmo instante cai no índice único e é sorteado de novo. Teste `CodigoPessoalGarantirTest`.
- Push Processual (bug de produção de 19/11, OAB 53290/DF sem nenhuma publicação): OAB cadastrada dentro da janela consultada busca os últimos 90 dias (`SincronizarPublicacoesDjenUseCase::periodoDaOab`). Antes, o cadastro não buscava histórico, o "Sincronizar agora" olhava só hoje e a captação diária só 2 dias. Vale nas duas noites seguintes ao cadastro e no "Sincronizar agora" até lá, então uma falha passageira do DJEN ainda tem outra chance.
- O 500 "O sistema está muito ocupado" do DJEN ganha 2 novas tentativas por página, com 3s entre elas, na consulta por OAB. A consulta por número de processo, o 429 e o timeout seguem como estavam.
- "Buscar processos" (`ProcessosDaOabController::buscarDaOab`): se o DJEN seguir ocupado, o aviso diz "Diário Oficial ocupado, tente de novo em alguns minutos" e qual OAB ficou sem resposta.
- Achados da revisão dos PRs #815 (A6) e #812 (A8), já no master. Tela "Selecione um escritório" (`tenant-selecionar.css`): no tema escuro o perfil (`.sel-conta-texto > span`) ficava cinza sobre o azul do hover; agora fica branco no hover e no foco. O foco do teclado ganha contorno sólido #0b5f86 por fora (o anel translúcido sumia sobre o azul). Chat I.A. (`chat-ia.css`, `chat_ia/pagina.html.twig`): o texto do estado "perto do limite" da barra da I.A. gratuita volta ao âmbar, com o token novo `--ci-aviso` (#7a5a0c no claro, #e3b341 no escuro).
- Pasta e Cliente: a foto do cabeçalho da pasta (do cliente ou da própria pasta) podia aparecer quebrada em produção. Causa: a URL terminava em `.jpg`/`.png` e o nginx de produção responde 404 sozinho a todo caminho com extensão de imagem (regra de arquivos estáticos), sem passar pelo PHP. As rotas `pasta_foto` (`/pasta/{id}/foto/{nome}`) e `cliente_foto` (`/clientes/{id}/foto/{nome}`) passam a receber o nome SEM a extensão; a entrega confere o nome guardado sem a extensão (`pathinfo` FILENAME) e manda o arquivo com o nome completo. Links atualizados no cabeçalho da pasta (`_cabecalho_foto_cliente.html.twig`) e na resposta JSON de trocar/remover (`FotoDoCabecalhoDaPasta`). Mesmo conserto do #811 (foto da candidatura no Voto). `/perfil/foto/` não muda: já tem exceção própria no nginx.
- Ponto, janela "Antes de registrar": no retorno antes do mínimo do intervalo, a resposta da batida leva `contador: intervalo` e `faltamSegundos` (`IntervaloDaBatida::faltamDoIntervalo`, na hora do servidor) e a janela mostra um contador regressivo HH:MM:SS em destaque, ao vivo, com a mesma conta do aviso do dia (`segundosParaOMinimoDoIntervalo`), acertada pelo `faltamSegundos` (relógio do aparelho fora da hora não abre a janela em "cumprido" logo depois da recusa). Zerou com a janela aberta: texto de intervalo cumprido. "x", "Aguardar" e "Registrar assim mesmo" continuam.
- Aviso azul do intervalo no cartão: "Em intervalo desde 12:00 (há 00:04:22). Faltam 00:55:38 para completar o mínimo de 1h." O que falta passa a HH:MM:SS (antes "se completa em 00:56", que parecia segundos) e sem arredondar, igual ao contador da janela (antes 56 no aviso e 57 na janela).
- Textos novos no catálogo `ponto_intervalo.js` (português e inglês), pelo `BJ_T`.
- Tela "Selecione um escritório" (`tenant/selecionar.html.twig`, pedido A6 de 19/11): com duas ou mais contas, cada escritório volta a ser uma linha com o nome em cima e o perfil embaixo. A padronização de 18/11 tinha posto `.bjp-btn` com estilo inline, e o botão em linha (inline-flex) deixava nome e perfil lado a lado. Agora é a linha de conta do desenho `bj-contas.js` (a mesma do "Trocar conta" do menu do usuário), em `tenant-selecionar.css`, com ícone do escritório, seta à direita e o realce do guia v30 (#2b7ab0 com texto branco) ao passar o mouse e no foco do teclado. Teste `testDuasContasEmLinhasDeConta`.
- Voto: a foto da candidatura aparecia quebrada na lista "Candidaturas", na prévia da urna e no formulário da pauta. Causa: a URL da foto terminava em `.jpg`/`.png` e o nginx de produção responde 404 sozinho a todo caminho com extensão de imagem (regra de arquivos estáticos), sem passar pelo PHP. A rota `voto_assembleia_foto_candidatura` passa a receber o nome da foto sem a extensão (`/voto/assembleias/{id}/fotos/{32 hex}`); o repositório procura a opção da assembleia entre as extensões aceitas (jpg, jpeg, png, webp). A guarda continua igual: o nome só vale se uma opção dessa assembleia o tem. A rota da urna do eleitor (`/votar/{token}/foto/{opcao}`) não mudou.

## [2.61.0] - 2026-11-19

### Adicionado

- Pasta: vincular e desvincular cliente da pasta saíram do `PastaController` para `VincularClienteAPastaUseCase` e `DesvincularClienteDaPastaUseCase`, sem sessão; a tela passa a usá-los.
- Conector de I.A. (spec mcp-remoto-oauth, PR 11b): ferramenta `atualizar_cliente`. Direto: `completar` e `contato` em campo vazio, `vincular_a_pasta`, `principal` e `ligar_documento`. Por proposta e `confirmar_acao`: `cadastrar` (lote de 1 a 50, sem os já cadastrados e os repetidos no lote), troca de valor já preenchido e desvincular da pasta (`vincular_a_pasta` com `operacao: desvincular`). Cliente com envio automático do Push ligado recusa e-mail, vínculo, principal e o desvincular que o promoveria. A saída leva só ids, nomes e os nomes dos campos.
- Cliente: a busca de clientes da pasta (`pasta_clientes_buscar`) saiu do `PastaController` para o `BuscarClientesUseCase`, sem sessão; a tela passa a usá-lo, com a mesma guarda, os mesmos vinculados, o limite de 10 e a máscara do documento.
- Conector de I.A. (spec mcp-remoto-oauth, PR 11c): ação `buscar` da `ler_clientes`, pelo trecho do nome ou pelo CPF ou CNPJ inteiro, com o escopo do acesso restrito e o recurso `cliente` de ver. Até 20 clientes, com `mais_resultados`; sai só id, nome e tipo, sem documento.
- Conector de I.A.: `ler_clientes` ganha a ação `documentos_do_cliente` (lista só os dados dos documentos do cadastro que a pessoa vê na tela; documento de pasta em segredo de justiça ou sem acesso sai e é contado). `atualizar_cliente` ganha `excluir_documento` e `excluir_cliente`, sempre por proposta e com a mesma permissão da tela. Cliente com carteira de cobrança é recusado antes de propor e na confirmação. Os arquivos saem do disco só depois do COMMIT.
- A exclusão de cliente e de documento do cadastro foi extraída da tela para `ExcluirClienteUseCase` e `ExcluirDocumentoDoClienteUseCase`, sem mudar o que a tela faz. A leitura de documentos virou `ListarDocumentosDoClienteUseCase`.
- Cliente: a leitura do cliente e a conferência de CPF ou CNPJ saíram dos controllers para `LerClienteUseCase` (com `LeituraDoCliente`) e `ConferirDocumentoDoClienteUseCase`, sem sessão, `TenantContext` nem TenantFilter. A janela "Detalhes do cliente" e o aviso de documento já cadastrado passam a usá-los, sem mudança na tela. `PendenciasDoCadastro::porAbaVistoPor` conta as pendências por quem olha, dado por parâmetro.
- Conector de I.A. (spec mcp-remoto-oauth, PR 11): ferramenta `ler_clientes` com `ler` (nome, tipo, estado civil, profissão, nacionalidade, cidade, UF, quais campos estão preenchidos e quais faltam, pendências e pastas visíveis), `conferir_documento` (só se o CPF ou CNPJ já é de um cadastro que a pessoa vê, com id e nome) e `documentos_de_identidade` (metadados, sem as pastas em segredo, contadas, nem as pastas com a aba Documentos oculta). Nenhum valor de documento, contato ou endereço sai. `buscar` e `documentos_do_cliente` chegam depois.
- Conector de I.A. (spec mcp-remoto-oauth, PR 12): ferramenta de gravação `documentos_e_pecas`, com `acao` igual à chave da tabela de aba e chave e a ação fina em `operacao`. Toda ação exige o recurso `pasta` de editar, a pasta do escritório da chamada, fora de segredo e fora da lixeira.
- Diretas: mover, copiar, reordenar e favoritar documentos; criar subpasta; restaurar da lixeira; escrever peça (HTML pelo saneador ou texto simples convertido em parágrafos), destino da peça, usar modelo (preenchido no servidor), salvar modelo novo e favoritar modelo; checklist: adicionar, marcar e reordenar item, ligar ou desligar (com motivo ao desligar), salvar como modelo e aplicar modelo.
- Por proposta e `confirmar_acao`: editar documento, editar peça, renomear subpasta, salvar sobre modelo existente, editar texto de item e renomear modelo de checklist; e as exclusões: documentos para a lixeira, subpasta, item e modelo de checklist, modelo de peça.
- Ferramenta de gravação `financeiro_da_pasta`, só com o Financeiro da pasta visível. Diretas: situação do contrato (move o andamento), pro bono, valor da causa vazio, registrar, parcelar e marcar recebido ou desfazer pagamento, marcar ou desmarcar documento assinado. Por proposta: valor da causa já preenchido e corrigir o valor de um pagamento (os dois recusam se o valor mudou depois da proposta), excluir pagamento e excluir documento do Financeiro para a lixeira.
- As duas implementam `ExecutorDeProposta`: `reconferir` repete a guarda, a edição, o segredo, a aba e a lixeira antes de gravar. Mensagens de recusa fixas, sem dado de outra pasta.
- Ficam para o PR 14: renomear documento do Financeiro, listar modelos de checklist e excluir de vez da lixeira pelo conector (a purga apaga o arquivo antes do COMMIT da confirmação).
- Conector de I.A. (spec mcp-remoto-oauth, PR 10): ferramentas de escrita na pasta `atualizar_pasta`, `mudar_andamento`, `registrar_na_pasta` e `prazos_e_metas_da_pasta`, cada uma com o executor de proposta à parte (`<Nome>Executor`), porque uma classe não pode ser ferramenta e executor ao mesmo tempo.
- Acrescentar, marcar e escolher numa lista fechada gravam direto; trocar valor já preenchido, voltar fase, reativar pasta finalizada e toda exclusão vão por proposta (6.6, 6.7). A confirmação confere tudo de novo e recusa se o valor mudou desde a proposta.
- `atualizar_pasta` ganha a ação `excluir` (decisão 31), com alvo `pasta`, `marcador` ou `reu`, cada um com a mesma permissão da tela. `situacao` para Ativo e `restaurar` recusam quando o cliente principal recebe o envio automático do Push (`ErroDaFerramenta::envioAutomatico`).
- `CriarMetaUseCase` sai do `TarefaController::criarParaPasta`: a tela e o conector criam a meta da pasta pelo mesmo caminho (módulo de metas, ver a pasta, pasta fora da lixeira, responsáveis ativos, análise do prazo e aviso).
- `GuardaDaAcaoDoConector::exigirEdicaoDaPasta` passa pelo `AcessoAPasta::podeEditar`; `ErroDaFerramenta` ganha `recusada()` com mensagem fixa.
- Conector de I.A. (spec mcp-remoto-oauth, PR 13): ferramenta de gravação `processos_da_pasta`, com o recurso `pasta` de editar e a aba Processo. Diretas: vincular processo novo (cadastra e liga à pasta), já cadastrado ou apensado; definir o principal; preencher os dados do cartão ainda vazios e as marcas sim/não; ação da pasta vazia; via administrativa; criar nota técnica. Por proposta e `confirmar_acao`: desvincular, trocar dado do cartão ou ação da pasta já preenchidos, editar e excluir nota técnica. Dados do cartão e nota técnica pedem também o recurso `processo` de editar.
- `processos_da_pasta` recusa vincular quando o cliente principal recebe o envio automático do Push, e recusa processo em segredo de justiça (do tribunal ou do cartão). O campo de segredo do cartão não é exposto. Excluir processo fica para o PR 14.
- Ferramenta de gravação `gravar_na_agenda`, com o módulo `agenda`. Diretas: criar compromisso, concluir, cancelar ou reabrir (cancelar avisa os participantes) e avisar colegas de compromisso ou prazo. Por proposta: editar, mover e excluir. Editar, mover, mudar a situação e excluir valem só para compromisso que a pessoa criou; participantes e avisados têm de ser da equipe ativa. A resposta lembra que o compromisso vai para a agenda Google de quem a ligou.
- `ler_processos` ganha a ação `cnj`: consulta ao DataJud pelo número, a partir de uma pasta (recurso `pasta` de editar e aba Processo). Antes de consultar, procura o número no escritório: processo em segredo recusa e o CNJ não é chamado. Partes só pelo nome.
- A consulta ao DataJud sai do `ProcessoController` para o `ConsultarProcessoNoCnjUseCase`, usado pela tela e pelo conector, com as mesmas respostas e mensagens de hoje.
- Toda proposta guarda o valor de antes e recusa na confirmação se ele mudou depois da proposta.
- Conector de I.A. (spec mcp-remoto-oauth, PR 14): - `buscar_pastas` ganha os relatórios do Expediente `pastas_paradas` e `pastas_sem_processo`. Em `pastas_paradas`, o `sem_contrato` (que é do Financeiro) vai nulo e fica fora do total para quem não vê o Financeiro da pasta. - `ler_pasta` ganha as partes `timeline` e `controladoria` (alertas e pontos do relatório inicial). - `financeiro_da_pasta` ganha `renomear_documento`, por proposta. - `ler_documentos_e_modelos` ganha `modelos_de_checklist`. - `documentos_e_pecas` ganha `excluir_de_vez` da lixeira, por proposta. - `processos_da_pasta` ganha `excluir_processo`, por proposta, com o recurso `processo` de excluir, como a tela.
- Saem de controller para UseCase, sem mudar as telas: `ListarAlertasDaPastaUseCase`, `LerPontosDoRelatorioInicialUseCase`, `RenomearDocumentoDoFinanceiroUseCase`, `ListarModelosDeChecklistUseCase` e `ExcluirProcessoUseCase`.
- Confirmação do conector: `ResultadoDaConfirmacao` ganha um passo que roda só depois do COMMIT (remoção de arquivo, INV-6), o que estava na memória é gravado antes do executor, e a proposta é relida depois dele. A purga da lixeira ganha o caminho que devolve os arquivos para remover depois do COMMIT.
- Conector de I.A. (PR 7b da spec mcp-remoto-oauth, 6.5): a ação `ler` da `ler_documentos_e_modelos` passa a devolver como texto a peça do editor, DOCX, DOC, ODT, RTF, TXT, CSV, XML e KML, no `dados.texto`, neutralizado linha a linha e sem máscara (6.2.6), com `cortado` e `aviso`. PDF e imagem seguem como arquivo. O texto começa nos 60 mil caracteres da spec e encolhe até a resposta caber no teto de 45 mil do JSON (6.2, regra 7).
- `LeitorDeDocumentosDaPasta::textos`, com as mesmas conferências do `anexos` (pedido, pasta, escritório, lixeira, abas e aceite), o formato gravado conferido pelo conteúdo e os tetos de bytes do upload.
- `ExtratorDeTextoDocx` sai do Chat I.A. para `Shared/Texto`, com a exceção neutra `ArquivoSemTextoException`; o Chat I.A. converte e segue igual. Extrator comum novo (`ExtratorDeTexto`) com leitores próprios de DOC (Word 97-2003), ODT e RTF, com a proteção de pacote, sem DOCTYPE nem entidade; XML e KML lidos como texto, nunca interpretados.

### Alterado

- Compartilhar pasta com outra conta (oitava fatia de `docs/specs/acesso-restrito-e-compartilhar.md`): cada usuário ganha um código pessoal `BJ-XXXX-XXXX-XXXX` (`user.codigo_pessoal`, sorteado na primeira vez que a pessoa o vê, único também contra o código da conta e fora da auditoria). Na janela Compartilhar pasta, a aba "Outra conta (código)" convida pelo código quem não é da equipe; o convite nasce pendente e avisa o destinatário no sino, sem dado da pasta. A Lista ganha o botão "Recebidas", com o número dos convites que aguardam, e a janela "Pastas recebidas de outras contas" (seu código, copiar, aceitar, recusar, deixar de colaborar). O menu ⋮ ganha "Republicar para outra conta…", "Copiar meu código" e o 1 clique também para quem já recebeu por código. O convite aceito não abre nada pelas telas do escritório da pasta: o escopo e as permissões de lá só olham o compartilhamento com a equipe; a pasta recebida abre pela página própria da nona fatia (`mudancas/acesso-restrito-pasta-recebida.md`).
- Abrir a pasta recebida de outra conta, só para leitura (fatia 9a de `docs/specs/acesso-restrito-e-compartilhar.md`, adendo §4.5.1). O convite aceito passa a abrir uma página própria e reduzida da pasta (`expediente_recebida_pasta`), com Andamentos, Documentos e Metas abertas, sem link para cliente, processo, cobrança ou outra tela do escritório dono. Ver documento vale para todo convite; baixar exige a permissão "Baixar documentos". Uma conferência única (`PastaRecebidaDoUsuario`) roda a cada abertura: o acesso nunca passa do de quem republicou (vínculo e conta ativos, sem acesso restrito, editando a pasta), pasta com cadeado não abre, a aba oculta no escritório dono some, e quem entrou depois no escritório dono usa o acesso de lá. Documentos da aba Financeiro nunca aparecem. A janela "Pasta recebida" (permissões, metas abertas, Abrir metas, Deixar de colaborar, Abrir pasta) e as linhas "Recebida · conta" no topo da Lista chegam junto. Cada abertura e cada documento ficam na trilha do escritório dono, e a recusa de baixar também.
- Escrever na pasta recebida de outra conta (fatia 9b de `docs/specs/acesso-restrito-e-compartilhar.md`, mini-adendo da 9b no §4.5.1). Com a permissão "Movimentar", quem recebeu anota na linha do tempo (com prazo no texto, como na pasta) e muda a fase, sem cruzar a fase Contrato e sem finalizar nem reativar; com "Enviar documentos", envia arquivo (só arquivo; contrato e categorias do Financeiro recusados). Tudo grava no escritório dono com o autor de outra conta na trilha, pela mesma conferência da leitura (escritório dono suspenso = só leitura). Menção a pessoas não existe para quem é de outra conta: vira texto simples e não avisa ninguém. Metas seguem só leitura para a outra conta (decisão do Samuel, 18/11). `EnviarMensagemPastaUseCase` ganha o parâmetro `autorDeOutraConta`, sem mudar os chamadores de hoje.
- Toda pasta nova nasce com quem a criou como responsável: Nova pasta do Expediente, Nova demanda, importação em lote, cadastro pelo Chat I.A e pasta judicial aberta pela Cobrança. O acervo por CSV, a descoberta pelo Drive e a correção de pasta judicial duplicada continuam criando sem responsável. Pastas antigas não mudam. Primeira fatia de `docs/specs/acesso-restrito-e-compartilhar.md` (regra 6).
- Base do "acesso restrito às pastas sob responsabilidade" (segunda fatia): o perfil ganha a opção no banco (`tenant_role.escopo_pasta` e `rotulo`) e o servidor passa a aplicá-la. Quem tem o perfil restrito só alcança as pastas em que é o responsável (pasta alheia dá 404 e some da Lista, do CSV, das contagens, da busca Ctrl+K e das setas da pasta), perde todas as permissões fora da lista de liberação e recebe a tela "Fora do seu acesso" nas telas do escritório; também não troca o responsável. Clientes e processos seguem a mesma regra: o restrito só abre o cliente de uma pasta dele e o processo ligado a uma pasta dele; o resto dá 404 e some da lista de processos e da busca de cliente para vincular.
- Tela de Perfis (quarta fatia): o formulário do perfil secundário ganha o cartão "Acesso restrito às pastas sob responsabilidade", com as regras, a identificação do perfil (Prospectador, Parceiro, Equipe comercial, Correspondente ou Colaborador externo) e as permissões administrativas travadas enquanto a opção estiver ligada. A lista de perfis mostra o selo e a descrição do restrito; a lista de usuários e a ficha do usuário mostram a identificação em destaque.
- Compartilhar pasta com a equipe (quinta fatia, parte do servidor): nova tabela `pasta_compartilhamento`. Quem edita a pasta e não tem acesso restrito pode compartilhá-la com um colega do escritório, sem aceite; o colega com acesso restrito passa a ver a pasta na hora, com as permissões marcadas (movimentar, enviar e baixar documentos), até a validade ou até alguém encerrar. Na Lista do Expediente (quinta fatia, parte da tela), a linha ganha o ícone de compartilhar, verde e com a contagem de quem colabora; ele abre a janela Compartilhar pasta, com a equipe, as permissões, a validade, uma mensagem, quem colabora agora e o histórico. O menu ⋮ ganha a seção Compartilhar: compartilhar em 1 clique com um colega recente e, para quem recebeu a pasta, "Deixar de colaborar".
- Trilha do acesso restrito (sexta fatia): cada vez que quem tem o acesso restrito abre uma pasta, baixa um documento ou o ZIP, e cada tentativa recusada (pasta, cliente ou processo de fora, tela fechada), fica uma linha no registro de auditoria com a pessoa, o que tentou abrir, a rota, o IP, a data e a hora.
- Troca de responsável com confirmação (sétima fatia): ao trocar o responsável de uma pasta que já tem um, aparece uma janela pedindo a confirmação. Ela avisa que o responsável atual será desvinculado e, se tiver o acesso restrito, deixará de ver a pasta. A opção "Manter como colaborador" compartilha a pasta com ele (movimentar e enviar documentos, sem baixar). Para quem tem o acesso restrito, escolher outra pessoa só mostra o aviso de que a pasta fica com ele.
- Avisos do sino para quem tem o acesso restrito (terceira fatia, parte dos avisos): o aviso de uma meta agora abre a aba Metas da pasta, já na meta, em vez da tela de metas, que é fechada para esse perfil. O aviso de metas sem uma meta própria fica sem link. Os outros perfis seguem com o registro de sempre.
- Conector de I.A. no acesso restrito (terceira fatia, parte do conector): quem tem o acesso restrito pode conectar o BlueJus a um app de I.A. (como o Claude), e o conector só mostra as pastas sob a responsabilidade dele (e os processos delas), como na tela. A lixeira do escritório e a agenda ficam fora, também como na tela.
- Conector de I.A.: a `ler_pasta` passa a mostrar `[registro_id N]` em cada observação das partes `detalhes` e `financeiro`, tirado da assinatura que o `MontadorDeContextoDaPasta` já monta. Com isso o `registrar_na_pasta` responde, edita, destaca e exclui qualquer observação do relatório inicial e do relatório financeiro (spec, decisão 33).
- Teste de integração novo (`ConectorNaPastaRecebidaTest`) que prova o isolamento da pasta recebida de outra conta no conector de I.A.: quem recebeu a pasta por convite (escritório B) não a alcança por nenhuma ferramenta (busca, leitura da pasta, processos, documentos, peças, financeiro, prazos e metas, andamento, registro, atualizar pasta, agenda e a confirmação de ação), e nada é gravado no escritório dono. Quem é do escritório dono segue usando a pasta normalmente pelo conector. Nenhuma mudança no código do conector foi necessária.
- Pasta: "Excluir pasta" do cabeçalho pergunta numa janela do sistema (`.mp-modal`, #psExcluirPasta) no lugar do prompt() do navegador; continua pedindo o número da pasta, e o botão só habilita com o número certo. O servidor segue conferindo `confirmar_nup`.
- Textos da exclusão: a janela e o aviso depois de excluir dizem que a pasta sai das listas, que o número fica livre para outra pasta e que ela pode ser restaurada pela Lixeira do Expediente (sai o "restaurável a qualquer momento").
- Restaurar pasta excluída sempre funciona: se o número antigo já é de outra pasta do escritório, a pasta volta com o próximo número livre (maior número + 1), e o histórico registra "antes era N". A rota `pasta_restaurar` responde JSON para o fetch da Lixeira do Expediente e avisa o Drive só quando o número mudou.
- A Lixeira do Expediente lista todas as pastas excluídas, mesmo sem documentos na lixeira, com o botão "Restaurar pasta" para quem pode excluir a pasta. A janela de restaurar do cabeçalho avisa quando o número ficou ocupado.

### Corrigido

- Cadastro PF/PJ (`cliente-cadastro.css`): `.cad-btn` passa de 36px para 34px e `.cad-aba` ganha altura fixa de 40px (`padding: 0 11px`), como no desenho "02 - EXPEDIENTES - VS 31.10.26" (L.854-855, 3509, 3523). O botão BlueJus IA da Pasta segue em 40px, que é o que o mesmo desenho pede (L.1291).
- Conector de I.A.: o `DespachoDasFerramentas` converte em array, em profundidade e na entrada, todo objeto aninhado dos argumentos (o SDK do MCP entrega `\stdClass`). Hoje nenhuma ferramenta do master aceita objeto no esquema (o SDK já recusa com -32602 antes do despacho), então nada muda para elas; a conversão vale para os campos de objeto que entram a partir da `atualizar_cliente`. Testes pelo `/mcp` com `atualizar_pasta` e `registrar_na_pasta`.
- Conector de I.A. no acesso restrito (spec acesso-restrito-e-compartilhar, fatia 3): conferidas as ferramentas novas (`ler_clientes`, `atualizar_pasta`, `mudar_andamento`, `prazos_e_metas_da_pasta`, `registrar_na_pasta`, `documentos_e_pecas`, `financeiro_da_pasta`, `ler_pasta` com os ids, `confirmar_acao`, `processos_da_pasta`, `gravar_na_agenda` e `ler_processos` `cnj`), com o teste `ConectorNoAcessoRestritoEscritaTest`.
- `atualizar_pasta` `responsavel`: quem tem o acesso restrito não troca o responsável, com a frase da tela (L7), antes de procurar o colega pedido.
- `ler_processos` `cnj`: processo fora do alcance da pessoa (cadeado ou fora do escopo do restrito) é tratado como inexistente também no segredo; a resposta não diz que ele existe.
- Acesso restrito: a rota `expediente_acervo_geral` sai das `ROTAS_FECHADAS` da `BarreiraDoAcessoRestritoListener`. Todos os painéis da Lista do Expediente carregam por ela, e a consulta já vem escopada às pastas do restrito (`findByFilters` e `countByFilters`). Teste funcional `testPainelDaListaSoComAsDele`.
- Indicação: o texto das pendências do perfil junta a lista com vírgulas e "e" antes do último item (`PortaoDaIndicacao::textoDasPendencias`).
- Menção aninhada no Registro, nas notas técnicas, nas observações e no despacho (`ResolucaoDeMencoesDoRegistro::resolver`). Num texto como `@[Fulano @[x](user:1)](user:6)`, só o token de dentro era conferido; trocá-lo fazia o de fora virar uma menção nova, gravada com um id que ninguém conferiu (inclusive de outro escritório). Agora a conferência se repete até o texto parar de mudar: o id de fora também passa pela lista de colegas ativos do escritório e, se não for um deles, vira texto comum. Ninguém de fora era avisado antes, e continua sem ser.
- Pasta: o número digitado à mão no "Editar dados" e na proposta de pasta do Chat I.A passa pela mesma trava por escritório da numeração automática e da restauração (`GerarNumeroDePasta::recusaDoNumero`, `NumeracaoDePasta::emUsoPorOutraPasta`). Número de outra pasta viva é recusado com `NumeroDePastaEmUsoException`; a pasta na lixeira e a de outro escritório não ocupam número. Só o número que muda é conferido, então a pasta do legado que já divide o número segue editável. Acervo e Drive continuam aceitando o número repetido da origem. A recusa sai da transação como valor, para não fechar o EntityManager. No Chat I.A, volta 422 no campo `pasta.nup` e a proposta segue pendente.

## [2.60.0] - 2026-11-18

### Adicionado

- Conector de I.A. (spec mcp-remoto-oauth, PR 9): ferramenta `confirmar_acao` (`proposta_id` e o `resumo` exato), com escopo `mcp:escrita`, `destructiveHint` e `_meta["anthropic/requiresUserInteraction"]`, e teto próprio de chamadas (`conector_confirmacao`).
- `PropostasDoConector::propor` grava a proposta (`conector_ia_proposta`) presa à pessoa, ao escritório, ao consentimento e ao app de I.A. do token, com os dados, o hash deles e o resumo, 10 minutos de validade e uso único; só o hash do id vai ao banco. Ao propor, as pendentes vencidas do escritório viram expiradas e perdem os dados.
- `ConfirmarPropostaDoConectorUseCase`: trava de linha numa transação; recusa com mensagem fixa a proposta usada, vencida, de outra pessoa, de outro escritório, de outro app ou de consentimento revogado; confere o resumo e o hash, a linha da tabela de aba e chave e a reconferência da ferramenta; grava, mede o resultado antes de confirmar, guarda só os ids e zera dados e resumo. Toda recusa (salvo o vencimento) e toda falha desfazem a transação e deixam a proposta pendente.
- Contrato `ExecutorDeProposta` para as ferramentas de gravação (PRs 10 a 13): `reconferir` sem gravar e `executarConfirmada` dentro da transação da confirmação.
- I.A. gratuita por pessoa em escritório sem plano pago: franquia de 100 mil tokens (equivalente a 3 peças), somando Chat I.A., análises, agentes, comandos, Ler documentos, BlueJus I.A. da Central e resumo do Push.
- Cada colega que se cadastra pelo link de indicação e confirma o e-mail libera mais 100 mil tokens para quem indicou; quem indicou recebe uma notificação.
- Nova recusa `saldo_da_pessoa_esgotado` (409) no portão da I.A.; escritório com plano pago não tem o limite.
- Barra de uso no Chat I.A., na I.A. da pasta e na BlueJus I.A. da Central, e janela "Sua I.A. gratuita acabou" com os atalhos de convite.
- Link de indicação: a indicação só conta se o código aparece no Criar conta e a pessoa o mantém ligado; o código guardado na sessão deixa de valer sozinho.
- Voto: a aba Acompanhar ganhou o botão "Unidades", ao lado de "Assistir". Abre uma janela com todas as unidades da pauta (as que ela aceita, em ordem de bloco e identificação), que se atualiza a cada 5 segundos. A unidade que votou fica com fundo azul claro e letra azul escura; as que ainda não votaram ficam brancas e as inaptas, cinza. Mostra só a identificação da unidade (CPF mascarado, como na ata), nunca o nome, o voto ou a hora. Só aparece, e a rota só abre, para quem pode ver a relação de votantes, em assembleias com lista de votantes (condomínio, associação, sociedade); as demais dão 404. A regra de como a unidade é escrita passou para `IdentificacaoDaUnidade`, usada também pela ata (sem mudança nela).

### Alterado

- Padronização visual pelo Guia visual BlueJus: componentes únicos em app/public/css/bj-padrao.css (botão de 32px em 5 níveis, botão de ícone, painel, etiqueta e prazo, prefixo .bjp-), aplicados tela a tela no lugar dos botões, cartões e etiquetas crus do Bootstrap/AdminLTE. Só aparência: nenhuma função entra nem sai.

## [2.59.0] - 2026-11-18

### Adicionado

- Conector de I.A. (spec mcp-remoto-oauth, PR 7): ferramenta `ler_documentos_e_modelos` (listar, ler PDF e imagem, lixeira da pasta, modelos de peça e o corpo de um modelo sem preencher), ferramenta `ler_processos` (buscar, detalhar com movimentações paginadas e para vincular) e a parte `publicacoes` do `ler_pasta`, que lê as publicações do Diário sem marcar como lidas.
- PDF e imagem vão num bloco à parte da resposta (`ArquivoNaResposta`), fora do teto de 50 mil caracteres; o log guarda só o sha256 do arquivo.
- `LeitorDeDocumentosDaPasta` aceita a porta do aceite (`PortaDaLeituraDeDocumentos`): a I.A. continua com o aceite da BlueJus I.A.; o conector usa a liberação do conector.
- `ler_agenda`: o prazo sai com o status da tela da agenda (`agendado` ou `concluido`), não mais nulo quando está em aberto.

### Corrigido

- BlueJus IA do administrador (/admin/inteligencia): espaço no fim da tela para o botão Desligar do conector rolar até acima da bolha da Central, que o cobria.

## [2.58.1] - 2026-11-18

### Corrigido

- Push Processual: "Vincular à Pasta N" acha a pasta viva quando o número N era de uma pasta excluída e foi reusado; antes podia achar a excluída e responder que a pasta não existia.
- Agente de pastas: a busca por número deixa a pasta excluída de fora, na lista e na contagem.
- Ficha e resumo do cliente: a pasta excluída deixa de aparecer entre as pastas do cliente.

## [2.58.0] - 2026-11-18

### Adicionado

- Conector de I.A. (spec mcp-remoto-oauth, PR 6): ferramentas de leitura `buscar_pastas` (buscar, contar, opções de filtro, lixeira do escritório, número, minhas demandas), `ler_pasta` (resumo, andamento, registro, prazos, metas, detalhes, checklist, financeiro, cadastro, equipe) e `ler_agenda` (agenda e Minhas Metas).
- Tabela de aba e chave por ferramenta e ação (`TabelaDeAbaEChave`) e `GuardaDaAcaoDoConector`: ação, chave do Master, módulo, escritório, ver a pasta e abas conferidos a cada chamada. Pasta em segredo de justiça sai das listas e é contada (`SegredoNasListas`); pasta trancada segue a Lista do navegador.
- `LerAndamentoDaPastaUseCase`, Registro paginado (`PastaMensagemRepository::paginaDoRegistro`) e `PoliticaDeMascaramento`: no conector, a máscara de dados pessoais fica sempre ligada. Em toda saída, a máscara passa antes do corte do texto (também nos montadores do chat, que passam a mascarar o dado que antes saía cortado e aberto no limite).
- Minhas Metas pelo conector: `ConsultarPrazosEMetasUseCase` aceita a porta do chamador (`PortaDaConsultaDePrazos`); a do conector confere o módulo Metas e a liberação do conector.

### Corrigido

- Conector de I.A.: o mesmo pedido de autorização enviado de novo logo depois de autorizado (segundo clique enquanto a volta ao app carregava) mostra "Conexão feita" em vez de "Este pedido de conexão não vale mais", sem conceder nada de novo; depois de negado, o reenvio continua recusado.
- Conector de I.A.: a tela de autorização envia o formulário uma vez só.
- Conector de I.A.: autorizar de novo o mesmo aplicativo no mesmo escritório derruba as autorizações anteriores dele (motivo `substituida`), com os tokens e as renovações delas; valem só as permissões escolhidas agora.
- Conector de I.A.: o log `mcp` registra também o método JSON-RPC e a versão do protocolo de cada requisição, conferidos pelo formato, para diagnosticar o app conectado.

## [2.57.0] - 2026-11-18

### Alterado

- Pasta excluída (lápide) sai da lista do Expediente, das contagens, dos marcadores, do CSV, das setas da pasta, dos números do Dashboard e da consulta do agente de pastas: fica só na lixeira do escritório. Substitui as decisões de 28/08 e 31/08 (lápide riscada na lista), a pedido do Samuel.
- O próximo número de pasta não conta mais a pasta excluída: se ela era a última, o número dela volta a ser usado. Números do meio continuam sem uso (maior número + 1).
- Restaurar da lixeira é recusado quando outra pasta do escritório já usa o mesmo número, com a mensagem "O número X já é usado por outra pasta. Mude o número dela antes de restaurar esta."

### Corrigido

- Push Processual: o teor em texto corrido (TJGO, TJDFT e outros) decodifica as entidades HTML antes de escapar, então "JUDICI&Aacute;RIO", "&nbsp;" e "-&gt;" aparecem como acento, espaço e seta. Vale também para as publicações já gravadas, porque a correção é na exibição. O texto continua escapado na tela (sem abrir XSS).

## [2.56.0] - 2026-11-16

### Adicionado

- Conector de I.A. (spec mcp-remoto-oauth, PR 3): base do servidor de autorização próprio. Constantes do servidor (`ServidorDeAutorizacao`: issuer, resource, escopos, nomes de rota), `ErroOAuth` (códigos da RFC 6749 com descrição fixa), `SegredoOpaco` (256 bits em base64url, banco guarda só o SHA-256), `ImpressaoDaSenha` (HMAC do hash da senha com o segredo da aplicação) e `LiberacaoDoConector` (os três níveis da decisão 14.a: chave geral, escritório liberado pelo Master, ligado com o aceite vigente).
- Registro do cliente por CIMD: interface `RegistroDeClientes` com a recusa `ClienteRecusado` (motivo e host, sem redirecionar) e a implementação `RegistroDeClientesPorCimd`.
- Chave `conector_ia` nas Funções do catálogo de telas e recursos do Master, sem rota; a rota de ligar e desligar chave do Master passa a aceitar sublinhado.
- Motivo novo `codigo_reutilizado` na revogação da concessão; troca de escopos no consentimento ao reautorizar; busca do código com a linha travada (`FOR UPDATE`).
- Rotas do `/oauth/*` nas listas do `TenantContextValidatorListener`, do `TermoAceiteListener` (sem o authorize) e do `TenantFilterListener` (o authorize e o token, sem o filtro da sessão); `/oauth/authorize` como destino do login.
- Tela de autorização `/oauth/authorize`: valida o pedido do app (PKCE S256, `resource`, `redirect_uri` da lista, `iss` em todo retorno), guarda o pedido na sessão para uso único, lista os escritórios da pessoa e grava consentimento, concessão e código; comando `conector:liberar <escritório> --master=<e-mail>` para o escritório piloto.
- Troca do código e da renovação no `/oauth/token` (rotação com janela de 60 s, renovação reapresentada derruba a concessão, rotações em fila pela concessão) e metadado RFC 8414 em `/.well-known/oauth-authorization-server`.
- Registro do cliente por CIMD com busca segura (sem rede interna, sem redirecionamento, teto de tamanho e tempo), cache pelos cabeçalhos e uso do documento gravado quando a renovação falha.
- Faxina diária `app:conector:faxinar` no Scheduler (01:10): códigos, tokens, concessões e propostas vencidos.
- `security.yaml`: acesso público só ao `/oauth/token` e ao metadado RFC 8414. `framework.yaml`: limites `conector_token` e `conector_cimd`. Parâmetro `conector.cimd_hosts` (`CONECTOR_CIMD_HOSTS`, padrão `claude.ai,chatgpt.com`).
- Conector de I.A. (spec mcp-remoto-oauth, PR 5): contrato do `/mcp`. Rotas e caminhos do `/mcp` e do metadado do recurso em `ServidorDeAutorizacao`; `TipoDeFerramenta`; `CatalogoFechadoDoConector` com as 17 ferramentas (7 de leitura, 9 de gravação e a `confirmar_acao`), títulos, anotações MCP explícitas, `_meta` com `securitySchemes` e a `ScopePolicy` do SDK (`mcp:escrita` para gravar e confirmar); interface `FerramentaDoConector` (tag `conector.ferramenta`), `ChamadaDoConector`, `RespostaDaFerramenta`, `ErroDaFerramenta`, `RequisicaoDoConector` (por requisição, com `reset`) e `RegistroDasFerramentas`.
- `security.yaml`: firewall `conector_mcp` (`^/mcp$`, sem sessão, autenticador de bearer) e acesso público ao `/mcp` e ao metadado do recurso nas duas URLs. `framework.yaml`: limites `conector_chamada`, `conector_chamada_escritorio`, `conector_documento` e `conector_confirmacao`. Parâmetro `conector.mcp_hosts` (`CONECTOR_MCP_HOSTS`, padrão `bluejus.com.br`).
- Rotas do `/mcp` e do metadado do recurso nas listas do `TenantContextValidatorListener` e do `TermoAceiteListener`; o `/mcp` sem o filtro de escritório da sessão (`TenantFilterListener`). O `IdiomaDaRequisicaoListener` não toca a sessão em requisição sem sessão.
- nginx de produção: `location ^~ /.well-known/oauth-` antes do bloqueio de arquivos ocultos, que barrava os metadados OAuth com 403. O deploy confere e recarrega o nginx sozinho.
- O `/mcp`: autenticação pelo token de acesso a cada pedido (tipo, validade, `resource`, conferência da concessão e o portão do escritório), limite de chamadas por pessoa e por escritório, servidor do SDK MCP sem sessão, metadado RFC 9728 nas duas URLs, log `mcp` de uma linha por pedido sem dado pessoal, e a primeira ferramenta, `quem_sou_eu`.
- Listeners de sessão (`ExpiracaoDaSessaoListener`, `SessaoEncerradaEmTodosOsAparelhosListener`) e a pasta da rota não tocam a sessão em rota sem sessão.
- Conector de I.A. (spec mcp-remoto-oauth, PR 8): telas pela convenção do sistema. Cartão "Conexões de I.A." no Meu Perfil (lista as conexões da pessoa em todos os escritórios e revoga, com confirmação); cartão "Conector de I.A." na aba "Configurações da I.A." do Master (liberar ou bloquear por escritório, com a contagem de conexões ativas); cartão no `/admin/inteligencia` para o administrador ligar o conector com o aceite ou desligar.
- UseCases `ListarConexoesDaPessoa`, `RevogarConexao`, `AlterarLiberacaoDoConectorPeloMaster`, `ObterConectorNoPainelDoMaster`, `AlterarConectorDoEscritorio` e `ObterConectorDoEscritorio`; controllers `ConexoesNoPerfilController`, `ConectorDoEscritorioController` e `ConectorDoMasterController`; textos novos em `translations/conector/`.
- Desligar ou bloquear o conector suspende sem derrubar a conexão: a renovação do token não confere mais a liberação, e o `/mcp` responde 403 "conector desligado" sem desafio, em vez de 401. Religar volta a valer sem reconectar; o limite de 7 dias continua correndo.
- Serviço `SemFiltroDoEscritorio`: o único lugar do conector, fora do portão, que suspende o filtro de escritório (nunca o liga).
- Voto: tabela `voto.ocorrencia_da_unidade` (migration `Version20261117050000`), só acrescenta: ocorrência com texto até 80, origem (importação ou manual), autor, avaliação (pendente, mantida, tornada apta), decisão e justificativa até 160. Índice único parcial: uma avaliação pendente por unidade. Entra na purga e em `NAO_AUDITAVEIS`.
- `Assembleia` ganha `hash_da_lista` (sha256) e `lista_travada_em`, gravados quando a primeira pauta sai de Aguardando; a decisão do conselho não recalcula.
- Casos de uso `RegistrarOcorrenciaUseCase`, `DecidirAvaliacaoUseCase` e `ObterAvaliacoesDaAssembleiaUseCase`, trilha em `audit_log` ("Ocorrência registrada", "Inaptidão alterada pelo conselho", "Inaptidão mantida pelo conselho") só com ids.
- `AcessoAAssembleia`: `podeRegistrarOcorrencia`, `podeDecidirAvaliacao`, `podeVerAvaliacoes`. A decisão do conselho é a única escrita do nível Visualizar (rota em `ROTAS_DO_VISUALIZAR`, papel conferido também no caso de uso); funções Twig `voto_decide_avaliacao`. `docs/AUTORIZACAO.md` atualizado.
- Importação da lista aceita a 8ª coluna "Ocorrência" (sem abrir avaliação).
- Telas: sub-aba "Avaliações", busca, hash e contador na lista de unidades, ocorrência na cédula da unidade não apta e seção na ata.
- Master: KPIs "Ocorrências", "Avaliações pendentes", "Inaptidões mantidas" e "Tornados aptos" por assembleia, colunas `ocorrencias;pendentes;mantidas;tornados_aptos` no CSV e "N ocorrência(s)" em cada linha.
- Voto: categoria da assembleia (condomínio, associação, sociedade, entre outras) com rótulos próprios de entidade, identificação e assinaturas, levados às pautas, à cédula, às unidades e à aba Votar.
- Voto: lista de aptos com soma das frações.
- Voto: pauta com horário programado de abertura e encerramento, grupos que votam nela, ordem das candidaturas e voto aberto com relação nominal.
- Voto: aba Votar lista as votações publicadas, com as opções de cada pauta e simulação sem link de acesso.
- Voto: minuta de ata em Word (com papel timbrado opcional) e em PDF, por votação.
- Voto: simulação do evento inteiro, com reiniciar e apagar, fora dos números do painel e marcada "(SIMULAÇÃO)" na ata e na minuta.
- Voto: o cadastro da assembleia virou um assistente de 7 passos (Categoria, Regras e prazo, Acesso, Cargos, Lista de aptos, Equipe e Revisar), com trilho clicável, aviso de alterações não salvas, revisão com pendências e "Ver na urna" (simulação, sem registrar voto).
- Voto: equipe própria por assembleia (tela Perfis), que só restringe o acesso: comissão edita; auditoria, fiscal e conselho só leem; quem não está na equipe não vê a assembleia. Sem equipe própria, todos com o módulo seguem operando a assembleia.
- Voto: relação de votantes na ata só nas categorias com lista, só depois do encerramento da pauta, em ordem alfabética, com faixa de horário no lugar da hora exata e registro de cada emissão na auditoria.
- Voto: passo Equipe do assistente com a escolha "Usar a equipe padrão" ou "Equipe própria com os cargos desta categoria", lista de cargos ("A designar") e botão Indicar pessoas; a revisão avisa dos cargos sem pessoa indicada.
- Master: estatísticas de todas as votações (só números agregados), com filtro por categoria e exportação em CSV.

### Corrigido

- Contribua: saem dois ícones que o desenho de 14 e 15/11 não tem: o da linha do bônus de indicação em "Meu espaço" (`bi-gift`) e o do aviso "Você digita o cartão na página segura" no checkout (`bi-box-arrow-up-right`). Os textos continuam.

## [2.55.0] - 2026-11-16

### Adicionado

- Voto: painel da Gestão eleitoral agrupado por entidade (nome e CNPJ opcional na assembleia), com filtros (busca, entidade, situação), indicadores clicáveis de votações abertas e cédulas depositadas, e etapas de 1 a 6 no cartão.
- Voto: menu de três pontos no cartão da assembleia, na pauta, no cargo e na candidatura (editar, pautas, unidades, link e QR Code, resultados, telão, lembrar, duplicar, mover, numerar, remover).
- Voto: ciclo de vida da votação: suspender, retomar, cancelar e retirar de pauta (com motivo), arquivar e desarquivar a assembleia, excluir rascunho, "Mostrar arquivadas" e seleção em lote para arquivar ou excluir.
- Voto: telão para conduzir a assembleia em tela cheia, com QR, ordem do dia, participação, barra de quórum, resultado, abrir, encerrar, suspender e retomar.
- Voto: janela "Relatório" com o completo e os resumos para divulgar em imagem (PNG) e PDF, só com votações encerradas e sem dado pessoal; o PDF leva hash SHA-256, data de emissão e linhas de assinatura.
- Voto: duplicar assembleia como rascunho (pautas, candidaturas, fotos e lista de aptos, sem os e-mails) e duplicar pauta.
- Voto: lembrar quem não votou, com mensagem pronta, envio pelo WhatsApp e lista em CSV; telefone opcional na lista de unidades.
- Voto: foto 3x4 da candidatura (reduzida no navegador, guardada no armazenamento de arquivos) exibida na urna, com silhueta quando não há foto.
- Voto: regras e textos do resultado do desenho novo (Aprovada/Rejeitada, Abstenções/Brancos), dados da candidatura (unidade, descrição, propostas, composição) e modelos prontos de pautas.
- Voto: a ata registra a pauta retirada da ordem do dia e a votação cancelada.
- Identifique pautas de eleição de cargo e confira se há candidaturas antes de publicar a votação.

## [2.54.0] - 2026-11-16

### Alterado

- Contribua igual ao desenho de 14 e 15/11 ("o BlueJus é gratuito"): selo GRATUITO, linha "Sem mensalidade" recolhível, faixa Convênio OAB, Perguntas frequentes, nova ordem das seções e Apoie recolhível (abre com `#apoie`).
- Meu espaço: caixa "Solicitar mais espaço" em 3 estados, opções de compra ocultas até a liberação (pelo Master ou com uso a partir de 97%), garantias em duas versões, "Não comporta seu uso" no pacote menor que o uso, painel "Pedidos de espaço" do Master com liberar e recusar.
- Pedidos de espaço: tabela `contribua_pedido_de_espaco` e colunas de liberação em `contribua_espaco_do_escritorio` (migration Version20261116180000); um pedido pendente por escritório, só o primário pede, trava por escritório contra clique duplo; checkout e "Quero +N GB" recusados sem liberação, exceto Master e escritório com plano pago; purga do escritório apaga os pedidos.
- Avisos em todas as telas: barra de espaço reescrita, pop-up dos 97% (marca `auto` gravada na resposta), barra do Master com pedidos pendentes e modal global de pedido (`data-espaco-solicitar`).
- Chave "Indique e ganhe" no catálogo de recursos: desligada, some o painel da Contribua, o botão da barra e o item "Indicar" do menu (o Master continua vendo, marcado).
- E-mails: confirmação do pedido, "Liberamos as opções de espaço extra" na liberação pelo Master, resposta na recusa e novo assunto do aviso de 100%.
- Ponto: o motivo deixa de ser obrigatório na justificativa "Esquecimento de Registro" (envio pela janela "Registro de esquecimento", pela janela "Justificar falta" e na edição); em branco grava nulo. Os outros tipos continuam exigindo o motivo.

## [2.53.0] - 2026-11-16

### Adicionado

- Identifique pautas de eleição de cargo e confira se há candidaturas antes de publicar a votação.

## [2.52.1] - 2026-11-16

### Corrigido

- Teste `VersaoDoPdfTest::testParaAssinar`: o cancelamento na Lixeira usava a data de hoje, mas o documento do teste foi enviado em 09/11 com prazo de 7 dias. Em 16/11 o prazo venceu, o documento não era mais cancelado e o teste falhava no master (Qualidade vermelha, Release sem tag). A data agora é fixa (10/11), dentro do prazo.

## [2.52.0] - 2026-11-13

### Adicionado

- Acrescente a importação de unidades por XLSX e CSV, com planilha modelo para baixar.
- Acrescente a conferência antes da publicação, o andamento geral pelas pautas e a oferta de abertura pela mesa, com proteção contra alterações simultâneas na configuração.

## [2.51.0] - 2026-11-13

### Adicionado

- Envie o comprovante de participação por e-mail com PDF gerado no servidor, destinatário editável e limite de três tentativas por hora por unidade.

## [2.50.0] - 2026-11-13

### Adicionado

- Implementa voto nulo na cabine e na alternativa sem JavaScript, com contadores agregados e exibição na apuração, cédula, resultados e ata.
- Expõe presets, vagas, dígitos, critério, base e quóruns na edição das pautas, com numeração sequencial e autosave dos selects.

## [2.49.0] - 2026-11-12

### Adicionado

- Voto: cabine de votação (urna virtual) do desenho na cédula da assembleia, com teclado de tela e físico, BRANCO como abstenção, simulação, "Conhecer candidaturas", sons, LEDs e telas de gravação, FIM e erro. O voto continua gravado pela mesma rota da cédula, agora com resposta JSON para a cabine.
- Voto: comprovante de votação (código BJV, imagem e conferência pública no portal da assembleia) e aviso de número inválido na cabine no lugar do voto nulo.

### Alterado

- Ponto eletrônico: o motivo do ajuste de batida (incluir, ajustar, desconsiderar e restaurar) deixa de ser obrigatório na ficha do colaborador. Em branco, o registro guarda "Motivo não informado."
- Ponto eletrônico: a barra da Folha de Ponto fica só com "Baixar PDF". Saem "Ver PDF" e "Baixar XLSX".
- Voto: a apuração da pauta passa a seguir o critério (mais votos, maioria absoluta, dois terços ou unanimidade) e a base de cálculo (votos válidos, presentes ou total de aptos) definidos na pauta, e a eleger mais de um nome quando a pauta tem várias vagas. O quórum e a contagem de votantes passam a vir das unidades que participaram, cada uma uma vez.
- Voto: a cédula e a cabine passam a aceitar o voto em até N nomes nas pautas de várias vagas. O voto vira uma só participação, com o mesmo peso somado em cada nome escolhido. O servidor confere a lista inteira antes de gravar (limite de vagas, nome repetido, abstenção só sozinha). A cabine mostra "Escolha k de N" e os números com zeros à esquerda. A tela do gestor para definir as vagas chega na próxima etapa.
- Voto: cada pauta da assembleia passa a guardar suas regras (critério de decisão, base de cálculo, dígitos do número, vagas e quórum de cada convocação). Esta etapa prepara o cadastro; a tela de edição e a votação em vários nomes chegam nas próximas.
- Voto: resultados, decisão do painel, cédula e ata apresentam todos os eleitos nas pautas de várias vagas. Empate na última vaga mantém a situação sem proclamar eleitos. A ata informa o critério e a base configurados, inclusive na pauta aberta, e totaliza escolhas e pesos sem confundir com a quantidade de participantes.

## [2.48.0] - 2026-11-11

### Adicionado

- Migration Version20261111132746: código público único nas assembleias existentes e novas; campos de controle do código por e-mail nas unidades. Não altera votos ou resultados já registrados.
- O QR Code usa o endereço público configurado em DEFAULT_URI. O Voto continua dependendo da ativação global e da liberação do escritório pelo Master.

## [2.47.0] - 2026-11-10

### Adicionado

- Assinatura de documentos, conferência de 10/11/2026 (etapa 5, E5-12): o PDF que chega já assinado vira o original guardado mesmo quando o conteúdo não tem página dele. A tela manda o arquivo enquanto houver o quadro do já assinado (`w.pres`), o `SalvarRascunhoUseCase` confere o original de qualquer arquivo enviado e o `OriginalJaAssinado` leva o nome do arquivo (o documento sem página não tem nome de PDF). Sem PDF novo, o original fica enquanto o conteúdo tiver a página do PDF ou o parágrafo dele (o "Continuar e enviar" não perde o original) e sai quando o conteúdo é trocado; o Duplicar copia o original também sem página.
- Textos do PDF da Assinatura nas traduções (etapa 3, seção 2, item 10): `TextosDaFolha` vira objeto montado pelo tradutor com o bloco `pdf:` de `assinatura_eletronica_tela`; a folha, a moldura, o fundo de segurança, o selo e o `EscritorDePdf` (título e produtor) leem dele. O PDF sai byte a byte igual.
- Testes do cliente do validador de cadeia (etapa 6, seção 2.1): o cliente do container tem 45 s de `timeout` e de `max_duration` e nenhum redirecionamento, e o tempo esgotado é passageiro (aviso no log, sem erro).
- Spec da etapa 5: E5-10 (conferência fora do ar no passo 1), E5-11 ("Original não encontrado.") e E5-12 (original sem página do PDF).
- Assinatura de documentos, conferência de 10/11/2026 (E3-11 da etapa 3): a falha definitiva do worker do PDF final desfaz o vínculo pendente. O `FalhaDoPdfFinalListener` ouve o `WorkerMessageFailedEvent` do `GerarPdfFinalDoDocumento` sem nova tentativa (`willRetry()` falso, a falha que lança ao gerar ou gravar; a do selo que tenta de novo volta à fila sem lançar) e chama `VinculoComAPasta::pdfFinalFalhou()`: "vínculo não aplicado" com o motivo do PDF indisponível, em nome de quem vinculou, e o vínculo pendente desfeito (o "Vincular à pasta" volta). O documento é relido na trava antes de decidir (a instância do worker é a do começo da tentativa): se outro processo guardou o PDF final no meio, o vínculo vai para a pasta como sempre, e se o PDF aparece só na trava da falha nada é desfeito. Nenhuma falha do ouvinte sobe: o erro vai para o log e a mensagem segue para a fila de falhas.
- Log do vínculo que falha com erro: sai depois da decisão na trava, como erro só quando o vínculo é desfeito; relido já aplicado, com o PDF final guardado ou noutra pasta, fica como aviso. A spec registra o resíduo das duas séries de tentativas (conclusão e Vincular) na E3-11.
- `DocumentoParaAssinarRepository::reabrirSeFechado()`: o EntityManager fechado por uma exceção dentro da transação é reaberto antes de o ouvinte ler o documento.
- Testes: o ouvinte com a oficina do vínculo (falha definitiva, nova tentativa, PDF guardado durante a tentativa e na trava da falha, aguardando, ordem do reabrir, nada a fazer, erro no ouvinte) e o reabrir no repositório com o banco.
- Completa o registro das etapas 3, 5 e 6 da Assinatura: PDF final com código BJA, QR e manifesto; consulta pública; vínculo à pasta; importação de PDF já assinado com preservação do original; fluxo público de devolução de PDF gov.br ou ICP-Brasil, condicionado ao validador próprio.
- Documenta a liberação inicial pela assinatura Simples, usando o SMTP existente, sem certificado e-CNPJ do BlueJus ou serviço externo de biometria. O envio por link, o lembrete, os modelos do escritório, a Reforçada e o selo opcional têm registros específicos nesta entrega.
- Assinatura de documentos, etapa 2 (docs/specs/assinatura-documentos-etapa-2.md): "Gerar links e enviar" congela o documento e grava `hash_enviado` (sha256 do conteúdo canônico); convite por e-mail aos signatários (com ordem, só ao primeiro); detalhe com Copiar link, E-mail (`mailto:`), WhatsApp, prévia só de leitura da tela do signatário e Cancelar envio com confirmação; lembrete ao primeiro pendente pela lista (1 por hora).
- Tela pública `/assinar/{token}` sem login, nível Simples: código de 6 dígitos por e-mail (15 minutos, 5 tentativas, teto diário), assinatura desenhada ou digitada, aceite versionado, recusa com motivo e "Assinatura registrada"; avisos por e-mail ao próximo da fila e ao remetente (recusa e conclusão).
- Token do link derivado por HMAC do segredo `ASSINATURA_SEGREDO` (variável nova; só o sha256 vai ao banco); limitadores por IP, por link e por signatário; cabeçalhos `noindex`, `no-store` e `no-referrer`; filtro de escritório desligado só nas rotas públicas.
- Trilha de auditoria com as evidências de cada passo (IP e porta, navegador, hora do servidor, versão da chave). Sem migration. Runbook: docs/runbooks/assinatura-segredo-em-producao.md.
- Assinatura de documentos, etapa 4 (docs/specs/assinatura-documentos-etapa-4.md): modelos do escritório. Aba Modelos com "Criar novo modelo", Editar, Excluir (com confirmação) e "Duplicar e adaptar" nos prontos; editor com nome, categoria, formato, folha branca, texto lateral, barra de formatação, "Inserir campo", "Criar campo", lugar de assinatura, Importar Word e prévia ao vivo; "Criar novo modelo" também no passo 1 do assistente, e o modelo do escritório entra no passo 1 junto dos prontos.
- Tabela nova `assinatura_eletronica_modelo` (migration `Version20261109260000`), com escritório, autor e datas; entra na purga do escritório. Rotas JSON `GET/POST /assinatura/modelos`, `POST /assinatura/modelos/{id}` e `POST /assinatura/modelos/{id}/excluir` (módulo, CSRF e 404 para modelo de outro escritório).
- Nenhum HTML vai ao servidor: o navegador converte o editor em campos, papéis de quem assina e blocos, e o servidor confere tudo (`ValidadorDoModelo`) e recusa com o texto da regra (422), sem cortar nada. O documento guarda a chave `esc-<id>` e os próprios blocos: excluir o modelo não muda o que já foi enviado.
- Assinatura de documentos, etapa 5 (parte independente, contrato em docs/specs/assinatura-documentos-etapa-5-motor.md): motor de conferência de PDF já assinado em `App\AssinaturaEletronica\Service\ConferenciaDePdf`, porta em PHP do `bj-assina-pdf.js`. Para cada assinatura confere a faixa de bytes, o resumo (messageDigest) e a chave do certificado (RSA PKCS#1 v1.5, RSA-PSS e ECDSA P-256, P-384 e P-521, só com `openssl`), lê titular, emissor, validade, CPF ou CNPJ declarados pelo certificado (sem cadeia conferida até a etapa 6), hora declarada e DocMDP, confere o vínculo do certificado com a assinatura (signingCertificateV2 ou v1) e devolve o veredito com motivo em português; confere também o prefixo byte a byte com a versão anterior e o CPF esperado do signatário.
- Defesas para arquivo de fora: limites de tamanho do PDF, de assinaturas, de profundidade e elementos do DER, de certificados e de inflate (bomba de compressão), faixa de bytes com números absurdos, sobrepostos ou fora do arquivo, e trecho fora da faixa que não é só a assinatura em hexadecimal (fecha o "signature wrapping"). Nenhuma exceção sai do motor. Sem tela, rota, migration nem dependência nova.
- Análise conservadora do acréscimo de cada assinatura (M27): lista os objetos que cada nova assinatura define ou redefine e os índices dela, aceita só o que a assinatura precisa (campo e dicionário da assinatura, formulário, dados de validação, aparência, /Annots só com campos de assinatura a mais) e deixa o conteúdo "não conferido", com o objeto nomeado no motivo, quando o acréscimo mexe em página, conteúdo, catálogo, anotação, ação ou índice. A comparação completa das versões fica para o pyHanko da etapa 6.
- Assinatura de documentos, etapa 7 (docs/specs/assinatura-documentos-etapa-7.md): nível Reforçada. O envio aceita signatário Reforçada (código por e-mail, selfie com documento e localização) e recusa a Reforçada para papel de menor e quando falta a chave da selfie.
- Tela pública: aviso sobre o uso da selfie e da localização, botão "Enviar selfie com documento" (câmera frontal) e a linha da localização, entre o código e o aceite, como no desenho; a prévia do escritório mostra o botão desabilitado. A foto é reduzida no navegador e, no servidor, conferida (JPEG ou PNG pelo conteúdo, até 4 MB, de 240 a 4.096 px), regravada em JPEG (sai o EXIF) e cifrada com XChaCha20-Poly1305 amarrada ao escritório, ao documento e ao signatário.
- Chave nova `ASSINATURA_SELFIE_CHAVE` (64 hexadecimais), separada das outras; a versão dela vai no arquivo e na trilha. Migration `Version20261109270000` (colunas da selfie no signatário); a localização usa as colunas que já existiam.
- Detalhe do documento: "E-mail e código, selfie, localização ..." de quem assinou Reforçada; trilha "... assinou (Reforçada): selfie e localização ...". Serviço que abre a selfie para o manifesto da etapa 3 (sem tela nesta etapa). Runbook: docs/runbooks/assinatura-selfie-chave-em-producao.md.
- Revisão: o espelho no R2 passa a cobrir a rubrica de quem assinou (faltava desde a etapa 2) e a selfie cifrada; o `app:conferir-segredos` confere `ASSINATURA_SEGREDO` e `ASSINATURA_SELFIE_CHAVE` sem mostrar os valores; chave com quebra de linha no fim é recusada; a precisão da localização passa a ser obrigatória; o papel de menor reconhece também "menores", "criança(s)" e "adolescente(s)"; o aviso sobre a selfie diz o que é cifrado e quem vê.
- Assinatura de documentos, etapa 8, bloco 8B (docs/specs/assinatura-documentos-etapa-8.md): cliente PHP do selo PAdES do BlueJus no PDF final. `SeladorDePdf` com a implementação nula (sem `ASSINATURA_VALIDADOR_URL` ou sem `ASSINATURA_VALIDADOR_TOKEN`, nenhum pedido sai) e a `HttpSeladorDePdf` (`POST /v1/selar` do `validador_pdf`, token Bearer, 45 s, teto de 20 MB, sem redirecionamento), escolhidas pela fábrica `EscolhaDoSeladorDePdf` em `services.yaml`.
- Cada resposta vira o PDF selado (conferido como acréscimo do original: começa com os bytes dele e é maior), nulo (`503 selo_nao_configurado`) ou `FalhaNoSelo` com o código e a classe da tabela 2.1 da etapa 6: passageira, configuração, definitiva ou certificado inválido. O conteúdo do PDF e o token nunca vão para o log nem para a exceção.
- O selo ligado no PDF final: o `PdfFinalComSelo` gera o PDF na área temporária, sela esse arquivo (`SeloDoPdfFinal::aplicar()`), mede o sha256 do que vai ao armazenamento e grava; `hash_final` é o do PDF selado. O pedido ao validador roda fora da transação; `pdf_selado` ou `selo_nao_aplicado` (com o código da falha em `dados.motivo`) entram na transação de quem guarda (`SeloDoPdfFinal::registrar()`, com o resultado em `ResultadoDoSelo`), e o pedido que encontra o PDF já guardado por outro não registra nada. PDF acima de 19 MiB (`PdfDaAssinatura::TETO_PARA_O_MOTOR`) vira a falha definitiva `pdf_grande_demais` sem ser lido: o selo acrescenta de 10 a 20 KB, e o selado precisa caber nos 20 MiB do Validar do BlueJus.
- Falha definitiva (`pdf_ilegivel`, `pdf_grande_demais`, `nao_selavel`): guarda sem o selo na hora, com `selo_nao_aplicado` e `logger->error`. Falha que tenta de novo no worker: `GerarPdfFinalDoDocumento` ganha `tentativa` (começa na 1) e o handler despacha a mesma mensagem com a seguinte e `DelayStamp` de 1, 5 e 15 min; a 4ª é a última e guarda sem o selo. Outras falhas da geração seguem no retry do Messenger.
- Download pela web do concluído sem PDF guardado: tenta selar uma vez; a falha que tenta de novo não guarda nada, marca a cadeia do selo do documento por 30 min (`CadeiaDoSeloPendente`, trava na loja das vagas), passa o pedido ao worker só quando a marca é nova (se a fila falhar, solta a marca nova e a falha sobe) e responde o 429 "O PDF deste documento está sendo gerado. Tente de novo em alguns minutos.". Com a cadeia marcada (pela web ou pelo worker), o clique seguinte responde o mesmo 429 sem gerar, sem vaga e sem cota, e o vínculo à pasta não pede o PDF ao worker de novo (segue pendente e aplica quando o PDF for guardado). O `logger->error` do PDF guardado sem o selo só sai depois do COMMIT. `PdfFinalDoDocumento::garantir()` ganha `$aCadaPedaco` e `$ultimaTentativa`, opcionais no fim.
- Perfil leve no PDF final: gerado acima de `PdfDaAssinatura::TETO_PARA_O_MOTOR` (19 MiB) no perfil do desenho, o `PdfFinalComSelo` gera de novo uma vez no perfil leve (metade dos pixels, JPEG 70) antes do selo; o leve ainda acima de 19 MiB não é lido nem vai ao validador: falha definitiva `pdf_grande_demais` e guardado sem o selo.
- Eventos novos da trilha `pdf_selado` e `selo_nao_aplicado`, com os textos (sem ponto final, como os outros eventos). URL e token do selo limpos como os da cadeia da etapa 6 (`HttpSeladorDePdf::ESPACOS`, com o avanço de página `\x0C`), na fábrica e no cliente HTTP. Sem migration.
- Testes: a tabela de respostas com `MockHttpClient` e a ida e volta pelo motor `ConferenciaDePdf` com PDFs selados pelo próprio validador com o certificado de teste (`app/tests/AssinaturaEletronica/Fixtures/Selo`); o selo no PDF final com o selador dublado (selado, não configurado, definitiva, falha que tenta de novo, corrida), o perfil leve com o selador dublado (o selo recebe o leve, e o guardado é o leve selado), as tentativas do handler com a espera de cada uma, o vínculo com a cadeia pendente e o download pela HTTP (selado guardado e entregue; falha que vira 429 com o pedido ao worker; fila fora do ar que solta a marca; a cadeia marcada responde antes da vaga; a marca posta por outro pedido no meio da falha não pede o worker de novo), o `hash_enviado` igual depois do selo e os textos dos dois eventos na trilha.

### Corrigido

- Assinatura de documentos, conferência ✓/✗ das etapas 1, 2, 4 e 7 contra o desenho 17 (09/11/2026; decisão D6 em `docs/specs/assinatura-documentos.md`).
- Lixeira: o documento com prazo vencido continua Expirado e não ganha o evento "Envio cancelado pela exclusão"; só o que aguarda assinatura dentro do prazo é cancelado (`DocumentoParaAssinar::moverParaLixeira`). O "Cancelar envio" recusa o documento na Lixeira (`DocumentoParaAssinar::cancelarEnvio`).
- Trilha e tela pública com os textos do desenho: "Enviado para assinatura. Hash {16 caracteres}...", "Assinado por {nome digitado} · E-mail e código" (com ", selfie, localização" na Reforçada), "Recusado por {nome}: {motivo}", "Documento concluído", "Envio cancelado. Documento e evidências preservados" e o título "Assinatura" na aba da tela pública. Os textos são montados na leitura (`ApresentacaoDoDocumento`), então valem também para os eventos já gravados.
- Assistente: escolher um modelo depois de retomar um rascunho começa outro documento; o prazo vai como foi digitado e o servidor recusa fora de 1 a 90 com a regra escrita, em vez de a tela cortar em silêncio; "Salvar rascunho" volta à aba em que estava; "Alterar logo" aceita qualquer imagem; o signatário vindo do modelo com o campo do cliente vazio traz o nome "____________" para preencher (nome só de sublinhados conta como vazio no envio).
- CSS: sem mãozinha nos rótulos da logo e da ordem; a caixa de seleção da lista com 30px também no celular; janelas e aviso com as medidas do desenho (content-box), na lista e na tela pública.
- Segunda conferência (10/11/2026, commit bc30041ae, 718 itens): a página de espera do link de assinatura (muitas tentativas) com o cabeçalho do desenho (logo, separador e nome); a prévia do detalhe com o nome cadastrado sob a linha de assinatura (o digitado continua na lista de signatários); o editor de modelo vazio em duas colunas mostra a folha inteira, como o desenho. Trilha do envio (D7 em `docs/specs/assinatura-documentos.md`): o "Gerar links e enviar" registra "Documento criado" no servidor, logo antes de "Enviado para assinatura"; a gravação que vem antes (`envio=1`) não registra "Rascunho salvo", e a recusa da conferência do envio o registra, para o documento novo não ficar com o histórico vazio. A aba Modelos continua sem filtrar pela busca do passo 1 (defeito do desenho, decisão 10 da etapa 4).

### Segurança

- Limita cada leitura da saída do Ghostscript a 8 KiB antes de conferir o teto total. Um produtor rápido não acumula mais saída no buffer interno do Symfony Process antes da aplicação do limite.
- Preserva o temporário privado, o descarte da saída de erro, o código de saída e a interrupção com recolhimento do processo no teto ou no tempo. Acrescenta regressão com 50 execuções de saída sem fim em processo PHP limitado a 32 MiB.

## [2.46.0] - 2026-11-10

### Adicionado

- Ponto Eletrônico, conferência ✓/✗ do desenho 16 (10/11/2026), grupo A: no catálogo do Master, "Ponto: comprovante" passa para antes de "Ponto: geolocalização" nas Funções, como o desenho.
- O PDF e o XLSX da folha saem com o nome da pessoa sem acento (`NomeDoArquivoDaFolha`): no PDF só letras em maiúsculas ("JOAODASILVA"), no XLSX letras e números.
- As janelas do esquecimento e da justificativa levam a aba aberta (campo `aba`, acompanhado pelo `ponto-abas.js`): depois de enviar, a tela volta para a mesma aba.
- O subtítulo da justificativa (`.pe-just-sub`) entra sempre na linha, vazio quando não há, como o desenho.
- A aba Auditoria busca a trilha de novo a cada vez que abre e, quando está aberta, depois de cada ação gravada na tela: batida, fila e justificativa excluída (`data-recarregar-ao-abrir`, `PontoPaineis.recarregarAbertos`). A recarga sai quando a busca da tela termina, para não segurar a tela depois da batida, e um pedido de busca no meio de outra fica guardado e roda depois dela.
- A troca de escala na aba Equipe grava o rótulo da escala no detalhe da trilha (`escala`), e a Auditoria mostra "Nome · 44h · seg a sáb (7h20)". A versão salva pela ficha continua com o texto da versão.
- A barra do topo mostra "Ponto Eletrônico" nas telas do Ponto (rotas `ponto_` no `base.html.twig`).
- Spec `docs/specs/ponto-desenho-0811.md`: estado da conferência registrado na seção 9.
- Ponto Eletrônico, conferência do desenho 16 (09/11/2026): o texto da coluna "Detalhe" da aba Auditoria segue o formato do desenho. A batida mostra os segundos e as marcas " · home office" e " · sem internet" (chave `sem_internet` gravada no detalhe dos eventos novos); a justificativa sai como "dd/mm/aaaa · Tipo · subtítulo", com a batida esquecida ou o abono parcial (`parcial`, `parcial_de` e `parcial_ate` no detalhe); o abono em lote de um dia só mostra "(N justificativas)". O texto é gerado na leitura, então os eventos antigos também mudam de aparência, sem mexer no selo.
- A chave de uma função do Escritório ligada ou desligada entra na trilha ("Configuração do escritório"), na mesma transação da chave: se a trilha falha, a chave não muda (`AlterarFuncaoDoPontoNoEscritorioUseCase`).
- A rodada da fila sem internet que enviou batidas grava o evento "Sincronização" na trilha: `POST /ponto/fila/sincronizada` (`FilaDoPontoController`, `RegistrarSincronizacaoDaFilaUseCase`) com os `idEnvio` da rodada; o servidor conta só as batidas da pessoa, neste escritório, vindas da fila e ainda fora de outra sincronização (`pg_advisory_xact_lock` da trilha).
- Na tela /ponto, a saída prevista some do aviso do repouso quando o trabalhado até o repouso já cobre a meta do dia.
- A chave Global do Ponto mostra o aviso no balão flutuante do Ponto, e os botões de página da aba Auditoria seguem o molde do desenho (espaço de 6px e fundo azul claro no passar do mouse).
- Spec `docs/specs/ponto-desenho-0811.md`: decisões da conferência registradas na E1, E9, E14 e E16.
- Ponto Eletrônico, E11 do desenho 16 (P21, alertas que não bloqueiam): o retorno com o intervalo abaixo do mínimo e a entrada antes da interjornada deixam de ser recusados. Com a chave `ponto-alertas` ligada, a primeira tentativa volta com o alerta (200, `success: false`, `alerta`) e nada grava; a janela "Antes de registrar" da tela (moldura das janelas do Ponto, sem modal do Bootstrap) mostra o alerta e a frase "O alerta não impede o registro: a folha deve refletir o horário real."; "Registrar assim mesmo" manda de novo a mesma batida (o mesmo `idEnvio` da E13) com `confirmarAlerta: true`, e ela grava. A folha continua marcando o intervalo intrajornada e a interjornada como não conformes pelos horários.
- Os mínimos são os da Jornada do escritório (não o 1h e 11h fixos do desenho), no formato do desenho: "Faltam 18 minutos para completar o intervalo mínimo de 30min.", "Faltam 2h00 para completar 11h de descanso desde a saída de ontem.". A saída do mesmo dia (dois turnos) avisa sem a frase da folha, que só compara a entrada com a saída do dia anterior. Novo alerta do 7º dia seguido: "Este será o 7º dia seguido com registro, sem o descanso semanal." (6 ou mais dias seguidos com registro antes de hoje neste escritório, só na primeira batida do dia; segue só a chave).
- Chave `ponto-alertas` ("Ponto: alertas de intervalo") no catálogo do Master e na aba Configurações do Ponto (camada Escritório), nascendo ligada (P96). Desligada em qualquer camada, a batida segue sem aviso e sem recusa (desenho L498), sem o alerta do 7º dia e sem o aviso do intervalo no cartão (P12); a folha continua marcando o que ficou fora da regra.
- Regras em `AlertasAntesDaBatida` (`src/Ponto/Service`), que o `PontoController::batida` chama no lugar do bloco do repouso e do método `interjornada()`. A saída vinda de esquecimento continua só avisando depois de gravar (R4), com ou sem a chave; a batida da fila sem internet grava sem a janela e nunca fica presa no alerta.
- PDF e XLSX da folha: o "Descanso Semanal Remunerado" passa a ser calculado (conforme até 6 dias seguidos com registro no mês, desenho L693), em vez de "Conforme" fixo.
- "Registrar assim mesmo" com o botão da batida cinza (outro envio no meio ou o dia completo com a janela aberta) não some mais calado: a caixa de aviso da batida diz que ela não foi registrada e por quê.
- Atalho do cabeçalho: com o alerta, pergunta (confirm do navegador, como na saída) e, confirmado, relê o estado e a posição antes de mandar a mesma batida com a confirmação; se o estado mudou, não envia. A frase da saída diz que a próxima entrada antes do descanso avisa antes de registrar (alertas ligados) ou só informa o descanso mínimo (desligados); o estado do dia ganha `alertasLigados`. Sem migration.
- Ponto Eletrônico, etapa E5 do desenho 16 (VS 08.11.26): a aba "Equipe" da /ponto ganha o painel do desenho (L210 a L219), buscado quando a aba abre: 5 indicadores, a tabela da equipe (situação de hoje, entrada, último registro, banco, pendências e escala) e as justificativas a analisar com "Abonar selecionadas". Só para quem gere a equipe no escritório da sessão (`GestaoDoPonto::veEquipe`).
- Escala (P56 a): as 4 escalas do desenho são modelos. Trocar a escala grava uma versão nova da jornada pessoal valendo a partir de hoje (`TrocarEscalaNaEquipeUseCase` sobre o `SalvarVersaoDaJornadaUseCase`), com a mesma conferência de choque com outro escritório da ficha, agora em `ChoqueDaJornadaProposta` (a ficha passa a usá-la, sem mudar o comportamento). Os dias de antes não mudam.
- Abono em lote (P57): `AbonarJustificativasDaEquipeUseCase` confere escritório, vínculo ativo e a análise da própria (P43 a) id a id e chama o abono da ficha pela interface `AbonoDeJustificativa` (`AbonoPelaAnaliseDaJustificativa`). Como no desenho (L818), a própria de quem analisa é abonada sozinha (`AnalisarJustificativaUseCase::abonarPorId`), com o evento "Justificativa abonada" na trilha; as da equipe são abonadas numa transação só (`AnalisarJustificativaUseCase::abonarDaEquipe`), cada uma pelas regras da ficha sob a trava da linha, e a trilha ganha UM evento "Abono em lote" no mesmo COMMIT, com o texto "N justificativa(s) da equipe" no plural certo e, no detalhe (`DetalheDaTrilhaDoPonto::daEquipe`, chave `da_equipe`), o id, a pessoa e o dia de cada abonada. O "aprovar todos" da ficha continua com o detalhe e o texto dele. Cada abonada recebe o aviso do sininho depois do COMMIT, como na ficha.
- O botão "Tentar de novo" do painel das abas de gestão que não carregou (`.pe-painel-tentar`) ganha o molde do botão de borda azul do desenho (L196): alinhamento, mouse em #e5f1f7 e o foco do teclado da tela.
- O subtítulo da justificativa (esquecimento e abono parcial) passa a sair de um macro só, usado pela aba "Minhas Justificativas" e pela lista da Equipe, sem mudar o que a aba mostra. Sem migration.
- Ponto Eletrônico, etapa E7 do desenho 16 (VS 08.11.26), "Liga e desliga": a tela `ponto` e a função `ponto-geo` entram no catálogo do Master (Telas e recursos), ligadas. Com a tela desligada, quem não é Master vê a página "em preparação" na /ponto e na batida; o estado do dia e o alerta de horário continuam, e o cartão de pendência não aparece (o link dele levaria à tela fechada). A rota do Master aceita chave com hífen.
- Aba Configurações do Ponto: seção das funções, com a chave "Escritório" (quem administra o ponto do escritório, o usuário primário e o Master) e a "Global" (só o Master). O Global desligado trava a do escritório, também na hora, se o Master desligar com a aba já aberta. Gravação por `ponto_configuracao_funcao`, com registro no histórico de alterações; dois primeiros salvamentos ao mesmo tempo não dão erro nem duplicam a configuração.
- Tabela nova `ponto_config_escritorio` (Version20261109180000): as chaves do escritório e os ajustes que as próximas etapas usam (raio da sede nova, limite e prazo do banco de horas, trabalho externo). Entra na purga do escritório.
- Geolocalização desligada: a batida entra sem exigir a localização e sem conferir a sede (não vira home office), e a posição que chegar não é gravada; a tela e o atalho do avatar não pedem a localização.
- Ponto Eletrônico, E9 (trilha de auditoria encadeada, P64): tabela `ponto_auditoria` (migration `Version20261109190000`), uma cadeia por escritório com sequência sem buraco (`pg_advisory_xact_lock(4203, escritório)` e índice único), cada evento selado com HMAC-SHA256 junto com o último selo da cadeia. A chave é derivada de `PONTO_HMAC_SECRET` (`ChavesDoHmacDoPonto`, finalidade `ponto-trilha`, versão gravada em cada linha); sem o segredo, os eventos entram sem selo e nada falha.
- Entram na trilha, no mesmo COMMIT do fato: batida, justificativa enviada, editada e excluída pelo colaborador, abonada, recusada, voltou para análise, abono em lote, lançada já abonada pelo gestor (com a batida de cada esquecimento lançado), batida do esquecimento abonado e escala alterada. Sede, feriado, limites, prazos, modo facial, foto e a chave Global do Master continuam só no `audit_log`.
- Aba "Auditoria" na /ponto para quem gere o ponto do escritório (`GestaoDoPonto::veAuditoria`, `admin.ponto.manage`; primário e Master passam): eventos do mais recente ao mais antigo, 300 por página, com a conferência da cadeia no cabeçalho: íntegra, alterada (com o número do primeiro evento que não confere), trecho sem selo (as faixas de eventos sem selo, que não podem ser conferidos, na cor de alerta) ou sem selo (servidor sem o segredo).
- A purga do escritório apaga a trilha dele (`PurgarEscritorioUseCase`).
- Produção: criar `PONTO_HMAC_SECRET` no `.env.prod` para os eventos saírem selados.
- Ponto Eletrônico, abas de gestão na /ponto (E5, E6 e E9): o `PontoController::index` passa `veEquipe`, `veConfiguracoes` e `veAuditoria` (`GestaoDoPonto`) e o número da aba Equipe (`JustificativasAAnalisarDaEquipe::contarAAnalisar`, contado só para quem vê a Equipe). O endereço abre `?aba=equipe` e `?aba=configuracoes`; quem não vê a aba pedida cai em Pendências.
- Excluir a justificativa sem recarregar (E3, P41): a rota `ponto_justificativa_excluir` responde com JSON, sem flash e sem redirecionar. Outra pessoa, outro escritório e a já analisada continuam recusadas (403, 404 e 422, com a frase).
- Na tela (`ponto-abas.js`): a linha sai na hora, o número de "Minhas Justificativas" acompanha (e o da Equipe, quando a justificativa contava lá) e a Folha e as pendências são buscadas de novo pelo caminho de depois da batida (`atualizarTelaDoPonto`), sem recarregar a página.

### Alterado

- Ponto Eletrônico, etapa E10 do desenho 16 (VS 08.11.26): a batida gravada é só inserção (P65 a, P29, D18, P66). Migration `Version20261109280000`: tabela `ponto_ajuste`, gatilho `registro_ponto_so_insercao` (recusa qualquer UPDATE; DELETE só na purga do próprio escritório), coluna `sede.removida_em` e o CHECK da linhagem da inclusão. Todo setter da `RegistroPonto` recusa depois do id.
- Correção por linhagem em `ponto_ajuste` (inclusão, ajuste, desconsideração, restauração; vale a cabeça). Leitor único das batidas efetivas no `RegistroPontoRepository` (consultas, folha, banco de horas, PDF e XLSX), com teste de arquitetura.
- Ficha do gestor: "Incluir" (com motivo), "Ajustar", "Desconsiderar" e "Restaurar", em `AjusteDeBatidaController` com UseCases próprios; saem `pontoAdd`, `pontoEdit` e `pontoDelete` do `TenantController`. Na própria ficha, só o primário ou o Master faz as quatro (P43). Batida ligada a justificativa em análise não se ajusta pela ficha (decisão C5).
- Decisão C5: com a justificativa ligada ainda em análise (o trabalho externo da E12; o esquecimento ligado a uma inclusão que conta), `AjustarBatidaUseCase`, o `DesconsiderarBatidaUseCase` pela tela e o `RestaurarBatidaUseCase` recusam com `em_analise` (`JustificativaPontoRepository::temEmAnaliseLigadaA`), e a página "Ajustar batida" nem abre; decidida, a ficha corrige como qualquer batida. O caminho da análise (`pelaAnalise`) não passa por essa recusa, e o Restaurar segue recusando a desconsideração dela.
- Ficha: a janela do "+" vira "Incluir batida" com o botão "Incluir", e a dica do "+" diz "Incluir saída" (o rótulo, não o código). Na própria ficha de quem não corrige (P43), a aba "Batidas de Ponto" diz por que os botões somem.
- Marca "aj" na hora ajustada na folha da tela, com a dica "Ajustado por NOME em dd/mm/aaaa. Registro original preservado.", e no XLSX, com a legenda nas observações. O PDF da folha (E16, em imagem) não leva o "aj": as observações do dia dizem "<Batida> ajustada em dd/mm/aaaa".
- Esquecimento abonado vira inclusão ligada à justificativa; voltar para análise a desconsidera; a justificativa que já mexeu na folha não se exclui. A purga apaga os ajustes com o escape do gatilho. O "desfazer" da auditoria não toca batida.
- Remover sede (na página "Sedes do ponto" e na aba Configurações): sem batida, apaga; com batida, encerra (`Ponto\Service\RemocaoDaSedeDoPonto`), e a sede some da lista, da cerca e do fuso do home office; as batidas mantêm a sede. Sai `RegistroPontoRepository::desvincularSede`.
- Ponto Eletrônico, etapa E12 do desenho 16 (VS 08.11.26): fora do raio, a tela /ponto mostra a sede mais próxima, a distância e o raio, e oferece "Registrar como trabalho externo". A janela pede o local e o motivo (até 500 caracteres), e a batida segue para a análise do gestor. Sem internet, ela vai pela fila da E14 com os dois campos.
- Migration `Version20261109230000`: `trabalho_externo` e `motivo_trabalho_externo` em `registro_ponto`; `registro_ponto_id` em `justificativa_ponto` (ON DELETE SET NULL, com índice).
- O raio passa a considerar a precisão do GPS (`CercaDoPonto`, teto de 50 m). Com o GPS impreciso e a pessoa podendo estar dentro, o servidor responde 422 e a tela pede nova leitura. Nada que entrava antes passa a ser recusado.
- `POST /ponto/batida` aceita `trabalhoExterno` e `motivoTrabalhoExterno`. A batida entra sem sede e, na mesma gravação, cria uma justificativa "Trabalho Externo" em análise ligada a ela. Essa justificativa nunca abona saldo, e o colaborador não pode excluí-la nem editá-la. Na folha, a batida aparece sem selo próprio (o desenho não o tem), com a justificativa "Em análise", e o subtítulo da justificativa diz a batida ("Entrada às 08:12"), também em "Justificativas a analisar" da aba Equipe (`JustificativaAAnalisarOutput::registroPonto`, na mesma consulta).
- Trilha do Ponto: a batida de trabalho externo leva " · trabalho externo", entre " · home office" e " · sem internet" (`DetalheDaTrilhaDoPonto`).
- Recusar a justificativa do trabalho externo tira a batida ligada da conta pelo Desconsiderar da E10 (`DesconsiderarBatidaInput::pelaAnalise`), na mesma transação; voltar a recusada para análise restaura a batida (`desconsideracaoDaJustificativa` e `GravacaoDoAjusteDoPonto::restaurar`). Batida já tirada pela ficha fica como está. Textos novos `analise.recusada_externo` e `reverter.feito_restaurada`.
- Aba Configurações: caixa "Permitir trabalho externo, com motivo e análise" (rota `ponto_configuracao_trabalho_externo`), ligada por padrão.
- Ponto Eletrônico, etapa E13 do desenho 16 (VS 08.11.26): a batida guarda a hora do aparelho (só como informação), a hora de chegada ao servidor e um identificador único do envio. Migration `Version20261109220000` em `registro_ponto`: `hora_aparelho`, `hora_chegada`, `enviada_sem_internet` e `id_envio`, com índice único por pessoa e envio.
- `POST /ponto/batida` aceita `idEnvio` (UUID v4 do toque) e `horaAparelho` (milissegundos), ambos opcionais. O mesmo envio da mesma pessoa não cria duas batidas, nem com dois pedidos ao mesmo tempo: responde "Esta batida já tinha sido registrada.". A leitura dos campos mora em `EnvioDaBatida`.
- A tela do Ponto e o atalho do cabeçalho passam a mandar os dois campos. A hora que vale continua sendo a do servidor.
- Ponto Eletrônico, etapa E14 do desenho 16 (VS 08.11.26): fila sem internet na tela /ponto. Sem internet (ou quando o envio falha por rede), a batida fica guardada no aparelho, cifrada (AES-GCM com chave não extraível no IndexedDB, `public/js/ponto-fila.js`), e é enviada sozinha ao carregar a tela, quando a conexão volta e a cada 60 s. Caixa do desenho "Sem internet: N batida(s) aguardando envio." e o aviso "Batidas sem internet enviadas.". Batidas da mesma pessoa guardadas em outro escritório aparecem numa linha própria. A recusa do servidor tira a batida da fila e a guarda, cifrada, até a tela mostrar o tipo e a data. Entradas que não abrem ou com mais de 7 dias são apagadas do aparelho.
- `POST /ponto/batida` aceita a batida da fila (`semInternet`, `usuarioId`, `escritorioId`): vale a hora do aparelho, a hora de chegada fica guardada e a batida leva a marca de enviada sem internet. Recusa a batida guardada há mais de 72 horas ou com o relógio do aparelho mais de 2 minutos adiantado; batida de outra conta ou escritório volta 409 e continua guardada. Todas as regras da batida (home office, cerca, outro escritório, repouso, interjornada, entrada do dia) são avaliadas na hora da batida.
- Folha da /ponto e ficha do gestor: etiqueta "Sem internet" no dia com batida vinda da fila (`FolhaPontoBuilder`, chave `semInternet`). Sem migration (usa as colunas da E13).
- Ponto Eletrônico, etapa E15 do desenho 16 (VS 08.11.26): número sequencial do registro (NSR) por escritório em toda batida que a própria pessoa registra, também a guardada sem internet (D2; `NumeroSequencialDoRegistro`, contador `ponto_contador_nsr` com `INSERT ... ON CONFLICT ... RETURNING` na transação da batida, `RegistrarBatidaDaPessoaUseCase`). O número é único por escritório (índice `uniq_registro_ponto_tenant_nsr`), e a batida que não chega a ser gravada (recusa, o mesmo envio repetido, falha) devolve o número no rollback. Inclusão do gestor e batida de esquecimento abonado não recebem NSR (viram ajuste na E10).
- Comprovante da batida (P48, P49): tabela `ponto_comprovante` (pessoa, NSR, código `BJP-XXXX-XXXX-XXXX`, HMAC, versão da chave, dados assinados no formato 1, com local, "sem internet" e "trabalho externo"), aba "Comprovantes" na /ponto com "Baixar" e "Validar código", e a imagem JPEG do comprovante gerada no servidor com QR Code, marca d'água e padrões de segurança, com limite de 10 imagens por minuto por pessoa (`ponto_comprovante_imagem`). O selo é HMAC-SHA256 com a chave `ponto-comprovante` derivada do segredo do Ponto (`SeloDoComprovanteHmac` sobre `ChavesDoHmacDoPonto`, da E9); sem o segredo, nada é emitido e a aba não aparece. O comprovante sobrevive à batida apagada pelo gestor (ligação nula) e continua na aba da pessoa.
- Validação pública (P50, D20): `/ponto/validar/{codigo}` sem login, com limite de 20 consultas por minuto por IP (`ponto_validacao`), "Comprovante autêntico." só quando o código existe, o HMAC confere e o formato é conhecido, e "Código não localizado." igual para todo o resto; mostra o nome inteiro, sem CPF nem localização; `noindex`. Nomes das rotas públicas sem o prefixo `ponto_`, para não caírem quando a tela do Ponto for desligada, e fora das barreiras de escritório e de Termos.
- Chave `ponto-comprovante` no catálogo de recursos, ligada. A purga de escritório apaga os comprovantes e o contador antes das batidas. Migration `Version20261109240000`.
- Ponto Eletrônico, etapa E16 do desenho 16 (VS 08.11.26): folha de ponto com código BJF, PDF novo e aceite mensal (P22, P33 a P36, P87 a P89, D6, D17 e D19).
- PDF da folha em imagem, gerado no servidor com o arranjo do desenho (GD e um PDF de uma página escrito em PHP, sem Ghostscript): código `BJF-...`, QR Code, "Base Legal", pendências do dia nas observações ("Registro incompleto", "Horário fora de sequência: revisar", "Falta: em análise"; "registro em outro escritório" continua fora), com os ajustes da E10 primeiro ("<Batida> ajustada em dd/mm/aaaa", no lugar da marca "aj" e da legenda, que ficam na tela e no XLSX; a observação que não cabe encolhe de 10 até 8 e, se preciso, corta só os ajustes), CPF e CTPS mascarados e o carimbo do aceite que vale. Cada PDF gerado é uma emissão nova, gravada em `ponto_folha_emitida` com HMAC-SHA256 (chave `ponto-folha` derivada do segredo do Ponto da E9) e o evento "Folha emitida" na trilha; limite de pedidos por minuto por pessoa (`ponto_folha_pdf`, resposta 429). Sem o segredo, o PDF sai sem código, sem QR e sem selo, e nenhuma folha emitida é gravada.
- Validação pública: o código BJF vale na mesma página do comprovante (`/ponto/validar`), com "Comprovante autêntico." e o texto da folha, ou "Código não localizado." para todo o resto.
- Aceite mensal (`ponto_folha_aceite`): "Assinar folha" na barra da folha da /ponto, só no mês fechado da lista da pessoa, sem aceite que valha, com a função ligada e o segredo presente. Janela do desenho (L290) com "Concordo" ou "Discordo de parte dos registros (ressalva)" e a ressalva de até 1.000 caracteres, obrigatória no "Discordo". POST `ponto_folha_assinar` com CSRF, só a própria pessoa no escritório da sessão, com o módulo Ponto; volta para a /ponto na competência com "Folha assinada." no aviso flutuante da E8 (`FLASH_AVISO_FLUTUANTE`), ou a recusa no aviso do topo. Histórico numerado por pessoa, escritório e mês (vale o último), o aceite selado com HMAC sobre a situação, a ressalva, a data, o IP, o navegador e o código da folha vista, emitida junto, e os eventos "Folha assinada" ou "Folha assinada com ressalva" na trilha, sem o texto da ressalva.
- Selo do aceite na barra: "Assinada em dd/mm/aaaa" (verde), "Ressalva em dd/mm/aaaa" (ocre) ou "Alterada depois do aceite" (vermelho), quando a folha de agora difere da folha vista no aceite (ou o selo dela não confere); nesse caso o "Assinar folha" volta. A ficha do colaborador, aberta pelo gestor, mostra só o selo.
- Barra da folha na ordem "Ver PDF", "Baixar XLSX", "Assinar folha", "Baixar PDF". "Ver PDF" sai do modal do Bootstrap para a janela do desenho (o "Baixar" de dentro salva o mesmo arquivo, sem nova emissão); "Baixar PDF" mostra o aviso flutuante "Gerando a folha em PDF..." e depois "Folha baixada em PDF. Código ..." (`X-Codigo-Folha`), ou o aviso de falha. O aviso é o flutuante da E8 (`window.PontoAvisoFlutuante`), também na ficha do gestor, que passa a carregar `js/ponto-aviso-flutuante.js`. Comportamento em `js/ponto-folha.js`.
- XLSX: a justificativa em análise sai como "(em análise)" pela tabela de nomes (chave `folha.pendente`), sem código BJF.
- Chave `ponto-aceite` ("Ponto: aceite da folha") no catálogo de recursos do Master, ligada, e na camada Escritório da aba Configurações do Ponto (só com o selo pronto). Migration `Version20261109250000`.
- Folha de outra pessoa (PDF e XLSX): o Master só exporta a de quem é ou foi do escritório da sessão (vínculo ativo ou não, saída da equipe gravada ou batida nele, `Ponto\Service\PassagemPeloEscritorio`, decisão 28); de quem nunca foi, 404 com a mensagem de sempre.
- PDF: as duas linhas do endereço e os dois nomes da assinatura que não cabem encolhem até 8 antes do "..." (`PaginaDaFolha::linhaQueCabe`, agora com centralização).
- XLSX: sem vínculo ativo ou sem código, o "Código:" sai vazio, como no PDF (antes saía o próximo código livre do escritório); o "Saldo mês" da linha de hoje é o acumulado até ontem.
- PDF: na linha de hoje (dia em andamento, sem saída), o "Saldo mês" é o acumulado até ontem (`saldoAcumuladoAteOntem` do motor da E17), vermelho se negativo, como a tela; no dia 1º, vazio.
- Ponto Eletrônico, etapa E17 do desenho 16 (VS 08.11.26): banco de horas por lotes (P51 a). Cada mês com saldo positivo vira um lote com vencimento no último dia do mês "competência mais prazo"; as horas negativas abatem primeiro os créditos mais antigos. O banco não zera mais em 1º de janeiro: `calcularSaldoAteMes` atravessa o ano e `calcularSaldoAnual` saiu (`BancoDeHorasPorLotes`, fonte única `saldosDoBancoPorCompetencia` no `FolhaPontoBuilder`).
- Horas pagas continuam no saldo, na competência do lançamento (P53), inclusive no saldo anterior do PDF e do XLSX de janeiro, que agora herda o banco de dezembro.
- Aba "Banco de Horas" no cartão de abas da /ponto (saldo atual, limite, prazo, tabela de lotes e a nota da lei), faixa amarela acima do limite (P52) e triângulo amarelo no número do topo (P2). Limite e prazo pela interface `LimitesDoBancoDeHoras`, lidos das Configurações do Ponto de cada escritório (`LimitesDoBancoDeHorasDoEscritorio`, E7: prazo de 1 a 24 meses, limite maior que zero; fora disso ou sem configuração, 120h e 6 meses). A linha do escritório é lida uma vez por pedido.
- A mesma jornada em todo lugar (spec jornada §10.4, `FolhaPontoBuilder::jornadaDaFolha`): a pessoal ou, sem ela e nos dias antes da primeira versão, a do escritório. Vale para o banco, o saldo anterior, as linhas da folha na /ponto, no PDF, no XLSX e na ficha do gestor; antes o banco, a ficha e as exportações contavam zero nesses dias. O total "Saldo do mês" da /ponto e da ficha passa a ser a conta do banco para a competência, sem as horas pagas: inclui os dias sem batida depois da última batida do mês e, na ficha, também o mês sem batida nenhuma.
- Coluna "Saldo mês" do dia em andamento mostra o acumulado até ontem (campo novo `saldoAcumuladoAteOntem` da linha de hoje).
- Comando só de leitura `app:ponto:banco:comparar-virada`: saldo de cada pessoa antes (ano corrente) e depois (lotes), só com ids. Sem migration.
- Aba Configurações do Ponto: campos "Limite do banco (horas)" e "Prazo de compensação (meses)" na grade do desenho (L245, L250 e L251), gravados por escritório ao sair do campo (`AlterarLimitesDoBancoDoEscritorioUseCase`, rota `ponto_configuracao_banco_de_horas`, só para quem administra o ponto). Limite de 1 a 9999 horas (o campo aceita 0 como o desenho e o servidor recusa) e prazo de 1 a 24 meses; a mudança vai para o `audit_log`. Sem migration.
- Ponto Eletrônico, etapa E3 do desenho 16 (VS 08.11.26): a coluna da direita da /ponto ganha o cartão de abas "Pendências" e "Minhas Justificativas" no molde do desenho (partials novos `_abas*.html.twig`, `ponto-abas.js`), troca de aba sem recarregar. Os partials da tela antiga ficam intactos.
- Situações da justificativa com um nome só em todas as telas, inclusive a ficha do gestor e o sininho: "Em análise", "Abonado" e "Recusado"; na ficha, "Recusar" e "Motivo da recusa" (P40). Os textos passam por `NomesDasSituacoesDaJustificativa`, também o aviso do atestado travado, a mensagem da justificativa já analisada e o "(recusada)" da folha em PDF e XLSX.
- Excluir a própria justificativa em análise (P41): `ExcluirJustificativaEmAnaliseUseCase`, só o dono, só em análise, só no escritório dela, com confirmação; o anexo sai depois do commit.
- Análise da própria justificativa (P43 a): só o primário ativo e o Master abonam, recusam, revertem ou lançam justificativa para si (`AnaliseDaPropriaJustificativa`); o gestor pelo perfil não vê os botões na própria e o servidor recusa com 403. A análise da justificativa de outra pessoa segue a regra de antes. Sem migration.
- Ponto Eletrônico, etapa E4 do desenho 16 (VS 08.11.26): as janelas "Justificar falta", "Registro de esquecimento" e "Editar justificativa" da /ponto saem do modal do Bootstrap para a moldura do desenho (`role="dialog"`, Esc fecha, clicar fora não fecha, foco preso, erro na linha do desenho). Comportamento em `ponto-janelas.js`, sobre a moldura do `ponto-abas.js`.
- "Motivo" obrigatório ao justificar e ao pedir esquecimento (P44 e P46): coluna nova `motivo` em `justificativa_ponto` (migration `Version20261109210000`), até 2000 caracteres, o mesmo em cada dia do lote. Aparece na aba "Minhas Justificativas", na janela de editar e na ficha do gestor.
- Horário do registro de esquecimento com segundos (P46).
- Na edição, o motivo novo vale para todos os dias do lote ainda em análise, e o horário esquecido gravado com segundos só é regravado (em minutos) se a hora, o minuto ou a batida mudar.
- O tipo da justificativa aparece nos 6 grupos (P45), na janela de justificar e na de editar.
- A janela alta (a da falta, com o calendário) rola quando passa da altura da tela, em vez de esconder o topo.
- Ficam do sistema dentro da moldura nova (P45 e P47): vários dias de uma vez, os tipos, o abono parcial com horário, o anexo PDF, JPG ou PNG e a edição da justificativa em análise. Os formulários da ficha do gestor não mudam.
- Depois de editar uma justificativa, a tela volta na aba "Minhas Justificativas", no mês dela.
- Ponto Eletrônico, etapa E6 do desenho 16 (VS 08.11.26): a aba "Configurações" da /ponto ganha as seções "Sedes e raio de registro" e "Feriados do escritório" no molde do desenho (parciais `_config_sedes`, `_config_sede_linha`, `_config_feriados`, `_config_feriados_lista`; comportamento em `ponto-configuracoes-sedes.js`). Cada seção só aparece com a permissão da página de hoje: sedes com `admin.ponto.manage`, feriados com `admin.tenant.settings.manage`. As páginas "Sedes do ponto" e "Feriados e Folgas" continuam.
- Rotas novas no domínio Ponto para gravar e remover sede e feriado (JSON, token da página, escritório da sessão, 403 sem a permissão da seção, 404 para o que é de outro escritório), com os UseCases `SalvarSedeDoPontoUseCase`, `RemoverSedeDoPontoUseCase`, `CadastrarFeriadoDoPontoUseCase` e `RemoverFeriadoDoPontoUseCase`. Remover pede confirmação na janela do desenho.
- Feriado por lotação (desvio necessário do P71, decidido pelo Coordenador): migration `Version20261109200000` acrescenta `feriado.lotacao_id` opcional (ON DELETE NO ACTION: a lotação com feriado não se apaga). Os feriados de hoje ficam sem lotação e valem para todos, como antes. A regra mora em `FeriadosDaPessoa` e vale na folha, na ficha, no PDF, no XLSX, no saldo, nas horas pagas e nas pendências de registro. O comando dos feriados nacionais não conta o feriado de uma lotação só.
- Sede nova nasce com 150 m (P70 a), na aba e na página antiga (`Sede::RAIO_PADRAO`); as sedes que já existem ficam com o raio delas, e o raio vazio na aba mantém o raio da sede que já existe. As validações de latitude, longitude e raio ficam numa regra só (`RestricoesDaSede`), usada pela página antiga e pela aba; na aba, a coordenada aceita vírgula.
- Agenda (`ListarDatasDoSistemaUseCase`): o feriado de uma lotação só entra para quem é dela, pelo id da lotação do vínculo de quem vê (grade e sincronização com o Google, que é por pessoa). O dia útil do escritório (`DiaUtilDoEscritorio`: cobrança do checklist e resumo diário) só considera os feriados de "Todas as sedes".
- A página "Feriados e Folgas" ganha a coluna "Abrangência" ("Todas as sedes" ou o nome da lotação).
- Tela /ponto: a meta do dia (contador de horas excedentes, "Saída prevista às HH:MM" e o lembrete de saída) zera só com o feriado que vale para a pessoa no dia (o do escritório todo ou o da lotação dela, `FeriadosDaPessoa`), a mesma regra da folha.
- Lotação com vigência (decisão do Coordenador, no molde da jornada): tabela `lotacao_vigencia` na mesma migration `Version20261109200000`, com uma versão inicial por vínculo (a lotação de hoje, valendo desde sempre). O feriado da lotação vale no dia para quem tinha aquela lotação naquele dia (`FeriadosDaPessoa` com `HistoricoDeLotacoes`, uma consulta por pessoa e escritório). A troca pela edição do vínculo grava a versão que vale de hoje (`RegistrarTrocaDeLotacaoUseCase`, chamado no `TenantController::editUserRole`); trocar de novo no mesmo dia substitui a versão do dia. O down da migration recusa quando já há troca gravada ou feriado de uma lotação. A tabela entra na purga do escritório, antes de `lotacao`.
- Apagar lotação (decisão do Coordenador): na aba "Lotações" da edição do escritório, a lotação com feriado não é apagada; a tela avisa "Esta lotação tem feriados no Ponto e não pode ser apagada." e o resto do envio vale (`ApagarLotacoesQueSairamUseCase`, no lugar do laço de `remove()` do `TenantController::edit`). A chave de `feriado.lotacao_id` é NO ACTION (antes CASCADE). A sem feriado apaga, e as versões de `lotacao_vigencia` que apontavam para ela ficam sem lotação (SET NULL): no Ponto, lotação sem feriado e "sem lotação" dão o mesmo resultado. Na edição do vínculo, a lotação de um formulário recusado volta à de antes e não chega ao banco pelo flush do perfil.
- `ponto-configuracoes-sedes.js`: atributos próprios (`data-pc-sede-*`, `data-pc-feriado-*`, `data-pc-sf-*`), o "Remover" da janela não faz nada sem janela aberta, o foco que sai da janela aberta volta para ela, e a criação da "Nova sede" sem resposta mostra o erro na linha e busca o painel de novo (o lixo da linha fica desligado durante a criação).
- Ponto Eletrônico, etapa E8 do desenho 16 (VS 08.11.26): a batida abre a validação em tela cheia (relógio completando a volta, "Horário oficial confirmado", "Localização validada", "Registro selado") e termina na confirmação verde ou no erro vermelho, com "Tentar novamente" e "Fechar" (`js/ponto-tela-cheia.js`, `templates/ponto/_tela_cheia.html.twig`).
- Fora do raio, a tela vermelha traz "Registrar como trabalho externo" quando o escritório permite (ligação com a E12).
- Aviso flutuante (`js/ponto-aviso-flutuante.js`) no lugar da caixa de resultado e dos flashes de envio, abono e recusa de justificativa na /ponto, inclusive o "Enviado para aprovação do gestor.".
- Sons de confirmação e de erro sem arquivo de áudio (`js/ponto-sons.js`), vibração no celular e botão para silenciar no rodapé do cartão, guardado no aparelho.
- Lembrete de saída: depois do horário previsto sem a saída batida, uma vez por dia, com som, aviso e notificação do navegador quando já permitida.
- Chaves novas no catálogo do Master, ligadas por padrão: `ponto-animacao`, `ponto-sons` e `ponto-lembrete`.
- A janela do alerta de horário passa para a moldura de janela do desenho, em toda página (`css/ponto-alerta-janela.css`), com os mesmos textos, som e notificação. Os outros avisos globais continuam esperando por ela.
- Com o comprovante da batida (E15), a confirmação em tela cheia mostra o código e o botão "Baixar comprovante"; sem a tela cheia, o aviso do sucesso diz "Comprovante na aba Comprovantes.".
- A janela "Antes de registrar" (E11) abre depois de a validação fechar, e o alerta de horário, os avisos e o lembrete esperam ela fechar. O lembrete de saída não toca com a saída já marcada na tela.
- Ponto Eletrônico, desenho 16 (VS 08.11.26): voltam à /ponto três funções que as etapas E1 e E2 tinham tirado (regra 2, função do sistema não sai). Sem migration.
- Folha: o "+" do registro de esquecimento volta a valer no dia de hoje (`chaveDia <= dataHoje` em `_folha_table.html.twig`), como antes da E2. Feriado segue sem "+", e a batida de hoje que já tem esquecimento pendente ou abonado não oferece outro (`EsquecimentosRegistrados`).
- Cartão: durante o repouso, o aviso do dia mostra o tempo do intervalo ao vivo em HH:MM:SS, com ou sem a validação do repouso ("Intervalo em andamento há 00:42:10. O mínimo de 1h se completa em HH:MM.", "Intervalo mínimo de 1h cumprido. Em intervalo há 01:05:00." e, sem a validação, "Intervalo em andamento há 00:42:10."). O mínimo vem da Jornada do escritório. Usa o tique de 1 s do relógio do dia e a hora da batida de repouso que o cartão já tem, sem busca nova.
- Cartão: durante o repouso, o aviso também traz "Saída prevista às HH:MM.", quando há previsão. No repouso, `saidaPrevista(agora)` é entrada + meta + o maior entre o intervalo já feito e o piso (o maior entre o almoço da escala e o mínimo que o servidor aplica: o da Jornada do escritório com a validação do repouso ligada, zero desligada), recalculada a cada segundo; sem escala, não aparece. O que falta para o mínimo arredonda para cima, no minuto.

### Corrigido

- Ponto, aviso de horário (`VerificadorAlertaPonto`, /ponto/alerta-horario): o aviso não olhava feriado nenhum, nem o de todas as sedes. Agora lê os feriados do escritório e aplica o `FeriadosDaPessoa` (o de todas as sedes ou o da lotação da pessoa no dia, a mesma regra da folha). No feriado da pessoa saem os avisos que vêm da escala: "Você ainda não registrou sua entrada hoje!", o repouso no horário da escala e o "Jornada concluída. Hora de registrar sua saída!". Ficam os que vêm das batidas de quem trabalha no feriado: 6 horas sem repouso e intervalo mínimo concluído.
- Ponto, aviso de horário (`VerificadorAlertaPonto`, /ponto/alerta-horario): o dia que a escala não cobre (folga, domingo; meta do dia 0, como na folha e na tela) passa a seguir o mesmo critério do feriado da pessoa. Saem os avisos que vêm da escala ("Você ainda não registrou sua entrada hoje!", o repouso no horário da escala e o "Jornada concluída. Hora de registrar sua saída!"); ficam os das batidas de quem trabalha mesmo assim (6 horas sem repouso e intervalo mínimo concluído). Antes, o aviso de entrada aparecia em qualquer dia sem entrada.
- Ponto Eletrônico, ficha do colaborador: a janela "Incluir batida" (`abrirModalAddBatida`, `tenant/edit_user_role.html.twig`) abre com a hora e o motivo vazios a cada vez, como as janelas Desconsiderar e Restaurar já limpam o motivo. Teste `FichaJanelaIncluirJsTest`.
- Comentários de `AjusteDeBatidaController` e `IncluirBatidaUseCase` passam a citar "Incluir batida", o nome que a ficha mostra.
- Ponto Eletrônico, corrida da E3: a análise do gestor (abonar, recusar, voltar para análise e "aprovar todos") relê a justificativa com a linha travada (`FOR UPDATE`) na mesma transação da gravação (`AnalisarJustificativaUseCase`). Se o colaborador a excluiu entre a leitura da ficha e a gravação, nada é gravado (nem a batida do esquecimento) e a ficha volta com "Esta justificativa foi excluída pelo colaborador.". No "aprovar todos", a excluída fica de fora e as outras são abonadas; o abono e a batida de cada uma comitam juntos.
- `AnalisarJustificativaUseCase::abonarPorId` é a porta para abonar uma justificativa sem a ficha (aba Equipe), com a regra da própria (P43 a) e as recusas da ficha.
- "Aprovar todos" sem nenhuma em análise: "Nenhuma justificativa em análise encontrada neste lote.".

## [2.45.1] - 2026-11-10

### Corrigido

- Voto, pautas da assembleia em rascunho: o campo "Nº" das opções aceita só algarismo (o navegador tira letras e símbolos ao digitar ou colar, como os campos numéricos do desenho 18); o servidor continua recusando com "Número X deve ter 1 dígito(s).", agora coberto por teste.
- Voto, pautas da assembleia em rascunho: o "Salvar" de uma pauta grava por fetch, sem recarregar a página, e mostra o toast do desenho; o da pauta nova recarrega só depois de gravada. Antes de uma ação que recarrega ou sai da tela (atalho, remover, "Salvar e sair", "Voltar", "Continuar", abas), as pautas alteradas são gravadas; se uma for recusada, o erro aparece acima do rodapé (o erro da etapa do desenho), o que foi digitado continua na tela e repetir a ação segue sem ela; falha de rede ou de sessão só avisa e repetir tenta gravar de novo. Saída por fora da tela com alteração pendente pede confirmação do navegador.
- Incluir, salvar e remover pauta respondem JSON (`ok`, `mensagem`) ao pedido por fetch (200; 422 na recusa de validação e 404 na pauta que não existe mais, que a tela deixa seguir sem a pauta ao repetir; 403 na sessão expirada, que a tela tenta de novo) e seguem com o redirecionamento no envio comum.

## [2.45.0] - 2026-11-09

### Adicionado

- BlueJus Voto: assembleia de condomínio (spec docs/specs/voto-assembleia-condominio.md, desenho 18). Migration `Version20261109170000` cria no schema `voto` as tabelas `assembleia`, `assembleia_pauta`, `assembleia_opcao`, `assembleia_unidade` e `assembleia_participacao` (FK de escritório com CASCADE, todas na purga do escritório). A chave `voto` continua desligada.
- Gestor (`/voto/assembleias`, rotas `voto_assembleia_*`, só com o escritório liberado no Master): criar a assembleia (peso por fração ideal ou uma unidade, um voto), pautas com opções numeradas e abstenção automática, importação da lista colada (unidade, bloco, situação, fração, responsável, e-mail; inadimplente fica inapta), publicar, links por unidade (copiar, mensagem para o WhatsApp, e-mail em lotes de 25, gerar novo link), mesa por pauta (1ª ou 2ª convocação, abrir por minutos ou sem prazo, definir prazo, encerrar com motivo; prazo vencido encerra sozinho), Acompanhar e Assistir (participação e quórum, nunca parcial), Resultados pela regra do desenho ("Decidido", "Quórum não atingido", "Empate", "Critério não atingido") e ata imprimível.
- Morador (`/votar/{token}`, público): cédula da unidade pelo link pessoal (token derivado por HMAC, só o hash no banco), um voto por pauta com confirmação, resultado depois do encerramento. Limitador `voto_cedula_invalido` (20/min por IP) só para link inválido; cabeçalhos noindex, no-store e no-referrer; escritório sem liberação dá 404.
- Sigilo prático: a participação (unidade, pauta, hora) e o voto ficam separados; o voto soma no contador da opção por SQL direto, tocando todas as opções da pauta na mesma transação, sem auditoria da opção nem da participação.
- Proteções: com peso por fração ideal, editar e publicar recusam unidade apta sem fração; o link por e-mail só vai para unidade apta (o reenvio para inapta é recusado); definir um prazo já vencido grava o encerramento e avisa; endereço de e-mail inválido conta como falha daquela unidade e o lote segue.
- A faixa "Ambiente demonstrativo" saiu de todas as abas de `/voto`.

## [2.44.0] - 2026-11-09

### Alterado

- Ponto Eletrônico, etapa E2 do desenho 16 (VS 08.11.26): a Folha de Ponto da /ponto ganha o molde do desenho (tabela `pe-tab`, barra do mês, selos, rodapé de totais e cartões no celular até 760 px), sobre o motor de hoje. Na /ponto, a folha mostra só os dias com batida e o feriado com horas (P25); o dia sem batida sai da tela e continua descontando do saldo. Lista de meses do início da contagem até o mês corrente (P23, D7). O "+" do esquecimento vale em qualquer dia passado com batida, sem hoje nem feriado, e o "Em análise" vai para a coluna Justificativa (P30). A ficha do colaborador usa o mesmo molde e continua com todos os dias do mês. PDF, XLSX e cálculo do saldo sem mudança. Sem migration.
- A spec docs/specs/ponto-desenho-0811.md registra as decisões da E2 e as chaves do HMAC por finalidade (`hash_hkdf` sobre o `PONTO_HMAC_SECRET`, com a versão da chave em cada registro).

### Corrigido

- `app:documentos:calcular-hash`: a fila passa a ter cursor (`--a-partir-de=N`, só ids maiores que N), nos modos hash e `--paginas`. O resumo traz `ultimo_id`, `a_frente` e `do_espelho` no fim da linha e sugere a próxima fatia. Antes, documento que ficava NULL prendia o começo da fila e toda fatia com `--limite` repetia os mesmos ids.
- `app:documentos:calcular-hash --paginas` lê o PDF liberado do disco pelo `ArmazenamentoEspelhado` (cache de leitura com teto, piso de 5 GiB e trava por SHA). Exceção da spec `leitura-pelo-r2-e-liberacao-de-disco.md` §5.0 só para este comando; o modo hash continua lendo só o disco.
- No modo hash, o documento fora do disco recebe o SHA da prova do espelho (envio `verificado` da outbox ou liberação aberta), sem baixar do R2.

### Segurança

- BlueJus Voto, condição antes da M3 (docs/specs/voto-redes-do-schema.md): as redes que conferem "todo dado do escritório" passam a olhar todos os schemas da aplicação (todos menos `information_schema` e os `pg_*`), pelo catálogo do PostgreSQL e não pelo `information_schema`. Nome sem prefixo no `public` e qualificado fora dele (`voto.liberacao`). Sem migration.
- Purga do escritório (`PurgarEscritorioUseCase`): a conferência antes de apagar o escritório usa a nova constante `SQL_TABELAS_COM_TENANT_ID` e cita cada parte do nome no `COUNT`. A `voto.liberacao` entra na Fase 3 da ordem de deleção (com `tenant_id = :tenant` explícito); sem ela a conferência travaria a purga de todo escritório liberado. O dry-run passa a contar a `voto.liberacao`.
- Testes da purga (`PurgaCoberturaSchemaTest`, `PurgarEscritorioUseCaseTest`) usam a mesma descoberta; o teste das pontes compara schema e nome nos dois lados. Provas novas: tabela do schema `voto` fora da purga aparece como não coberta, ponte no `voto` aparece como ponte, e tabela do `voto` com linha do escritório aborta a purga com o escritório preservado.
- MCP de leitura: `descrever_esquema` lista e descreve pelo catálogo, aceita `voto.liberacao` (sem ponto, schema `public`) e traz tipo por `format_type` e padrão por `pg_get_expr`; nenhuma permissão nova para a role do MCP. A checagem de escrita da `ConexaoLeitura` olha todos os schemas da aplicação: uma role com escrita só no `voto` passa a ser recusada.
- scripts/testar-paralelo.sh: a impressão digital do banco cobre colunas e índices de todos os schemas, com o schema no texto. Os bancos `_P*` são clonados de novo uma vez.

## [2.43.0] - 2026-11-09

### Adicionado

- Assinatura de documentos, etapa 1 (docs/specs/assinatura-documentos-etapa-1.md): domínio `App\AssinaturaEletronica` e tela `/assinatura` na moldura do sistema, desenhada pelo JS a partir de JSON (como a Agenda 1A). Aba Documentos com chips e contadores, busca, pastas, cores, seleção, menu de contexto, Lixeira, Duplicar e exclusão definitiva só de rascunho na Lixeira; aba Modelos com os 13 modelos prontos; assistente Novo documento em 4 passos (modelo pronto, PDF ou .docx, dados com prévia A4, signatários, mensagem e prazo) com Salvar rascunho; detalhe do documento em leitura com a trilha de auditoria.
- Trilha de auditoria só de acréscimo, encadeada pelo hash do evento anterior. PDF e logo enviados vão para a nova categoria de armazenamento `ASSINATURA_DOCUMENTO`, isolada por escritório, com purga, espelho e auditoria.
- Item "Assinatura" no menu lateral, chave `assinatura` no catálogo de Telas e recursos do Master e permissão `modules.assinatura_eletronica.view` (rótulo "Assinatura de documentos" no painel de Perfis).
- Migration Version20261109150000: tabelas do domínio; o recurso `assinatura` nasce desligado (só o Master vê) e a permissão é concedida aos perfis que já veem Pastas.
- Ponto Eletrônico, etapa E1 do desenho 16 (VS 08.11.26): a /ponto ganha a grade de duas colunas e o cartão "Registrar Ponto" com os componentes e os valores do desenho (CSS próprio `ponto-eletronico.css`, prefixo `pe-`), sobre o motor de hoje. Tipos em botões de rádio com a hora de cada batida (P6, P8); tipo já batido travado e dia completo com o botão cinza "Jornada de hoje concluída" (P7, decisão do dono de 09/11/2026); relógio com a hora do servidor; situação do dia; aviso do intervalo ligado à chave da Jornada do escritório; faixa da pendência do escritório atual; saída prevista pela escala. Sem migration.
- A spec docs/specs/ponto-desenho-0811.md passa a trazer as decisões de 09/11/2026 (P1 a P96, D1 a D22), as etapas ajustadas e as pendências do dono (relógio da VPS, segredo do comprovante, fornecedor da biometria). As specs ponto-batida-que-responde-e-conta-certa e ponto-folha-uma-batida-por-tipo ganham nota do P7.
- BlueJus Voto, fase A1 (docs/specs/bluejus-voto.md): tela `/voto` (rota `voto_index`, domínio `App\Voto`) dentro da moldura do sistema, com título, faixa de ambiente demonstrativo e as quatro abas do desenho (Votar, Resultados, Gestão eleitoral, Acompanhar); Votar e Acompanhar mostram o estado vazio, Resultados e Gestão eleitoral chegam nos PRs seguintes.
- Item "Voto" no menu lateral, chave `voto` no catálogo de Telas e recursos do Master e permissão `modules.voto.view` (rótulo "Voto (eleições e votações)" no painel de Perfis).
- Migration Version20261109120000: o recurso `voto` nasce desligado (só o Master vê) e a permissão é criada sem ser concedida a nenhum perfil.
- BlueJus Voto, fase A1b (docs/specs/bluejus-voto.md): liberação por escritório pelo Master, no molde da liberação da I.A. Nova aba "Voto" no Painel do Master (`/master/voto`, `master_voto_dados` e `master_voto_escritorio`, token `master_voto`) com a lista dos escritórios ativos e a chave "Liberado" por linha.
- Trava nova no Voto: além da permissão `modules.voto.view` e da chave `voto` do catálogo, o escritório precisa estar liberado (`LiberacaoDoVotoNoEscritorio`, Twig `voto_liberado()` no menu lateral); o Master passa sempre. Liberar e bloquear ficam no audit_log do escritório alterado.
- Migration Version20261109140000: cria o schema `voto` (primeiro fora do `public`) e a tabela `voto.liberacao`, com a FK do escritório em ON DELETE CASCADE.
- Spec do Voto: decisões da D8 (correções do desenho) registradas item por item.

## [2.42.1] - 2026-11-09

### Corrigido

- `symfony/process` passa de dependência só de desenvolvimento para `require` (mesma versão, v7.4.21). A imagem de produção instala com `--no-dev`, então o `ExecucaoDoGhostscript` não achava a classe `Process` e o Ghostscript nunca rodava em produção. A falha caía só no log, porque compressão e contagem de páginas são de melhor esforço.
- Efeito medido em produção (09/11/2026): nenhum dos 15.472 PDFs de `pasta_documento` tem `paginas` preenchido.
- Teste de arquitetura novo `DependenciasDeProducaoArquiteturaTest`: falha quando `src/` usa classe de pacote que só existe em `require-dev` (fixtures e Story ficam de fora: carregam só em dev e test).
- Depois de publicar, preencher as páginas do acervo com `app:documentos:calcular-hash --paginas`, fatiado com `--limite`.

## [2.42.0] - 2026-11-07

### Adicionado

- Chat I.A: ferramenta de leitura `consultar_prazos_e_metas` (períodos hoje, próximos 7 dias e atrasadas; papéis da tela Minhas Metas). Reusa a consulta da tela (`TarefaRepository::findParaMinhasMetas` com cadeado e "só acompanhar não basta"), tira meta de outro escritório e de processo em segredo de justiça, e devolve o resultado numa segunda chamada sem ferramentas, em bloco `<prazos_e_metas>` neutralizado e mascarado. Oferecida só a quem tem o módulo Tarefas num escritório com o aceite de envio. Prompt `chat-livre-v5`. Spec `docs/specs/chat-ia-prazos-e-metas.md`.

### Corrigido

- Chat I.A, contexto `metas` (painel da IA em Minhas Metas): a meta de pasta com algum processo em segredo de justiça (sigilo do tribunal ou "Sim" manual do cartão, regra 4 da Inteligencia) sai das listas antes de o bloco `<metas>` ser montado; o modelo recebe só quantas ficaram de fora, nunca título, NUP ou cliente. As listas também passam a tirar, por guarda explícita, meta de outro escritório. Novo `ProcessoRepository::idsDasPastasEmSegredoDeJustica` (o mesmo da branch `chat-ia-prazos-e-metas`).
- O contexto `metas` passa a exigir o módulo Tarefas, como a tela Minhas Metas: sem ele, o envio é recusado com 403 `sem_acesso` antes de qualquer leitura.

## [2.41.0] - 2026-11-07

### Alterado

- Contribua: no checkout de página hospedada (Asaas), a janela de assinatura de espaço deixa de mostrar e de exigir o campo "CPF/CNPJ do titular"; o pagador o informa na página do gateway. No formulário de cartão (Stripe, Mercado Pago, Pagar.me) o campo continua obrigatório. O `Pagador` aceita documento nulo e o modo da janela sai de `MontarPagamentoDoContribuaUseCase::modoDoGateway`, usado também pelo `IniciarAssinaturaUseCase`.

## [2.40.1] - 2026-11-07

### Corrigido

- Contribua (Asaas): o checkout da assinatura de espaço vai sem `customer` e sem `customerData`. Com um cliente pré-criado só com nome, CPF/CNPJ e e-mail, o Asaas recusava o checkout com HTTP 400 (pedia telefone e endereço; provado no sandbox). Agora o pagador preenche os próprios dados na página do Asaas, e o BlueJus não cria nem atualiza cliente no Asaas.
- O checkout leva a referência do pedido em `externalReference`; a consulta da assinatura lê o `checkoutSession` e a liga ao pedido exato pelo id do checkout que o pedido já guardava.
- Checkout de pedido cancelado ou de outro escritório não liga a assinatura a outro pedido. Toda assinatura paga sem pedido avisa o Master: com o escritório da referência ou, sem ela, o do pedido que abriu o checkout; sem nenhum dos dois, o aviso sai sem escritório.

## [2.40.0] - 2026-11-07

### Adicionado

- Ponto, aba "Jornada Personalizada" do colaborador: campo "Vale a partir de" (padrão: hoje) e "Histórico da jornada", com o período de cada versão, a que vale hoje, as agendadas e os botões Editar e Excluir.
- Salvar com uma data nova cria uma versão e deixa as anteriores como estavam; com a data de uma versão existente, atualiza aquela. "Editar" muda a versão escolhida, inclusive a data, desde que não caia no dia de outra (422). "Excluir" passa os dias da versão para a vizinha e não apaga a única (422). "Habilitar alertas de ponto" vale para todas as versões.
- "Limpar jornada personalizada" apaga todo o histórico. A confirmação avisa que a folha de todos os meses volta a usar a jornada do escritório. Data no passado pede confirmação de que a folha e o saldo serão recalculados desde aquele dia.
- Coluna nova `jornada_colaborador.cobre_dias_anteriores` (migration `Version20261107110000`, `true` em todas as linhas existentes). A primeira jornada criada pela tela vale só da data dela em diante, então criar a jornada de alguém não muda o passado dele.
- API: o GET devolve `hoje`, `versaoVigenteId` e `versoes[]`. O POST aceita `valeAPartirDe` e `versaoId`. Rota nova `DELETE /tenant/{tenantId}/user/{id}/jornada-colaborador/versao/{versaoId}`. UseCases `SalvarVersaoDaJornadaUseCase`, `ExcluirVersaoDaJornadaUseCase` e `LimparJornadaPessoalUseCase`. O choque entre escritórios continua conferido em toda gravação.
- Na tela do ponto do colaborador, os dias antes da primeira jornada criada pela tela continuam calculados pela jornada do escritório, como antes de ela existir (`HistoricoDeJornadas::comJornadaAntesDaPrimeira`). O `down` da migration recusa quando há jornada criada pela tela.
- Spec: `docs/specs/ponto-jornada-vigencia.md` §10.

### Alterado

- Ponto: a jornada pessoal de cada colaborador passa a ter versões, cada uma com a data em que começa a valer (`jornada_colaborador.vale_a_partir_de`, migration `Version20261107100000`). O índice único passa a ser pessoa, escritório e data.
- A folha (tela, PDF e XLSX), o saldo do mês e o banco de horas do ano usam, em cada dia, a versão que valia nele (`HistoricoDeJornadas`, `JornadaColaboradorRepository::historicoDe`). O cabeçalho do PDF e do XLSX mostra a versão do último dia do mês. A tela do ponto, o alerta e o choque entre escritórios usam a versão de hoje.
- A migration transforma cada jornada existente em uma versão só, com a data do primeiro registro de ponto da pessoa no escritório. A versão mais antiga vale também para os dias anteriores à sua data, por isso nenhum saldo muda (teste `MigracaoDaJornadaComVigenciaTest` compara a folha e o saldo do ano antes e depois).
- Ainda sem tela para criar versões: o campo "Vale a partir de" e o histórico chegam na próxima etapa.
- Spec: `docs/specs/ponto-jornada-vigencia.md`.

## [2.39.1] - 2026-11-06

### Corrigido

- Tela do ponto: depois da batida com sucesso, a tela não recarrega mais. Ela busca o próprio HTML (`PontoBatida.buscarTelaDoPonto`, com prazo de 15 s) e troca só a lista do dia, o banco de horas, as pendências, o card da folha, o estado do relógio (previsão de saída, repouso, excedente) e a sugestão do tipo. A troca é tudo ou nada; se falhar, recarrega como antes.
- A recarga zerava a liberação de som do navegador, e o toque da volta do intervalo e da saída não tocava sem um clique.
- A permissão de notificação do sistema passa a ser pedida no clique da batida (tela do ponto e atalho do cabeçalho), só quando a pessoa ainda não respondeu.
- A notificação do alerta não mostra mais "Horário:" vazio no retorno e na saída, e a da saída não substitui mais a do retorno (cada tipo com sua `tag`).
- Spec: `docs/specs/ponto-atualiza-sem-recarregar.md`.

## [2.39.0] - 2026-11-06

### Adicionado

- Ponto: o alerta da ida ao intervalo (`repouso`) também toca som, com um 3º toque (duas notas iguais, agudas), distinto da volta (duas subindo) e do fim da jornada (três descendo). Mesmas regras: um toque por tipo por dia, "Sons de alerta" do Meu Perfil e `alertaHabilitado` da jornada. A entrada e o aviso das 6 horas continuam sem som.
- Meu Perfil: logo abaixo de "Sons de alerta", "Ouvir os toques do ponto" com um botão por toque (Ida ao intervalo, Volta do intervalo, Fim da jornada). Só para quem recebe o alerta de ponto (módulo ponto e jornada no escritório). O desenho 07 não tem esta linha: botões de contorno do próprio perfil (`mp-btn-contorno`, compacto). - `ponto-alerta-som.js`: `ouvir(tipo)` toca na hora (o clique libera o áudio), sem marcar o dia e sem olhar a chave; carregado no Meu Perfil e no modal, liga uma vez só. - Testes: `SomDoAlertaDePontoTest` ajustado, `OuvirSonsDoPontoNoPerfilTest`.

### Alterado

- /expediente: as 6 contagens da seção EXPEDIENTES do trilho (Respondidos nos últimos 10 dias, Prazo findou, Audiências, Prazos, Metas sem resposta, A protocolar) saem numa consulta só (`PastaRepository::contagensDosFiltrosDoExpediente`, com `SUM(CASE WHEN ...)`). Antes eram 6 consultas.
- A condição de cada filtro continua vindo do mesmo `aplicarFiltroDoExpediente`. A base também é a mesma: escritório, só as pastas que a pessoa vê pelo cadeado e sem as excluídas. Nenhum número muda.
- Teste: `ContagensDosFiltrosDoExpedienteTest` compara, filtro por filtro, com o caminho de antes para o Master, o primário, o colaborador liberado e o de fora do cadeado e para alguém de outro escritório. Também trava em uma consulta.
- /expediente: os submarcadores do trilho vêm na consulta dos marcadores (`MarcadorRepository::findRaizPorTenant` com join em `filhos`). Antes, uma consulta por marcador de topo. A tela Demandas usa o mesmo método e ganha o mesmo.
- `ia_disponibilidade()` guarda a resposta durante a requisição (por usuário e escritório, `reset()` no kernel.reset). A página chamava duas vezes, e cada chamada eram até 5 consultas.
- Preferências do usuário: a primeira leitura da requisição traz todas as linhas da pessoa naquele escritório (no máximo 3 em produção). O layout pedia chaves diferentes em consultas separadas.
- Aviso da cota de e-mail (Master): o total de enviados nas últimas 24 horas é contado uma vez só.
- Medido no dev (Master, escritório com 6 marcadores): de 53 para cerca de 41 consultas. No teste: primário 35, colaborador 31, e o total não cresce com o número de marcadores.
- Testes: `ExpedienteQueriesDaPaginaTest` (trava a contagem), `InteligenciaExtensionMemoriaTest`, novo caso em `CotaDeEnvioTest`.

## [2.38.0] - 2026-11-06

### Adicionado

- Ponto: contador de horas excedentes na tela /ponto, pedido de 05/11. - `PontoController::index` passa `metaDiaMinutos`: `JornadaResolver::resolverMetaDia` (a mesma meta do alerta de saída, já sem o almoço), zerada em feriado como na folha. - `ponto/index.html.twig`: `#excedente-hoje` logo abaixo do relógio, verde `#1e7b45` (desenho do Expediente), com `data-meta-dia-minutos`. O JS da página mostra `+HH:MM` quando o trabalhado passa da meta em pelo menos 1 minuto; pausa no intervalo e fica parado depois da saída (mesma conta da folha: retorno sem repouso não conta em dobro). Abaixo da meta ou com meta 0, escondido. - Nada é gravado; banco de horas e folha seguem as regras de sempre. - Limite aceito: na jornada legada (sem blocos), a meta do alerta e da tela pode diferir da folha em casos raros (sábado em `diasSemana` sem `cargaHorariaSabado`, sábado fora de `diasSemana` com carga de sábado, pessoa sem jornada cadastrada). Fica a meta do alerta. Com blocos, as duas batem. - Testes: `ExcedenteDoDiaNaTelaTest`.
- Ponto: som no alerta de horário para a volta do intervalo (`retorno`) e o fim da jornada (`saida`), pedido de 05/11. - `public/js/ponto-alerta-som.js` (novo): som sintetizado (AudioContext, sem arquivo de áudio), duas notas subindo na volta e três descendo na saída. O navegador exige interação com a página atual: onde `navigator.getAutoplayPolicy('audiocontext')` diz `allowed`, liga ao carregar; senão o alerta aberto antes da interação fica pendente e toca na primeira interação, se o aviso continuar aberto. Bloqueado, fica só o modal, sem erro no console (`resume()` sem promessa do webkit tratado). Um toque por tipo por dia (localStorage, chave do aviso com sufixo `_som`), marcado só com o contexto rodando. - `_modal_alerta_ponto.html.twig`: o modal leva `data-perfil-sons` (`perfil_sons()`, "Sons de alerta" do Meu Perfil) e chama o som ao abrir. Gatilho, consulta de 60 s e `alertaHabilitado` da jornada continuam os de sempre (`VerificadorAlertaPonto`). - Entrada, ida ao intervalo e aviso de 6 horas continuam sem som. - Testes: `SomDoAlertaDePontoTest`.

### Alterado

- Acervo geral do expediente (e o painel de um marcador, que usa a mesma Lista): clientes, marcadores, metas e vínculos de processo de todas as pastas da página saem em uma consulta por coleção (`PastaRepository::carregarColecoesDaLista`), e o nome de cada pasta é resolvido de uma vez (`ResolvedorIdentificadorDaPasta::primeParaPastas`). Antes, cada linha consultava sozinha.
- Medido em teste com 10 pastas: de 84 para 49 consultas (primário), de 94 para 59 (colaborador), de 76 para 41 (Master). Com 1 pasta: de 39 para 40.
- Continua uma consulta por pasta com cliente cadastrado: o cliente principal (Cliente tem herança PF/PJ e o Doctrine não agrupa essa carga). Fica para outra entrega.
- Teste: `AcervoGeralEmLoteTest` (número de consultas com 1 e com 8 pastas cheias; conteúdo da Lista igual ao de antes, com cadeado, meta concluída e excluída e pasta de outro escritório).
- Lista do expediente (acervo geral, painel de marcador, exportação, Minhas demandas e a busca de pastas do agente e do chat): o cliente principal de cada pasta deixa de ser consultado pasta a pasta. `PastaRepository::findByFilters`, `findPorMarcador` e `findByFiltrosEMarcador` buscam os ids da página (mesmos filtros, GROUP BY, ordem e paginação de antes) e depois as pastas com o cliente principal junto, em lotes de até 1000.
- Medido no `AcervoGeralEmLoteTest`: com 8 pastas cheias, de 41 para 34 consultas; com 1 pasta, 34 antes e depois. O número de consultas não cresce mais com o número de pastas.
- Testes: `AcervoGeralEmLoteTest` passa a exigir o mesmo número de consultas com 1 e com 8 pastas; `PastaRepositoryClientePrincipalEmLoteTest` compara pastas, ordem, páginas e total com a busca de antes, nos filtros e ordenações usados pelas telas, e confere o cliente principal PF e PJ.
- /dashboard: as opções dos filtros Responsável e Cargo usam a equipe que o `ObterDadosDashboardUseCase` já leu (colaboradores ativos, cargo e foto), que agora vem no `DashboardOutput` como arrays simples. Antes o controller repetia as 3 consultas. Quando o UseCase não leu (filtro que esvazia a tabela pula a foto), o controller consulta como antes.
- Medido: de 48 para 45 consultas (primário e Master), de 51 para 48 (colaborador).
- Teste: `DashboardEquipeNumaLeituraTest` (uma leitura de cada consulta de equipe, com e sem filtro; mesmas opções, foto, cargo e "Sem cargo"; nada de outro escritório).
- Desempenho: o layout deixa de repetir a mesma consulta várias vezes na mesma página (spec `docs/specs/memoria-do-layout.md`). - `NivelNoCadeado`: a pergunta "Master ou primário?" usa o vínculo já guardado e as pastas ocultas ficam guardadas por pessoa e escritório; `esquecer()` limpa as duas. - `CentralExtension`: o vínculo de quem está logado é lido uma vez para `central_disponivel()` e `presenca_sou_primario()`. - `ConfiguracaoDePresencaRepository`: o limite de ausência fica guardado por escritório; `salvar()` esquece. - `PreferenciaDoUsuarioRepository`: as chaves já lidas ficam guardadas por escritório e pessoa; `gravar()` e `apagarDoUsuario()` esquecem. - `BloqueioPorPedidoDeExclusao`: o "tem pedido pendente?" fica guardado por escritório; ouvinte de entidade do pedido esquece ao criar, decidir ou apagar. - Tudo zera entre requisições e entre mensagens do worker (`ResetInterface`). Nenhuma regra de acesso mudou. - Testes: `NivelNoCadeadoMemoriaTest`, `BloqueioPorPedidoDeExclusaoMemoriaTest` (unitário e funcional), `PreferenciaDoUsuarioRepositoryMemoriaTest`, `MemoriaDaCentralNoLayoutTest`, `QueriesDoLayoutGeralTest`.
- `UserTenantRepository::findAtivoPorUserETenant` e `existeVinculoAtivo` guardam por requisição o vínculo ativo já achado (chave usuário + escritório). O layout pedia o mesmo vínculo de 4 a 7 serviços diferentes (cadeado, Central, ponto eletrônico, avisos, edição sem prazo, guarda da exclusão); agora vai ao banco uma vez.
- Resposta igual à da consulta: a memória só devolve o vínculo que continua no EntityManager e cujo `is_active` no banco (dado original do UnitOfWork) é true. Vínculo desativado ou removido some depois do flush, como antes; o "não achou" nunca fica guardado. Zera no `kernel.reset` (fim da requisição e cada mensagem do worker).
- Meu Perfil (página que mede o layout), somando a memória do layout (#663): de 57 para 40 consultas (primário) e de 55 para 37 (colaborador). Teto do `QueriesDoLayoutTest` baixado.
- Teste: `UserTenantRepositoryMemoriaTest` (equivalência com e sem memória, uma consulta para N leituras, desativar com e sem flush, reativar, remover, clear, reset do kernel).
- Desempenho: Minhas Metas (`GET /tarefas/minhas`) deixa de consultar o banco uma vez por meta e de repetir a leitura das caixas da esteira (PR 4c da revisão de queries por página). - `TarefaRepository::carregarCartoesDasMetas`: a pasta (com o cliente principal), o criador, os responsáveis e os clientes da pasta de todas as metas da lista chegam em duas consultas, presas ao escritório. O "Concluir etapa" do cartão (`QuemCuidaDaMeta`) lê os responsáveis já carregados; responsáveis e clientes saem na ordem do id, a mesma da leitura de antes em produção. - `ListarMinhasMetasUseCase`: chama a leitura em lote e o `ResolvedorIdentificadorDaPasta::primeParaPastas` (identificador e cliente de todas as pastas da lista numa consulta). A lista continua vindo filtrada como antes (aba ou esteira, cadeado, pastas só acompanhadas sem ver, pastas visíveis na esteira). - `CaixaDaEsteiraRepository::configuradasDoEscritorio` roda uma vez por tela: o `TarefaController::minhas` lê as caixas e as entrega à lista (nome da etapa no cartão) e à esteira. - Medição (cenário da revisão): primário 50 consultas com 1 meta e 71 com 10 passou para 51 e 51; colaborador 55 e 91 passou para 54 e 54. - Testes: `MinhasMetasEmLoteTest` (mesma contagem com 1 e 8 metas nas abas Sou responsável, Acompanhando, Todas e na lista da esteira; mesmo conteúdo para primário, colaborador, quem só acompanha meta de pasta que não vê, quem está fora do cadeado e a esteira vista por quem não vê a pasta) e casos novos nos testes unitários da lista e da esteira.
- Desempenho: a tela da pasta (`GET /pasta/{id}`) deixa de consultar o banco uma vez por meta e de repetir leituras na mesma página (PR 4b da revisão de queries por página). - `TarefaRepository::carregarResponsaveisEDespachosDaPasta`: os responsáveis (com o perfil), o criador e as respostas de todas as metas da pasta chegam em duas consultas, presas ao escritório. O relatório da meta, os "Próximos prazos" e o "Excluir" da meta (`ExcluirTarefaUseCase::podeExcluir`, mesma regra) leem as coleções já carregadas. - `VisibilidadeDasAbasDaPasta`: as regras de aba oculta de cada pasta ficam guardadas por escritório e pasta durante a requisição; ouvinte de entidade de `AbaOcultaDaPasta` esquece ao gravar ou apagar; zera entre requisições (`ResetInterface`). - `AndamentoDaPasta::publicacoesRecentes`: o estado do andamento e as publicações recentes do Push são lidos uma vez e servem às sugestões de fase e à faixa histórico (`HistoricoDaTrilhaDaPasta::montar` aceita a lista já lida). - Cadeado: o `PastaController::show` monta o cadeado uma vez e o entrega ao template como `cad`; a equipe do cadeado não é mais lida duas vezes. - Medição (cenário da revisão): primário 97 para 91 consultas com 1 meta e 115 para 91 com 10 metas; colaborador 102 para 98 e 112 para 99. - Testes: `PastaShowEmLoteTest` (mesma contagem com 1 e 8 metas; mesmo conteúdo para primário, colaborador, colaborador em Visualizar e fora do cadeado).
- O perfil do usuário (`User::$profile`, lado inverso de OneToOne, que o Doctrine não troca por proxy) passa a vir na mesma consulta das listas da equipe: `leftJoin('u.profile', 'pf')->addSelect('pf')` em `UserRepository::findColaboradoresAtivosPorTenant`, `UserTenantRepository::findAtivosComPerfilPorTenant` e `UserTenantRepository::findAtivosComCargoELotacaoPorTenant`. Antes, cada colega listado custava uma consulta a mais. Mapeamento, filtros (escritório, vínculo ativo), ordenação e linhas devolvidas não mudam; sem migration.
- Medido em teste (10 colegas): 12 consultas a menos no Dashboard, na Agenda, na Central, na Equipe da Central e no Acervo geral (primário, colaborador e Master), na pasta (12 para primário e Master, 11 para o colaborador) e em Minhas metas (primário e Master). Com 1 colega, 2 ou 3 a menos nas mesmas telas.
- Teste: `QueriesPorColegaTest` exige o mesmo número de consultas com 1 e com 6 colegas em dez combinações de tela e pessoa.
- `PermissionChecker` guarda para o request o vínculo da pessoa com o escritório (chave usuário:escritório, só o vínculo encontrado). `isActive()`, o papel e as permissões continuam lidos ao vivo; o vínculo que o EntityManager não gerencia mais é consultado de novo (`UserTenantRepository::continuaGerenciado`). `ResetInterface`: zera entre requests e entre mensagens do worker. Spec `docs/specs/permission-checker-memoria.md`.
- `TenantRolePermission::$permission` com `fetch: 'EAGER'`: as permissões do papel vêm numa consulta, não uma por item. Sem migration.
- Medido em teste: de 30 a 57 consultas a menos por página (colaborador no Meu Perfil: 112 para 55; contador do sino: 39 para 19). O Master não muda.
- Testes: `PermissionCheckerMemoriaTest` (unitário e funcional: equivalência com e sem memória para todas as permissões, invalidação no mesmo request) e `QueriesDoLayoutTest` (teto de consultas do Meu Perfil). `PermissionExtensionMemoriaTest` ajustado à nova contagem.
- Desempenho: a tela do processo (`GET /processos/{id}`) deixa de consultar o banco uma vez por meta da aba Tarefas (PR 4d da revisão de queries por página). - `TarefaRepository::carregarResponsaveisDasMetasDoProcesso`: os responsáveis (com o perfil) de todas as metas da aba chegam numa consulta só, presa ao escritório. Os ids vêm do `findByProcesso` de sempre, com o filtro de escritório e sem as metas das pastas ocultas pelo cadeado. Responsáveis na ordem do id do usuário, a mesma da leitura de antes em produção. - Medição (cenário da revisão): primário 36 consultas com 1 meta e 45 com 10 passou para 36 e 36; colaborador 40 e 50 passou para 40 e 41 (a consulta a mais vem do sininho de avisos do topo, não da aba Tarefas). - Testes: `ProcessoShowEmLoteTest` (mesma contagem com 1 e 8 metas para primário e colaborador; mesmo conteúdo para primário, colaborador, colaborador fora do cadeado de uma das pastas, colaborador com todas as pastas ocultas e outro escritório).
- Sino do topo: o selo e os números das abas "Minhas" e "Gestão" saem de uma consulta só (`NotificacaoService::contarNaoLidasDoSino()` e `NotificacaoRepository::contarNaoLidasPorCategoria()`, com `COUNT` e `SUM(CASE WHEN ...)` pela lista `Notificacao::TIPOS_GESTAO`), no lugar das três contagens que o `NotificacaoExtension` fazia em toda página. Os filtros são os mesmos de antes: escritório do sino (incluindo o caso sem escritório escolhido), cadeado, cortes da leitura da pasta e silêncio do sininho.
- Medido: 2 consultas a menos em toda página com o layout, para primário, colaborador e Master (Meu Perfil: 44 para 42 no primário, 46 para 44 no colaborador). O `/notificacoes/count` e o `/notificacoes/lista-dropdown` já faziam uma contagem só e não mudaram.
- Testes novos: os números da consulta nova são iguais aos das três contagens antigas (primário, colaborador fora do cadeado, sem leitura da pasta, sininho em silêncio, sem escritório escolhido, avisos lidos e não lidos, outro escritório) e uma trava do número de consultas do sino no layout e no `/notificacoes/count`.

### Corrigido

- Ponto: o relógio "Tempo trabalhado" da tela /ponto passa a fazer a mesma conta da folha (`CalculadoraJornada::calcularMinutosDaEscolha`), achado da revisão do #666. - `ponto/index.html.twig`: `calcSegundosTrabalhados` conta os dois trechos só com intervalo válido (retorno depois do repouso); sem ele, o span da entrada até a saída (ou agora). Ao vivo, em repouso sem retorno, para no repouso. - Antes: retorno sem repouso somava o trecho do retorno por cima do span (entrada 08:00, retorno 13:00, saída 17:00 dava 13 h na tela e 9 h na folha); repouso sem retorno com saída parava no repouso (4 h na tela, 9 h na folha). - Par invertido com a saída batida (saída antes da entrada, repouso antes da entrada, saída antes do retorno) conta 0, como `CalculadoraJornada::parInvertido` (achado da revisão). - Limite: a folha corta cada trecho no minuto e o relógio soma os segundos; a tela pode ficar até 1 minuto por trecho acima da folha. - Uma conta só para o relógio e o contador de horas excedentes (sai a `segundosComoNaFolha`). - Testes: `RelogioContaComoAFolhaTest`; `ExcedenteDoDiaNaTelaTest` ajustado.
- Testes: `SinoSemEscritorioTest::testConvidadoComConviteVencidoNaoVe` marcava o convite como vencido com o `CURRENT_DATE` do Postgres, que no CI está em UTC. Das 21h à meia-noite em Brasília o "ontem" do banco é o "hoje" do PHP, o convite ainda valia e o teste falhava (Suíte completa do #668 e do #669, 06/11 por volta de 00:00Z). Agora a validade é "ontem" pelo relógio do PHP, como em `ConviteDoTrabalhoExternoTest`.

### Segurança

- Meu Perfil, seção Segurança: botão "Sair de todos os aparelhos" (sem desenho; botão de contorno do próprio perfil e confirmação no modal do perfil). `POST /perfil/sair-de-todos-os-aparelhos` (`app_profile_sair_todos`, token `perfil_sair_todos`) chama o `SairDeTodosOsAparelhosUseCase`.
- O caso de uso grava o corte em `"user".sessoes_encerradas_em` (migration `Version20261105140000`, coluna nula) e apaga todas as séries de `rememberme_token` da pessoa na mesma transação, antes de ler a hora do corte (`ManterConectadoDoUsuario`, implementado por `EncerrarManterConectadoDoUsuario`). Assim um aparelho que voltou pelo cookie logo antes do DELETE também cai.
- A sessão guarda a hora da entrada (`_bj_entrou_em`, gravada no login pelo `MarcaDaSessaoNoLoginListener`). O `SessaoEncerradaEmTodosOsAparelhosListener` encerra no pedido seguinte a sessão que entrou até o segundo do corte: navegação vai ao /login com aviso, pedido de dados recebe 401 em JSON. A sessão de quem apertou o botão é marcada depois do corte e continua. As sessões ficam em arquivo, sem lista por usuário: por isso o corte mora no usuário.
- A senha não muda. Sessões abertas antes desta versão não têm a marca: só caem se a pessoa usar o botão.
- Testes que faltavam do teto de tentativas por conta (#652): a troca de senha pelo código do e-mail abre o login de novo, e no teto um e-mail que não existe recebe a mesma resposta da conta real.

## [2.37.2] - 2026-11-05

### Corrigido

- Sino e Ver todas (auditoria de segurança, item 1.17): a leitura refaz a pergunta da Timeline da pasta, e não só a do cadeado. - Novo `LeituraDasPastasDosAvisos` (Pasta): pega os ids das pastas nos links dos avisos da pessoa no escritório e decide, em lote, quais ela não pode mais ver (`PermissionChecker::idsPermitidosComVinculo`, com os cadeados carregados antes) e quais têm a aba Financeiro oculta para ela (`VisibilidadeDasAbasDaPasta::abasOcultasPorPasta`). Primário e Master: nada. Resposta guardada até o fim da requisição (`ResetInterface`). - `NotificacaoRepository`: `findNaoLidasByUsuario`, `countNaoLidasByUsuario`, `findPaginadasByUsuario` e `countByUsuario` recebem `cortesDaLeitura`. Pasta sem leitura tira o aviso com link `/pasta/{id}` (barra, âncora ou query), menos a resposta ao pedido de acesso. Financeiro oculto tira o aviso com âncora `#financeiro`. O corte de leitura é pelo link, não pela meta: o responsável continua vendo a meta sem ver a pasta. - `NotificacaoService::cortesDaLeituraDe` alimenta o sino, o selo e o `NotificacaoController::index`. - Testes: `SinoReaplicaALeituraDaPastaTest`.
- MCP, uploads, webhook da Cora e retenção da IA (auditoria de segurança, lote J: 1.10, 3.13, 3.16; 2ª rodada: 1.18, 1.19): - 1.10: `ConexaoLeitura::consultar()` roda cada consulta numa transação própria, somente leitura, com `SET LOCAL statement_timeout` reaplicado e `ROLLBACK` no fim. Um `set_config` feito numa consulta não desliga mais o teto nem o modo somente leitura da seguinte. O runbook do MCP ganha `temp_file_limit`, `CONNECTION LIMIT` e o comando de conferência da role. - 3.13: o nginx de produção não monta mais o volume `uploads_prod` (php, worker e scheduler continuam montando). Todo `/uploads/` já ia ao PHP; agora um erro na regra do nginx não entrega arquivo. Teste novo trava a regra do nginx, o compose e a cópia para o static. - 3.16: limitador `webhook_cora` (60 por minuto por IP; acima disso, 200 sem gravar nem enfileirar) e só uma reconsulta pendente por recurso no último minuto (`NotificacaoRecebidaRepository::haPendenteDoRecurso`), sem migration. - 1.18: o `audit_log` deixa de guardar o texto da `AnaliseDeInteligencia` (resumo, pontos, quem age, texto da análise, texto bruto e as versões editadas). A migration `Version20261105120000` apaga essas chaves das linhas antigas. - 1.19: `app:inteligencia:expirar-conteudo` apaga também as falas do Chat I.A mais antigas que o prazo, os anexos dessas falas (o arquivo sai depois do COMMIT) e as conversas que ficam vazias, em todos os escritórios (`RetencaoDoChatIa`, `ExpiracaoDoChatIa`).
- Ponto: escritório explícito nas consultas da folha (auditoria de segurança, lote J, item 1.13; spec `docs/specs/ponto-escritorio-explicito-na-folha.md`): - `RegistroPontoRepository::findByUserAndCompetencia` e `findBatidasDoDia` recebem o `Tenant` e filtram `r.tenant = :tenant`. - `JustificativaPontoRepository::findByUserAndCompetencia`, `findByUserAndCompetenciaIndexed` e `findByTenantUser` recebem o `Tenant` e filtram `j.tenant = :tenant`. - Os chamadores passam o mesmo escritório que já usam para jornada e feriados: `PontoController` (folha, espelho em PDF e XLSX, aviso de horário), `FolhaPontoBuilder` (saldo do mês e anual), `VerificadorAlertaPonto`, `EsquecimentosRegistrados`, `ObterEstadoDoPontoDoDiaUseCase` e a ficha `TenantController::editUserRole`. - Defesa em profundidade: antes o escritório dependia só do `TenantFilter`, que não age fora de requisição. Sem migration, sem mudança de entidade nem de rota.
- Sino, chat do Trabalho Externo, PIX do Contribua e esteira de Minhas Metas (auditoria de segurança, 2ª rodada, lote K: 1.15, 2.09, Contribua pix, esteira): - 1.15: as leituras do sino (`findNaoLidasByUsuario`, `countNaoLidasByUsuario`, `findPaginadasByUsuario`, `countByUsuario`, `temNotificacaoGestao`) recebem o escritório explícito. Sem escritório na sessão, só o Master continua sem corte; os demais veem apenas os avisos do Trabalho Externo dos escritórios com vínculo ativo ou convite vigente, e a aba Gestão fica fechada (`NotificacaoService::escritorioDoSino`). - 2.09: o registro da proposta (com o valor) e os de reabrir, pedir e responder informações, pedir ajustes, recusar, cancelar e aceitar a proposta gravam como `TipoMensagem::Negociacao`, que o Convidado não lê no chat, nas não lidas, no aviso do painel nem nos avisos de andamento. No histórico da demanda, os marcos dessas ações chegam ao Convidado sem o motivo, mesmo depois do aceite (`AcaoDemanda::destinosDaNegociacao`). Solicitante e Central continuam lendo tudo. Mensagens antigas do chat não mudam. - Contribua pix: `/contribua/pix` passa a ser POST com o token CSRF da página (GET responde 405); sem o token, 403 e nenhuma cobrança criada no banco. - Esteira: a lista de `?etapa=` e as contagens das caixas aplicam o "ver a pasta" (`PastasVisiveisNaEsteira`, em lote): só entra a meta de pasta que a pessoa pode ver ou de que ela cuida.
- Ponto: remove `JustificativaPontoRepository::findOneByUserAndData`, consulta sem chamador em `src` e `tests` que buscava justificativa só por pessoa e data, sem filtrar o escritório (sobra do lote J da auditoria, item 1.13). Sem migration.

### Segurança

- Troca de senha no perfil (auditoria 3.27): a conferência da senha atual no POST /perfil/senha tem limite por conta, 5 tentativas em 15 minutos (limitador `perfil_senha_atual`, chave = id do usuário, em `config/packages/limites_de_acesso.yaml`). O `AlterarSenhaUseCase` consome antes do `isPasswordValid`; passado o limite, nem a senha atual certa troca, e a tela mostra "Muitas tentativas. Tente de novo em alguns minutos.".
- Login por senha (auditoria 3.28): além dos limites de usuário+IP e de IP, o `LimitadorDeTentativasDeLogin` soma as falhas pelo e-mail normalizado, de qualquer IP: `10 * n` por hora (`_login_conta_main`, n = tentativas do Master, padrão 5, então 50). No teto, nem a senha certa entra, com o mesmo aviso de "Muitas tentativas" do limite usuário+IP (a chave é o e-mail digitado, então o aviso não revela se a conta existe). Vale só para o formulário (POST /login); Google e Facebook não passam por ele. O login certo zera o contador da conta, e a troca de senha pela recuperação (link ou código) também (`zerarConta`), para a dona entrar com a senha nova na hora. Troca aceita: quem erra de propósito (POSTs anônimos, sem sessão nem CSRF válido) fecha o login por senha da conta alheia enquanto mantiver 50 falhas por hora; a recuperação de senha segue aberta. E-mails que só diferem na caixa dividem o teto. A defesa contra quem troca de IP só vale com o proxy confiável configurado (`SYMFONY_TRUSTED_PROXIES`); sem ele, todo pedido chega com o IP do nginx.
- Anotações do lote G (PR #651), sem mudança de código: o limite de 10 por hora por e-mail na confirmação do código da recuperação pode ser gasto por terceiros e fechar a recuperação por código da vítima por 1 hora (troca aceita, igual ao teto por conta). Com "manter conectado", a sessão não expira por inatividade e vale até 1 dia.
- "Manter conectado" com token persistente (auditoria 3.29): o `remember_me` do firewall `main` passa a usar `token_provider: doctrine` (tabela `rememberme_token`, migration `Version20261105130000`). Cada cookie é uma série guardada no servidor; sair apaga a série, e uma cópia do cookie feita antes do logout não autentica mais. A senha segue na assinatura do token (`signature_properties` padrão): trocar a senha continua derrubando todos os cookies. Login sem "Manter conectado" não grava série.
- O banco guarda só o HMAC (kernel.secret) do valor do cookie (`TokenDoManterConectado`, que delega ao `DoctrineTokenProvider` do Symfony e também é o `token_verifier`): quem só lê o banco (consulta de leitura, dump, backup) não monta um cookie válido. O `EsquemaDoManterConectadoListener` mantém a tabela no esquema do Doctrine. A cada série nova, as que passaram 30 dias sem uso são apagadas. Valor errado numa série existente (o Symfony trata como cookie roubado e não registra) vai para o log como aviso.
- Escritório fora do ar: excluir ou suspender a conta pelo Master, excluir o escritório e o pedido de exclusão do primário apagam, na mesma transação, as séries de todos os usuários vinculados ao escritório (`ManterConectadoDoEscritorio`, implementado por `EncerrarManterConectadoDoEscritorio`). Quem também é de outro escritório só entra com a senha de novo.
- Na publicação, os cookies assinados do formato antigo deixam de valer: quem estava com "Manter conectado" entra de novo com a senha uma vez.
- Sem o botão "Sair de todos os aparelhos" (função nova sem desenho, fica para decisão).

## [2.37.1] - 2026-11-05

### Corrigido

- Controladoria (auditoria de segurança, item 1.21): o cartão que a rotina de segunda-feira grava no Registro da pasta não cita mais pasta com cadeado nos alertas "Duas pastas no mesmo contrato" e "Duas pastas na mesma unidade", mesmo quando o autor do cartão é o primário. `LancarAlertasDaControladoriaUseCase` passa `CadeadoDaPastaRepository::idsDasPastasComCadeado` para `AlertasDaPasta::montar` (parâmetro novo `$semCitar`). O painel da Controladoria segue calculando pelo leitor. Teste: `RotinaDaControladoriaTest::testCartaoNaoCitaPastaComCadeado`.
- Push Processual e cadeado da pasta (auditoria de segurança, lote A: 1.01, 3.06, 3.07, 3.08, 3.09). O processo cujas pastas são todas ocultas para a pessoa (K3) não abre por nenhuma porta do Push: - `PublicacaoDjenRepository::findOneByIdVisivelDoTenant()` devolve `null` para a publicação de número oculto. Passam por ele o detalhe (`/publicacoes/{id}/detalhe`, 404 e sem marcar lida), as partes (`/publicacoes/{id}/partes`, 404) e os UseCases de prazo e prazo cumprido ("Publicação não encontrada.", nada gravado). - `ProcessosDaOabRepository::relatorio()` recebe os ids ocultos (como `acompanhados()`). O Relatório, a contagem da sub-aba e a do flash de "Buscar processos da OAB" não mostram nem contam o processo oculto. - Parar, incluir, incluir do Relatório, incluir cadastrado, cadastrar (número que já existe) e anotações recebem `AcessoAPasta::idsDosProcessosOcultos()` e recusam o processo oculto com "Processo não encontrado.", sem gravar nada. Parar com vários números não grava nenhum se um deles for oculto. - Testes: `CadeadoNoPushTest` (funcional, 15 casos) e `CadeadoNosUseCasesDoPushTest` (unitário).
- Cadeado da pasta e permissão de ver a pasta em pasta, processo e relatórios (auditoria de segurança, lote B: 1.02, 1.03, 3.04, 3.05, 3.12, 2.01): - 1.02: o relatório de pastas paradas (tela e PDF) tira as pastas ocultas pelo cadeado (`AcessoAPasta::idsOcultosPara`), também para quem vê todas as pastas ou é da Controladoria. O envio automático não muda. - 1.03: a aba Tarefas do processo não mostra metas de pasta oculta. `TarefaRepository::findByProcesso(Processo, Tenant, pastasOcultas)` com tenant explícito. - 3.04: vincular processo (por id, por CNJ já cadastrado, apensado e pelo Push) recusa o processo cujas pastas são todas ocultas com "Processo não encontrado." (`ProcessoOcultoPeloCadeadoException`), e a busca para vincular não o lista. No Push, "trocar a pasta" vincula antes de desvincular, na mesma transação. - 3.05: o relatório de registros do Dashboard só mostra o trecho do texto de quem pode ver a pasta (`AcessoAPasta::podeVer`, uma vez por pasta), em todas as abas; total e contagem iguais. - 3.12: `AcessoAMeta` exige cuidar da meta ou poder ver a pasta; nos demais casos, 404 (show, despacho, responsáveis, anexos, duplicar). Decisão registrada em `docs/AUTORIZACAO.md`. - 2.01: as buscas de clientes e de processos da pasta exigem EDIT (como o vincular), 403 na pasta excluída e 404 para outro escritório.
- Cadeado da pasta e permissão de ver a pasta: sobras do lote B da auditoria de segurança. - Envio automático do relatório de pastas paradas: o relatório é montado uma vez e filtrado por destinatário. A Controladoria e o responsável não recebem a pasta oculta pelo cadeado para eles (`AcessoAPasta::idsOcultosPara`) nem a que não veem pela visibilidade do relatório: nem o número, nem o responsável, nem a contagem. Primário e Master recebem tudo; quem fica sem pasta não é avisado. - Envio do relatório de pastas sem processo (2ª rodada, 1.20), automático e manual: o resumo da Controladoria é refeito por destinatário sem as pastas ocultas para ela (`ResumoSemProcesso::deAnalises`), e o responsável oculto não recebe o número da pasta trancada. Primário e Master recebem o total; o histórico mensal continua com o resumo do escritório inteiro. - Minhas Metas (3.12 nas listas): a meta só acompanhada de pasta que a pessoa não pode ver sai das abas Acompanhando e Todas, das contagens das abas (também as do clique em "acompanhar"), do trilho e das atrasadas lidas pelo chat da I.A. Responsável e criador continuam vendo. Em lote: `PastasSoAcompanhadasSemVer` + `PermissionChecker::idsPermitidosComVinculo`. Regra em `docs/AUTORIZACAO.md`.
- Auditoria de segurança, lote C (3.10, 3.11): trocar os marcadores da pasta exige permissão de EDITAR a pasta. `SincronizarMarcadoresDaPastaUseCase` recebe o usuário, busca a pasta por id e escritório (404) e confere `canAccessResource(pasta, edit)` (403), nas rotas do Expediente e das Demandas. A Lista (Expediente e Demandas) e o cabeçalho da pasta só entregam o botão e o token dos marcadores a quem edita (`PastasEditaveisDaPagina`, em lote).
- Auditoria de segurança, lote C (3.02, 3.03): as rotas antigas da Agenda (`/agenda/{id}`, editar, excluir, cancelar) aplicam a visibilidade da Agenda nova (`EventoDaAgendaRepository::visivelPara`): "Só eu" de outra pessoa e "Para Todos" com participantes de que a pessoa não faz parte dão 404, até para o administrador. Editar, excluir e cancelar passam a exigir o módulo agenda. No detalhe, editar, cancelar e excluir só aparecem para o criador ou quem administra usuários.
- Auditoria 5.01 (XSS por DOM no Expediente): `expediente-nova-pasta-push.js` não aceita mais a URL do POST pelo hash (`&acao=`). O hash leva só identificadores (`&processo=1` ou `&publicacao=<id>`, só dígitos) e a URL sai dos data-atributos que o Twig grava na tag do script (`data-url-vincular-processo`, `data-url-vincular-publicacao`). `push-processos-pasta.js` deixa de mandar `&acao=`.
- Auditoria 4.04 (item 1): a senha de dev que estava em 15 arquivos versionados (docs, `scripts/carregar-fixture-dev.sh` e o help do `app:create-super-admin`) saiu. A guarda `verificar-segredos.py` ganhou a regra `senha-vazada` (sha256 do valor), que recusa essa senha em qualquer arquivo, mesmo com `segredo:permitido`.
- `docker-compose.yml`: o Postgres de dev publica a porta 5432 só no `127.0.0.1`.
- Auditoria 3.01 (ajuste da revisão do #635): o `AuditLogSubscriber` grava também o escritório dono do registro do próprio escritório (`Tenant`) e do vínculo (`UserTenant`), não o da sessão. Sem escritório na sessão (comando, worker), segue sem escritório.
- Teste novo: o Master altera os dados do escritório na edição legada `/tenant/{id}/edit`.
- Auditoria 2.02: comentário interno do Service Desk sai no servidor para quem não tem `admin.servicedesk.manage` (`Chamado::interacoesVisiveis`, variável `interacoes` no `show`, contador incluído).
- Auditoria 2.03: na edição legada `/tenant/{id}/edit`, o formulário de dados do escritório (nome, CNPJ, endereço) só existe para quem passa `GuardaDaEdicaoDoEscritorio` (primário ou Master). POST dele sem poder: 403 com registro de acesso negado, como no Meu Escritório. Para o secundário, a aba "Dados" fica somente leitura (campos desabilitados, sem o botão de salvar); cargos e lotações seguem iguais.
- Auditoria 3.01: o desfazer da auditoria exige prova de posse da entidade (TenantAware, Cargo, Sede, Lotação e, pelo chamado, ChamadoAnexo e ChamadoInteracao); sem prova, "Registro não encontrado.". O `AuditLogSubscriber` grava o escritório dono da entidade (não o da sessão) quando a requisição tem escritório; limitação conhecida: comando e worker seguem gravando sem escritório (gravar o dono ali levaria logs de rotina para a trilha de cada escritório).
- Auditoria 1.04: a regra C8 da troca de senha (`HierarquiaDePerfis::recusaDaSenha`) passa a usar `AcessoDaContaForaDoEscritorio`: vínculo em outro escritório, convite de escritório pendente de outro escritório para o e-mail da conta, ou convite aceito e vigente do Trabalho Externo de outro escritório. `docs/AUTORIZACAO.md` atualizado.
- Cliente e pasta (auditoria de segurança, lote F1: 1.06, 3.15, 3.17): - 1.06: a ficha do cliente (`GET /clientes/{id}`) só lista as pastas que a pessoa pode ver. Usa `canAccessResourceIgnoringPastaLock` de `pasta`/`view`, a regra da janela do cliente sem o teto do cadeado. A pasta trancada segue aparecendo só com o número (D1). - 3.15: a recusa da ficha, da edição e da exclusão do cliente manda `resourceLabel = "Cliente #<id>"` no pedido de acesso, sem o nome do cliente na URL. - 3.17: `POST /pasta/{id}/cliente/vincular` carrega o cliente com o tenant explícito (`findOneBy(id, tenant)`) e exige `canAccessResource('cliente', view)`. Quem não pode ver o cliente recebe o mesmo 404 de id inexistente, sem vínculo gravado e sem CPF/CNPJ na resposta. - Testes: `ClienteBaixasDaAuditoriaTest`.
- Pasta oculta e aba oculta (auditoria de segurança, lote F2: 1.07, 1.11, 2.04, 1.12, 2.05, 3.18): - 1.07: o aviso de pasta duplicada (`POST /pasta/nova`) e o total dele deixam de fora as pastas ocultas pelo cadeado para quem cria (`findSemelhantesPorClienteEAcao` e `contarSemelhantesPorClienteEAcao` recebem os ids ocultos de `AcessoAPasta::idsDasPastasOcultas`). - 1.11: a média do valor da causa por cliente (aba Financeiro, `valor-causa` e cliente principal) não soma as pastas ocultas para quem olha. Primário e Master seguem com a média de todas. - 2.04: com a aba Financeiro oculta, as respostas de cliente principal, vincular, cadastrar e desvincular cliente voltam com `mediaFormatada` e `mediaRotulo` nulos (`VisibilidadeDoFinanceiroDaPasta::podeVer`). - 1.12: o aviso de arquivo duplicado no upload do Peticionar respeita as abas ocultas da pasta onde o duplicado mora: com Documentos oculta, nada daquela pasta; com Financeiro oculta, sem o contrato de honorários. - 2.05: a barreira das abas ocultas passa a cobrir `pasta_push_cliente*`, `pasta_push_monitoramento`, `pasta_push_buscar`, `pasta_push_avisos` (Push) e `pasta_modelos_*` (Modelos). Teste novo falha se surgir rota em `/pasta/{id}/push/` ou `/pasta/{id}/modelos` fora do mapa. - 3.18: `RegistrarPagamentoDaPastaUseCase` recusa pasta de outro escritório (`DomainException`, 404 no controller). - Testes: `PastaOcultaNaMediaENaDuplicadaTest`, `PeticionarUploadDuplicadoControllerTest`, `BarreiraDeAbaOcultaListenerTest`, `BarreiraDeAbaOcultaMapaTest`, `RegistrarPagamentoDaPastaUseCaseTest`.
- Auditoria 4.07: a migration `Version20260508170000` só cria o usuário `e2e@jusprime.local` quando o banco termina em `_test`/`_e2e` ou com `E2E_SEMEAR_USUARIO=1` (variável real); a senha saiu do comentário. O `UserChecker` recusa conta `@jusprime.local` em `prod`.
- Auditoria 4.08: `app:create-super-admin` pede a senha sem eco quando o argumento falta, aplica a régua `ForcaDaSenha` e recusa a senha de exemplo.
- Auditoria 4.11: comando novo `app:conferir-segredos` (APP_SECRET com 32+ caracteres e diferente do modelo; `SYNC_CRYPTO_KEY` e `CONTRIBUA_CRYPTO_KEY` com 32 bytes e diferentes do modelo; nunca imprime valor), chamado pelo `scripts/go-live-check.sh`. Não entra no entrypoint nem no deploy por ora.
- Auditoria 4.09: a guarda de segredos reconhece a chave do Asaas (`$aact_`), só aceita `$` como referência quando o valor inteiro é uma variável curta, e acusa nomes com CHAVE, SEGREDO (em maiúsculas), CREDENCIA e CREDENTIAL. `.gitleaks.toml` com as regras equivalentes.
- Auditoria 4.10: no modo `--intervalo`, arquivo criado na resolução de um merge passa pela checagem de nome, e binário novo vira `binario-na-resolucao`. O workflow Segredos ganhou o passo "gitleaks na resolução dos merges" (`extrair-resolucao-merges.py` + `gitleaks dir`). Runbook atualizado.
- Auditoria 5.03: o currículo e o termo do Trabalho Externo imprimem por iframe com sandbox sem scripts (`imprimirEmQuadro`), não mais por `document.write` numa janela da mesma origem.
- Auditoria 5.04: CSP do /master com nonce por requisição (`NonceDaCsp`, função Twig `csp_nonce()`), sem `'unsafe-inline'` nem CDN em `script-src`; o editor do blog (novo/editar) passa a ter a CSP do painel e a prévia uma política estrita. Teste lê o HTML das páginas e confere contra a CSP (zero violações).
- Auditoria 5.08: jQuery, Bootstrap, OverlayScrollbars, Select2, AdminLTE e qrcode-generator servidos de `app/public/js/vendor/` (arquivos iguais aos do npm, com VERSION e sha384). Teste de arquitetura: script de CDN só com `integrity` (9 legados tolerados, a lista só encolhe).
- Auditoria 5.06: peça de texto limpa no servidor antes de gravar (`SanitizadorDePecaDeTexto`): sem script, on*, iframe, `javascript:`; imagem só do escritório; tabela, estilo e quebra de página preservados.
- Auditoria 5.07: JSON do modal "Mover para" com as flags HEX dentro do `<script>`.
- Auditoria 5.09: link do inteiro teor do DJEN só `http(s)`, no mapper e no `djen/show`.
- Auditoria 5.10: dica de clientes do Expediente montada com nós DOM (`textContent`).
- Auditoria 4.06 (passo 2): `3ee0082a:app/.env:url-com-credencial:14` e `:15` no `.gitleaksignore`, depois da conferência do Samuel em 05/11/2026 (runbook atualizado).
- Auditoria de segurança (continuação do 3.02/3.03): desfazer pelo registro de auditoria num compromisso da agenda passa a exigir também o módulo agenda e ver o compromisso (`EventoDaAgendaRepository::visivelPara`, na `GuardaDaTelaNoDesfazer`), as barreiras do `agenda_editar`. "Só eu" de outra pessoa e reunião "Para Todos" com participantes de que o ator não faz parte são recusados, até para o administrador e o Master; o botão de desfazer some para eles.
- Auditoria 4.01 (parcial): no `nginx.conf` de dev, `/_profiler` e `/_wdt` (também por `/index.php/_profiler`) só respondem a `127.0.0.1` e ao gateway da rede `saas_net` (`172.18.0.1`, que é como o Docker entrega o acesso de `localhost:8080`). Outro IP recebe 403. A porta 8080 continua aberta na rede.
- Conferência ao vivo com um nginx temporário usando este arquivo: do computador, `/_profiler/` 302 (painel); de outro IP na rede Docker, `/_profiler/`, `/_wdt/x`, `/index.php/_profiler/`, `/%5Fprofiler/` e `//_profiler/` dão 403, e `/login` segue 200.
- Teste: `NginxDevProfilerSoLocalTest`. Produção não muda.
- Auditoria 4.07 (resto): as senhas dos testes E2E não têm mais valor padrão no repositório. `e2e/senha-do-ambiente.js` (`senhaDoAmbiente(nome)`) lê da variável de ambiente e, sem ela, para o teste com mensagem dizendo qual variável definir no `e2e/.env`. Vale para `E2E_USER_PASSWORD` e para as senhas dos smokes (`E2E_VISUAL_SENHA`, `CENTRAL_E2E_SENHA`, `PONTO_ATALHO_E2E_SENHA`, `FECHAR_E2E_SENHA`, `SMOKE_SENHA`). Os dois smokes que se pulavam sem configuração seguem pulando quando a senha falta.
- `e2e/.env.example`: `E2E_USER_PASSWORD` vazio e comentário atualizado para a trava nova da migration.
- Monitor de desempenho: o limite de 60 eventos por minuto (`POST /monitor/evento`) lê a hora pelo relógio do Symfony (`ClockInterface`) em vez de `gmdate`. O teste `MonitorEventoControllerTest::testLimite` para o relógio no minuto corrente (`MockClock`), sem falhar quando o minuto vira no meio das 61 requisições, e confere que a janela recomeça no minuto seguinte.
- Push Processual, aba Processos da OAB: "Parar de acompanhar" (`PararDeAcompanharProcessoUseCase`) exige que a pessoa edite cada pasta não excluída do processo (`AcessoAPasta::podeEditar`, a mesma regra do "Excluir processo"). Sem isso, recusa com "Você não tem permissão para pausar o processo da Pasta X. Nada foi pausado." e não pausa nenhum dos números enviados. Decisão do Coordenador a partir da auditoria de segurança (lote A, 3.09).
- Push Processual, aba Processos da OAB: retomar o acompanhamento de um processo que já tem pasta exige que a pessoa edite cada pasta não excluída dele (`AcessoAPasta::podeEditar`, a mesma regra do "Parar de acompanhar" do #634 e do "Excluir processo"). A regra vale para incluir pelo formulário, incluir do Relatório, incluir cadastrado (`IncluirProcessoNoAcompanhamentoUseCase`, `IncluirProcessoCadastradoNoPushUseCase`) e cadastrar com número que já existe. Sem a permissão, a tela recusa com "Você não tem permissão para retomar o acompanhamento do processo da Pasta X." e nada é gravado. Cadastrar processo novo, sem pasta, continua igual. Decisão do Coordenador a partir da auditoria de segurança (lote A, 3.09).

### Segurança

- Expiração da sessão por inatividade (auditoria 3.19 e 3.20): o `ExpiracaoDaSessaoListener` mede a pausa por um carimbo próprio na sessão (`_bj_ultimo_uso`), que só o pedido autenticado de dentro e o login renovam. Abrir o /login ou outra rota pública não renova mais a sessão vencida. O "manter conectado" passa a ser uma marca gravada pelo servidor no login (`_bj_manter_conectado`, pelo novo `MarcaDaSessaoNoLoginListener`, quando o badge do lembrar-me ficou ligado); o cookie REMEMBERME sozinho, que o cliente cria com qualquer valor, não segura mais a sessão.
- Senha por código (auditoria 3.14): teto de 15 tentativas por conta em 24 horas, somando todos os pedidos (limitador `senha_codigo_erros_conta`, chave = id da conta). O limitador tem trava (`lock.recuperacao_codigo.factory`), para pedidos em paralelo não furarem o teto. Na tentativa que atinge o teto sem acertar, os pedidos pendentes são encerrados (sem apagar, para seguirem no teto diário) e a dona da conta recebe um e-mail de aviso, no máximo um por dia (`senha_codigo_aviso_teto`); passado o teto, nem o código certo passa, com o mesmo texto neutro (RN02). O POST /senha/codigo/confirmar ganha também um limite por e-mail normalizado (10 por hora, `senha_codigo_email`). O código segue com 6 números (a tela e o e-mail do desenho 10 não mudam). Troca aceita: como o teto é por conta, de qualquer IP, quem erra de propósito fecha a recuperação por código da conta alheia por um tempo.
- Rota antiga `escritorio_excluir` (auditoria 2.06): só o Master passa, como no `app_tenant_delete`; o admin do escritório com `admin.tenant.settings.manage` recebe 403 e o escritório segue ativo. O token CSRF tem id próprio (`escritorio_excluir_{id}`), nunca o genérico `excluir_{id}`. O template legado `tenant/show.html.twig` (que nenhum controller renderiza) segue o mesmo critério.
- Rotas `/tenant/{tenantId}/user/{id}/...` (auditoria 1.08: nome, batidas, justificativas, anexo e dados pessoais): a guarda de quem executa (403) roda antes da do alvo (404). Quem é de outro escritório recebe 403 com o alvo dentro ou fora do escritório e não mapeia mais quais usuários estão em qual escritório.
- Trabalho Externo sem escritório (auditoria 1.09): o `TenantContextValidatorListener` deixa de liberar pelo prefixo do nome `trabalho_externo_*` e passa a liberar pelo default de rota `_sem_escritorio`, posto no `#[Route]` de cada controller do TE. Teste de arquitetura novo exige que toda rota `trabalho_externo_*` esteja liberada ou nas `ROTAS_IGNORADAS` e que toda liberada resolva o contexto pela `FabricaDeContexto`. A regra está em `docs/AUTORIZACAO.md`.
- `scripts/carregar-fixture-dev.sh` (auditoria 4.04, item 2): depois do restore e das migrations, regrava o hash de TODOS os usuários do banco de dev com uma senha só, lida de `DEV_SENHA_USUARIOS` em `app/.env.local` (o script confere que o arquivo está fora do git). O hash sai do `security:hash-password` com o hasher do User; a senha entra pela entrada padrão, nunca como argumento, e nunca é impressa. Sem a variável, o script para antes de apagar o banco, com a instrução de como defini-la. O aviso final deixa de mandar criar um super-admin.

## [2.37.0] - 2026-11-04

### Adicionado

- Reconhecimento do Drive antes de qualquer envio: ao definir a pasta-raiz (e pelo botão "Reconhecer de novo" em `/sync/drive/conexao`), o worker (`ReconhecerPastasDoDrive`, `ReconhecerPastasDoDriveUseCase`) casa as subpastas diretas da raiz com as pastas sem vínculo pelo nome do envio ("NUP - CLIENTE - AÇÃO") ou pelo cliente sozinho, sem diferença de caixa, acento e espaços e ignorando o número da frente (`NormalizadorDeNomeDoDrive`).
- Casamento único grava `drive_folder_id` na pasta e `drive_file_id` nos documentos de mesmo nome e tamanho (pasta do Drive e subpastas, até 10 níveis), respeitando o vínculo único do arquivo (`LigadorDeArquivosDoDrive`). Nada é criado, apagado ou renomeado no Drive.
- Dúvida (nenhuma candidata, várias, ou pasta disputada) vira `ReconhecimentoPendente` (tabela `sync_drive_reconhecimento`, migration `Version20261104130000`), decidida na tela: "Ligar a esta pasta" (candidata ou número digitado) ou "Ignorar".
- Enquanto a dúvida está pendente, o envio automático não cria pasta nova no Drive para as candidatas e a importação não cria pasta a partir da subpasta.
- Trava: até o 1º reconhecimento terminar (`sync_drive_conexao.reconhecimento`), o envio não cria pasta nova no Drive. Se ele falhar, a trava continua e a tela pede para tentar de novo.
- "Importar do Google Drive" no modal Nova Pasta do Expediente, ao lado do "Importar em lote", só com o Drive do escritório conectado. O mesmo `expediente-importar-lote.js` recebe a árvore do Drive (`expediente_importar_lote_drive_arvore`, `LoteDoDrive`) com os caminhos no formato do navegador: pergunta, subpastas até 10 níveis, número da frente, ignorados, recusados e IA são os do lote do computador.
- Cada arquivo vai por `pasta_peticionar_upload_drive`: o servidor baixa do Drive (ou exporta Docs, Planilhas e Apresentações como DOCX, XLSX e PDF) e grava pelo mesmo `UploadPecaUseCase`. O trecho comum do upload foi para `PeticionarController::anexar`.
- Segurança: só vale pasta e arquivo dentro da pasta-raiz conectada (conferido pelos `parents`, na árvore e em cada envio) e com o módulo Pastas.
- A pasta criada fica ligada à pasta de origem (`drive_folder_id`) e cada documento ao arquivo de origem (`drive_file_id`); o envio automático usa essa pasta e não a renomeia (`pasta.drive_manter_nome`, migration `Version20261104120000`).

### Alterado

- Importar pastas em lote: a pergunta D11 aparece sempre que a pasta escolhida tem subpasta com arquivo (antes, só com arquivo solto e subpasta juntos). Texto com os nomes e a contagem: "A pasta "X" tem N subpastas (A, B, C...). Criar N pastas, uma por subpasta, ou 1 pasta só, "X", com tudo?". Botões "Criar N pastas" (primeiro) e "1 pasta só, "X"". O botão da IA aparece junto da pergunta.
- `scripts/lote-teste/gerar.py` segue a regra nova (pergunta, texto e resposta certa em cada cenário).
- Importar pastas em lote copia a organização do computador (D12): as pastas abaixo de cada pasta criada viram subpastas dos Documentos, pela rota do explorador (`pasta_secao_criar`, `CriarPastaSecaoUseCase`), e cada arquivo vai com `secao_id` para a sua. A criação da pasta devolve `secaoUrl` e `secaoToken` só para quem pode editar. Até 10 níveis; o que passar fica no 10º, com o resto na descrição. O caminho na descrição (D11) deixa de ser o padrão.
- `scripts/lote-teste/gerar.py` mostra a subpasta de cada arquivo e ganha o cenário 11 (subpastas fundas).

### Corrigido

- Ponto (`templates/ponto/index.html.twig`): o aviso de GPS distingue o erro do navegador. Erro 2 (posição indisponível) e 3 (demora) dizem "Não foi possível descobrir sua localização agora" / "demorou demais", com botão "Tentar de novo". Erro 1 consulta `navigator.permissions`: em "prompt", botão "Permitir localização" (abre a janela do navegador); em "denied", passo a passo para liberar no cadeado (com variação para celular); em "granted", o aparelho está bloqueando e o aviso manda ligar a localização do sistema. Quando a permissão vira "granted" com a página aberta, a busca recomeça sozinha. A validação de raio do servidor não mudou.

## [2.36.0] - 2026-11-04

### Adicionado

- Importar pastas em lote: botão "Sugerir agrupamento com IA" (rota `expediente_importar_lote_sugerir`, `SugerirAgrupamentoDoLoteUseCase`). A IA (Haiku 5.5 fixo) lê só a árvore de nomes, mascarada e neutralizada, até 2.000 itens, e escolhe pastas do computador que viram um caso cada; o servidor recusa arquivo, pasta dentro de outra escolhida e cliente inválido.
- Novo tipo de análise `agrupamento_lote` (sem migration): conta na cota do escritório, guarda só o hash e as contagens, nunca os nomes nem a resposta.
- A IA nunca grava: as pastas continuam criadas pelo Importar, pela rota de sempre.

### Alterado

- Espelho R2 (etapa 9): novo comando `armazenamento:esvaziar-lote --lote=ID`, que apaga de vez as cópias de um lote em `.liberados/`. Simula por padrão; com `--executar`, exige `--confirmo-backup-testado`.
- Cada cópia só sai depois de 7 dias da liberação, sem exclusão registrada, com o envio verificado igual na outbox, com a cópia igual à da liberação e com um download inteiro do R2 que confere o SHA-256 e o tamanho. A linha de liberação continua aberta, e `armazenamento:restaurar-lote` traz o arquivo de volta baixando do R2.

## [2.35.0] - 2026-11-04

### Adicionado

- Editor de artigos dos blogs (Painel do Master): botões Revisar texto, Localizar e substituir (Ctrl+H, plugin searchreplace do TinyMCE), Diminuir/Aumentar recuo (só dentro de lista, gera sublista `ul`/`ol` dentro do `li`) e Inserir símbolo, com os mesmos ícones, dicas e textos do editor da pasta.
- A parte pura da revisão (dicionários, símbolos, correção, sugestão e as regras de ortografia, palavra repetida e espaço duplo) saiu do `editor-rico.js` para o módulo comum `public/js/revisao-de-texto.js`, carregado antes dos dois editores; o comportamento do editor da pasta não muda.
- Teste de ida e volta da sublista: a lista branca do artigo mantém `ul`/`ol` dentro do `li` e o conversor gera o Markdown recuado.
- Editor de artigos dos blogs (Painel do Master): botão Inserir tabela (plugin `table` do TinyMCE, ícone bi-table, ao lado do Inserir símbolo). Fora da tabela abre a grade linhas × colunas; a tabela nasce com a primeira linha como cabeçalho (`thead > tr > th`). Dentro da tabela, a barra de contexto traz as ações da tabela da pasta (inserir linha acima/abaixo, coluna à esquerda/direita, remover linha, coluna e tabela) com os mesmos ícones e textos. Sem mesclar células, propriedades, largura, estilo nem atributo.
- `ListaBrancaDoArtigo` aceita a tabela só no nível de cima do corpo e sempre na mesma forma (`table > thead > tr > th` + `tbody > tr > td`, sem atributos); na célula só ficam texto, strong, em, a e br (bloco vira texto, imagem cai, tabela dentro de tabela vira texto).
- `HtmlDoArtigoParaMarkdown` exporta a tabela como tabela GFM (`| a | b |`, `| --- | --- |`, uma linha por linha), com `|` escapado, br virando espaço e as linhas completadas com células vazias; `MarkdownDoArtigoParaHtml` (importação) lê a tabela GFM e devolve o mesmo HTML, fechando a ida e volta.
- A tabela só fica solta no corpo: o botão fica desabilitado dentro de lista, citação, bloco BlueJus ou outra tabela, e a importação recusa, com mensagem, tabela dentro de diretiva, citação ou lista. Na importação, a tabela fecha em linha horizontal e no começo de outro bloco, e o parágrafo para antes da linha que começa uma tabela.
- Estilo simples da tabela (borda clara) no editor e na pré-visualização.
- Contribua: dobra automática do espaço. Com a chave "Ampliação de GB automática" ligada e assinatura ativa, o envio que passa do espaço contratado dobra o multiplicador (quantas vezes precisar, sem limite de vezes, como no desenho), muda o valor da assinatura no gateway (vale da próxima cobrança, sem proporcional) e avisa o primário.
- Contribua: gateway recusou o valor novo: espaço e valor continuam os de antes, vai ao log e o Master recebe aviso; o próximo envio acima do limite tenta de novo.
- Contribua: os botões + e − do maior pacote deixam de parar em ×16 (decisão do Samuel, igual ao desenho 08); o único limite é o valor que a coluna guarda (R$ 21.474.836,47 por mês).
- Gateway: novo `alterarValor` no contrato; no Asaas, `PUT /subscriptions/{id}` com `updatePendingPayments`.
- Master: a receita da apuração de custos considera o multiplicador (preço do plano vezes as vezes que o pacote foi dobrado).
- Editor rico (registro da pasta, Detalhes, Financeiro, nota técnica, anotação de cobrança, despacho da meta): botão "Inserir tabela" (ícone `bi-table`, ao lado de "Inserir símbolo"), com o módulo `table` do Quill 2. Grade para escolher linhas e colunas (até 8 × 8); dentro da tabela, inserir linha acima ou abaixo, coluna à esquerda ou à direita, remover linha, coluna ou a tabela. Sem mesclar células.
- Sanitizador `textoRico`: passa a aceitar `table`, `tbody`, `tr` e `td` (só o atributo `data-row`); `style`, `colspan`, `rowspan` e `th` continuam fora.
- Tabela com borda clara no texto exibido (inclusive no tema escuro), no resumo para impressão e PDF e no extrato da meta.
- Textos derivados (sino, cartão encaminhado à Central, relatório de registros, linha do tempo, leitor de prazos, determinações do juízo) separam as células em vez de grudá-las.

## [2.34.0] - 2026-11-04

### Adicionado

- Contribua (desenho 08 VS 03.11.26): botões + e − no checkout do maior pacote dobram o espaço e o valor mensal (×2, ×4, até ×16); a assinatura e o espaço do escritório guardam o multiplicador e o limite sai multiplicado.
- Contribua: chave "Ampliação de GB automática" no checkout, gravada por escritório (só o primário liga); a dobra automática em si vem no próximo PR.
- Recompensa: o crédito de indicação expira em 3 meses. O saldo que já existia conta a partir desta versão; o crédito novo, da data em que foi ganho. Vale no cartão do Contribua e no painel de Recompensas do Master.
- Contribua: o texto do "Indique o BlueJus" virou balão no título, com a validade de 3 meses.
- Migration Version20261104110000 (multiplicador, ampliação automática e validade do crédito).
- Painel do Master > Perfis, gráfico Crescimento (desenho 05 - Perfis 1.2, VS 03.11.26): visão "Diário" (linha fina, referência de 30 dias atrás e ponto final verde ou vermelho) e botão "Acessos ao sistema" (linha com escala própria à direita, tracejada por mês e na linha contínua, média de 7 dias no Diário, oculta em "Por ano").
- Foto diária das métricas (contas, usuários, pastas, armazenamento) na tabela `master_metrica_diaria`, gravada pela tarefa agendada `app:master:retratar-metricas` às 23h50; o passado é reconstruído pela data de criação.
- Registro de acesso por pessoa e por dia (`master_acesso_diario`, uma linha por pessoa por dia) no login bem-sucedido; uma falha ao gravar nunca impede o login. A linha de acessos começa no dia da publicação.
- Migration `Version20261104100000` (as duas tabelas).

### Alterado

- Espelho R2 (etapa 6): a reconciliação, a carga do acervo e a liberação de disco passam a conhecer as referências de seis categorias que ainda não eram espelhadas: `pasta_foto` (`pasta.foto`), `tenant_logo` (`tenant.logo_chave`), `chat_ia_anexo` (`chat_ia_anexo.chave`), `inteligencia_documento_juridico` (`inteligencia_documento_juridico_versao.nome_arquivo`), `recompensa_comprovante` (`lancamento_de_recompensa.comprovante_chave`) e `blog_imagem` (`artigo_blog_imagem.chave`). As quatro últimas são globais. Fecha a pendência da P4 do blog em `FontesDeReferencia`.
- Nenhuma categoria é ligada por este PR: elas continuam desligadas até entrarem em `ARMAZENAMENTO_ESPELHO_CATEGORIAS`.

## [2.33.1] - 2026-11-03

### Corrigido

- Modal da lixeira (pasta e Lixeira do Expediente): o fundo da tela ficava todo branco. Causa: no `pasta-explorador.css` o bloco que dá os tokens ao `.pex-lix` também aplicava o cartão (`background: var(--pex-card-bg)`, borda, sombra) e o `.pex-lix` é a raiz do `.modal` do Bootstrap, que cobre a tela inteira. O cartão ficou só no `.pex`; o `.pex-lix` recebe só os tokens. Teste em `PastaExploradorLixeiraTest`.

## [2.33.0] - 2026-11-03

### Adicionado

- Lixeira do Expediente: "Abrir a lixeira da pasta" abre ali mesmo o modal da lixeira da pasta (Restaurar, Excluir de vez, selecionados), sem ir para a pasta. A cada leitura da lista a linha da pasta é refeita com a contagem nova (ou sai, se a lixeira dela esvaziou).
- O modal da lixeira saiu do `pasta-explorador.js` para `pasta-lixeira.js` (o mesmo na pasta e no Expediente); o mapa de tipos de arquivo foi para `pasta-tipos-de-arquivo.js`. Sem mudança de comportamento na aba Documentos.
- Abrir arquivo excluído: nova rota `pasta_documentos_lixeira_abrir` (GET `/pasta/{id}/documentos/lixeira/{documento}`), só leitura, com a permissão da lixeira da pasta (EDITAR), tenant conferido, contrato oculto respeitado e o arquivo lido pela chave (vale o espelho no R2). No modal, o nome do arquivo e o botão "Abrir" abrem numa aba nova.

## [2.32.0] - 2026-11-03

### Adicionado

- Ajuda: ícone "?" no cabeçalho de todas as telas logadas (antes do Indicar e do sino), página `/ajuda` com o manual do usuário aberto inteiro no leitor de PDF do navegador e o botão "Baixar manual", e o atalho "Manual do usuário" no Service Desk. O PDF é estático (`public/manual/manual-do-usuario.pdf`), igual para todos os escritórios.
- Expediente: botão "Lixeira" no cabeçalho abre a lixeira do escritório inteiro, agrupada pela pasta de onde cada item saiu. Cada grupo mostra o número e o nome da pasta, quantos documentos e subpastas estão na lixeira (a subpasta conta com a subárvore, como na lixeira da pasta), a exclusão mais antiga e a mais recente, quem excluiu, o link "Abrir a lixeira da pasta" (`?pex_lixeira=1` abre a janela da lixeira no explorador) e as ações "Restaurar tudo" e "Excluir de vez tudo", com confirmação.
- Nova rota `GET /expediente/lixeira` (`expediente_lixeira`, JSON, só leitura, módulo Expediente), `LixeiraDoEscritorioController` + `ListarLixeiraDoEscritorioUseCase`. A contagem é uma agregação no banco (GROUP BY pasta, categoria e autor; `excluido_em IS NOT NULL` e tenant na consulta, dentro do `AcessoALixeira`). Só entra a pasta em que a pessoa pode EDITAR (`PermissionChecker`, a mesma permissão da lixeira da pasta) e vê a aba Documentos; o contrato de honorários com o Financeiro oculto não conta. Páginas de 50 pastas, da exclusão visível mais recente para a mais antiga, continuando por chave estável (`?apos=<data>|<id>`), com número fixo de consultas por página: regras de aba do escritório, acessos item a item e vínculo carregados em lote (`AbaOcultaDaPastaRepository::doEscritorio`, `VisibilidadeDasAbasDaPasta::abasOcultasPorPasta`, `ResourceAccessRepository::findForUserAndResources`, `PermissionChecker::idsPermitidosComVinculo`, a mesma regra do `canAccessResourceComVinculo`).
- As ações usam as rotas que já existem por pasta (`pasta_documentos_restaurar` e `pasta_documentos_excluir_de_vez`, token `pex_lote_<id>`), com os ids lidos da lixeira da própria pasta: só as raízes de cada bloco (o critério da lixeira da pasta), em lotes de até 2.000 itens, relendo a lixeira entre uma rodada e outra. Pasta excluída aparece só para olhar.
- Lixeira da aba Documentos: botão "Excluir de vez" por item e "Excluir de vez os selecionados" no rodapé, sempre com confirmação. Nova rota `POST /pasta/{id}/documentos/excluir-de-vez` (`pasta_documentos_excluir_de_vez`), com a mesma permissão, token e prova de posse do restaurar (pasta `edit`, CSRF `pex_lote_<id>`, só item na lixeira desta pasta e deste escritório). Apaga na hora a linha e, depois do COMMIT, o arquivo, pelo mesmo laço da purga de 30 dias (`PurgarLixeiraUseCase::purgarSelecao`, via `ExcluirDeVezDaLixeiraUseCase`): subpasta leva a subárvore, arquivo com outra referência fica, subpasta com contrato de honorários oculto (aba Financeiro) em qualquer nível é 404 sem efeito; banco que recusa um lote de 100 não tira do disco nada daquele lote (os lotes anteriores, já confirmados, ficam apagados). Com o espelho R2 ligado, a cópia remota sai pelo decorador do armazenamento.

### Alterado

- Painel do Master, Segurança e auditoria: a trilha passa a ser paginada no servidor (`GET /master/dados/auditoria` com `pagina`, `porPagina` 20/50/100, padrão 50, `tipo`, `conta` e `todas=1`). Filtro de ação, pílulas e contagem valem para o filtro inteiro; o PDF pede `todas=1` e continua com o filtro inteiro. A lista ganha rolagem própria com o cabeçalho fixo.
- Importar pastas em lote: o número no começo do nome da subpasta sai do nome do cliente ("001 - Fulano", "01_Fulano", "1. Fulano" viram "FULANO"). Nome só com número fica como está. O gerador `scripts/lote-teste/gerar.py` segue a mesma regra (cenário 04).
- Espelho R2 (frente D6): a exclusão de arquivo em categoria espelhada passa a apagar também a cópia no R2. A outbox grava `excluir`/`pendente` e o worker da réplica apaga o objeto (uma chave por vez, conferida por HEAD), a não ser que o arquivo tenha voltado ao disco. Exclusões em falha entram no alerta da conferência e no `reenfileirar-falhas`; as concluídas saem pela retenção de 90 dias.
- Agendador: `app:documentos:purgar-lixeira` roda todo dia às 0h50 (lixeira de 30 dias da aba Documentos).
- Prazo do deploy (decisão do Farlei, 03/11/2026): migration `Version20261103170000` cria `lixeira_purga_inicio` (1 linha, hora do deploy no fuso de São Paulo). O que já estava na lixeira conta os 30 dias a partir dela; até lá a purga não apaga nada e avisa a data (`aguardando_ate=` no log).
- Espelho R2 (etapa C, sem esvaziar): `armazenamento:liberar-disco --categoria=pasta_documento [--frio-dias=90] [--lote=200] [--sem-acesso] [--executar --confirmo-reconciliacao-limpa]`. Simula por padrão. Na execução, cada arquivo frio já provado no R2 é baixado e conferido por SHA, ganha a linha em `armazenamento_liberacao` e sai do lugar para `uploads/pastas/.liberados/<lote>/`, sem apagar nada. Manifesto em `var/liberacao/<lote>.tsv`.
- `armazenamento:restaurar-lote (--lote=ID | --chave=CHAVE) [--executar] [--baixar-para=PASTA]`: devolve os arquivos ao lugar (dos liberados ou baixando do R2), nunca sobrescreve e fecha a linha. `--baixar-para` só confere o R2 numa pasta do operador.
- Exclusão de um arquivo liberado (pelo usuário ou pela purga) apaga também a cópia em `.liberados` e registra a exclusão para o R2. Documento na lixeira nunca é liberado. Os dois comandos têm trava de execução única.
- O esvaziamento dos liberados continua bloqueado. Nenhum comando novo roda sozinho: nada entra no agendador.
- Espelho R2 (etapa B da liberação do disco): migration `Version20261103180000` cria `armazenamento_liberacao` (registro de liberação, só aditiva, com índice único parcial de uma linha aberta por chave). Nada grava nela ainda: o comando de liberar é a etapa C.
- Reconciliação (`armazenamento:reconciliar-espelho`): arquivo ausente no disco com liberação aberta e o R2 conferindo vira `liberado` (não alerta, contado à parte); presente no disco com liberação aberta vira `restaurado_sem_registro` (aviso, sem falhar a rodada). Sem liberação, nada muda.
- Leitura de recuperação: aceita como prova também a liberação aberta, quando a outbox já não tem linha da chave (retenção de 90 dias), conferindo o SHA do que vem do R2.

### Corrigido

- Expediente, Importar pastas em lote: pasta escolhida com arquivos soltos e subpastas pergunta "Esta é a pasta de um cliente só?". Sim junta tudo numa pasta com o nome da pasta escolhida e grava o caminho da subpasta na descrição do documento; Não mantém o agrupamento por subpasta (spec D11).
- Importar pastas em lote: arquivos dentro de pasta oculta (nome começando com ponto), em qualquer nível abaixo da pasta escolhida, passam a ser ignorados, como já eram os arquivos ocultos. Antes, a pasta oculta virava um cliente (".OCULTOS").
- Importar pastas em lote: a mensagem final lista cada arquivo recusado com nome e motivo curto ("passa de 3 MB", "tipo não aceito"), até 5 pelo nome e "e mais N" depois. Antes, o nome saía repetido e os outros recusados sumiam em "e outros".

## [2.31.0] - 2026-11-03

### Alterado

- Espelho R2: `armazenamento:carregar-acervo --do-disco` carrega as categorias sem tabela no banco (imagens do editor das pastas) listando a subpasta de cada escritório. Só vale para `pasta_imagem_editor` e `cobranca_documento`; idempotente, com `--simular` e `--limite`.
- Leitura pelo R2 (§5.0 da spec): a espera pela trava do cache de leitura termina em 60 s, com 503, em vez de prender o worker; o download que deixaria o disco do cache com menos de 5 GiB livres é recusado (503); o cálculo de hash e de páginas dos documentos lê só o disco local, sem buscar no R2.

## [2.30.0] - 2026-11-03

### Alterado

- Processos da OAB (Push Processual): a sub-aba "Processos acompanhados" passa a ser a primeira e a que abre por padrão (sem `?sub`). Ordem: Acompanhados, Relacionados, Acervo por jurisdição. Links com `?sub=relatorio` e a volta ao incluir processos (Relacionados) continuam iguais.

## [2.29.0] - 2026-10-31

### Adicionado

- Rota pública `POST /contato` (form-urlencoded) para o formulário de Contato do site institucional: nome, e-mail, assunto (Suporte, Dúvidas comerciais, Parcerias institucionais, Sugestão de funcionalidade, Problema técnico), mensagem e consentimento=1, com honeypot `website`. Reaproveita o `EnviarMensagemSuporteUseCase` com origem `site` (sem migration): grava a mensagem, avisa o Master no sino e ela aparece na Central de Notificações como "Fale conosco". Cota por IP do limitador `suporte_entrada` numa chave própria (`site:<ip>`). Resposta JSON `{ok: true}` ou `{ok: false, erro}`.

### Alterado

- O nginx de produção serve os 3 sites estáticos do repositório sfbdata/sites-bluejus no bluejus.com.br: o site institucional em `/` e nas páginas dele (como-funciona, duvidas, funcionalidades, gratuito, para-escritorios, seguranca, sobre, contato), mais robots.txt, sitemaps, `/_astro/` e `/imagens/`; o blog em `/blog` e o gratis em `/gratis`. Arquivo ausente responde 404 sem passar pelo PHP; o POST de `/contato` vai ao Symfony. Volume `./sites-publicados:/var/www/sites:ro` (fora do git).
- A rota `homepage` do sistema passa de `/` para `/inicio`; sair do sistema volta à tela de entrada (`target: app_login`). O "espaço esgotado" sem Referer volta para `/inicio`.

### Corrigido

- Rotina de segunda da Controladoria: os alertas do Cadastro (contrato ou unidade repetidos, titular diferente, prescrição próxima, cadastro incompleto) ganham tipo próprio. Antes saíam com o Tipo vazio no resumo do `--simular` e dividiam a mesma marca, então um alerta já lançado escondia os outros. A chave do `AlertaDaPasta` passa a ser obrigatória.

## [2.28.0] - 2026-10-31

### Adicionado

- Controladoria: toda segunda-feira, às 7h30, o sistema analisa as pastas ativas de cada escritório e lança no Registro da pasta, como cartão "Controladoria", só o alerta novo (meta vencida, prazo vencido, pasta parada). O mesmo alerta não se repete enquanto continuar valendo; se sumir e voltar, é lançado de novo. Sem migration.
- O rodapé do painel da Controladoria volta a citar a rotina de segunda-feira.
- A tarefa aparece com nome legível na lista de tarefas agendadas do Master.

### Corrigido

- Página Novidades: textos "Sem efeito para o cliente" e semelhantes trocados por frases que dizem o que mudou; a versão 2.27.0 ganhou o texto completo. O check do registro agora exige "## Para o cliente" nos tipos novidade, alteracao e correcao e recusa frases de "sem efeito".

## [2.27.0] - 2026-10-31

### Adicionado

- Nova aba Cálculo (`/calculo`) no menu lateral: atualização monetária de valores devidos com correção por INPC até 08/2024 e IPCA depois (Lei 14.905/2024), juros de 1% ao mês até 29/08/2024 e taxa legal (Selic menos IPCA) depois, incidência dos juros, meses futuros projetados pela média de 12 meses, geração de parcelas, abatimentos, multa, honorários e art. 523 §1º do CPC, com demonstrativo na tela.
- Cálculo: botão Baixar PDF com o demonstrativo no mesmo formato do exemplo, com código de verificação no rodapé, e botão Atualizar índices (séries do Banco Central). A série Selic mensal (SGS 4390) passa a ser importada junto com INPC e IPCA; o comando `app:importar-indices-monetarios` e o botão usam a mesma rotina.
- Permissão nova `modules.calculo.view` (migration `Version20261030110000`, só INSERT): concedida por padrão aos perfis que já veem Pastas.
- Cálculo: o código de verificação impresso no rodapé do PDF agora vale de verdade. Cada PDF emitido fica registrado (tabela `calculo_emitido`, migration `Version20261030120000`) e a página pública `/calculo/verificar`, sem login, confirma o código mostrando só o que o PDF já mostra (escritório, data de emissão, data final e total). Quem recebe o PDF pode também enviá-lo na página para saber se ele é idêntico ao original (o arquivo não é guardado).
- Painel do Master, Contas e escritórios: código da conta (BJ-XXXX-XXXX-XXXX) em destaque ao lado do Nº, seletor "Ordem:" (nº da conta, nome, mais usuários, mais armazenamento, mais pastas, mais recentes) e busca por código (aceita minúsculas e sem hífens).
- Migration `Version20261030100000`: dá o código a todas as contas que ainda não tinham.
- Contribua (desenho 08 de 30/10): cartão "Seu saldo de recompensa" no topo, com o saldo calculado pelas mesmas regras do painel de Recompensas do Master, o prêmio por escritório, o cupom BJ- (Copiar cupom e Compartilhar) e os contadores de convites, aguardando confirmação e contas abertas. No Contribua, a dica do botão de indicar diz "ganhe saldo".
- Contribua: o escritório sem limite de espaço mostra o uso contra a cota do plano (com o percentual real, mesmo acima de 100%, e a faixa de alerta do desenho) e os planos sem "Menor que o atual".
- Minhas Demandas no desenho 15: a mesma Lista do Expediente (filtros, Visualizar com modos e 25/50/100 por página, colunas, cabeçalho fixo, menus, Lista e Cartões), sem o trilho, com o título "Minhas Demandas", "Todas as demandas" e linhas zebradas.
- A lista mostra só as pastas de que a pessoa é responsável e respeita o cadeado: pasta escondida para a pessoa não aparece mais nas Minhas Demandas.
- Colunas padrão próprias (NUP, Cliente, Ação, Prioridade e Metas), guardadas por pessoa numa preferência separada da do Expediente.
- Botão "Nova demanda": abre a Nova Pasta e quem cria fica como responsável; a lista recarrega e avisa "Demanda da pasta N aberta para CLIENTE com você como responsável".
- Rotas próprias da tela (`/demandas/colunas`, `/demandas/exportar.csv`, `/demandas/nova-pasta/sugestoes`, `/demandas/pasta/{id}/...`) com o acesso ao módulo Pastas e a guarda do escritório.
- Ficam da tela antiga (função do sistema não sai): a ordem padrão "urgentes primeiro", a coluna "Mod." (escondida por padrão, quem quiser liga no menu de colunas; só nas Demandas) e os vários clientes juntos com "; ".
- Aba Financeiro, caixa CONTRATOS: o botão Adicionar aceita vários arquivos de uma vez (desenho de 31.10). Cada arquivo sobe em fila e aparece na lista, com abrir, renomear e excluir como antes.
- Contrato assinado digitalmente (arquivo .p7s/.p7m ou PDF com assinatura) cujo nome tem "contrato" passa o selo Contrato para Assinado na hora. Recibo ou guia assinados não mexem no contrato.
- Sem nenhum arquivo em CONTRATOS, o selo Contrato fica Pendente e a dica diz: "Nenhum contrato anexado: fica pendente até anexar o contrato em CONTRATOS."
- Pagamentos, tipo Recorrente (honorários mensais fixos): conferido de ponta a ponta (valor mensal x meses, sem entrada nem juros, "Mensalidade k/n", mês a mês, 1 a 60 meses) e coberto por teste da tela. Sem migration.
- Upload de CONTRATOS aceita também assinatura digital .p7s e .p7m (checagem de extensão e tipo; octet-stream só para essas duas extensões; mesmo limite de 10 MB). Executável renomeado continua recusado.
- A janela "BlueJus IA" da Central agora conversa com o mesmo motor do Chat I.A: resposta aparecendo aos poucos, lista das suas conversas, botão "Nova" e "Abrir em página inteira". As respostas aparecem formatadas (negrito, listas, tabelas), como na página inteira. Perguntas da barra da pasta continuam abrindo a janela com o texto preenchido.
- Minhas Metas: a pergunta feita no painel "BlueJus IA" é respondida no próprio painel, ao vivo, com link discreto "Abrir em página inteira". A IA agora enxerga as suas metas (atrasadas, que vencem em 7 dias, aguardando revisão e o que fazer primeiro, com pasta, cliente e dias). O servidor monta isso a partir das suas metas; só as suas.
- O histórico antigo da conversa com a BlueJus IA na Central é trazido uma vez para o Chat I.A como "Conversa anterior com a BlueJus IA". Nada é apagado da Central.
- Migration `Version20261028190000` (coluna `origem` em `chat_ia_conversa`).
- Chat I.A propõe cadastro de cliente e de pasta: a pessoa manda o que tem (texto, CNH, ficha, contrato) e a I.A monta um cartão na conversa com os dados, que podem ser editados. A I.A nunca grava: só o clique em Confirmar cria o cliente ou a pasta, com a sua permissão e no seu escritório. Cancelar não grava nada; a proposta vence em 24 horas.
- Avisos no cartão: CPF ou CNPJ que já está cadastrado (com a opção de usar o cadastro existente na pasta) e pasta parecida já aberta (só segue com "Criar mesmo assim").
- Provedor da Anthropic com tool use (ferramentas `propor_cliente` e `propor_pasta`, oferecidas só a quem tem permissão); prompt `chat-livre-v3`; migration `Version20261028180000` (tabela `chat_ia_proposta`).
- Proposta é auditada (propor, confirmar, cancelar: quem e quando) sem gravar CPF, nome nem endereço; os dados somem da proposta ao decidir ou vencer, e a tabela entra na purga do escritório.
- Chat I.A em página inteira (`/chat-ia`), fase do servidor: conversas particulares por pessoa (criar, listar com busca, renomear, fixar, trocar o modelo e excluir), mensagens com resposta em fluxo (SSE), pasta citada com as mesmas travas do chat da Central (aceite, segredo de justiça), anexos em PDF, imagem e DOCX, título automático, teto diário de tokens por pessoa e por resposta.
- Provedor da Anthropic em fluxo (`stream: true`) e modelo por pedido (Haiku 5.5, Sonnet 5.5 e Opus 5.5).
- Comando `app:inteligencia:testar-conexao` e `scripts/servir-frente.sh`; migration `Version20261028170000` (tabelas `chat_ia_conversa`, `chat_ia_mensagem`, `chat_ia_anexo`).
- Chat I.A em página inteira, a tela (`/chat-ia`): layout próprio claro e escuro, barra lateral recolhível com histórico (Fixadas, Hoje, Últimos 7 dias, Mais antigas, buscar, renomear, fixar, excluir), resposta aparecendo aos poucos com markdown completo, botão Parar, Regenerar, Editar a última pergunta, Copiar, anexos (clipe, arrastar e colar), citar pasta (`#`) e seletor de modelo. Celular com a barra como gaveta.
- Chat I.A: editar a última pergunta mantém pasta e anexos; limite de ritmo ao criar conversa e anexar (e teto de 20 conversas vazias por pessoa); servidor de pré-visualização com 4 processos.
- Chat I.A: criar, renomear, fixar, trocar o modelo, excluir conversa e anexar ou remover arquivo ficam na trilha de auditoria (quem e quando), sem gravar o título, o nome do arquivo nem o texto das mensagens.
- Expediente: "Importar pastas em lote" (desenho 03 de 30/10). Escolha a pasta do computador com as pastas dos clientes: cada subpasta vira uma pasta nova com o nome dela como cliente, e os arquivos vão para Documentos (Demais documentos). Dá para desmarcar pastas, corrigir o nome do cliente antes de importar e acompanhar o progresso. Arquivo recusado (tipo ou tamanho) não para o lote e entra no resumo final; espaço esgotado interrompe.
- Pasta: botão "Controladoria" no canto inferior esquerdo, com contador de alertas, e painel lateral com os alertas da pasta: metas vencidas, prazos vencidos e pasta parada (30, 60 e 90 dias, como no relatório de pastas paradas). Somente leitura. Os alertas de mesmo contrato ou unidade, titular do extrato e prescrição entram junto do cadastro da pasta.
- Pasta: aba "Cadastro da pasta" na Controladoria. Informa réu, CPF, qualificação, e-mail e endereço (salva mesmo sem e-mail ou endereço; o cadastro fica com pendência até ter CPF e qualificação), contrato, unidade, titular do extrato e data-limite de prescrição. Unidade e titular vêm da Cobrança quando a pasta nasceu de uma judicialização, e podem ser corrigidos à mão.
- Pasta: novos alertas na Controladoria: duas pastas no mesmo contrato ou na mesma unidade, titular do extrato diferente do réu, prescrição próxima ou vencida e cadastro do réu incompleto. Migration `Version20261031120000` (só ADD COLUMN).
- Pasta: na linha do tempo do andamento, quem edita a pasta pode dar um nome (até 12 letras) à etapa entre duas fases, pelo botão "+" sobre a linha. Clique no nome para trocar, botão direito para remover. Cada pasta guarda os nomes da sua via (judicial ou administrativa) e o Registro conta a mudança.
- Pasta: faixa "histórico" sob a linha do tempo, com as metas abertas e respondidas e as decisões, sentenças, despachos e intimações do Push; clicar numa ficha abre a aba da ocorrência.
- Painel do Master: "Revisão de OAB" (desenho 05 - Perfis 1.2 de 31/10), como seção própria e dentro de Usuários e OABs. Lista as inscrições de todos os escritórios com abas (Pendentes, Divergentes, Não verificadas, Confirmadas, Todas), busca, confirmar e conferir pelo nome que consta no CNA (nome igual confirma; diferente vai para Divergentes; em branco volta a Não verificada). Validação automática liga e desliga "Ao cadastrar"; "Validar agora" confere o formato da inscrição (formato inválido vai para Divergentes) e nunca confirma sem o CNA. Diariamente e Semanalmente aparecem desabilitadas até a consulta ao CNA ser ligada. A fila antiga de revisão continua disponível.

### Alterado

- Expediente no desenho 03 (VS 30.10.26): linhas da tabela zebradas (#ffffff e #eef3f7, borda #eef2f5); hover azul e destaque de linha continuam por cima. Tema escuro com zebra suave.
- Pasta arquivada esmaecida (opacidade .62, cinza .35) com a dica "Pasta arquivada".
- Modal Nova Pasta do Expediente: botão "Importar em lote" à esquerda do rodapé (só com o módulo Pastas). O clique fecha a Nova Pasta e, depois de fechada, dispara `bj:importar-lote` no document; o modal do lote abre por esse evento.
- Nada sai da tela; sem migration.
- Financeiro da pasta (desenho de 31/10): o cartão de status (parcelas vencidas, Contrato, Pró-bono, Valor da causa e Média por CPF) passa para o topo da coluna da direita, acima de CONTRATOS, como no desenho. O título do trilho vira CONTRATOS e o aviso de vencidas usa o ícone do desenho.
- Novo pagamento: o tipo Proveito econômico ganha a descrição do desenho e o campo de percentual passa a se chamar "% sobre o proveito econômico".
- Minhas Metas no desenho 04 (VS 31.10.26): os 4 indicadores de Suas Metas viram cartões de 160px com borda inferior de 3px na cor, anel tracejado e ícone 46x46 no canto (atrasadas, vencem em 7 dias, aguardando revisão, sem prazo), rótulo 12px com traço, número 42px e a descrição embaixo. Hover levanta o cartão com sombra. Grade de 190px com espaço de 16px.
- Cartão da meta: pasta com cliente e "de quem criou" ficam numa linha só, cortados com reticências; a dica mostra o texto inteiro.
- Os atalhos de filtro dos indicadores continuam. Nada sai da tela; sem migration.
- Minhas Metas: os 4 indicadores de Suas Metas voltam ao visual anterior ao #561 (cartão baixo, borda esquerda na cor, rótulo e descrição à esquerda, número 28px à direita, sem ícone nem anel), por decisão do dono em 31/10.
- Fica o corte com reticências da pasta com cliente e de "de quem criou", com a dica mostrando o texto inteiro.
- Sem migration.

### Corrigido

- Pasta: clicar numa ficha de meta da faixa histórico abre a aba Metas; ficha de meta também deixa de aparecer quando a aba Metas está oculta para quem vê. O botão Controladoria passa a ficar abaixo do menu lateral aberto.
- Pasta, Financeiro: o cartão que soma os pagamentos passa a se chamar "Valor da causa", como no desenho de 31.10 (com "total dos pagamentos · sincronizado").
- Pasta: corrige o erro de JavaScript "BJ_T is not defined" a cada carga da pasta (a janela Vincular processo lia o catálogo de textos antes de ele existir).

## [2.26.0] - 2026-10-29

### Adicionado

- Minhas Metas: botão BlueJus IA no topo e painel lateral com os números (atrasadas, vencem em 7 dias, em revisão), "O que fazer primeiro" (até 5 metas) e perguntas sugeridas. Os números e a lista saem dos dados; perguntar abre o assistente da Central com a pergunta preenchida.
- Push Processual, OABs monitoradas: ação Editar apelido (modal pequeno com salvar e cancelar). Número e UF não se editam. Coluna de ações alargada para caber o novo botão.

### Alterado

- Dashboard: o botão da IA no cabeçalho ganhou a marca nova do desenho de 29/10. O nome "BlueJus" é digitado, o símbolo entra e vira o selo "IA". Com o painel aberto, o botão recolhe e mostra só o selo. O texto "Intelligence" saiu do botão.
- O Master primário agora pode promover a Master do sistema também o usuário primário de um escritório, não só os secundários.
- Continuam valendo: só o Master primário promove, conta e vínculo ativos com o escritório, ainda não ser Master e a promoção na auditoria.
- Push Processual, Processos da OAB: a sub-aba Processos relacionados vem primeiro e abre por padrão, depois Processos acompanhados e Acervo por jurisdição. Desvio do desenho 11 (que ordena acompanhados, relacionados, acervo) aprovado pelo dono em 29/10. As ações que voltam à lista continuam voltando a Processos acompanhados.
- Coluna Ações da lista de processos: cada botão é uma caixa própria, com o conteúdo centralizado dentro do quadrado (o P do vínculo e o número de publicações não saem mais do enquadramento) e a coluna foi alargada de 150 para 270 px.
- Pasta: nos modais "Vincular processo" e "Vincular apensado", a lista de processos já cadastrados aparece inline no corpo do modal (até 60% da altura da tela, um único scroll), mostra até 30 resultados e o modal ganhou botão para ampliar.

## [2.25.0] - 2026-10-28

### Alterado

- Quem abre o BlueJus por www.bluejus.com.br passa a ser levado para bluejus.com.br (redirecionamento 301, HTTP e HTTPS), o endereço canônico. Corrige o erro 400 "redirect_uri_mismatch" ao entrar com o Google, que acontecia só pelo endereço com www.

## [2.24.0] - 2026-10-28

### Alterado

- Agenda: /agenda volta a mostrar a tela de 18/10; a tela 1A fica guardada em /agenda/1a, sem link. Tipos novos, local e descrição seguem valendo.

## [2.23.0] - 2026-10-28

### Adicionado

- Meu Escritório refeito conforme o desenho 13 (28/10): cartão "Informações do Escritório" com logo, código da conta, nome, CNPJ ou CPF (com conferência dos dígitos), registro na OAB, e-mail, telefone, endereço, data de criação e situação, edição no próprio cartão e o rodapé "Alterado por X em".
- Só o usuário primário (e o Master) edita os dados e a logo, conferido no servidor; a tentativa de um secundário é recusada e fica na trilha de auditoria.
- Novo cartão "Backup de arquivos" ligado à conexão do Google Drive que já existia, e cartão "Excluir conta" com senha do primário e nome do escritório, que segue para o pedido de exclusão já em vigor (guarda de 365 dias).
- Migration `Version20261028150000`: colunas novas e nulas em `tenant` (OAB, e-mail, telefone, logo, quem e quando alterou, código da conta) e índice único parcial. Sem UPDATE e sem DROP. O código da conta é gerado no primeiro acesso à tela.
- Nova categoria de arquivo `TENANT_LOGO` (logo do escritório, guardada por chave, apagada junto com o escritório).

### Alterado

- Cabeçalho da pasta: o botão "BlueJus Intelligence" virou "BlueJus IA". O nome aparece letra a letra, o símbolo da marca entra e sai e fica o ícone IA. Com o painel da IA aberto, o botão recolhe para só o ícone.
- Aba Perguntar da IA: o carregamento da resposta ganhou o cartão novo, com faixa que varre, símbolo girando, passos (consultando, lendo, redigindo), frases e barra de progresso. Os passos avançam por tempo decorrido, não por etapas reais do servidor.
- Linha do tempo da pasta: o título só aparece quando o mouse passa pela faixa.

### Corrigido

- Pastas: na coluna Cliente, o cliente principal de uma pasta comum passa a aparecer pelo nome fantasia (senão a razão social ou o nome completo), a mesma regra das pastas judicializadas. Cadastros com razão social composta ("a - b") deixam de aparecer assim na lista do Expediente.
- Pastas: o cartão da lista de demandas, os cartões e a tela de Metas, o resumo do processo, o financeiro da pasta, o relatório de registros do Dashboard, o LEIA-ME do ZIP de documentos e as análises de pastas paradas e sem processo passam a mostrar o mesmo nome da coluna Cliente, e não mais o texto composto gravado nas pastas antigas.
- O comando `app:cobranca:regravar-nome-pasta-judicial` também alinha as pastas que não são judiciais, têm cliente principal e ainda guardam texto composto ("a - b"): passam a guardar o nome do cliente principal. Simula por padrão e é idempotente.

## [2.22.0] - 2026-10-27

### Adicionado

- Contribua C3: assinatura mensal de espaço no cartão. "Quero +N GB" abre o checkout "Pagamento seguro"; no Asaas o cartão é digitado na página segura do gateway (cliente por escritório e checkout recorrente pela API).
- O webhook do gateway (`/api/webhooks/<gateway>`) só avisa: o BlueJus reconsulta a assinatura antes de mudar o espaço. Conciliação de hora em hora (`app:contribua:conciliar-assinaturas`).
- Modal "Pagamento por cartão · só Master": gateway, chave pública, links por pacote (fora do Asaas), página de retorno, carência da inadimplência (7 dias) e "Confirmar pagamento" manual.
- Cancelar no bloco "Assinatura" do Meu Perfil: o espaço vale até o fim do mês pago e nada é apagado.
- Limite próprio do Master nunca deixa um plano pago com menos espaço ou usuários do que o plano.
- Contribua C4: integração bancária do Master com a Cora (Integração Direta, mTLS, token de 24 h; certificado e chave cifrados com `CONTRIBUA_CRYPTO_KEY`, a tela mostra só os nomes); PIX dinâmico por conta (QR Code Pix v2) no lugar do estático quando a integração está conectada, com volta ao estático sem CNPJ, abaixo de R$ 5 ou com falha do banco; webhook `/api/webhooks/cora/pix` só como aviso, com reconsulta mTLS que confirma o apoio uma vez; conciliação `app:cora:conciliar`; prêmio do apoiador na página Contribua; interface `BancoPix` para Inter, Banco do Brasil e API PIX do BACEN depois. Tabelas `contribua_integracao_bancaria` e `contribua_cobranca_pix`; colunas novas em `contribua_apoio`.
- Chat com o BlueJus IA na tela de uma pasta: novo interruptor "Incluir outras pastas do cliente" na barra da pasta (desligado por padrão, vale só na conversa aberta). Ligado, a IA lê também as outras pastas dos clientes da pasta aberta que a pessoa pode ver (no máximo 5 pastas, a aberta primeiro), e a barra mostra o aviso de dados pessoais.
- O servidor decide quais pastas entram: mesmo escritório, não excluídas, só as que a pessoa vê (cadeado), financeiro e abas decididos pasta a pasta. Pasta em segredo de justiça é omitida e a IA recebe só "N pastas não puderam ser consultadas". Pasta aberta em segredo continua recusada.
- O escritório precisa ter dado o aceite da BlueJus IA; sem ele a pergunta com outras pastas responde 409 `cruzamento_sem_consentimento`.
- `POST /central/ia/perguntas` aceita `escopo` (`pasta` ou `clientes`; `clientes` exige `pastaId`). Prompt `chat-central-v3`. Sem migration.
- Chat com o BlueJus IA: a pergunta pode levar o número da pasta que a pessoa tem aberta na tela (`pastaId`). O servidor confere se a pasta é do escritório e se a pessoa pode vê-la (cadeado e permissão), recusa pasta com processo em segredo de justiça e só então envia à IA os dados da pasta (cadastro, processos, movimentações, metas, anotações, documentos e, se a pessoa pode ver, o financeiro). Sem `pastaId`, tudo segue como antes.
- Pasta inexistente, de outro escritório ou oculta para a pessoa: o mesmo aviso fixo "Não encontrei essa pasta ou você não tem acesso." (404). Pasta com segredo de justiça: recusada (409). Nada é gravado nessas recusas.
- Antes de chamar a IA o sistema confere de novo o acesso: quem perdeu o acesso à pasta (ou ao financeiro) entre a pergunta e a resposta tem a pergunta encerrada sem chamar a IA.
- Com pasta, a IA só recebe as perguntas anteriores da própria pessoa, nunca as respostas antigas dela (que podem ter lido outra pasta). Prompt novo `chat-central-v2`; o `chat-central-v1` segue para perguntas sem pasta.
- Registro da análise guarda só números e marcas (pasta, financeiro, abas ocultas), nunca texto nem número de processo. Nada vai para log nem auditoria.
- Backend apenas: ainda sem tela (a barra "PASTA N · cliente" e a sugestão "Faça um resumo desta pasta" vêm no 4b). Sem migration.
- Chat com o BlueJus IA na tela de uma pasta: a conversa mostra a barra azul "Pasta {NUP}" com o nome do cliente e o botão "Abrir pasta". Enquanto a barra existe, a pergunta leva o contexto da pasta (o servidor revalida acesso, escritório e segredo de justiça).
- Estado vazio ganha a sugestão "Faça um resumo desta pasta", só com a barra. As outras três continuam.
- Nova rota `GET /central/ia/pasta/{pastaId}` (só NUP, cliente principal e link; pasta inexistente, de outro escritório, excluída ou sem acesso responde o mesmo 404; sem cache).
- Pergunta recusada (segredo de justiça ou pasta sem acesso) mostra o aviso fixo do servidor; no 404 a barra some.
- Sem migration.
- Chat com o BlueJus IA na Central: nasce o caso de uso da pergunta (`PerguntarABlueJusIaUseCase`). Confere vínculo, texto (1 a 2000 caracteres) e disponibilidade da IA (plataforma, escritório, módulo, cota, orçamento), grava a mensagem da pessoa, cria a análise e a enfileira só depois do commit. Pergunta já em andamento devolve a mesma, sem gastar cota. Ainda sem tela nem rota (vêm no PR seguinte).
- Retenção: a rotina diária `app:inteligencia:expirar-conteudo` passa a apagar também as mensagens do chat com a IA (pergunta e resposta) anteriores ao prazo escolhido pelo Master. A saída e o log do comando trazem só números.
- Sem migration.
- Chat com o BlueJus IA na Central, parte do servidor: a conversa com a IA passa a aparecer só para o próprio dono (lista de conversas, histórico, não lidas e novidades). A lista sempre traz a conversa e a cria na primeira vez. Mensagem comum nessa conversa é recusada: nela só se pergunta.
- Rotas novas: `POST /central/ia/perguntas` (faz a pergunta; 201 nova, 202 se já há uma em andamento; só devolve ids e estado, nunca o texto) e `GET /central/ia/perguntas/{id}` (estado da pergunta, só do próprio usuário). Mesmo limite de pedidos por pessoa da aba Perguntar da pasta.
- A Equipe e os destinos do Encaminhar seguem sem a conversa com a IA: o uso do chat é pessoal e não aparece a colegas.
- Pergunta sem resposta há mais de 10 minutos (fila parada) deixa de bloquear o chat: a próxima pergunta a encerra como falha e segue.
- Sem migration.
- Chat com o BlueJus IA na Central: a conversa "BlueJus IA" aparece fixa no topo da lista (avatar do desenho, prévia e não lidas). Abre como as outras, com cabeçalho "Assistente · inteligência do BlueJus", sem ligar nem informações de grupo, e menu só com lida/não lida e silenciar.
- Perguntar: o campo envia por `POST /central/ia/perguntas`; enquanto a resposta não chega aparece "digitando..." e o campo fica travado (sem custo duplo). A resposta chega pelo polling como mensagem do BlueJus IA (selo IA, fundo verde claro, alinhada à esquerda). Pergunta que falha ou fica indisponível mostra o aviso fixo do servidor, nunca texto da IA.
- Estado vazio com três sugestões clicáveis e aviso fixo de que a resposta é gerada por IA e pode errar. Textos em `central.ia.*` (translations), entregues à tela por `data-ia-*`.
- A lista repete uma vez o pedido quando duas abas criam a conversa ao mesmo tempo (409).
- Sem migration.
- Configurações globais do Master passam a ter efeito: novo leitor `ConfiguracaoDaPlataforma` (valor gravado, senão o padrão do catálogo; nunca derruba a página).
- Cadastro aberto, só por convite ou fechado: com "Só por convite" ou "Fechado", as três portas públicas (e-mail, Google, Facebook) respondem 403 com a mensagem da política e nada é criado; a tela de entrada esconde o "Criar conta" e mostra o aviso em `/cadastro`, `?abrir=cadastro` e `/i/{codigo}`.
- Google e Facebook sem conta, com o cadastro fechado ao público, voltam ao login com o aviso e não guardam a identidade.
- Com "Fechado", também não nascem contas por convite de escritório nem do Trabalho Externo; o convite da plataforma (emitido pelo Master) continua. Login de quem já tem conta não muda. Padrão "Aberto": nada muda.
- Login: o limite de tentativas de entrada com senha errada passa a vir da configuração "Tentativas" do Master (Segurança), de 1 a 50, padrão 5. Antes era 5 fixo no `security.yaml`.
- Novo `App\Security\LimitadorDeTentativasDeLogin` (`login_throttling.limiter`): lê o valor a cada requisição, mantém a janela fixa de 15 minutos e o limite por IP em 5 vezes o limite do usuário+IP. Valor ausente, inválido ou falha na leitura valem 5; o login nunca cai por causa da configuração. Sem migration.
- A mudança vale para as próximas janelas de contagem; a janela já aberta termina, em no máximo 15 minutos, com o limite com que começou.
- Nova meta da pasta: bloco "Análise do prazo" (desenho 02). A tela estima o prazo jurídico pelo tipo da providência (tabela do CPC, dias úteis, feriados e recesso), mostra data, termo inicial e fonte, a folga e a prioridade, e sugere o prazo interno.
- A meta só é criada depois de confirmar a análise, informar o prazo jurídico ou corrigir as informações. Datas de publicação e ciência podem ser informadas.
- Migration `Version20261027153400`: a meta guarda prazo jurídico, estado, datas de origem e se usou o prazo sugerido.
- Aba Modelos da pasta (antes "Detalhes"): banco de modelos de petições do escritório, com lista, busca (título, tipo, matéria e texto), filtros por matéria e tipo, ordenação, estrela nos modelos e nas matérias (por usuário), visualização em folha A4 e editor de texto. Quem pode editar a pasta cria, edita, duplica e exclui; quem só vê, consulta. O Relatório inicial da pasta continua na aba, agora recolhido embaixo. Entram 3 tabelas novas (migration aditiva). Usar o modelo na pasta, variáveis, Word e importação ficam para as próximas etapas.
- Aba Modelos da pasta: ao abrir um modelo, dá para alternar entre "Modelo" e "Preenchido com esta pasta". As variáveis {cliente}, {cpf}, {processo}, {pasta}, {cidade}, {data}, {advogado} e {oab} vêm da pasta e podem ser ajustadas antes de gerar; o que não tem dado aparece como ___ para completar. Botões novos: Copiar, Word (arquivo .docx de verdade) e "Usar na pasta", que guarda a minuta preenchida nos documentos da pasta e conta o uso do modelo. Quem só consulta a pasta pode copiar e baixar; usar na pasta exige poder editá-la. Entra 1 tabela nova (migration aditiva). Salvar em Documentos/Metas, checklist, teses, timbrado e importação ficam para as próximas etapas.
- Painel BlueJus Intelligence, perfil individual: botão "Criar acompanhamento" com confirmação (prazo de revisão de 24 horas, 48 horas ou 7 dias), chip "Em acompanhamento" (ou "Revisar acompanhamento" quando o prazo passa), "Renovar prazo" e "Encerrar acompanhamento". Só o Master e os usuários primários criam, renovam e encerram; nada é criado sozinho e a pessoa acompanhada não recebe aviso. Nova tabela `dashboard_acompanhamento_pessoa` (sem texto livre) e auditoria `acomp_cria`, `acomp_rnv` e `acomp_fim`.
- Painel Intelligence, perfil da pessoa: a comparação com o período anterior ganha Conclusões e Tempo médio, contados pela data de conclusão das metas nos dois períodos (e não pela criação com o status de hoje, que inflava o anterior). Sem conclusão registrada antes do período anterior, a comparação não é feita e o limite é declarado. Zerar e cadeado valem nas duas pontas.
- O perfil passa a ter Matriz de desempenho, leituras com as etiquetas Observado, Correlação e Hipótese, fatores, "O que isso pode causar?" e Plano de ação sugerido, todos por regras fixas sobre números reais do período (a regra de cada frase está na spec dashboard-parte-1, bloco PR-M). Apoio ao gestor: nada vira nota ou decisão sobre a pessoa. Sem migration.
- As setas de Metas concluídas, Taxa de conclusão e Tempo médio na tabela seguem retiradas: o número da célula é por criação e a comparação honesta é por conclusão.
- Painel, BlueJus Intelligence: com a meta de pastas do mês definida e o painel no mês inteiro (sem responsável nem cargo), o painel ganha o selo do ritmo (Ritmo adequado, de atenção, abaixo do necessário ou crítico), o gauge de quatro faixas, o "Ritmo atual" e o "Ritmo necessário", contados em dias úteis. Sem meta ou em outro recorte, o bloco não aparece.
- Painel, Central de Inteligência: cada alerta ganha os botões Resolvido, Ignorar, Aplicar e Não se aplica. A marca é pessoal (cada usuário vê a sua), fica gravada no servidor (chave `dashboard.ia_alertas` em `preferencia_usuario`, sem migration), esmaece o alerta e o leva para o fim da lista; tocar de novo desfaz. Novo endpoint `POST /dashboard/inteligencia/alerta`.
- Perguntas guiadas: abre uma resposta por vez.
- Fora desta entrega, de propósito: "Criar tarefa" (não existe tela de tarefa avulsa para receber o título) e "simular dia" (controle de teste do protótipo).
- Dashboard, painel BlueJus Intelligence: novo bloco "Aumentar o nível" (desenho 01 VS 25.10.26, dc L1284-1325). Quatro níveis (Manter, +10%, +20%, +35%) sobre a meta de pastas do mês: nova meta, ritmo por dia útil, viabilidade, resumo, meta por colaborador (pelas pastas que cada um já criou), marcos por semana útil e alavancas. Tudo por regras fixas sobre dado real, sem IA e sem migration.
- O bloco é só do usuário primário (quem define a meta) e só aparece com meta definida, no mês inteiro, sem filtro de responsável ou cargo e sem pasta oculta pelo cadeado.
- "Definir X como meta do mês" grava a meta pelo mesmo POST `/dashboard/meta-pastas` (1 a 9999, CSRF, módulo bi, 403 para quem não é primário).
- Painel do Escritório: cada linha da tabela Desempenho ganha o botão "Análise de desempenho de {nome}". Ele abre o painel BlueJus Intelligence no modo individual, com "← Equipe", o nome da pessoa no título e o perfil dela, por regras fixas (sem IA): Recebidas, Concluídas, Pendentes, Atrasadas, Prazos próximos e Taxa de conclusão, comparação com o período anterior, diagnóstico com a tag "Observado" e "Por que chegou a essa conclusão".
- Os números saem do mesmo cálculo da tabela (cadeado e "Zerar" já aplicados) e levam às tarefas da pessoa quando a lista conta o mesmo número. O que o sistema não registra (prazos cumpridos, situação, causa, plano de ação) não aparece.
- Só o Master ou um primário ativo abre a análise; quem não pode vê o botão bloqueado ("Seu perfil não pode abrir análises individuais"). "Marcar como analisado" e "Essa análise ajudou?" guardam a marca de cada usuário; cada visualização e cada marca entram no registro de auditoria (`ia_pessoa`, `ia_marca`). Novas rotas `GET /dashboard/inteligencia/pessoa/{id}` e `POST /dashboard/inteligencia/pessoa/{id}/marca`. Sem migration.
- Painel BlueJus Intelligence, perfil individual: botão "Redistribuir" (aparece quando a pessoa tem meta ativa e está acima da média de metas do escritório). Abre uma janela com as metas ativas da pessoa, todas desmarcadas, com uma sugestão de destino por regra fixa (quem tem menos metas ativas, sem IA e sem avaliação de desempenho) que o gestor pode trocar. Só "Confirmar redistribuição" grava, com no máximo 50 metas por vez. Só o Master e os usuários primários redistribuem. Cada meta ganha um registro no histórico ("Responsável alterado de A para B por C."), a auditoria guarda `meta_redis` e `ia_redis`, e quem recebe e quem entrega recebem um aviso neutro. Sem alteração de banco.
- Painel BlueJus Intelligence: rodapé com o controle "Teste, simular dia" do desenho. Arrastar o controle recalcula o "dia X de Y", o dia útil, o selo, o gauge e o ritmo necessário como se hoje fosse outro dia do período; o painel avisa que é simulação.
- A simulação é só de leitura (parâmetro `dia_simulado` da tela): não grava nada, não muda o "hoje" do sistema, só vale dentro do período e até o fim do mês, e os números realizados continuam os de hoje. Fechar o painel desfaz. Pasta oculta pelo cadeado continua fora do selo. Sem migration.
- Painel: a foto diária do estoque (`dashboard_foto`) passa a guardar também metas em revisão, pastas urgentes e total de metas (migration `Version20261026152200`: três colunas anuláveis, sem preenchimento do passado).
- Painel: Metas ativas, Demandas ativas, Em revisão e Pastas urgentes ganham a seta de tendência (e a pílula no Total) comparando o estoque de hoje com a foto do dia anterior ao período. Sem foto, a seta fica oculta.
- Painel: o histórico mensal dos cards Metas ativas, Demandas urgentes e Meta global passa a mostrar a série a partir da primeira foto; meses sem foto aparecem vazios ("sem histórico").
- Metas concluídas, Taxa de conclusão e Tempo médio seguem sem seta, de propósito: o período anterior distorceria a comparação.
- Painel BlueJus Intelligence, Modo avançado: cada alerta com ação sugerida (exceto o nível Normal) ganha o botão "Criar tarefa" (desenho 01, dc L967), só para quem acessa o módulo de tarefas.
- Como toda tarefa pertence a uma pasta, o botão abre antes um seletor de pasta (busca por número, cliente ou ação, a mesma do Push: só pastas do escritório, sem excluídas e só as que a pessoa edita no cadeado). Ao escolher, abre a pasta com o modal "Nova meta" já preenchido com a ação e o resumo do alerta, e com o responsável que o alerta nomeia marcado (quando ele está na lista do escritório). O prazo e a criação seguem as regras de sempre.
- Nova rota `GET /dashboard/inteligencia/pastas-para-tarefa` (módulos bi e tarefas, 403 sem eles) e `BuscarPastasParaTarefaDoAlertaUseCase`. Sem migration.
- Meu Perfil, "Editar informações": novo campo "Chave PIX para recompensas" (desenho 07), depois do telefone. Aceita CPF, CNPJ, e-mail, celular ou chave aleatória, conferidos pelo formato; vazio vale. A chave só aparece no próprio modal de edição (não entra na grade de dados, na revisão do cadastro nem na completude) e a tela de dados pessoais do admin não a apaga.
- Nova coluna nula `user_profiles.chave_pix_recompensa` (migration `Version20261027153900`); nenhum dado existente é alterado.
- Painel do Master, Recompensas, "Dados para pagamento": quando o indicador informou uma chave PIX no Meu Perfil e o Master ainda não cadastrou a dele, o diálogo mostra "Chave informada pelo indicador: X" com o botão "Usar". Só copia para o campo; o Master confere e salva. A lista do painel não mostra a chave do perfil. Sem migration.
- Painel do Master, seção "Recompensas": antifraude. Uma conta indicada fica "Em análise" e NÃO conta para a recompensa (nem como ativa, nem em carência) quando pertence ao mesmo escritório de quem indicou, tem o mesmo CNPJ de escritório ou o mesmo domínio de e-mail corporativo (provedores públicos não valem: gmail, hotmail, outlook, yahoo, icloud, bol, uol e, ampliando o desenho, live, msn, terra, ig, globo, globomail, proton, protonmail e zoho; lista a confirmar com o dono). CPF e aparelho, que o desenho também cita, não são guardados pelo BlueJus e ficam para depois de a decisão de LGPD.
- Menu ⋮ do indicador ganha "Revisar suspeitas e aprovar" (só aparece com suspeita): mostra a quantidade e os motivos, sem nome nem e-mail de quem foi indicado, e aprova todas as pendentes de uma vez; se a lista mudou desde que o Master abriu o diálogo, a aprovação é recusada para ele revisar de novo. Só contam vínculos ativos e escritórios não excluídos. A aprovação é por conta, fica na auditoria e repetir não grava de novo.
- Situações da lista, na ordem do desenho: Bloqueado, Em análise, Alerta (contas aceitas nos últimos 7 dias iguais ou acima do alerta do programa; só sinaliza), Liberado, em carência e Em andamento, com os motivos no balão.
- "Bloquear recompensa" e "Desbloquear recompensa": o indicador mostra "Bloqueado" e sai do filtro "A pagar"; saldo e extrato não mudam. "Apagar da lista" exige digitar APAGAR (conferido também no servidor): o indicador sai da lista e dos KPIs e o extrato continua guardado. Ainda não há tela para desfazer o "apagar" nem nova indicação o traz de volta.
- "Voltar à regra geral" não desfaz mais bloqueio nem apagado. Novas rotas só do Master, com CSRF: aprovar suspeitas, bloqueio e apagar.
- Nova tabela `aprovacao_de_conta_de_recompensa` e duas colunas nulas (`bloqueado_em`, `apagado_em`) em `condicao_de_recompensa`; nenhum dado existente é alterado. Ninguém é pago nesta entrega.
- Painel do Master, seção "Recompensas": "Dar baixa (registrar pagamento)" no menu ⋮ de cada indicador. O Master registra um pagamento que fez fora do sistema, com valor (padrão: o saldo), forma (PIX, transferência, desconto na mensalidade ou crédito de espaço), observação e comprovante opcional em PDF, PNG, JPG ou WEBP de até 5 MB. O BlueJus não movimenta dinheiro: ele só registra e confere.
- A baixa só é aceita para indicador liberado, não bloqueado, sem contas em análise, com nome e CPF ou CNPJ cadastrados e valor até o saldo. Dois pedidos ao mesmo tempo nunca pagam acima do saldo, e repetir o mesmo pedido (duplo clique) não paga duas vezes. As colunas "Saldo" e "Já pago" da lista e o KPI "Já pago" passam a refletir os pagamentos.
- Novo item "Dados para pagamento" no menu ⋮: nome, CPF ou CNPJ (conferido pelos dígitos verificadores) e chave PIX de quem recebe. A lista mostra só os 2 últimos dígitos do documento. O sistema guarda o valor bruto e não calcula imposto; o cadastro é o que o contador usa.
- O extrato mostra o tipo "Pagamento", a forma e um clipe para abrir o comprovante (só o Master consegue). O CSV do extrato ganha a coluna "Forma".
- Nova tabela `dados_de_recebimento_de_recompensa` e três colunas nulas em `lancamento_de_recompensa` (forma e comprovante); nenhum dado existente é alterado. Comprovantes ficam em `recompensa-comprovantes` (arquivo da plataforma, fora dos escritórios).
- Peticionar: a lista de documentos segue a ordem manual da pasta, a mesma da aba Documentos. Cada linha mostra o número da posição e pode ser arrastada; o menu da linha ganha "Mover para cima" e "Mover para baixo". Saem os separadores por dia.
- Push Processual, aba Processos da OAB: nova sub-aba "Acervo por jurisdição". Agrupa os processos acompanhados pela situação do prazo da publicação mais recente (pendentes de ciência ou de resposta, ciência dada, prazo findou, sem prazo, respondidos nos últimos 10 dias) e, dentro de cada grupo, por órgão. Tem busca por número e botão Atualizar.
- Push Processual, aba Diário da OAB: marcar publicações como lidas (por seleção ou ao abrir o texto), excluir as selecionadas e "Limpar lidas". Excluir e limpar pedem confirmação e a palavra EXCLUIR.
- O número de novas na aba Diário atualiza ao ler.
- Push Processual, aba Diário da OAB: cada publicação mostra "Pasta N" ou "Avulsa" e pode ser vinculada, trocada ou desvinculada de uma pasta (quem edita a pasta).
- A coluna Prazo mostra o selo de dias úteis restantes (vence em N d, vence hoje, vencido), como nas Publicações.
- "Criar meta com este prazo": a meta nasce na pasta vinculada, com o vencimento do prazo, e só existe uma por publicação. Sem pasta ou sem prazo, a tela avisa o que falta.
- Push Processual, aba Diário da OAB: agora dá para registrar à mão uma publicação do Diário (botão "Registrar publicação"), com data, seccional, tipo, ato, processo, órgão, prazo e texto.
- A lista mostra as publicações de cada usuário, com busca por processo, ato ou texto, filtros Todas, Éticas e Comunicados, texto que abre ao clicar e cadeado nas éticas (sigilosas).
- O número da aba Diário passa a contar as publicações ainda não lidas de quem está logado.
- Push Processual, aba Publicações: clicar na linha abre o detalhe da publicação (marca como lida), com a caixa PRAZO (5, 10, 15, 30 ou outro número de dias úteis, sem opção pré-marcada), "Prazo cumprido" e o botão "Criar meta com este prazo". A linha ganha o selo do prazo e o aviso "meta criada".
- Push Processual, aba Publicações: seleção em lote (Selecionar, Marcar como lidas, Excluir), Limpar lidas e menu do botão direito na linha (abrir, marcar lida ou não lida, copiar número, excluir). A exclusão é lógica (coluna `excluida_em`), para a sincronização com o DJEN não trazer a publicação de volta.
- Push Processual, aba Publicações: vincular e desvincular a pasta pela linha (botão e menu do botão direito), com o modal "Vincular a uma pasta". "Vinculada" passa a significar processo dentro de uma pasta (cartão, filtro e selo com o número da pasta). Se o processo ainda não existe no escritório, ele é cadastrado a partir da publicação.
- Push Processual, modal "Vincular a uma pasta": mostra as partes da publicação, oferece "Vincular à Pasta N" quando o número digitado não está na lista e "Abrir nova pasta" abre a Nova Pasta do Expediente; ao criar a pasta, o processo já fica vinculado a ela.
- Service Desk (desenho 12), fatia 3: tela "Meus chamados" em `/service-desk` (saldo, extrato, filtro por status, busca, abrir chamado, ver chamado e adicionar saldo por PIX). O item de menu Service Desk passa a abrir a tela nova; as rotas do help desk antigo (`/servicedesk`) seguem no ar.
- `RecargaManual` passa a devolver o PIX copia e cola estático da BlueJus, com a referência da recarga (BJSD...) como txid. O PIX é só mostrado ao abrir "Adicionar saldo" (referência assinada, nada gravado); o pendente nasce em "Já paguei". Cartão fica fora da tela até existir o adaptador do provedor.
- Arquivos quentes tocados: `_sidebar.html.twig` e `base.html.twig` (uma linha cada).
- Trabalho Externo, Nova solicitação: os botões "Novo escritório" e "Salvar edição" da seção SOLICITANTE passam a funcionar. "Novo escritório" guarda nome, e-mail, telefone, UF e município digitados e já o seleciona; "Salvar edição" aparece só com um escritório guardado selecionado e dados alterados.
- Os escritórios guardados ficam numa tabela própria do usuário (`trabalho_externo_escritorio_solicitante`, migration `Version20261027153100`), listados depois dos escritórios da conta no mesmo select. O escritório da plataforma (Tenant) nunca é criado nem alterado por aqui, e um escritório guardado nunca vira o escritório da solicitação.
- Novas rotas `POST /trabalho-externo/api/escritorios-solicitantes` e `POST /trabalho-externo/api/escritorios-solicitantes/{id}` (CSRF, só o dono; id de outro usuário é 404). Teto de 20 por usuário (409). Nome vazio: 422 "Informe o nome do escritório para salvar."
- Trabalho Externo, aba Pagamento: o Master ganha o botão "Recusar comprovante" (com motivo de 10 a 300 caracteres), ao lado de "Confirmar recebimento", quando há comprovante enviado e o pagamento ainda não foi confirmado.
- A recusa remove o comprovante (registro e arquivo, o arquivo só depois do COMMIT), grava o marco "Comprovante recusado" no histórico (arquivo e motivo; o Convidado não vê), deixa a mensagem de sistema do tipo Pagamento no chat (sem o motivo) e avisa o solicitante com o motivo. Sem migration.
- Sem comprovante o valor volta a ser editável pelo Master e o solicitante pode enviar outro. Nova rota `POST /trabalho-externo/api/demandas/{codigo}/pagamento/recusa` (Master, CSRF, trava de linha).
- O termo vem DESLIGADO: nada dele aparece (rotas, botões, filtro, coluna do CSV, indicador, avisos) até o Master ligar. Liga e desliga pelo comando `trabalho-externo:termo on|off|status` ou pela configuração da Central (chave `termo`). Os termos já gravados continuam no banco.
- Trabalho Externo: termo de voluntariado do banco de talentos. A Equipe e o Master geram o termo no currículo (menu da linha ou detalhe), conferem a prévia, baixam em Word, imprimem e enviam para aceite. O voluntário aceita em Meu currículo, com registro de data, hora e código do aceite.
- Banco de talentos: filtro por termo (sem termo, aguardando aceite, aceito), coluna Termo no CSV e indicador "N aceitos · M aguardando".
- Avisos no sino: o voluntário é avisado quando recebe o termo e o escritório quando ele é aceito (sem CPF nem RG no aviso).
- CPF e RG do voluntário ficam só no termo gravado: não aparecem em lista, filtro, CSV, aviso nem histórico de auditoria.

### Alterado

- Objeto (desenho 25/10): a tela da unidade passa a ter cantos de 4px, como o desenho. Só a tela do Objeto muda; a lista e a carteira ficam como estão. Os textos do desenho com travessão já estavam com pontuação própria e ficam como estão.
- Agenda: a tela de `/agenda` passa a seguir o desenho "Agenda 1A": barra com Hoje, setas, busca e Mês/Semana/Lista; coluna direita com Detalhe do evento, Hoje e A seguir, Legendas e Filtros (Pessoa, Status, Mostrar cancelados). Seis tipos de evento (Audiência, Prazo, Reunião, Urgente, Pessoal e Lembrete) na janela de criar e editar.
- A tela antiga continua disponível em `/agenda/classica` até a nova ser aprovada. Nenhum backend foi apagado; a ligação com o Google Agenda segue num cartão no fim da coluna direita.
- Perdas declaradas: a alternância "Minha agenda / Equipe" (o filtro Pessoa cobre "só eu" e "todo o escritório") e os cartões de prazos de hoje, amanhã e 7 dias. Feriados e aniversários não aparecem mais na grade. A engrenagem "Gerenciar legendas" aparece sem ação (não há cadastro de legendas). Sem migration.
- Painel do Master, seção Custos: lançar custo, excluir lançamento e copiar os lançamentos do mês anterior. Tudo fica na trilha de auditoria da plataforma.
- Painel do Master: a seção Custos mostra o custo do mês, a receita recorrente, a margem, o custo por conta e por GB, os custos por categoria, a margem por plano com a projeção de 3, 6 e 12 meses e os lançamentos do mês.
- Página de descadastro dos e-mails (link "Não quero mais receber"): novo visual do desenho Vagas Públicas, com motivo opcional em quatro chips ("Recebo e-mails demais", "Não me interessa mais", "Não me cadastrei", "Outro motivo"), botões "Continuar recebendo" e "Confirmar descadastro" e tela final "Pronto, você não receberá mais". O motivo escolhido é gravado no registro do descadastro. O link assinado e o descadastro com um clique do provedor de e-mail continuam como antes.
- Painel do Master, seção Desempenho: abrir e resolver incidente, registrar backup e teste de restauração e limpar os registros medidos. Tudo fica na trilha de auditoria da plataforma.
- Painel do Master: a seção Desempenho mostra a saúde do sistema (disponibilidade, tempo de carregamento, erros, falhas de login e upload, backups), os incidentes, os backups, a situação das integrações e os erros recentes, por período de 24 horas, 7 ou 30 dias.
- Excluir pasta: a pergunta de confirmação e o aviso de erro dizem qual número digitar ("Digite 1391 (o NUP da pasta, não o número da URL)"), no navegador e no servidor.
- Se o navegador bloquear a janela de confirmação ("impedir novos diálogos"), a tela agora avisa em vez de não fazer nada. Sem migration.
- Base interna do gateway de pagamentos: registro único de pagamentos (quem, quando, quanto) e trilha de cada um. Sem tela e sem cobrança ainda; os consumidores entram nas próximas etapas.
- Documentação: spec do gateway de pagamentos (PIX com confirmação automática pela Cora). Sem mudança de código.
- Instância "Juizado Especial" nas opções de cadastro de processo (modal Vincular processo do Push e janela de processo da pasta), como no desenho 11. A lista de processos mostra o rótulo.
- E-mails do sistema (confirmação de cadastro, redefinição de senha, convites e demais avisos) passam a usar o nome e o e-mail remetente das Configurações globais do Master. Sem mudança no Master, o remetente e o prefixo do assunto continuam exatamente os de hoje (BlueJus e nao-responda@bluejus.com.br). A tela do Master avisa que trocar o remetente exige SPF, DKIM e uma conta SMTP da Hostinger.
- Véu "Abrindo o seu escritório digital": a saudação passa a usar o começo do e-mail (antes do `@` e do primeiro ponto, sublinhado ou hífen), como no desenho, tanto no cadastro quanto no `/login/entrando`; o nome completo deixa de entrar.
- Tela de entrada: o botão "Conexão segura" da tarja deixa de quebrar linha no celular, como no desenho.
- Sessão expira por inatividade conforme a configuração "Sessão" do Master (padrão 24 minutos, o mesmo de hoje). Passado o prazo, a pessoa volta ao login com o aviso "Sua sessão expirou por inatividade. Entre novamente."
- Pasta judicial aberta pela cobrança passa a se chamar só pelo cliente da carteira (nome fantasia, senão razão social ou nome completo), sem o nome da pessoa cobrada. A ordenação da coluna Cliente do Expediente acompanha a mesma regra.
- Expediente e demais telas: pasta que não veio da cobrança e tem cliente vinculado mostra o cliente principal; o nome gravado na pasta vira reserva e aparece só quando não há cliente. Pasta comum continua com o nome editável.
- Novo comando pontual `app:cobranca:regravar-nome-pasta-judicial --tenant-id=<id>` regrava o nome gravado das pastas judiciais no padrão novo. Simula por padrão; só grava com `--aplicar`. Sem migration.
- Painel Inteligência: as Perguntas guiadas viram pílulas lado a lado com uma única caixa de resposta abaixo, como no desenho. Tocar na pílula ativa fecha a resposta. As respostas continuam vindas das regras fixas, sem mudança de número. Sem migration.
- Financeiro da pasta (desenho de 27/10, parte B1): Contrato, Pró-bono, Total contratado e Média por CPF viram linhas de um cartão único, com faixa vermelha de parcelas vencidas no topo (atualizada a cada pagamento). O trilho "Arquivos" passa a "Contratos" e o Relatório financeiro ganha subtítulo. O contrato só consta como Assinado com o arquivo do contrato anexado.
- Pagamentos da pasta (desenho de 27/10, parte B2): novo tipo "Recorrente" (honorários mensais fixos: valor mensal × número de meses, sem entrada e sem juros) e o tipo "Êxito" passa a se chamar "Proveito econômico" na tela. Migration `Version20261027154600` amplia o CHECK do tipo em `pasta_pagamento`.
- Pasta, aba Dados: rótulo "Linha do tempo da pasta" acima das fases e chave "Marcadores do sistema" no Registro dos expedientes. Com a chave desligada (padrão do desenho), o marcador do sistema vira uma bolinha na linha do tempo, e marcadores seguidos do mesmo mês dividem a bolinha com a contagem. O cartão do marcador ganhou cabeçalho branco com o título e "de → para". A escolha fica no navegador.
- Lista de clientes da pasta mostra o telefone ao lado do CPF.
- Cadastro do cliente: a aba Réu passa para depois de Documentos.
- Painel do Master, Visão geral (desenho 05 de 27/10): os números dos KPIs encolhem a fonte conforme a largura do cartão (de 36px até 20px), com o valor completo na dica, e o ícone do canto saiu.
- Painel do Master, Armazenamento: nova faixa no topo com espaço cobrado, espaço físico, espaço economizado e quantidade de arquivos (reais e virtuais). O cálculo agrupa por impressão digital (sha256) os documentos de pasta de todos os escritórios, sem contar escritório excluído. Sem migration.
- Peticionar: cabeçalho enxuto como no desenho 07. Mostra o número da pasta, a ação, o processo, "Voltar à pasta" e o nome do usuário. Saem o sino, a tela cheia e o menu do avatar.
- Peticionar: lista de documentos, rodapé e pré-visualização refeitos conforme o desenho 07. Adicionar peça mostra as opções Anexo e Texto com as dicas do desenho.
- Peticionar (F7): o seletor de processo do cabeçalho passa a gravar o processo de destino de cada peça (principal ou apensado da pasta). Ao selecionar uma peça, o botão mostra o destino dela; sem destino, o processo principal. Migration `Version20261027154400` (coluna `processo_destino_id` em `pasta_documento`).
- Peticionar (F9): peças em DOCX e XLSX passam a abrir numa prévia só de leitura no visualizador, convertida no servidor (sem biblioteca nova). A prévia sai sem script e sem acesso à rede; planilhas mostram até 500 linhas por 40 colunas; arquivo muito grande ou inválido mostra o aviso para baixar. Sem migration.
- Peticionar: seletor do processo no cabeçalho como no desenho 07. Lista o processo principal e os apensados, com o escolhido marcado. Sai o cartão com classe, assunto e jurisdição, que o desenho não tem.
- Push Processual, aba Processos da OAB: "Buscar processos da OAB" agora consulta os últimos 90 dias de cada OAB ativa no DJEN, fica na aba e avisa "Busca concluída: N processos encontrados para NNNN/UF". Sem OAB ativa, avisa e leva a OABs monitoradas.
- Página pública do Push compartilhado (`/p/{endereco}`): passa a receber o tema comemorativo do dia (cores da barra, fita e ícones no cabeçalho, mais o selo com a mensagem), como no desenho. Sem tema ativo nada muda.
- Push Processual, conferência com o desenho: ao parar de acompanhar processos, a confirmação agora pede digitar EXCLUIR; o campo do número do processo ganhou a máscara CNJ; a observação mostra o contador "N | 150"; o botão "Incluir N no acompanhamento" mostra a quantidade marcada; os botões de prazo da publicação mostram "5 dias", "10 dias" etc. e a nota do prazo cita o recesso forense (20/12 a 20/01).
- Push Processual, conferência com o desenho: os avisos das ações (vincular, sincronizar, excluir, etc.) agora aparecem no toast escuro do rodapé, igual ao desenho. Na aba Processos da OAB, o botão "Pasta" abre o modal "Vincular a uma pasta" (inclusive "Abrir nova pasta"), o botão de publicações mostra a quantidade e o botão direito na linha abre o menu do processo (ver publicações, abrir/trocar/desvincular pasta, editar anotações, copiar número).
- Push Processual, aba Processos da OAB: novo "Excluir processo" no menu do botão direito da linha (com confirmação e digitar EXCLUIR). O processo sai do acompanhamento, das pastas em que estava e do Relatório; as publicações já recebidas continuam no Push. Incluir o número de novo desfaz a exclusão.
- Push Processual: o botão "Cadastrar processo" abre o modal "Vincular processo" nas abas Publicações e Processos da OAB. Dá para vincular um processo já cadastrado (busca por número ou pasta) ou cadastrar um novo pelo número CNJ, com "Buscar no CNJ" preenchendo dados, partes e movimentações.
- Painel de Recompensas do Master (desenho 05): cada indicador com saldo liberado ganha o botão verde "Dar baixa" direto na linha, ao lado de "Ajustar". Abre o mesmo diálogo de baixa do menu.
- Menu ⋮ ganha "Copiar e-mail" (copia o e-mail do indicador) e o item "Voltar à regra geral" passa a se chamar "Usar a regra geral". Sem migration.
- Trabalho Externo, ajustes finos conforme o desenho: placeholders da proposta ("Prazo para executar", "Forma de pagamento"), nome dos documentos na cor do texto sem sublinhado, título do modal com reticências, hover do botão fechar e modal sem animação de entrada.
- Trabalho Externo, segunda rodada de conferência com o desenho: espaçamento dos botões da configuração de vagas, menus de contexto (largura, papel de acessibilidade e sem borda entre itens), menu do ⋮ do banco de currículos aberto no ponto do clique, cores dos chips de áreas e dos cartões de tipo da vaga, e tamanho final da foto do currículo, do lápis e do campo de quantidade.
- Trabalho Externo, alinhamento ao desenho 06: "Apagar para todos" (mensagem do chat) confirma com a caixa nativa do navegador; "Não aprovar" uma vaga pede o motivo numa caixa nativa (vazio vale, cancelar aborta).
- O item "Apagar para todos" do menu da mensagem perde o selo "sem prazo". Os textos do item travado seguem os do desenho.
- "Disponível por" na vaga com oferta passa a ter só 5, 10, 15, 30 e 60 min. Valores antigos (2 h, 24 h) caem em 15 min sem erro; ofertas já criadas valem até o fim.
- Pré-visualização do currículo: "Baixar PDF" aparece sempre; sem PDF pronto, abre o documento para imprimir ou salvar em PDF.

### Corrigido

- BlueJus IA: "Analisar esta pasta" (e os outros comandos longos, como Briefing e Raio-X) falhava em pasta grande com "a resposta foi cortada no limite de tokens". O limite dos comandos dos agentes subiu de 2500 para 4500 e uma resposta cortada agora é repetida uma vez com o dobro do limite antes de falhar.
- Sem migration.
- Tela de entrada: os avisos do sistema (sucesso e erro) sobre o céu passam a ter o verde e o vermelho do desenho; antes saíam como caixa branca neutra porque o CSS só conhecia as chaves em inglês.
- Login com senha: o cartão sai com a animação do desenho (0,35 s) antes da página "Abrindo o seu escritório digital" entrar.
- Comentários do login atualizados para o desenho VS 25.10.26.
- Aba Modelos da pasta: quem só visualiza a pasta agora também marca as próprias estrelas (modelo e matéria), que são preferência pessoal. Criar, editar e excluir modelo continuam só para quem edita a pasta.
- Modelos da pasta: ao usar um modelo na pasta, a minuta, a contagem de usos e o registro do uso passam a ser confirmados juntos (ou entra tudo, ou nada). O nome do cliente em negrito agora só é aplicado no texto da peça, nunca dentro de marcações, então nomes curtos não estragam o documento.

### Segurança

- Aviso de login novo: a cada login interativo (formulário, Google, Facebook; não o lembrar-me) o sistema guarda uma impressão do acesso (HMAC-SHA256 de família do navegador (sem versão), sistema e faixa do IP, /24 no IPv4 e /48 no IPv6; o IP cru nunca é gravado). Quando a impressão é nova para quem já tinha acessos, sai o e-mail "Novo acesso à sua conta" (data e hora no fuso do sistema, navegador, sistema e link para trocar a senha). O primeiro login só grava. Falha de gravação ou de e-mail nunca derruba o login.
- Nova tabela `acesso_conhecido` (migration `Version20261027153500`), sem tenant. Nova configuração do Master `avisoLoginNovo` (Ligado/Desligado, padrão Ligado), no grupo Segurança.
- A purga `app:purgar-dados-expirados` apaga os acessos não vistos há `retencao` dias (padrão 365).
- Painel: quem não enxerga alguma pasta (cadeado) deixa de receber a meta de pastas do mês no card "Pastas criadas" (barra, "X de Y", dica com "Faltam", ritmo e previsão). A meta é do escritório inteiro e, comparada ao realizado visível, revelava o total. Achado de auditoria interna. Sem migration.
- Teste novo varre a página e o fragmento do painel e afirma que nenhum número do escritório inteiro aparece para quem tem pasta oculta; o primário continua vendo a meta.

## [2.21.0] - 2026-10-26

### Adicionado

- Bônus de espaço por indicação: a conta nova que chegou por indicação e confirmou o e-mail ganha 5 GB extras por 30 dias, uma vez só. O bônus soma ao limite do plano (ou ao limite definido pelo Master) e vence sozinho pela data; nada é apagado.
- Página do espaço (Contribua): linha "Inclui 5 GB de bônus até dd/mm/aaaa" enquanto o bônus vale.
- Painel do Master: a conta mostra a origem (indicação) e a validade do bônus.
- Nova tabela `contribua_bonus_de_espaco` (migration `Version20261026151600`, reversível). Contas já confirmadas antes desta versão não recebem o bônus.
- Painel: o Total de "Pastas concluídas" agora abre o Expediente com as pastas da equipe (ou só do cargo escolhido no filtro), com o mesmo número do Total. Fica sem link quando há busca, quando a coluna foi zerada ou quando o Total é 0.
- Painel: na coluna "Relatório", clicar no número (ou usar "Ver relatório de X" no botão direito) abre uma janela com os registros da pessoa agrupados por pasta, com data e hora de cada um. O total da janela é igual ao número da célula e respeita o período, o "Zerar" e as pastas ocultas pelo cadeado. Nas abas Financeiro e Detalhes (e Dados) que a pessoa não pode ver, a linha e o total aparecem, mas o texto do registro é trocado por um aviso.
- Expediente: o filtro de responsável entende "Equipe" e "Equipe · cargo" (vindos do Painel) e mostra o rótulo no campo.
- Sem migration.
- Painel do Master, seção "Recompensas": novo bloco "Extrato de pagamentos e liberações" com os 60 lançamentos mais recentes (data, indicador, tipo e valor) e o botão "Exportar CSV" com o extrato completo.
- Menu ⋮ de cada indicador ganha "Lançar crédito ou estorno" (valor em reais, negativo para estornar, com observação), "Ver extrato deste indicador" (filtra o extrato, com o botão para mostrar todos) e "Baixar extrato (CSV)".
- O saldo e o "A pagar" passam a somar os créditos e estornos manuais. O saldo nunca fica negativo: estorno maior que o crédito zera o saldo.
- O extrato é um livro: lançamento não se edita nem se apaga, só se corrige com outro de sinal oposto. Cada pedido leva uma chave única, então um duplo clique ou reenvio não lança duas vezes. Tudo entra na auditoria da plataforma.
- O CSV usa ponto e vírgula, abre com acentos no Excel e protege células que começam com =, +, - ou @ contra fórmulas. Não traz dado de quem foi indicado.
- Nova tabela `lancamento_de_recompensa` (dado da plataforma, sem escritório). Ninguém é pago nesta entrega: a baixa de pagamento fica para a próxima.

## [2.20.0] - 2026-10-26

### Adicionado

- Painel do Master: a seção "Configurações globais" deixa de ser vazia e ganha os 14 campos do desenho (identidade, contas novas, segurança, região, manutenção programada), com Restaurar padrão, Descartar e Salvar. O espaço do Plano Free e o aviso de espaço gravam em Planos e Faixas; os outros 12 ficam na nova tabela configuracao_global, com auditoria.
- Aviso de manutenção: o texto escrito em "Manutenção programada" aparece no topo de toda tela de quem está logado, até a data e hora escolhidas.
- Os demais campos (cadastro, sessão, tentativas de login, verificação em duas etapas, retenção da auditoria, idioma, fuso, nomes e e-mails) já são gravados, mas ainda não mudam o comportamento do sistema: serão ligados um a um.
- Ao mudar o convênio OAB de um estado no painel do Master (valor diferenciado, sem convênio ou grátis de novo), o sistema enfileira um e-mail para cada usuário primário ativo dos escritórios daquele estado, com o valor em reais, a data de vigência e, quando houver, o motivo.
- Só avisa quando o convênio realmente mudou: salvar o mesmo estado duas vezes não repete o e-mail. Um e-mail por pessoa, sem expor a lista de destinatários, pela fila de envio e dentro da cota diária: todos entram na fila e o envio adia o que passar da cota, então em estado grande a entrega pode se espalhar por mais de um dia. A mudança e a fila andam juntas: se os avisos não entram na fila, nada é alterado.
- A resposta de POST /master/convenios ganhou o campo `avisados` (quantos e-mails entraram na fila). Sem migration.
- Painel do Master, seção Contas: novo painel recolhível "Convênio OAB por estado". Para cada um dos 27 estados o Master escolhe convênio grátis, convênio com valor diferenciado (valor por mês e data de início) ou sem convênio (mensalidade, data e motivo). Cada mudança fica na auditoria.
- Na lista de contas, abaixo do plano, aparece o convênio do estado da conta (verde grátis, azul valor diferenciado, vermelho sem convênio). Conta sem estado cadastrado fica sem rótulo.
- Por enquanto o convênio só é registrado e mostrado: o aviso por e-mail aos primários do estado e o efeito na cobrança entram em outra entrega.
- Painel do Master, mapa "Onde estamos atuando": novo botão "Indicações" ao lado de Pessoas, Escritórios e OAB (só no Brasil), com três visões: Indicações enviadas, Contas abertas e Recompensas pagas (R$). Cada indicação conta no estado e na cidade de quem indicou.
- Recompensas pagas aparece zerada até existir o extrato de recompensas.
- Painel do Master, Planos e limites: faixa do convênio OAB com a logo, rótulo "Planos de espaço", selos "Convênio OAB · toda conta nova começa aqui" (Free) e "Mais escolhido" (Profissional), botão "Ajustar" no topo do cartão, linhas "usuários ilimitados" e "Todos os recursos liberados", cor roxa do Avançado e nota de rodapé nova, conforme o desenho 05 de 25/10.
- Os planos Free, Essencial e Profissional deixam de limitar o número de usuários (antes 3, 8 e 15), como o Avançado: a tela passa a dizer "usuários ilimitados" e o convite de usuários não é mais recusado por limite de plano. O Master ainda pode definir um limite próprio para uma conta.
- Painel do Master: nova seção "Recompensas" (ícone de presente), com as regras do programa Indique e ganhe: chave de programa ativo ou pausado, recompensa por escritório (em reais), quantos escritórios ativos liberam, carência em dias, alerta antifraude e a opção "Só conta escritório com pastas abertas".
- A seção traz os KPIs (Indicadores, Contas abertas, Liberados, A pagar e Já pago) e a lista de Indicadores com busca, filtros e a situação de cada um (Liberado, em carência ou em andamento). O valor é calculado na hora da leitura: nada é gravado nem pago ainda.
- Condição individual por indicador (valor, "libera com", carência, parceiro recorrente e motivo), que não muda quando a regra geral muda, e "Voltar à regra geral". Tudo registrado na auditoria da plataforma.
- Novas tabelas `programa_de_recompensa` e `condicao_de_recompensa` (dado da plataforma, sem escritório). Baixa de pagamento, caixa, extrato e Fechamento do mês ficam para as próximas entregas.

### Corrigido

- Link de indicação `/i/{codigo}`: o código só é guardado na sessão quando a pessoa abre o link como página (navegação). Requisição vinda de `<img>`, `<iframe>` ou `fetch` de outro site deixa de atribuir a conta nova a quem indicou.
- Push Processual: corrige a grade da lista de Processos da OAB, que desalinhava cabeçalhos e células, sobrepunha número e órgão e quebrava os ícones de ação.

## [2.19.0] - 2026-10-26

### Adicionado

- Login: no "Criar conta", o cupom de indicação é conferido enquanto se digita ("Cupom válido" ou "Cupom não encontrado"), sem mostrar quem indicou.
- Novo endpoint público `POST /cadastro/cupom/conferir`, limitado a 20 consultas por 15 minutos por IP (`indicacao_cupom`).
- Login (desenho 10 VS 25.10.26): "Tenho um cupom de indicação" no Criar conta, com o campo BJ-XXXXXX; o código digitado liga a conta nova a quem indicou, pelo e-mail e pelo Google, e cupom inválido nunca impede o cadastro.
- Login: `?ind=`, `?codigo=`, `?ref=` e `#cadastro` abrem o Criar conta (com o cupom preenchido); o link curto `/i/{codigo}` leva o cupom junto.
- Login: título do Criar conta centralizado e sem ícone, como no desenho.
- Login: "Continuar com Facebook" volta ao Criar conta, ligado só quando as credenciais da Meta estão configuradas (sem elas o botão não aparece). O e-mail do Facebook é só sugestão: a conta nasce não confirmada e o e-mail é confirmado pelo link, como no cadastro por e-mail.
- Login: quem já ligou a conta ao Facebook entra por ele; o e-mail do Facebook nunca liga, confirma nem acessa uma conta existente.
- Nova coluna `user.facebook_id` (migration 150800).
- Painel do Escritório: meta de pastas do mês editável no card "Pastas criadas", como no desenho VS 25.10.26: barra de progresso, traço do ritmo esperado, "X de Y no mês" e status (No ritmo, Abaixo do ritmo, Meta batida). Sem meta, o primário vê o botão "Definir meta do mês".
- Só o usuário primário define, altera ou remove a meta (lápis do card ou botão direito no card: "Alterar meta do mês / Ver histórico"); os demais veem a meta sem o botão, e a rota recusa com 403. A meta vale do mês em que foi definida em diante, até ser trocada; remover encerra a meta a partir do mês corrente.
- O ritmo esperado conta dias úteis do mês (fim de semana, feriados nacionais e recesso), decisão provisória: o dono pode rever.
- Sem migration: usa a tabela `dashboard_meta_pastas` do PR3. Rotas novas `dashboard_meta_pastas_definir` e `dashboard_meta_pastas_remover` (POST, CSRF).
- Cabeçalho: botão discreto "Indicar o BlueJus" (ícone de compartilhar) antes do sino, em todas as telas; abre a janela de indicação que já existia no menu do usuário.
- Painel do Master, Visão geral: novo bloco "Metas de divulgação" depois do mapa. Mostra o mercado (advogados regulares), a meta de usuários em fases (1.000, 10.000, percentuais do mercado), o progresso, a tabela por estado com meta própria e as cidades de cada estado, ao lado do mapa do Brasil.
- Atualização automática do mercado pela tabela da OAB (semanal, mensal ou trimestral), com "Atualizar agora", avanço de fase ao bater a meta e "voltar a automático" quando o mercado foi fixado à mão.
- Clique com o botão direito num estado para destacá-lo no mapa com uma de seis cores. Metas, destaques e ajustes ficam gravados no servidor (tabela meta_de_divulgacao) e valem para todos os Masters.
- Trabalho Externo: nova aba "Pagamento" na demanda (entre Chat e Histórico), conforme o desenho de 25/10. Mostra o valor da última proposta aceita, a forma de pagamento, o QR Code e o código PIX "copia e cola" (gerados no servidor, só enquanto não pago) e o estado do pagamento em três faixas: aguardando, comprovante enviado e confirmado.
- Trabalho Externo: o solicitante envia o comprovante do PIX (PDF ou imagem, até 20 MB, um por demanda) e a Central confirma o recebimento pela própria aba; a confirmação usa a ação "Registrar pagamento" (histórico "PIX R$ x", aviso de andamento e de WhatsApp). "Enviar no chat" grava o aviso do PIX na conversa.
- O convidado não vê a aba, o valor, o comprovante nem os registros de pagamento no chat e no histórico.
- Nova dependência: `bacon/bacon-qr-code` (QR Code em SVG, PHP puro). Nova coluna `trabalho_externo_documento.comprovante`, com índice único parcial (um comprovante por demanda); confirmar recebimento e enviar comprovante travam a demanda na transação.
- Decisão a confirmar pelo dono: hoje a Equipe só confirma o recebimento com a opção "Alterar a situação das demandas" ligada, a mesma regra do botão "Registrar pagamento".
- Trabalho Externo: o Master altera o valor do pagamento na aba "Pagamento" (lápis ao lado do valor), informando o novo valor e o motivo (10 a 300 caracteres). Só com proposta aceita, antes do pagamento e sem comprovante enviado; o valor é lido e validado no servidor, com trava da demanda na transação.
- O novo valor passa a valer em tudo: QR Code, código PIX, mensagem do chat, histórico ("PIX R$ x") e confirmação do recebimento. A proposta aceita não muda; aceitar outra proposta zera o ajuste.
- Trilha: marco no histórico (valor antigo, novo, quem, quando e motivo), mensagem de sistema no chat sem o motivo e aviso de andamento ao solicitante. O convidado não vê nada disso.
- Nova coluna `trabalho_externo_demanda.valor_pagamento_ajustado` (migration `Version20261024150900`) e rota `POST /trabalho-externo/api/demandas/{codigo}/pagamento/valor`.

### Alterado

- Dashboard: a tela passa a se chamar "Painel do Escritório" (título, aba, PDF e migalha) e "Painel" no menu lateral, como o desenho VS 25.10.26.
- Dashboard: visual do desenho VS 25.10.26: cor primária #0a6fa0, título sem brilho, cabeçalhos azuis sólidos, cantos de 3px, cards sem glifo, Total sem calculadora e com fundo #f5f8fa, pílulas de Vencidas e Prazos sem fundo, contador de pessoas maior.
- Dashboard: dica em cada um dos 4 cards, que some depois de 3 passagens do mouse por card (localStorage `bj-dica-paineis`).
- Dashboard: "Este mês" vai do dia 1º ao último dia do mês; 60 e 90 dias passam a contar hoje incluído.
- Push Processual: tela de Publicações refeita conforme o desenho 11 (faixa de abas, cartões Não lidas/Hoje/Vinculadas/Avulsas que filtram a lista, filtros por tribunal, vínculo, leitura e período, tabela nova). Novo filtro de leitura. Entra a aba Diário da OAB, ainda sem publicações (casca com o estado vazio). A tela de OABs monitoradas ganha a faixa de abas.
- Push Processual, aba OABs monitoradas refeita conforme o desenho 11: formulário com UF em lista, tabela com a coluna Publicações (quantas cada OAB captou), botões Pausar/Retomar e confirmação ao remover.
- Push Processual: aba Processos da OAB refeita conforme o desenho 11, com inclusão de processo por número, sub-aba Relatório, anotações por processo e exportação em CSV. Nova tabela `djen_processo_acompanhado`.
- Painel do Master: saem da aba "Configurações da I.A." os blocos "Questões jurídicas" e "Documentos jurídicos" e o aviso global "Questões jurídicas a serem verificadas". Tabelas, rotas, UseCases e catálogo ficam dormentes.

## [2.18.0] - 2026-10-24

### Adicionado

- BlueJus IA: comando "Ler N documentos" na aba Documentos do drawer da pasta (`ler_documentos`, versão `agente-leitura-v1`). PDF e imagem (até 3 por vez; PDF até 10 MB, imagem até 3 MB, 20 MB juntos, 100 páginas somadas) vão inline ao provedor como blocos `document`/`image` em base64, com o tipo medido pelo conteúdo; sem Files API e sem OCR próprio; timeout de 300 s e `max_tokens` 8000 só nessa leitura. O worker relê cada documento por id e escritório, fora da lixeira, reconfere o acesso de quem pediu e as abas ocultas de agora, e conta as páginas que o upload não contou; falha de I/O do armazenamento volta à fila. Pasta em segredo nunca envia; `contexto_resumo` guarda só id e sha256. Versão do texto do aceite em `inteligencia_configuracao.consentimento_versao` (migration aditiva `Version20261024150400`, linhas atuais na 1): só a versão 2, que cita os documentos, libera a leitura; o administrador renova salvando a configuração com a IA ligada.
- BlueJus IA (ia-anthropic-ligar, PR C, sem migration): o orçamento mensal em US$ de cada escritório passa a valer. `DisponibilidadeDeInteligencia::para()` ganha, depois da cota mensal, o caso `orcamento_atingido` ("Orçamento mensal da BlueJus IA atingido; volta no dia 1º"), que responde 429 com o código `limite_atingido`, como as cotas. Vale nos modos `incluso` e `adicional`; orçamento vazio não trava; o worker (`paraProcessamento`) não confere o orçamento.
- BlueJus IA: no modo `limite_gratis` o orçamento é a parte grátis e NÃO bloqueia; o painel do Master mostra "acima do grátis". Padrão adotado em 24/10/2026, o dono pode rever.
- BlueJus IA: serviço `CustoDaIa` com o custo estimado em centavos de dólar, pelo preço de tabela de `ModeloDeIa` (modelo fora da lista paga o preço do Opus 5.5; região `us` custa 1,1x; arredonda para cima). O gasto do mês soma todas as análises com tokens desde o dia 1º, inclusive as excluídas e as que falharam, numa consulta agrupada por modelo com tenant explícito.
- Painel do Master, aba "Configurações da I.A.": colunas "Análises no mês" e "Gasto no mês (US$)" na tabela de escritórios, com os selos "orçamento atingido" e "acima do grátis" (uma consulta para todos os escritórios).
- `/admin/inteligencia`: bloco "Consumo do mês" com as análises e o limite mensal, o gasto estimado, o orçamento (quando houver) e o modo de cobrança, só do próprio escritório.
- Painel do Master, aba "Configurações da I.A.": bloco novo "Questões jurídicas". Cada questão mostra problema, risco, opções, sugestão e fontes. O conteúdo vem do catálogo em código (`config/inteligencia/questoes_juridicas.json`, lido por `CatalogoDeQuestoesJuridicas`).
- Download da versão atual de cada documento: Política de Privacidade, Termos de Uso, rascunho da política da IA (cópias em `app/resources/legal/`, porque `docs/` não vai para a imagem de produção) e o texto do aceite da IA, gerado na hora em .txt com os mesmos textos da tela do aceite.
- Upload da versão ajustada de cada documento (.docx, .doc, .pdf, .md, .txt e .odt, até 20 MB, com o tipo conferido pelo conteúdo), com histórico: quem enviou, quando, nome original, documento e questão. O download das versões enviadas também vale. Arquivos na categoria nova `inteligencia_documento_juridico` (escopo global, `public/uploads/documentos-juridicos`).
- Status de cada questão (pendente, em análise, resolvida), alterável pelo Master, com histórico de quem mudou e quando, e auditoria no escopo de plataforma.
- Aviso no topo das telas do Master, "Questões jurídicas a serem verificadas", enquanto houver questão não resolvida, com o link para o bloco.
- Tabelas `inteligencia_questao_juridica`, `inteligencia_questao_juridica_historico` e `inteligencia_documento_juridico_versao` na migration `Version20261024150300`. Rotas `master_ia_juridico_*`, só para o Master.
- Trabalho Externo (desenho 06 de 24/10, D8, PR 2): DESPACHO no Resumo da demanda. Só o Master despacha: natureza (5 opções que desmarcam), prazo (padrão hoje mais 5 dias úteis, pulando sábado, domingo e os feriados nacionais do calendário do sistema), texto até 5.000 com contador, anexos (arquivos de verdade, baixáveis pela rota dos documentos e fora da lista DOCUMENTOS) e o registro "Novo despacho da Central BlueJus{ · natureza}." no chat, que avisa as partes.
- Trabalho Externo: chave "Aceitar resposta" do Master; com ela ligada e um despacho publicado, o solicitante, a Equipe e o convidado vigente respondem (até 3.000), com o registro "Resposta ao despacho de {quem}.". Cada resposta avisa no sino os Master da Central, menos quem respondeu (tipo novo `trabalho_externo_despacho_resposta`, ação "Abrir a demanda").
- Trabalho Externo: lista numerada (o mais novo em cima), respostas recuadas em verde, "{Cidade}, {data por extenso}." e a assinatura eletrônica com o código (único), que segue a privacidade do nome do responsável e não repete "Central BlueJus"; "Extrato" para impressão (também na pré-visualização do Master) em `GET /trabalho-externo/demandas/{codigo}/despachos/extrato`.
- Rotas novas: `POST /trabalho-externo/api/demandas/{codigo}/despachos`, `.../despachos/respostas` e `.../despachos/aceitar-resposta`.
- Migration `Version20261024150500`: tabela `trabalho_externo_despacho`, `trabalho_externo_documento.despacho_id` e `trabalho_externo_demanda.respostas_ao_despacho_liberadas`.
- Trabalho Externo (desenho 06 de 24/10, D11b, PR 3): botão "Recusar" ao lado de "Aceitar oferta" na oferta com tempo, com a confirmação da própria tela ("Recusar esta oferta? O escritório e a Central BlueJus serão avisados."). A recusa fica gravada por vaga e pessoa, entra no histórico como "Oferta recusada por {quem}" e avisa no sino o dono da vaga (sem o nome de quem recusou) e os Master da Central (com o nome; tipo novo `trabalho_externo_oferta_recusada`). Depois, o botão vira "Você recusou · aceitar mesmo assim", que tira a recusa e aceita. "Ofertar novamente" não apaga a recusa.
- Trabalho Externo (D4): o profissional externo vê, junto com as abertas, as vagas expiradas há até 30 dias, com véu, carimbo EXPIRADA, faixa "Expirou em dd/mm/aaaa", selo "Expirada" e sem cronômetro, AO VIVO nem NOVA; o clique mostra o aviso "Vaga expirada" em vez de abrir. A vaga expirada há mais de 30 dias sai da lista de todos, inclusive da Central (o dado continua no banco).
- Rotas novas: `POST /trabalho-externo/api/vagas/{codigo}/recusa` e `.../recusa/desfazer`.
- Migration `Version20261024150600`: tabela `trabalho_externo_vaga_recusa` (única por vaga e usuário) e `trabalho_externo_vaga.encerrada_em`, gravada em "Encerrar vaga", "Finalizar oferta" e no fim da divulgação (reabrir zera), com o backfill das encerradas pelo histórico.

### Alterado

- BlueJus IA: a tarefa diária `app:inteligencia:expirar-conteudo` usa o prazo de guarda que o Master escolhe na aba "Configurações da I.A." (12 meses por padrão), em vez de 12 meses fixos. Decidido pelo dono em 24/10/2026. O comando e o log mostram o prazo usado.
- Telas do Master: 9 textos passam a mostrar só o estado, sem nome técnico e sem mandar o Master acionar alguém (regra de tom de 24/10/2026). - Comercial: "depende de decisão do dono" e "Aguardando a decisão" viram "ainda não está disponível". - "Integração no servidor" vira "integração ainda não disponível". - Relatório comercial: "quando o servidor registrar as leituras" vira "assim que as leituras forem registradas". - Aviso da cota de e-mail: sai "(limite da Hostinger)". - Criar escritório sem e-mail: sai "Verifique SMTP".
- Aviso de falha do agendador e Central de Notificações do Master mostram o nome da tarefa ("Captação das publicações do DJEN"), não o comando do console. Serviço novo `NomeDaTarefaAgendada`; um teste garante que toda tarefa da agenda tem nome. "Detalhe no log do agendador" vira "Os detalhes ficam registrados pela equipe BlueJus."
- Painel do Master, bloco "Questões jurídicas": cada questão mostra só o nome dos documentos afetados. Um bloco único no fim da página lista os 4 documentos (Política de Privacidade, Termos de Uso, rascunho da política da IA e texto do aceite), cada um com baixar e enviar, e avisa que cada envio substitui o documento em todas as questões. O envio pelo bloco não vincula a versão a uma questão.
- Catálogo de questões jurídicas: campo opcional `oculta` no JSON. Questão oculta some da listagem, da contagem de "em aberto" e do aviso do topo, sem apagar o texto e sem renumerar as demais. A questão `retencao_zero` (2. Retenção zero) foi ocultada.
- Aviso do topo "Questões jurídicas a serem verificadas": some depois do clique em "ver as questões" e só volta quando surge uma questão em aberto que o Master ainda não viu (guardado no navegador, por usuário).
- Envio de versão de documento jurídico no Master deixa de aceitar o formato antigo .doc (binário legado, sem validação confiável de conteúdo). Continuam aceitos .docx, .pdf, .md, .txt e .odt.

### Corrigido

- Pasta, cabeçalho: o círculo do cliente abre o menu "Carregar foto" também na pasta sem cliente cadastrado (desenho 02 VS 18.10.26); antes ficava inerte. A foto fica na própria pasta (migration `Version20261024150000`: `pasta.foto` e `pasta.foto_atualizada_em`, categoria `pasta_foto` em `uploads_dir/fotos`), com as mesmas regras da foto do cliente: editar a pasta, escritório, CSRF, lápide e cadeado, imagem até 3 MB, a anterior apagada depois do commit, registro na pasta e purga do escritório.
- Com cliente vinculado depois, a foto da pasta continua aparecendo até o cliente ter foto própria. Rotas novas `pasta_foto_trocar`, `pasta_foto_remover` e `pasta_foto`; as respostas das rotas da foto passam a dizer a origem da foto mostrada.

## [2.17.0] - 2026-10-24

### Adicionado

- Dashboard: nova coluna "Pastas concluídas" no Adicionar coluna, com as pastas que chegaram à etapa Finalizada do andamento no período, por responsável, e a seta de tendência contra o período anterior; voltar de fase ou reativar tira a pasta da conta, finalizar de novo conta na nova data e pasta excluída não conta.
- Pasta: a data de chegada à Finalizada passa a ser guardada (`pasta.finalizada_em`), também na troca entre via judicial e administrativa; as pastas já finalizadas recebem a data do andamento, e as arquivadas sem andamento, a do último arquivamento pelo Registro ou pela auditoria.
- Pasta: arquivar pelo "Editar dados" sai como na pílula (cartão "Situação da pasta" e andamento em Finalizada) também no caso de uso.
- Dashboard: tabelas `dashboard_zeramento` e `dashboard_meta_pastas` criadas para o Zerar de coluna e a meta de pastas (as telas vêm nos próximos PRs).
- Dashboard: botão direito no título de uma coluna (ou na célula de uma pessoa) abre o menu Zerar, que recomeça a contagem a partir de agora para a equipe ou só para aquela pessoa; nada é apagado e o menu mostra "Contando desde".
- Dashboard: "Desfazer zeramentos" devolve a contagem completa da coluna.
- Dashboard: só o usuário primário ou o Master zera; os demais veem "Pedir para zerar", que avisa o primário e a Controladoria pela Central (um pedido igual por dia).
- Dashboard: "Zerar" nos Comentários do cartão do colaborador e "Zerar relatório de todos" no menu da tabela.
- Login: "Entrar com o Google" para quem já tem conta. Pede só `openid email profile`, com `state`, `nonce` e PKCE; o `id_token` tem cliente, emissor, validade e e-mail confirmado conferidos. A conta é ligada pelo identificador do Google (coluna nova `user.google_sub`, migration `Version20261020151700`) ou, na primeira vez, pelo e-mail, só para conta Gmail ou Workspace (`hd`). Conta com o e-mail "a confirmar" que entra pelo Google é confirmada e tem a senha antiga trocada por uma inutilizável, antes do `UserChecker`. Mesmo destino e barreiras do login por senha; "Manter conectado" vale quando a ida sai do próprio botão. Cliente OAuth próprio (`GOOGLE_LOGIN_OAUTH_CLIENT_ID/SECRET`); sem ele, os botões do Google não aparecem. O conferente do `id_token` passa a ser compartilhado com o Google Agenda.
- Criar conta (desenho 10 VS 24.10.26): "Continuar com Google" e "Continuar com Facebook" acima dos campos. Pelo Google, a conta nasce confirmada e ligada, com o e-mail do Google guardado na sessão (`CadastroPeloGoogle`, 15 minutos), e entra na hora: cartão "conectado pelo Google" com "Usar outro e-mail", sem o campo E-mail. Rotas `POST /cadastro/google/criar` e `POST /cadastro/google/esquecer`. O botão do Facebook está na tela, sem app na Meta: o clique avisa que ainda não está disponível.
- Painel do Master: aba nova "Configurações da I.A." (`data-aba="ia"`). Ela tem: - o aviso da retenção zero (ZDR) com o que pedir à Anthropic; - o estado da instalação, que diz só se a chave está gravada, nunca o valor; - a chave geral para todos os escritórios; - a escolha do modelo, Haiku 5.5 por padrão; - o prazo de guarda das respostas, de 1 a 120 meses, 12 por padrão; - a tabela de escritórios: liberar, modo de cobrança e orçamento mensal em US$.
- Configuração da plataforma em linha única: `inteligencia_plataforma`, Auditavel.
- Três colunas novas em `inteligencia_configuracao`, todas na migration `Version20261020151800`.
- Rotas `master_ia_*`: POST JSON com CSRF no header.
- A disponibilidade ganhou o caso `nao_liberada_pelo_master`: a IA só funciona com a chave geral ligada E o escritório liberado pelo Master.
- Depois do deploy a IA fica desligada para todos até o Master ligar a chave geral e liberar o escritório piloto.
- O orçamento ainda não bloqueia (PR C).
- Pasta, menu ⋮: item "Acompanhar alterações" na seção Preferências, antes de "Fixar nos favoritos", como no desenho 02 EXPEDIENTES VS 18.10.26. Padrão ligado para quem vê a pasta; desligar grava a exceção em `pasta_acompanhamento_desligado` (migration `Version20261020151100`). Rota `pasta_acompanhamento_alternar` (POST, CSRF, guardas de escritório e de VER; passa no cadeado em Visualizar, recusada em Oculto e na pasta excluída).
- Mensagem nova no Registro da pasta avisa quem acompanha (tipo `pasta_acompanhada`, no sino e na Caixa da Central), menos o autor e quem recebeu o aviso próprio (o respondido e os mencionados avisados); no máximo um aviso não lido por pasta e pessoa, com o índice `idx_notificacao_tenant_tipo_lida` na mesma migration. O aviso sai depois do commit da mensagem: se falhar, vai para o log e a mensagem fica gravada.
- Documento novo na pasta (upload e peça de texto) e troca de situação pela pílula também avisam quem acompanha: "Novo documento na pasta N" (link da aba Documentos) e "Situação da pasta N alterada para X" (link do cartão no Registro). Sai o autor; quem tem a aba do evento oculta (Documentos ou Dados) não recebe; o limite de um não lido por pasta soma os três eventos. Meta e Push ficam de fora, porque já têm aviso próprio.
- Pasta, cabeçalho: foto do cliente (desenho 02 VS 18.10.26). O círculo do cliente vira botão para quem edita o cliente, com o menu "Carregar foto" / "Carregar nova foto", "Ajustar foto" e "Remover foto" e o editor de recorte do desenho (arrastar, zoom de 1 a 3, girar 90°); o navegador salva um JPEG 320x320. Quem só vê o cliente vê a foto sem menu; pasta excluída ou só de visualizar não deixa trocar.
- Migration `Version20261020151200`: colunas `cliente.foto` e `cliente.foto_atualizada_em`. Arquivo na categoria nova `cliente_foto` (`clientes_uploads_dir/fotos`), entregue por `cliente_foto` só a quem vê o cliente; a foto antiga sai do disco depois do commit; a purga do escritório apaga as fotos.
- Rotas `pasta_cliente_foto_trocar` e `pasta_cliente_foto_remover` (JSON, CSRF, editar cliente + escritório + cliente da pasta). A troca e a remoção ficam registradas no histórico da pasta e no do cliente.
- Trabalho Externo (desenho 06 de 24/10, PR 1, sem migration): "Meu currículo" compacto (Editar e Word), com o cartão "Prévia do currículo" (o documento formatado e "Baixar PDF"); o cartão "Minhas candidaturas" sai da aba e o toast da candidatura fica só com "Candidatura enviada".
- Trabalho Externo: rota `GET /trabalho-externo/curriculos/meu/word` (`.doc` com BOM, "Currículo - {nome}.doc", só o próprio currículo), com a foto embutida e o logotipo com URL absoluta.
- Trabalho Externo: animação depois de enviar a solicitação (busca, parceiro e confirmação, com som e o mapa do Google da cidade da execução).
- Trabalho Externo: aviso novo `trabalho_externo_demanda_andamento` a quem pediu e ao convidado vigente a cada mudança de situação e registro da demanda (um por pessoa, sem quem agiu nem a Central; o convidado só recebe o que leria no chat). A tela aberta lê os novos por `GET /trabalho-externo/api/andamentos` e mostra "Andamento · {ID}", com um som só (o da Central, quando o lançador está na página).
- Trabalho Externo: "Alertas de vagas" no menu do Master liga e desliga o sininho das vagas; "Sua vaga · acompanhe os candidatos acima" no detalhe da própria vaga; dica "Desmarcar todas" no chat.

### Alterado

- Telas que são regra deixam de dizer que são IA (decisão do dono de 24/10): rodapé da previsão do Push ("Previsão por regras do CPC, não é ato oficial.") e a abertura e a nota final do relatório de processos ("por regras"). Guarda nova: `RotuloDeIaSoNoQueChamaOModeloTest`. A volta da IA nessas telas, quando houver dado real, está em `docs/specs/ia-anthropic-ligar.md` §10.3.
- Painel do Master, aba Configurações da I.A.: saem o aviso da retenção zero (ZDR) e a linha da região de processamento; ficam no runbook.
- Painel do Master, aba "Configurações da I.A.": os textos separam o que é do Master (as chaves e as opções da aba, o pedido da ZDR) do que é do desenvolvedor (a chave da API no servidor, a chave de segurança do servidor e a região na Console da Anthropic), com "peça ao desenvolvedor". - "Trava do servidor (IA_HABILITADA)" passou a se chamar "Chave de segurança do servidor", com a explicação de que a IA só funciona com ela E a chave geral ligadas. - Nenhum nome de variável aparece mais no texto da tela.
- Painel do Master, aba "Configurações da I.A.": os textos mostram só o estado, em tom neutro, sem mandar o Master acionar o desenvolvedor (regra de 24/10/2026, substitui o "peça ao desenvolvedor" do #375). - A chave da API não instalada aparece como "ainda não instalada (configuração técnica da equipe BlueJus)". - A instrução técnica da Console da Anthropic saiu da tela e foi para o runbook (`docs/runbooks/ligar-ia-em-producao.md` §0.1); na tela fica "Região de processamento: EUA". - O teste da aba recusa "desenvolvedor", "peça ao", "avise", "suporte" e nome de variável no texto.
- Login (desenho 10, VS 24.10.26): o tema comemorativo ativo vale na tela de entrada e no véu "Abrindo o seu escritório digital": cores do tema na tarja, nos topos dos painéis e no véu, fita no topo, ícones na tarja e brilho no logo no tema animado. Sem selo nas telas de entrada, como no desenho. Reaproveita o parcial e o JS do tema com o modo `bjtSemSelo`. Placeholder do Nome do escritório no Criar conta: "Ex.: BlueJus Advogados Associados". Sem migration.
- Login: o botão "Continuar com Facebook" sai do "Criar conta" até existir o app na Meta (ponto de ligação na spec `entrar-com-google.md`).
- Login: "Entrar com o Google" (cartão) e "Continuar com Google" (Criar conta) aparecem sempre; sem `GOOGLE_LOGIN_OAUTH_CLIENT_ID`/`GOOGLE_LOGIN_OAUTH_CLIENT_SECRET`, a ida `/login/google` não vai ao Google e volta à tela com o aviso "O acesso pelo Google ainda não está configurado neste ambiente. Use o e-mail." (no cartão, ou no modal com `origem=cadastro`). Com a credencial, nada muda.
- Pasta, janela "Editar dados" (desenho 02, VS 18.10.26): a Ação vira só leitura ("Ação · vem do menu Processo"), com o botão "Abrir", que fecha a janela, vai à aba Processo e abre a edição da Ação. O campo `nome_acao` saiu do formulário e o `pasta_edit` passa a ignorá-lo no servidor.
- O CPF/CNPJ do cliente principal aparece só leitura, formatado (000.000.000-00 ou 00.000.000/0000-00), com atalho "Cadastro" para a edição do cliente; sem cliente ou sem documento, texto neutro e sem atalho. Sem migration.

### Corrigido

- Pasta: a página dava erro 500 quando a pasta tinha um cliente pessoa física com o CPF vazio. A lista de clientes da janela "Editar dados" lia a razão social, que a pessoa física não tem; agora usa o nome de exibição do cliente (`nomeExibicao`). Teste `PastaClienteSemCpfTelaTest`.
- Login: o botão "Entrar com o Google" e o "Continuar com Google" do Criar conta só aparecem quando o cliente OAuth do login com o Google está configurado.
- Ponto: o lançamento manual e a edição manual de batida pelo admin (aba Ponto do colaborador) recusam data e hora acima de agora no relógio do servidor, com a mesma régua de `App\Ponto\Service\HorarioFuturoDaBatida`. O lançamento volta com o aviso; a edição reabre o formulário com o aviso no campo Hora. Nada é gravado. A hora exata de agora passa. Sem migration.
- Auditoria: o desfazer passa a seguir as regras de estado da tela, pelo novo `App\Auditoria\Service\EstadoDaTelaNoDesfazer`. Recusa, com aviso e sem mudar nada: o registro que mudou depois do log; a pasta excluída (lápide) e as filhas, a meta e a mensagem dela; a reabertura da meta que seguiu adiante; a reconclusão com data impossível; a etapa de meta concluída; a meta que ficaria concluída sem data ou aberta com data; o nome do cliente montado pela carteira; a situação e a situação do contrato da pasta. Na meta, roda com a meta travada numa transação. As regras foram extraídas das telas (`ReabrirMetaUseCase::seguiuAdiante`, `DesfazerReaberturaDaMetaUseCase::motivoParaRecusarAData`, `MontarEtapaDaMetaUseCase::podeMexerNaEtapa`, `RenomearClienteDaPastaUseCase::nomeEMontadoPelaCarteira`, `PastaSomenteLeituraListener::MENSAGEM`), que passam a chamá-las também. Sem migration.
- Auditoria: desfazer as etapas saltadas de uma meta dava erro 500; os valores voltam como etapas.

### Segurança

- Infra: imagem base fixada em `php:8.2.35-fpm` (correções de segurança do PHP; o deploy não faz `--pull` e a tag flutuante podia reusar a 8.2.34 do cache) e `session.upload_progress.enabled = Off` em `conf.d/seguranca.ini`, conforme o aviso de segurança do PHP de 23/10/2026. Sem mudança de comportamento no app.

## [2.16.0] - 2026-10-24

### Adicionado

- Pasta, aba Financeiro: os tipos "Êxito" e "Sucumbência" do "Adicionar pagamento" passam a funcionar como no desenho 02 VS 18.10.26. Pedem só o percentual (padrão 20 e 10) e gravam uma linha prevista, sem vencimento ("Honorários de êxito (N%)" / "Sucumbência estimada (N%)"), com selo azul "Previsto" e "N% sobre o total contratado · condicionado ao resultado".
- O previsto fica fora do contratado, do recebido, da barra, dos vencidos, das pendências e do relatório de pastas paradas; aparece só como "+ R$ X previsto em êxito | sucumbência" abaixo da barra e, na impressão, como "Previsto (êxito/sucumbência)". O valor é calculado na leitura (`BaseDoPercentual`) e congela ao "Marcar como recebido" ou ao "Corrigir valor".
- O card "Honorários contratuais" da faixa vira "Total contratado": soma automática, só leitura, dos lançamentos não previstos (base do percentual). A edição do valor da causa sai desta tela (segue no cartão do Processo).
- Migration `Version20261020151400`: `pasta_pagamento.tipo` (padrão 'contrato'), `percentual` e `vencimento` nulo, com CHECKs de coerência. Sem backfill: lançamentos antigos ficam como contrato.

### Alterado

- E-mails: o limite de envio passa a contar as últimas 24 horas corridas (Hostinger Business Standard/Premium, 3.000 por caixa), com teto de 2.400 no total, 1.600 para campanhas e 800 reservados aos e-mails de conta, convite e avisos, e 10 por minuto; todos os padrões são configuráveis por ambiente.
- E-mails: os enviados direto pelo sistema (cadastro, convite, senha, avisos, agendador) passam a contar no limite, registrados como "sistema".
- Master: aviso no topo quando os e-mails chegam a 80% do limite e quando as campanhas ficam pausadas pelo limite, com a hora em que voltam a enviar e o botão Dispensar.
- Pasta, Nova meta: campo obrigatório "Caixa / etapa", entre Prazo e Responsáveis (desenho 02 de 22/10, L179). Oito botões na ordem da esteira, com o nome que o escritório deu à etapa e o setor; a sugestão pelo título e pela descrição só pinta o botão e mostra a dica, sem marcar. A regra da sugestão sai do `EtapaDaPasta` por um data-attribute (fonte única). "Preencha:" cobra também a etapa, no fim.
- `tarefa_criar_para_pasta` exige `etapa` (valor do enum): ausente ou inválida responde 422; a etapa escolhida é gravada antes do PrePersist do título.
- Duplicar meta: a cópia herda a caixa / etapa da original.
- Sem migration (a coluna `tarefa.etapa` já existe).
- Agendador: o envio ao Google Drive de hora em hora (`app:sync:reconciliar`) roda sem `--tenant-id` e percorre todos os escritórios com Drive conectado; o escritório que desconecta para de enviar (decisão do dono, 24/10/2026). Sem nenhum conectado, termina com sucesso, sem aviso de falha.

### Corrigido

- Campos de formulário escuros em tela clara para quem usa o sistema operacional em modo escuro: `base.html.twig` passa a declarar `<meta name="color-scheme" content="light">` (antes "light dark"); o tema escuro do sistema segue pelo `data-bs-theme="dark"`.
- Equipe > Editar Permissões, aba Dados Pessoais: os 5 campos ganham `form-control`. Cobrança > Acordo, janela Editar: o campo do valor total negociado também.
- Ponto: batida esquecida com data e hora acima de agora no relógio do servidor (a mesma régua da gravação da batida) é recusada no lote de justificativas do admin, no pedido de esquecimento do colaborador e na aprovação desse pedido (individual e "Aprovar todos", que deixa o pedido pendente). Antes, uma batida de hoje com hora futura passava. Regra única em `App\Ponto\Service\HorarioFuturoDaBatida`. Sem migration.

## [2.15.0] - 2026-10-23

### Adicionado

- Pasta, aba Metas: "Duplicar" no menu ⋮ da meta (desenho 02, PMC-032), entre "Editar nome" e "Encaminhar via Chat I.A". A cópia nasce na hora na mesma pasta, aberta, com descrição, prazo (mesmo vencido), prioridade exata (Normal fica Normal, sem herdar a da pasta) e tipo de demanda da original e o título com " (cópia)" (até 120 caracteres); não notifica ninguém. Dos responsáveis, só vão os que a Nova meta aceitaria (vínculo ativo); se nenhum sobrar, a duplicação é recusada com "Nenhum responsável desta meta pode receber metas agora. Crie pela Nova meta." Sem XHR, recusa e sucesso respondem com aviso e volta para a aba Metas. O aviso "Meta duplicada" traz "Desfazer", que exclui a cópia. Rota nova `tarefa_duplicar` (POST, CSRF por id, mesmas guardas da criação de meta; recusada na pasta excluída). `tarefa_excluir` passa a responder JSON por XHR.
- Pasta, modal "Nova meta" (D-META): prazo e ao menos um responsável passam a ser obrigatórios, com o "*" nos rótulos e o "Criar meta" desabilitado com "Preencha: título, descrição, prazo, responsável" (só os que faltam). Aberto pelo botão "Nova meta", o prazo já vem em hoje + 7 dias. O servidor responde 422 sem prazo válido ou sem responsável do escritório. Sem migration.
- Pasta, menu ⋮ do cabeçalho: "Mover para outra carteira", como no desenho 02 VS 18.10.26. O submenu "Mover pasta N para" lista as seis carteiras (Contencioso cível, Condominial, Família e sucessões, Trabalhista, Previdenciário, Empresarial), marca a atual com "· atual" e grava pela rota `pasta_mover_carteira` (POST, CSRF, permissão de editar a pasta). O Registro ganha o cartão "Carteira: movida de "X" para "Y"." e a Timeline mostra "Carteira alterada".
- Migration `Version20261020151500`: coluna nula `pasta.carteira`. As pastas existentes ficam "Sem carteira"; nada é preenchido para trás.
- Pasta, aba Processo: "Editar ação da pasta" no ⋮ do cartão do processo principal e no ⋮ do cabeçalho da aba (decisão do dono de 23/10/2026; desenho 02: "Ação · vem do menu Processo"). Formulário no padrão da edição no cartão (P5b), com XHR; rota `pasta_acao_salvar` (POST + CSRF), `EditarAcaoDaPastaUseCase` com a guarda de EDIT na pasta (teto do cadeado incluído) e do escritório; a lápide e o cadeado em Visualizar são recusados pelos listeners. A troca escreve o cartão do sistema "Dados da pasta: ação alterada pela aba Processo" no Registro, entra no audit_log e, se o nome da pasta mudou, enfileira a renomeação no Drive. Sem migration.

### Alterado

- Contribua, desenho 08 VS 21.10.26: selo "CONVÊNIO OAB" no pacote Free, que abre o modal do convênio (8 benefícios, "Uma parceria para durar", rodapé OAB + BlueJus); etiqueta "+ Espaço" com nuvem nos pacotes pagos maiores que o atual; botões dos cartões alinhados no rodapé. Sem migration.
- Central: os avisos do Contribua mostram "Ver sugestão" no lugar de "Abrir" (campo `acao` em `/central/avisos`, nulo nos demais tipos).
- Ponto: esquecimento nunca trava a batida. O ponto aberto em outro escritório e a interjornada contada de uma saída vinda de esquecimento viram aviso na resposta da batida; o "Regularizar ponto de ontem" do cabeçalho vira aviso ao lado do "Bater ponto"; a tela do ponto lista as pendências dos últimos 30 dias, deste e dos outros escritórios da pessoa; a saída sem entrada passa com aviso; um cartão diário lembra a pendência; os avisos só vão para quem registra ou bateu ponto no escritório; a ficha do admin sinaliza o dia com registro em outro escritório, sem dizer qual. Sem migration.

## [2.14.0] - 2026-10-23

### Adicionado

- Agenda: janela que orienta a conectar o Google Agenda ao abrir a tela, para quem ainda não conectou, com "Agora não", "Sincronizar agora" (mesmo fluxo do botão do painel) e a caixa "Não mostrar esta mensagem novamente". A dispensa fica em `preferencia_usuario` (chave `agenda.google_aviso_dispensado`, por escritório e usuário), gravada por `POST /agenda/google/aviso/dispensar` com CSRF. Não abre com o servidor sem as credenciais do Google. Sem migration.
- Relatório da Central de envios: "Cancelar envio" também nas campanhas na fila, enviando e enviadas com e-mails ainda na fila (antes só em agendada e recorrente), com a pergunta "Cancelar o envio desta campanha? O que ainda está na fila não sai.".
- Dashboard: o painel abre no período Este mês; "Limpar filtros" só aparece quando o filtro muda e volta para Este mês.
- Dashboard: nova coluna "Relatório" no Adicionar coluna, com os registros de cada pessoa em Dados da pasta, Financeiro e Detalhes no período.
- Dashboard: troféu para quem concluiu mais metas no período (empate: menos vencidas), com fanfarra no máximo duas vezes por página, desligável em Sons.
- Dashboard: botão direito no nome (ou toque longo no celular) abre o cartão do colaborador: posição no período, Comentários, 1º do mês por ano e Rendimento contra a média dos outros, com recorte por mês, trimestre, semestre ou ano.
- Dashboard: a coluna Relatório mostra a seta de tendência contra o período anterior.
- Pasta, aba Financeiro: selo "Assinado" na linha de cada arquivo, entre o nome e o menu ⋮, como no desenho 02 VS 18.10.26 (L1974-1976).
- Upload de documento da pasta (Financeiro, aba Documentos e peticionar): `.p7s`/`.p7m` e PDF com assinatura digital embutida (PAdES, ICP-Brasil, gov.br: `/Type /Sig` ou `/FT /Sig` com `/ByteRange` e `/SubFilter` conhecido) nascem assinados, origem `digital` (`DetectorDeAssinaturaDigital`, lê só o começo e o fim do arquivo, sem biblioteca nova). PDF assinado que a opção "reduzir tamanho" regravou nasce sem o selo, porque a assinatura não sobrevive à compressão.
- Menu ⋮ do arquivo no Financeiro: "Marcar como assinado" (assinado à caneta e escaneado) e, na marcação manual, "Desmarcar assinatura". Assinatura digital não se desmarca pela tela. Exige editar a pasta; pasta excluída fica somente leitura.
- Migration `Version20261020151000`: `pasta_documento.assinado_em`, `assinatura_origem` ('digital' ou 'manual') e `assinado_por_id` (FK user, ON DELETE SET NULL), todas nulas.
- Comando `app:pasta:detectar-assinatura-antigos` para os documentos que já existiam: sem `--aplicar` só lista e conta por escritório; com `--aplicar` grava a origem `digital`. Idempotente (pula o já marcado, digital ou manual, e nunca sobrescreve a marca manual), em lotes, lendo pelo armazenamento; arquivo ausente ou ilegível conta como erro e segue. Rodar uma vez depois da publicação, primeiro a simulação e depois `--aplicar` (DEPLOY.md, passo do dono).
- Gênero obrigatório (Feminino ou Masculino) na criação da conta: cadastro da tela de entrada, aceite de convite do escritório e da plataforma sem conta e convite do Trabalho Externo. O perfil nasce com o gênero, sem migration.
- Janela "Como devemos tratar você?" no layout para quem está logado sem gênero preenchido (sem perfil, nulo ou o legado `nao_informado`); Salvar grava no próprio perfil (`POST /perfil/genero`, CSRF) e o X fecha só na sessão (`POST /perfil/genero/fechar`).
- "Prefiro não informar" saiu das opções em todo lugar, inclusive no Meu Perfil; o valor `nao_informado` fica no enum como legado e conta como não preenchido (decisão do dono de 23/10).
- Esteira de Minhas Metas: avisado com OAB no cadastro e gênero declarado aparece como "Dra. Nome" ou "Dr. Nome" (desenho 04, `trat()`), sem adivinhar o gênero pelo nome.
- Menu da nota técnica do processo (aba Processo e Push Processual da pasta): novo item "Encaminhar via Chat I.A", depois de "Copiar texto", que abre o despacho da Central com a nota como item (tipo `nota_tecnica`, relido no servidor preso à pasta e ao escritório). Só com a Central disponível e fora da pasta excluída.

### Alterado

- Editar e excluir sem prazo para Master e usuário primário (spec `docs/specs/edicao-sem-prazo-master-primario.md`): - Nos 8 pontos com prazo (registro e mensagem da pasta, observações dos Detalhes e do Financeiro, nota técnica, exclusão da meta, anotação e desfazer qualificação da cobrança, apagar mensagem do Trabalho Externo), o Master edita e exclui qualquer conteúdo a qualquer momento; o primário também, quando a opção do escritório está ligada (padrão). Os demais seguem o prazo de sempre. - Opção na página do perfil "Usuário Primário" em Perfis: "Usuário primário pode editar e excluir qualquer registro sem limite de tempo". Só um primário altera. - Selo dourado "EXCLUSIVO DO MASTER" ou "EXCLUSIVO DO PRIMÁRIO" ao passar o mouse no botão liberado por esse poder. - Despacho da meta com código continua imutável para todos. Meta com despacho registrado só é excluída pelo Master ou primário, com confirmação explícita. - Toda edição ou exclusão feita por esse poder fica na auditoria. - Na página da meta saiu o "(editado)".
- Migration `Version20261020150600`: tabela `escritorio_configuracao_edicao`.
- Idioma do sistema: o seletor (menu do usuário e Meu Perfil) lista só Português (Brasil), Inglês e Espanhol (`Idioma::oferecidos()`); os outros sete saem da lista, sem apagar caso do enum nem catálogo. Só o português está liberado: inglês e espanhol seguem "em breve" e o `POST /perfil/idioma` continua recusando tudo que não é `pt-BR` (422). Quem tinha outro idioma gravado no perfil cai em português, sem erro. Sem migration.
- Termos de Uso (`/termos/aceitar`, GET e POST) e Política de Privacidade (página e PDF) fixam o locale `pt_BR` na rota, e o `IdiomaDaRequisicaoListener` respeita: o aceite e a ciência ficam amarrados ao texto em português, qualquer que seja o idioma da pessoa.
- Pasta, "Editar dados": a janela do desenho 02 (VS 18.10.26) no lugar do modal do Bootstrap. Sobreposição e caixa próprias, X, Fechar, clique no fundo e Esc fecham, foco no número com o texto selecionado ao abrir. Campos, regras e o POST para `pasta_edit` não mudam. Ação só leitura e CPF/CNPJ seguem com o dono (matriz PZ-MOD-N05 e PZ-MOD-16).
- Excluir pasta passa a mandá-la sempre para a lixeira (lápide restaurável), inclusive a última da sequência, que antes era apagada de verdade com os arquivos; o número da pasta excluída continua ocupado.
- Confirmação e aviso da exclusão com os textos do desenho 02 Expedientes, sem o prazo (decisão do dono em 23/10): "Essa ação vai para a lixeira e fica registrada no histórico." e "Pasta {n} enviada para a lixeira (restaurável a qualquer momento)".
- Sai o caminho de remoção definitiva do ExcluirPastaUseCase (ResultadoExclusaoPasta, NumeracaoDePasta::existeNumeroMaiorQue, PastaDocumentoRepository::listarParaRemocaoDaPasta). Sem purga (decisão do dono em 23/10): a pasta fica na lixeira até ser restaurada e o espaço dos arquivos dela continua contando no armazenamento.
- As varreduras periódicas (push dos lembretes a cada minuto, Google Agenda a cada 5 minutos, automações do Comercial a cada 15 minutos e expansor de campanhas a cada minuto) passam a ser disparadas pelo Symfony Scheduler, no worker de produção, em vez de se reagendarem sozinhas. Uma volta que falha não interrompe mais a varredura.
- Saem os comandos `app:agenda:push-varredura`, `app:agenda:google-varredura` e `app:comercial:varredura`: não é mais preciso semear nem religar as varreduras.
- Uma campanha confirmada começa a sair na volta do minuto seguinte do expansor.
- A importação dos índices monetários do BCB (INPC, IPCA e taxa legal) passa a rodar sozinha todo dia 11, à 1h de Brasília, pelo agendador. O resumo diário e a cobrança do checklist seguem desligados.
- As tarefas agendadas do sistema que estavam no crontab real da VPS (purga, DJEN, resumo semanal aos clientes, relatórios mensais de pastas e envio ao Drive) saem do crontab do host e passam ao Symfony Scheduler, no contêiner `jusprime_scheduler_prod`, com horários em Brasília, trava e estado no banco (migration `Version20261023150800`).
- O resumo diário, a cobrança do checklist e a importação de índices monetários, que nunca rodaram em produção, ficam desligados até decisão do dono.
- Falha de tarefa agendada gera erro no log e, com `AGENDADOR_ALERTA_EMAIL` preenchida, um e-mail de aviso.
- Falha de tarefa agendada aparece num aviso vermelho no topo da tela para o Master e para quem tem o e-mail de alerta, com o botão Dispensar, e fica listada na Central do Master.
- A foto diária do Dashboard passa a ser agendada (23h55), o que liga as tendências de Vencidas e Prazos.
- O deploy automático guarda e devolve também a imagem do agendador na volta.
- Se o crontab do host ainda tiver as tarefas do sistema, o deploy publica a versão sem ligar o agendador e avisa, para nada rodar duas vezes.
- Trabalho Externo, modal "Equipe e privacidade": a 6ª chave da Equipe, "Publicar vagas e analisar currículos" (`equipe.talentos`), como no desenho VS 18.10.26. O backend já respeitava a permissão (nasce ligada); faltava a chave na tela. Sem migration.

### Corrigido

- Ponto: o "Aprovar todos" do lote de justificativas passa a gravar a batida dos pedidos de esquecimento de registro, igual à aprovação individual. A gravação saiu do `TenantController` para `App\Ponto\UseCase\RegistrarBatidaDoEsquecimentoUseCase`, chamado pelos dois caminhos, com guarda de escritório. As outras justificativas seguem só abonadas. Sem migration.
- Ponto: a justificativa em lote lançada pelo administrador aceita de novo a data de hoje, que era ignorada como se fosse futura.
- Painel do Master: os itens "Exclusivo do Master" do menu do usuário passam a abrir a aba e a seção certas também quando o painel já está aberto (a âncora é relida no hashchange).
- Convites: as telas de quem gerencia convites (escritório e plataforma) e as listas do convidado logado deixam de levar o código do link do convite; revogar, reenviar, aceitar e recusar passam a usar o número do convite (achados de auditoria interna).
- Convites: quem gerencia convites só vê e mexe no convite de perfil que ele próprio poderia atribuir; convite de outro escritório ou fora do alcance responde 404.
- Convites: o e-mail do convite é validado na criação (mesma regra do cadastro) e a confirmação de reenviar e revogar sai do JavaScript da página.
- Convites: o banco guarda só o hash do código do link do convite; os links já enviados continuam valendo (achado de auditoria interna).
- Convites: reenviar um convite gera um link novo, e o link anterior deixa de valer.
- Auditoria: o código do link do convite não entra mais no registro de auditoria, e o que já estava gravado foi apagado.
- Cadastro: criar conta com um e-mail que já tem conta dá a mesma resposta do e-mail novo; a dona da conta recebe um e-mail avisando que já tem conta, com o caminho do "Esqueci a senha" (achado de auditoria interna).

### Segurança

- Auditoria: desfazer uma alteração de meta ou de pasta passa a exigir a mesma regra da tela que faria a alteração; a resposta da meta e a notificação deixam de ser desfeitas por aqui.
- A jornada pessoal e a chave "Registra ponto eletrônico" passam a valer por escritório, sem choque de horário entre escritórios (achado de auditoria interna F8/F11).
- Ponto eletrônico: correções de segurança no nome da sede, na planilha da folha e no desfazer da auditoria.
- Conta com pedido de exclusão não acessa as telas do escritório pelo endereço direto; o botão Sair passa a exigir a confirmação de segurança da sessão.

## [2.13.0] - 2026-10-22

### Adicionado

- Aprendizado das Metas, Fase 4 do desenho de 22/10 (spec `docs/specs/minhas-metas-esteira-2210.md`, 1.1 itens 1 e 2, C2 e D4): - **Despacho:** com o campo vazio, a página da meta sugere as 3 frases que a pessoa mais usa naquela etapa (filtradas pela natureza marcada), já marca a natureza preferida e troca o prazo padrão pelo prazo usual dela (mínimo de 2 despachos). - **Passagem de etapa:** o modal da meta mostra "Você costuma pedir:" com as 5 pendências mais frequentes da pessoa para a etapa destino. - **Meu Perfil:** chave "Sugestões a partir dos meus despachos" (ligada por padrão) e "Apagar o que foi aprendido". Desligada, nada é gravado nem sugerido. - O aprendizado fica no servidor, por pessoa e escritório, e nunca é compartilhado com colegas.
- Migration `Version20261020150400`: tabelas `tarefa_aprendizado_despacho` e `tarefa_aprendizado_pendencia`.
- Página da meta: bloco "Despacho" do desenho de 22/10 (spec `docs/specs/minhas-metas-esteira-2210.md`, Fase 2a). Natureza do despacho (Para ciência, Para providência, Para manifestação, Para conferência, Cumpra-se), prazo de cumprimento com padrão de 5 dias úteis pela regra do escritório (feriados nacionais, da UF e recesso) e "N dias úteis" ao lado, contador "N / 5.000" (limite conferido também no servidor), Ctrl+Enter e os botões "Despachar" e "Enviar para revisão". Título "Meta #N" com o número da meta no escritório.
- Linha do tempo: cada despacho como "DESPACHO N · natureza", com "Cumprir até", ciência automática ("Ciente · Fulano, data") quando o responsável ou o criador abre a meta, "Certificar cumprimento" (`tarefa_mensagem_certificar`) e a linha de registro "Registrado por NOME (Cargo) em DD/MM/AAAA às HH:MM · Cód. XXXX.XXXX" (decisão D1, nome e cargo do momento do despacho). Despacho registrado não pode ser editado.
- Conferência do código em `/tarefas/registro/{codigo}` (`tarefa_registro_validar`): só para quem é do mesmo escritório e está logado; mostra meta, autor, data e natureza, sem o texto.
- Página da meta alinhada ao desenho 04B: seta de voltar e trilha "Expediente / Pasta X / Meta", faixa "Aguardando despacho de" / "Aguardando revisão de" com os dias, painel de situação (Pendente, Aguardando revisão, Atrasada · N dia(s), Concluída) com "Etapa i/n · Nome", bloco "Detalhes da meta" (prazo com "Alterar", criada em, despachante), "Pasta: X · cliente", "DEMANDA" e a linha do tempo num formato único ("DESPACHO N", "MAIS RECENTE"). "Enviar para revisão" sem texto grava "Meta enviada para revisão do autor.". Despachar só com anexo e Cmd+Enter.
- Saem da página da meta "Excluir meta" e "Voltar à Pasta" (decisão do dono, o desenho não tem); excluir continua na aba Metas da pasta.
- "Precisa de atenção" em Minhas Metas abre a pasta no Expediente e deixa de fora metas de pasta excluída.
- `DiasUteisDoEscritorio` ganhou `somarUteis`, `uteisEntre` e `naoUteisEntre`.
- Migration `Version20261020150100`: colunas novas em `tarefa_mensagem` (natureza, prazo de cumprimento, ciência, certidão, código único por escritório e quem registrou).
- Página da meta, Fase 2b do desenho de 22/10 (spec `docs/specs/minhas-metas-esteira-2210.md`, seção 3.2 L9 e L10 e C3/C4): - **@menção no despacho:** mesmo mecanismo da pasta, com aviso na Central para quem é marcado e "quem → para" na linha do tempo. O placeholder volta a ser "Escreva o despacho. Digite @ para marcar alguém da equipe.". - **Anexo do despacho:** vira documento da pasta, pela regra de chaves, com a origem "Despacho · Meta #N", e aparece na linha do tempo como "nome · juntado à pasta". Os anexos antigos continuam como estavam. - **Extrato de tramitação:** o botão "Extrato" abre a tramitação para imprimir ou salvar em PDF pelo navegador, com a DEMANDA e cada despacho com natureza, quem → para, Cumprir até, Ciente e a certidão. - **Lembrar:** o botão na faixa "Aguardando" avisa na Central quem está com a meta (o autor, quando a meta está em revisão), no máximo 1 vez por hora por pessoa, e grava "Lembrete enviado para ..." no histórico. Tipo de aviso novo `tarefa_lembrete`.
- Sem migration.
- Passagem de etapa da pasta, Fase 3 do desenho de 22/10 (spec `docs/specs/minhas-metas-esteira-2210.md`, seção 3.2 L11 a L15): - **Faixa ETAPA DA PASTA** no topo da página da meta, com as etapas feitas, a atual, a próxima e as saltadas. - **Concluir e passar adiante:** botão "Concluir etapa" no cartão de Minhas Metas e "Concluir e passar para X" na lateral da meta. O modal escolhe a próxima etapa (com salto ou volta, na página da meta), o tipo de demanda, o responsável, o prazo (2 dias úteis) e as pendências. Conclui a meta, cria a da etapa seguinte, grava o histórico com código de registro e avisa o responsável novo e os avisados da caixa. - **Devolver para X** na lateral, para o responsável, com os motivos fixos do desenho. Em revisão, o despacho de quem criou a meta a devolve para pendente. - Concluir uma meta (inclusive na aba Metas da pasta) passa a ser só do responsável ou de quem criou.
- Migration `Version20261020150200`: `tarefa.etapas_saltadas` e `tarefa_mensagem.destinatario_id`.

### Alterado

- Minhas Metas e a página da meta ficam iguais aos desenhos 04 e 04B de 22/10, com os componentes do desenho no lugar dos do Bootstrap/AdminLTE (spec `docs/specs/minhas-metas-esteira-2210.md`, "Estado da frente"): - **Página da meta:** moldura centralizada com a lateral em coluna própria, título, trilha, faixa do DESPACHO no mesmo cartão, traço da linha do tempo, Acompanhar e as janelas de responsáveis, prazo e certidão no estilo do desenho. - **Minhas Metas:** KPIs refeitos (sem o ícone do canto, decisão do dono), cartões separados sobre fundo cinza, pílulas, barra de filtros, trilho, janela "Configurar caixa" e aviso de sucesso embaixo, que some em 3s. "Limpar filtros" também limpa a etapa da esteira. - **Saem, por decisão do dono (o que o desenho não tem):** traço vermelho do título, migalha, modo lista, menu ⋮ do cartão, selo "Nº", número da meta na pasta (vira a posição no grupo), contador de comentários, bloco "Pessoas" e o lápis de editar mensagem antiga na página da meta ("(editado)" continua). "Editar nome" e "Encaminhar via Chat I.A" seguem no ⋮ da aba Metas da pasta. - Avisos de erro continuam na tela até a pessoa fechar.
- Sem migration.
- Trabalho Externo: o Convidado de uma demanda cujo escritório está fora do ar (suspenso pelo Master ou excluído e em quarentena) só lê. Não manda mensagem, não registra andamento nem checklist, não envia documento, não apaga mensagem e não usa os botões de execução. Ver a demanda, o chat e o histórico, baixar documento e marcar como lida continuam. A tela mostra "Esta demanda está pausada. Fale com a Central." no lugar dos botões, sem o nome nem a situação do escritório. A Central segue agindo (spec `docs/specs/te-convidado-escritorio-fora-do-ar.md`).
- O link do convite de demanda de escritório fora do ar responde como o convite vencido ("Convite indisponível"), sem formulário: nem aceitar logado nem criar a conta gravam o aceite.
- Regra num lugar só: `App\Tenant\Service\SituacaoDaConta::foraDoAr`, consultada pelo `LocalizadorDeDemanda`, que marca o contexto do Convidado como só leitura. Sem migration.
- Vagas: a vaga aberta de escritório fora do ar sai da lista e do detalhe de quem é de fora, do link público de vagas e do e-mail da campanha, e recusa candidatura ("Vaga indisponível"). A pendente desse escritório sai da fila de aprovação do Master, e aprovar, reabrir ou ofertar de novo é recusado. Quem já se candidatou continua abrindo a vaga por "Minhas candidaturas".
- Avisos e entrada: o escritório fora do ar não recebe os avisos do Trabalho Externo, e quem tem vínculo com escritório fora do ar não é mandado direto ao Trabalho Externo depois do login: passa pela seleção de escritório e vê o aviso da conta.
- A janela "Vincular processo" (e "Vincular apensado"), dentro da pasta, ficou igual ao desenho 02 de 18/10: janela própria no lugar do modal do Bootstrap, busca de processo com a lista do desenho no lugar do Select2 (abre com os 8 primeiros do escritório, filtra enquanto se digita, aceita setas, Enter e Esc e mostra a origem de cada processo: "Pasta N", "Apensado · pasta N" ou "Push processual", e "Outra pasta" quando o usuário não pode ver a pasta), máscaras do número CNJ e de CPF/CNPJ, tribunal detectado enquanto se digita pela mesma tabela que o servidor grava, "Buscando…" no próprio botão "Buscar no CNJ", validação "Preencha: …" no clique que volta para a aba Informações, movimentação nova no topo, lixeira na própria linha e o aviso de sucesso "Processo vinculado". O aviso do rodapé da pasta ganhou a entrada animada do desenho.

### Corrigido

- Painel de presença do cabeçalho (a bolinha ao lado do avatar, "N on-line"): a lista mostrava só as iniciais, mesmo para quem tem foto, inclusive o próprio usuário. O `/central/equipe` já mandava a URL da foto (a mesma `app_profile_foto_serve` do avatar do topo), mas o `presenca-cabecalho.js` descartava o campo ao guardar a equipe. Agora a lista mostra a foto do perfil e deixa as iniciais só para quem não tem foto; a bolinha de status continua sobre o avatar. A cópia da equipe guardada na sessão do navegador mudou de chave, para não reaproveitar a antiga sem foto. A lista continua sendo só a equipe ativa do escritório.
- Trabalho Externo: o Convidado de uma demanda cujo escritório foi excluído (em quarentena) perde também a leitura, como o dono decidiu em 22/10. A demanda responde 404 para ele, inclusive no download e no marcar como lida, e some do painel dele. No escritório suspenso nada muda: ele segue só lendo. A Central continua agindo, e o acesso volta se o escritório for reativado.

## [2.12.0] - 2026-10-22

### Adicionado

- Google Agenda: as datas do sistema que a Agenda mostra (feriados nacionais e estaduais, pontos facultativos, recesso forense, datas dos tribunais e eleições, comemorativas, feriados do escritório, datas acrescentadas e aniversários da equipe) vão também à agenda do escritório no Google, como dia inteiro e sem ocupar horário, com os ajustes do escritório (oculta não vai, renomeada vai com o nome novo). Lá são só leitura. Tabela nova `agenda_google_data`.
- Comercial (F4): o bloco "Datas comemorativas" aparece na seção Comercial do Painel do Master, logo depois das Automações, como no desenho 05 de 21/10. São 17 datas nacionais (Ano Novo, Carnaval, Dia da Mulher, Páscoa, Tiradentes, Dia do Trabalho, Dia das Mães, Namorados, Dia dos Pais, Dia do Advogado, Independência, Dia do Cliente, Dia das Crianças, Finados, Consciência Negra, Natal e Réveillon), em ordem da próxima data, cada uma com o interruptor, o dia, "em N dias · envio dd/mm às 9h" (laranja a 7 dias ou menos), a antecedência (No dia, 1 dia antes, 3 dias antes), o "Para quem" (Todos, Primários, Base de contatos) e o "Ver mensagem", que abre o modelo da data na Central de envios. Os 17 modelos também entram na grade de modelos, para duplicar. Todas nascem ligadas, no dia, para Todos. No dia do envio, a partir das 9h, a varredura cria uma campanha única da data (uma por ano), que sai pelo mesmo caminho das campanhas (vazão, teto diário, descadastro, Relatório e Cancelar). Com o envio de campanhas desligado na instalação (o padrão), nada sai e a tela avisa. Rotas novas `GET /master/comercial/datas` e `POST /master/comercial/datas/{chave}`, só para o Master. Migration `Version20261020149800` (tabela `comercial_data_comemorativa`, semeada com as 17).
- Comercial (F3h): a Central de envios aparece também na seção "Indicações do BlueJus" do Painel do Master, em modo venda, como no desenho 05 de 21/10: sem o seletor de modelo (sai sempre o Convite, editável), com os passos 1 PARA QUEM e 2 MENSAGEM, os públicos Novos contatos (base), Importar lista (CSV) e Individual em 3 colunas e o filtro só com a busca e o Estado. O botão "Cadastrar e-mail" manda a cada endereço o pedido de confirmação dupla da Base de contatos (o contato só entra quando confirmar) e diz quantos pedidos saíram, quantos já existiam e quantos foram barrados. O servidor recusa, no modo venda, público, modelo e filtro que a tela não mostra. Rota nova `POST /master/comercial/contatos`, só para o Master. A seção Comercial continua igual.
- Central de envios, modo simples (decisão do dono 21/10, F3i (a); spec comercial-e-emails §12; dc 05 L274, L596, L659): "Adicionar imagem" / "Trocar imagem" e "Remover". O navegador reduz a 1080 px em JPEG, como o desenho; o servidor (`POST /master/comercial/imagens`, só o Master, CSRF) aceita só JPG ou PNG pelo conteúdo, até 1 MB e 4000 px, e regrava sem EXIF.
- A imagem fica no BlueJus (tabela `comercial_imagem`, migration `Version20261020149700`, categoria `COMERCIAL_IMAGEM`) e o e-mail a busca em `GET /e/i/{token}.{jpg|png}`, público, sem sessão, com `nosniff` e `noindex`. A mensagem guarda só o token; URL e `data:` são recusados.
- Validade: 30 dias sem uso; 1 ano a partir de cada envio (inclusive cada execução da recorrente) ou de cada modelo salvo. O `app:purgar-dados-expirados` apaga a linha e, depois do COMMIT, o arquivo.
- nginx de produção: `location ^~ /e/` manda as rotas dos e-mails (pixel `.gif`, imagem, clique, confirmação) ao PHP antes do regex de imagens estáticas, que respondia 404. Um teste guarda a ordem.
- Comercial do Master, F3g (tela): a chave "Confirmação de leitura" na barra de envio, entre os ícones e o escudo de LGPD, como no desenho 05. Com o rastreio global desligado (até a Política de Privacidade tratar dele), aparece desligada, sem clique e com a explicação; liberada, começa ligada e a escolha vai no "Enviar" da própria Central (seção Comercial ou modo venda das Indicações).
- Modo venda da seção Indicações: o botão "Descadastrados (N)" também no cabeçalho da Central; a lista (a mesma da seção Comercial) abre logo acima da Central de onde veio o clique.
- Comercial (F3e): o Relatório da Central de envios ganha as marcas de cada Master, como no desenho 05 de 21/10. Abas "Com estrela" e "Arquivadas" com a contagem; a estrela em cada linha (marca e desmarca sem abrir a campanha); com campanhas selecionadas, "Arquivar" (ou "Desarquivar"), "Estrela" e a lixeira "Remover do relatório" (só esconde para quem removeu, nada é apagado). O botão direito na linha abre o menu: Abrir campanha, Duplicar como nova, Reenviar a quem não leu (por enquanto só avisa), Encaminhar para um e-mail (desabilitado, aguardando decisão), estrela, arquivo, Exportar destinatários (CSV) e Excluir do relatório. O visualizador ganha "Reenviar a quem não leu" e "Exportar destinatários": o CSV vem do servidor com todos os destinatários (sem os endereços anonimizados), protegido contra fórmulas de planilha, e cada exportação fica registrada na auditoria. Rotas `POST /master/comercial/relatorio/marcas` e `GET /master/comercial/campanhas/{id}/destinatarios.csv`, só para o Master; tabela nova `comercial_campanha_marca`.
- Comercial: o Relatório da Central de envios (abas, busca, marcas, menu do botão direito, visualizador e CSV) aparece também na seção "Indicações do BlueJus" do /master, abaixo da Central, como no desenho 05 de 21/10. É a mesma lista nas duas seções; marcar, arquivar ou cancelar numa atualiza a outra, e o "Duplicar" preenche o editor da mesma seção.
- Idioma do sistema: os textos do Relatório da Central de envios passam ao catálogo de tradução (bloco `comercial_relatorio`, com o catálogo do JS). Nenhuma mudança visível.
- Comercial do Master (F3f): o ícone de teste abre o modal "Enviar e-mail de teste" do desenho, com o destino travado no e-mail do Master; o teste chega com [TESTE] no assunto e fica gravado como uma linha "Teste" no Relatório, contando no KPI Campanhas.
- Central de envios (decisão do dono 21/10, F3.3 (a), spec comercial-e-emails §11): com o modelo `vagas` ("Ofertas · vagas abertas"), o público "Base de contatos" soma os confirmados de `comercial_campanhas` e de `vagas_alerta`, sem repetidos (quem está nas duas sai por `comercial_campanhas`). Os outros modelos, inclusive as cópias `cu<id>`, continuam só com `comercial_campanhas`.
- Cada destino leva a lista pela qual entrou: coluna `lista` em `comercial_campanha_destino` (migration `Version20261020149600`, padrão `comercial_campanhas`). Ela decide o link de descadastro, o List-Unsubscribe e a checagem do Carteiro. No modelo `vagas`, quem saiu de qualquer uma das duas listas fica de fora.
- Âncora no servidor: o modelo `vagas` só é aceito no modo simples, com o botão para as vagas. A trava vale na confirmação, no envio de teste e na execução (uma campanha antiga sem a âncora não alcança a lista de vagas).
- A contagem recebe o modelo; a tela reconta ao trocar de modelo.
- Número da meta no escritório, o "Nº 0001" do desenho 02: selo depois do título na aba Metas da pasta, no cartão de Minhas Metas e no detalhe da meta, com a dica "Meta N desta pasta · nº X na sequência do escritório". A sequência é por escritório (nunca o id) e nunca reaproveita número: a meta excluída não o devolve.
- Toda meta nova ganha o número ao nascer (`GravarMetaNovaUseCase`, contador `tarefa_numeracao` sob a trava `pg_advisory_xact_lock(4717, escritório)`), inclusive as criadas pelo "Criar tarefa" do Push e do drawer da IA, que usam o mesmo modal.
- Migration `Version20261020148700`, só estrutura: coluna `tarefa.numero` (nula), índice único `(tenant_id, numero)` e a tabela `tarefa_numeracao`. As metas antigas ficam sem número, e sem selo, até o comando `app:tarefa:numerar-metas` rodar uma vez depois da publicação (DEPLOY.md); ele numera por escritório, em ordem de criação, aceita `--dry-run` e `--escritorio=ID`, e rodar de novo não muda nada.
- Minhas Metas: "Esteira da pasta" do desenho de 22/10 (spec `docs/specs/minhas-metas-esteira-2210.md`, Fase 1). Oito caixas (Comercial a Encerramento) com as metas abertas e atrasadas de todo o escritório, o selo GARGALO na caixa com mais atrasadas e, ao clicar numa caixa, a lista das metas daquela etapa de toda a equipe (aba Todas, filtro `etapa`). Abaixo, o divisor "Suas metas · Individual" antes dos números pessoais.
- Cada meta ganhou a etapa da pasta (`tarefa.etapa`) e o tipo de demanda (`tarefa.tipo_de_demanda`, judicial por padrão; consultoria pula Documentação e Acompanhamento). Meta nova sem etapa recebe a deduzida pelo título. O cartão mostra "i/T · Etapa" e "próximo: Etapa · Setor".
- Modal "Configurar caixa" (⋮, clique direito ou duplo clique no "CAIXA N"): nome da caixa, nome da etapa e quem é avisado quando chega demanda (@ com a equipe ativa). Só o usuário primário e quem administra perfis configuram (decisão D2). O aviso em si sai na passagem de etapa (Fase 3); nesta fase a caixa só guarda quem será avisado. Rotas `tarefa_minhas_caixa_salvar` e `tarefa_minhas_caixa_restaurar` (POST com CSRF), desligadas junto com a tela Minhas Metas pelo Master.
- Migration `Version20261020149900`: colunas `etapa` (preenchida nas metas existentes pela regra do título) e `tipo_de_demanda` em `tarefa`; tabelas `tarefa_caixa_esteira` e `tarefa_caixa_esteira_avisado`.
- Nova Pasta (desenho 03, L276): quando as pastas com o nome de cliente digitado apontam para um cadastro só (o cliente principal), `POST /pasta/nova` liga a nova pasta a esse cadastro (`CriarPastaDTO::vincularAoCadastroDoMesmoNome`, `PastaRepository::cadastroUnicoPorNomeDeCliente`). Nome sem cadastro, homônimos com cadastros diferentes e cadastro de outro escritório não ligam nada. Acervo, Drive e cobrança continuam sem vínculo por nome.
- `GET /expediente/nova-pasta/sugestoes` devolve `cadastro` em cada cliente; o aviso da Nova Pasta só mostra "A nova pasta será vinculada ao mesmo cadastro." quando é verdade.
- Prazo calculado do Push: quando a publicação do DJEN traz "no prazo de N dias", a pasta ganha o prazo contado a partir da publicação (dias úteis com feriados da UF e recesso), marcado "prazo calculado, confira". Quando a parte parece Fazenda, MP ou Defensoria, o aviso lembra que pode ser prazo em dobro. O prazo pode ser marcado como cumprido. Os filtros "Expediente com prazo", "Prazo findou" e "Audiência" passam a contar esses prazos, e a publicação do juízo não conta como resposta do escritório.
- Trabalho Externo: campanha por e-mail do Master (spec §4.10, desenho 06). Monta, mostra e exporta; não envia. Modal "Campanha por e-mail · Master" aberto pelo menu ⋮ ("Campanha por e-mail…"), pelo endereço `#camp=1` e pelo clique no KPI ALERTAS POR E-MAIL do painel (o `ir` passa a ser `{acao: "campanha"}`).
- Estado de hoje: a campanha sai com 0 destinatários. As três fontes estão desligadas até o dono decidir, numa regra só (`DestinatariosDaCampanha`): currículos (`CURRICULOS_LIBERADOS = false`, o aceite do currículo não cobre e-mail de campanha), inscritos nos alertas (entram só com o e-mail confirmado, que depende da 5d) e e-mails dos ofertantes no público Escritórios (`ESCRITORIOS_LIBERADOS = false`, botão desabilitado com a dica "A confirmar"). O modal diz quantos ficam de fora e por quê. O modal, a prévia e o HTML funcionam; o CSV responde "Sem destinatários".
- Regra quando liberada: currículos com o aceite LGPD nos filtros de UF e área, nunca de conta desativada; inscritos nos alertas nos dois públicos, como no desenho; sem e-mail repetido; ponto de troca do descadastro da 0d marcado no código.
- `GET /trabalho-externo/api/campanha` (`trabalho_externo_campanha`, `?pub=cand|esc&uf=&area=&assunto=`): públicos, filtros, assunto padrão, número de destinatários, quem fica de fora e por quê, vagas abertas no e-mail, resumo e a prévia do HTML com o link da página pública geral (não grava nada).
- `POST /trabalho-externo/campanha/destinatarios.csv` (`trabalho_externo_campanha_csv`, CSRF, filtros no corpo JSON): E-mail, Nome, Origem e UF, no formato das outras planilhas (BOM, `;`, aspas, proteção contra fórmula). Lista vazia: 404 em JSON com o toast "Sem destinatários".
- `POST /trabalho-externo/campanha/email.html` (`trabalho_externo_campanha_html`, CSRF, anexo `email-campanha-bluejus.html`) e `POST /trabalho-externo/api/campanha/registro` (`trabalho_externo_campanha_registro`, `{acao: "copiar"}`, CSRF, devolve o HTML para a tela copiar): o e-mail do desenho (tabelas e estilos inline, gerado por Twig, texto escapado) com um link de vagas próprio com as vagas abertas nos filtros e o marcador `{{descadastrar}}` no rodapé para a ferramenta de envio trocar.
- Só o Master de verdade: Equipe, externo e prévia `?como=` recebem 403 em JSON. Cada exportação (CSV, baixar e copiar o HTML) fica no log de auditoria (canal `audit`) com quem, quando, público, filtros e quantidade, nunca a lista. Sem migration.
- O download da lista de alertas por e-mail (§4.9) também passa a registrar no canal `audit`: no canal padrão, a produção descartava o registro.
- O item "Campanha por e-mail" do menu do Master (e da aba Master do Meu Perfil) deixa de abrir "em preparação" e leva ao modal da campanha no Trabalho Externo (`#camp=1`, desenho 06 l.1078).
- Trabalho Externo: Painel do banco de talentos, só do Master (F3b-1, spec §4.9). `GET /trabalho-externo/api/curriculos/painel` (`trabalho_externo_curriculos_painel`) devolve os 8 KPIs do desenho 06 (rótulos, ícones, cores, subtítulos e cliques), os 6 gráficos de barras (top 8, com o filtro de cada clique), as contagens por mês do crescimento (currículos, candidaturas e voluntários) e o número de inscritos. A Equipe, o externo e a prévia `?como=` recebem 403.
- Correções da §4.9: "ativos" (sem arquivados) é a base de todos os KPIs e barras de currículo; COM OAB conta e filtra advogado(a) e estagiário(a) com OAB (filtro `oab`, aceito também no CSV da lista); VOLUNTÁRIOS mostra "0 termo(s) aceito(s) · 0 aguardando" até o Termo de Voluntariado; a média de aceite das ofertas é a mesma do chip do banner.
- `GET /trabalho-externo/curriculos/alertas.csv` (`trabalho_externo_alertas_csv`, só Master): `alertas-vagas-bluejus.csv` com E-mail, UF, Áreas, Inscrito em e Origem, no formato das outras planilhas (BOM, `;`, aspas e proteção contra fórmula). Sem inscritos, 404 em JSON com o texto do toast "Ainda sem inscritos".
- Contadores anônimos da página pública, por dia (horário de Brasília) e por link: cada GET de `/vagas-juridicas/{token}` válido soma uma visita; `POST /vagas-juridicas/cta` (`vagas_publicas_cta`, 204, sem sessão nem CSRF, limitador `vagas_cta` de 30 por minuto por IP) soma um clique em "Criar conta". Robôs conhecidos e pedidos sem User-Agent não contam. Todo link de cadastro da página leva `data-url-cta`.
- Migration `Version20261019235900`: tabela `trabalho_externo_metrica_publica` (dia, link opcional com SET NULL, visitas, cliques; único por dia e `chave_do_link`), somada com `INSERT ... ON CONFLICT DO UPDATE`.

### Alterado

- Expediente: o menu "Colunas da tabela" guarda o ajuste de cada usuário no servidor, por escritório (`preferencia_usuario`, chave `expediente.colunas`, rota POST `/expediente/colunas`), traz uma vez o ajuste local da própria pessoa e deixa de ler a chave local sem usuário.
- Idioma do sistema: textos da aba Financeiro da pasta (contrato, pró-bono, honorários, relatório financeiro, arquivos e pagamentos, com as mensagens dos scripts da aba) no catálogo de tradução em português. Nenhuma mudança visível.
- Idioma do sistema: textos do Kanban (lista de murais, mural, detalhe do card e comentários, com as mensagens dos scripts) e do detalhe da meta no catálogo de tradução em português. Nenhuma mudança visível.
- Lembrete de confirmação (`email/comercial/automacao/lembrete_confirmacao.html.twig`) e modelo "validar" da Central de envios: o botão passa a "Confirmar e criar minha senha" e o prazo a "O link vale por 7 dias.", porque o link agora abre "Crie sua senha" e vale 7 dias (decisão (a) do dono, frente cadastro-senha-no-link). Um teste amarra o texto a `ConfirmacaoEmail::VALIDADE`.
- Minhas Metas segue o desenho 04 (decisão do dono, 21/10): grupos na ordem Atrasadas, Vencem em 7 dias, Aguardando revisão, No prazo, Sem prazo e Concluídas, cada um com a cor do desenho, sem nota; Concluídas é um grupo aberto (o corte de 30 dias continua). Rótulos de grupo e pílulas de status vêm do catálogo (`metas.grupos.*`, `metas.status.*`).
- "Seu andamento" mostra três itens na legenda (concluídas, atrasadas, em revisão); a fatia "em aberto" saiu.
- A barra de filtro perdeu o filtro Status (o `status` da URL é ignorado).
- Prioridade própria da meta (`PrioridadeDaMeta`: normal, alta, urgente; coluna `tarefa.prioridade`, migration `Version20261020149300`). A meta nova herda a da pasta (urgente vira Urgente, prioridade vira Alta); as antigas herdam pelo comando `app:tarefa:herdar-prioridade-da-pasta` (`--dry-run`, `--escritorio=ID`), a rodar uma vez depois da publicação (DEPLOY.md). O filtro "Prioridade" passa a olhar a prioridade da meta, e o cartão deixa de mostrar a prioridade da pasta.
- Painel Master, mapa "Onde estamos atuando": seccionais da OAB, janela da OAB e lista do que falta alinhadas ao desenho 05 inteiro. Modo "OAB" no seletor (Pessoas, Escritórios, OAB), com a coluna "Inscrições" e as linhas que abrem o cartão da sede; marca da seccional com 6 status, cor e data; seccionais visíveis guardadas no banco ("Mostrar todas" / "Todas visíveis"); subseção por cidade; nota do estado ou da capital, com "Nota salva em" data e hora; pílulas Estados e Capitais; busca do endereço oficial no Google; no Mundo o item que falta fica sem ação. Textos do mapa do Brasil no catálogo de idioma.
- Migration `Version20261020149500`: só acrescenta (colunas na `master_seccional_oab` e na `master_subsecao_oab`, tabela nova `master_nota_cidade_oab`). A tabela antiga de divulgações fica sem uso, para uma limpeza futura com o dono.
- Central de envios: a descrição do público "Base de contatos" passa de "Inscritos pela página de vagas e campanhas" para "Contatos que autorizaram campanhas" (decisão do dono 21/10, F3.9 (b); spec comercial-e-emails §11).

### Corrigido

- Google Agenda: a falha na volta da conexão (e o escritório trocado entre a ida e a volta) passa a ir ao log de erro de produção com o motivo; antes era um aviso que o log de produção descartava. A recusa do token traz o código do OAuth (ex.: `invalid_client`), sem a descrição livre do Google.
- Google Agenda: quem volta do Google sem a permissão da agenda (a caixinha desmarcada no consentimento) vê o aviso "Marque a permissão da agenda na tela do Google e tente de novo" com o botão "Tentar de novo", em vez do "Não foi possível conectar".
- Google Agenda: na primeira conexão, antes de ir ao Google, uma janelinha avisa para deixar marcada a permissão da agenda na tela do Google.
- Ponto: salvar um feriado (novo ou editar) com a data vazia dava erro 500 (`Feriado::setData(null)`). Agora a tela volta com "Informe a data do feriado." no campo Data (código 422) e nada é gravado; no editar o feriado fica como estava. O mesmo vale para o nome vazio no editar ("O nome é obrigatório.").
- Chat da Central: quem excluía uma conversa direta (`limpar`, que só esconde o histórico para si) e a reabria pelo colega via "Você não participa mais desta conversa." e não conseguia escrever. A tela tratava a conversa fora da lista como saída, mas a 1:1 não tem saída: ela só volta à lista com mensagem nova. Agora o bloqueio vale só para grupo (quem saiu ou foi removido); na 1:1 a pessoa escreve de novo na mesma conversa, sem o histórico que excluiu, e o colega segue com tudo.
- Sedes (Ponto): salvar uma sede (nova ou editar) com a latitude ou a longitude vazia dava erro 500 (`Sede::setLongitude(null)`). Agora a tela volta com o aviso no campo ("Latitude é obrigatória.", "Longitude é obrigatória.") e nada é gravado; no editar a sede fica com a cerca de antes. Os avisos de faixa e de texto não numérico (latitude, longitude e raio) também passam a aparecer na tela: antes o form recusava sem dizer o motivo. O ponto eletrônico segue conferindo a batida contra a cerca gravada, sem mudança.

### Segurança

- Cadastro: o passo "Criar conta" da tela de entrada não pede mais a senha nem mostra a régua de força; a senha é criada no link de confirmação do e-mail. O servidor continua ignorando `senha`, se um cliente antigo ainda mandar.
- Cadastro: a página "Crie sua senha" do link de confirmação pede a caixa "Li e aceito os Termos de uso e a Política de privacidade" (obrigatória; sem ela, a mensagem do cadastro e o link continua valendo) e grava, na mesma transação da senha e só para quem ganha a corrida, um aceite novo dos Termos e a ciência da Política (versão vigente, IP, user agent, escritório de que a pessoa é dona). Os do cadastro ficam.
- Termos: `aceite_termo` e `ciencia_politica` ganham a coluna `origem` (`cadastro`, `link_confirmacao`, `reaceite`, `cadastro_nao_ratificado`; as linhas existentes ficam `cadastro`), e o índice único passa a (user_id, versao, origem). O gate dos Termos grava `reaceite`. Migration `Version20261020149400`, com DROP INDEX: deploy MANUAL, aplicada pelo dono.
- Senha: a conta a confirmar que é confirmada pelo código do "Esqueceu a senha?" perde o valor do aceite dos Termos e da ciência da Política do cadastro (origem `cadastro_nao_ratificado`, sem apagar). Na primeira entrada, o gate dos Termos pede Termos e Política e grava os dois como `reaceite`.
- Cadastro: a senha passa a ser criada no link de confirmação do e-mail. A conta nasce com uma senha inutilizável (a digitada no cadastro é ignorada) e o link abre "Crie sua senha", com "Nova senha", "Confirmar nova senha" e a régua de força; "Criar senha e confirmar" grava a senha, confirma o e-mail e marca o link como usado numa transação só. Fecha a brecha de um terceiro cadastrar o e-mail de outra pessoa com a senha dele e entrar depois que a dona clica no link.
- Cadastro: abrir o link não confirma mais nada (o robô de antivírus que abre o link também não). Erro de senha volta ao formulário sem gastar o link; dois envios ao mesmo tempo só gravam uma senha. Não faz login sozinho.
- Cadastro: textos novos no modal "Confirme seu e-mail", no e-mail de confirmação (botão "Confirmar e criar minha senha") e na resposta do reenvio sem conta na sessão, que agora aponta o "Esqueci a senha".
- Processo: no Novo/Editar processo, os dados trazidos pela busca no DataJud (nome, documento e papel das partes; data, descrição, tipo e órgão das movimentações; nome e código dos assuntos) e a mensagem de erro da busca passam por escape antes de entrar na página. Um texto com HTML ou script vindo do tribunal aparece como texto e não executa nada.

## [2.11.1] - 2026-10-21

### Corrigido

- Build de produção: o `.env` de mentira do `cache:warmup` no Dockerfile ganhou `MAILER_FROM` (endereço válido, a `IdentidadeDeEmail` valida) e `DJEN_BASE_URL`. Sem o `MAILER_FROM`, o warmup do Twig instanciava a `FiltroDaCampanhaExtension` e o build da v2.11.0 caía em "Environment variable not found". O CI não via porque usa o `.env` do repositório.
- Teste de arquitetura `EnvDoBuildArquiteturaTest`: toda `%env(NOME)%` sem `default:` nos YAML de `config/` (fora de `when@dev`/`when@test`) precisa estar no printf do Dockerfile.
- Meu Perfil: depois de salvar a foto nova, a tela mostrava "Erro de comunicação." e o recorte não fechava (o script procurava o avatar antigo, `.perfil-foto-btn`). Agora o recorte fecha e a foto troca no avatar, no modal e no cabeçalho; o aviso de comunicação fica só para falha de rede.

## [2.11.0] - 2026-10-21

### Adicionado

- Central de Notificações do Master: entram os pedidos de exclusão de conta (com o motivo e a situação, e resposta para quem pediu) e os alertas de consumo de espaço (vindos da trilha, sem resposta). O link "Abrir Indicações" passa a aparecer só nos alertas do Indicar o BlueJus.
- Janela de Cadastro do cliente: nenhum campo é obrigatório para salvar (decisão do dono, 21/10/2026). Nome, razão social, CPF e CNPJ podem ficar vazios; CPF/CNPJ informado continua precisando ser válido e não pode ser de outro cadastro do escritório. O que falta segue como pendência, sem asterisco.
- Correção: o "Novo cliente" com "Empresa" escolhido era enviado sem o tipo e caía como pessoa física ("Informe o nome completo."). O JS agora envia o `tipo`.
- Modal Nova carteira de cobrança: link "Cadastrar cliente" abre a mesma janela de Cadastro sem pasta. Rotas novas `cliente_cadastro_novo` (GET/POST `/clientes/cadastro/novo`) e `cliente_cadastro_novo_documento`, só para quem tem `resources.carteira.gerenciar` (`CriarClienteAvulsoUseCase`). Ao fechar depois de salvar, a página recarrega com o cliente no select.
- Cadastro do cliente: aba "Histórico" na janela de Cadastro, com as 40 alterações mais novas (quando e o quê, a mais nova primeiro). Tabela própria `cliente_historico` (migration nova), gravada ao salvar o cadastro ("<quem> alterou nome, CPF..."), ao criar o cliente pela pasta (janela nova e "Cadastrar cliente" antigo) ou pela judicialização da cobrança ("<quem> criou o cadastro"), na ficha antiga de edição, na troca de contato da janela Detalhes do cliente e ao anexar, editar ou remover documento do cliente. O texto leva só os rótulos dos campos e o tipo do documento, nunca valores nem nome de arquivo. Entra na purga do escritório.
- Cadastro do cliente: bloco "Conferência do cadastro" (título e ícone neutros, sem `bi-stars`; o nome fica com o dono) no topo da aba Documentos (fatia F-A, só regras internas, sem leitura de documento nem consulta externa). Aparece para PF com CPF válido e PJ com CNPJ válido, carregado ao abrir a aba (`GET /cliente/{id}/inteligencia-cadastral`). Alertas no mesmo escritório: "Possível homônimo." (mesmo nome sem acento, caixa e pontuação, documento diferente) e "Mesmo CPF com outro nome." (outro cliente com os mesmos dígitos; pessoa da Cobrança só para quem acessa o módulo de cobranças). Nenhum CPF ou CNPJ no texto; o nome do outro cliente só aparece para quem pode vê-lo.
- "Encontrados no menu Documentos": documentos de identificação e comprovante de residência das pastas do cliente que o usuário vê (pasta excluída fica fora), fora da lixeira, ainda não vinculados e só da categoria que o cadastro ainda não tem. "Vincular ao cadastro" (`POST /cliente/{id}/inteligencia-cadastral/vincular/{documentoId}`, CSRF no header) liga o documento da pasta ao cadastro sem cópia do arquivo e grava no Histórico do cliente. Migration nova: `cliente_documento.pasta_documento_id` (FK com `ON DELETE CASCADE` e índice único por cliente).
- O documento vinculado abre e baixa pelo arquivo da pasta (com a permissão da pasta); remover o vínculo ou excluir o cliente nunca apaga o arquivo da pasta; documento da pasta na lixeira some da aba e das pendências do cadastro; o vínculo de pasta que o usuário não vê não aparece para ele nem resolve as pendências do cadastro para ele; o vinculado não é editável na página do cliente, só desvinculado. A purga do escritório não trata o vinculado como arquivo do cliente.
- Textos do bloco num ponto único (`RotulosDaInteligenciaCadastral`), neutros e sem rótulo de IA, a confirmar com o dono.
- Comercial (1b): avisos de espaço por e-mail aos usuários primários ativos do escritório. "Conta chegou a 90% do espaço" ao cruzar o limite escolhido (80, 85 ou 90%), "Espaço esgotado (100%)" com o bloqueio ligado (pela faixa ou pela primeira recusa de envio) e "Pedido de mais espaço" a cada plano pedido. Um aviso por escritório e dia (por plano, no pedido), em `comercial_aviso_espaco`. A prévia dos três modelos abre no painel do Master.
- Comercial do Master, F3g (servidor e relatório): a confirmação de leitura é gravada por campanha (`comercial_campanha.rastrear_leitura`) e o envio só rastreia com ela e com as duas chaves globais (a configuração e a Política de Privacidade). No relatório, a campanha sem rastreio mostra ✓ sem %, "não rastreada" em Lidos e Taxa de leitura e "Leitura: não rastreada nesta campanha" na dica. A chave na tela de envio vem depois da barra nova (F3a).
- Comercial (F2): motor do "Filtrar destinatários" das campanhas, com os nove campos do desenho 05 de 21/10 (busca, gênero, idade, estado, perfil, cargo, OAB, plano e aniversário), combinados com E. A contagem devolve quantos atendem, a base e quantos ficam de fora por falta do dado no cadastro. O filtro fica guardado na campanha e vale de novo a cada execução (idade e aniversário pela data da vez). A tela é a F3.
- Comercial (F3a): sai a lista antiga do Monitoramento (rota GET, caso de uso e estilos), substituída pelo relatório da F3d. O editor da campanha virou a "Central de envios" do desenho 05 de 21/10: cabeçalho com "Descadastrados (N)", "Salvar como meu modelo" nos modelos padrão, selo acima do título, "Nome na prévia", emojis no texto, a barra com "Enviar" ou "Programar envio" (data e repetição num só lugar), "Ver como vai chegar" no computador e no celular, e a linha de destinatários com os repetidos e inválidos retirados.
- Comercial (F3b): painel "Filtrar destinatários" na campanha de e-mail do Painel do Master (desenho 05 de 21/10): busca por e-mail ou nome, atalhos (Só mulheres, Só homens, Advogados, Estagiários, Primários, Aniversariantes do mês), gênero, idade, estado, perfil, cargo, OAB, plano e aniversário, com "N de M atendem ao filtro" e quantos ficam de fora por falta do dado no cadastro.
- Painel do Master, Comercial: os 4 KPIs do fim da seção (Campanhas, E-mails na fila, Base de contatos e Descadastrados) e o bloco "Descadastrados", com busca, "Registrar pedido", "Excluir" um por vez (com o aviso de LGPD e auditoria) e CSV. "Limpar lista" fica desabilitado até a decisão do dono.
- Descadastro de e-mail: a listagem aceita recortar por assunto, e há uma consulta em lote de quem não quer receber (a base de contatos já sai sem os descadastrados).
- Comercial (F3d): o bloco "Monitoramento" do Painel do Master vira o "Relatório como caixa de entrada" da Central de envios, como no desenho 05 de 21/10. Abas Enviadas, Agendadas e Recorrentes com a contagem, busca por campanha, público ou e-mail, páginas de 50 e seleção. Cada linha traz o selo do estado, o público, o nome, a leitura (✓ enviado, ✓ verde recebido, ✓✓ com o percentual de lidos, e os números no tooltip) e a data. O visualizador mostra os 4 indicadores (Destinatários, Enviados, Lidos, Taxa de leitura), o e-mail como sai (remontado da cópia guardada na campanha) e os destinatários com o estado do envio, com "Duplicar" (leva assunto e título ao editor) e "Cancelar envio" nas campanhas agendadas e recorrentes. Rotas `GET /master/comercial/relatorio`, `GET /master/comercial/campanhas/{id}` e `POST /master/comercial/campanhas/{id}/cancelar`, só para o Master.
- Meu Perfil: o usuário primário pede a exclusão da conta do escritório em 2 etapas (motivo; código de 6 dígitos enviado ao e-mail + EXCLUIR). A conta fica "suspensa a pedido": a equipe perde o acesso (sai da seleção de escritório, do login automático e do seletor), o primário fica só no Meu Perfil e pode "Desistir e reativar". Os Masters são avisados no sino. Tabelas `pedido_exclusao_conta` e `codigo_exclusao_conta`; limitador `exclusao_conta_codigo`.
- Painel do Master: reativar uma conta "suspensa a pedido" decide o pedido; excluir (quarentena de 365 dias) também, e a contagem começa na decisão do Master.
- Drawer da BlueJus IA na pasta com a aba Documentos, entre Análise e Relatórios: a lista dos documentos da pasta (nome, tipo, tamanho e data), com "Selecionar todos" e a contagem dos marcados.
- O botão "Índice inteligente" monta o índice só dos documentos marcados, pelos dados de cada arquivo (nome, título, categoria e data); o conteúdo dos arquivos não é lido, e a tela e o pedido dizem isso.
- A seleção é conferida no servidor: só valem documentos desta pasta, visíveis para quem pede e entre os mais recentes; seleção vazia ou documento fora da lista é recusado sem gastar o limite de pedidos. Pedir de novo com a mesma seleção e nada novo devolve o último índice; com um índice em andamento de outra seleção, a tela avisa para esperar.
- A aba some para quem tem a aba Documentos da pasta oculta. As análises antigas do Agente Documental passam a aparecer no histórico do "Índice inteligente".
- Aba Perguntar no drawer da BlueJus IA da pasta: a pessoa escreve uma pergunta (até 2000 caracteres), ou clica numa das quatro sugestões, e a resposta chega pela fila, com o cartão "Consultando os dados desta pasta" enquanto isso.
- A conversa é de cada pessoa em cada pasta: ninguém vê as perguntas de outra pessoa, nem pela lista nem pelos endereços da análise, e o texto da pergunta e da resposta não vai para o registro de auditoria do escritório.
- Uma pergunta em andamento por pessoa e pasta: um segundo envio, mesmo simultâneo, devolve a que já está em andamento sem criar outra nem gastar o limite de pedidos.
- A IA recebe as últimas quatro perguntas respondidas da conversa como histórico, com os mesmos cuidados de sigilo, máscara de dados pessoais e abas ocultas das outras análises.
- Painel do Master: seção "Central de Notificações" (desenho 05 Perfis 1.2, VS 21.10.26) com as sugestões do Contribua de todos os escritórios, as mensagens de suporte e os alertas de indicação numa caixa só: abas Recebidas, Não lidas, Com estrela, Respondidas e Arquivadas, busca, seleção em lote e páginas de 50.
- Estado por Master (lida, estrela, arquivada) em `central_master_estado` e histórico de respostas compartilhado em `central_master_resposta` (migration `Version20261020147500`); as duas tabelas entram na purga do escritório.
- Responder: por e-mail pelo Carteiro (transacional, origem `central_master:resposta`, sem citar a mensagem original) ou, sem e-mail, como aviso na Central do autor; a sugestão respondida fica atendida com a resposta. Alerta não aceita resposta.
- Painel do Master: nova seção "Indicações do BlueJus" (desenho 05 de 21/10). O cabeçalho mostra quantos convites foram enviados, quantos nas últimas 24 horas e quantos viraram conta; a chave pausa ou libera os convites de todos; os campos "Limite por dia (por pessoa)", "Limite por mês" e "Avisar no chat a partir de (24h)" gravam os limites (inteiros de pelo menos 1). Rotas `GET /master/indicacoes`, `POST /master/indicacoes/pausa` e `POST /master/indicacoes/limites`, só do Master, com token CSRF.
- Painel do Master, mapa "Onde estamos atuando" (desenho 05, Perfis 1.2, VS 21.10.26, L118, L140 e L481-495; spec `docs/specs/master-oab-estados-que-faltam.md`): no Brasil, cada estado da lista "Estados que faltam" e cada linha da tabela de UFs abre a janela da OAB daquela UF. O item mostra o ícone quando há nota e, no lugar do "0", "N subseções" ou "sem endereço". No Mundo, o clique avisa que a janela vale só para os estados do Brasil.
- Janela da OAB: "SECCIONAL · SEDE" com a sede da seccional, "Editar" (o mesmo "Editar sede"), "Ver no mapa" (Google Maps, só com endereço) e "Site oficial"; "SUBSEÇÕES" com "Adicionar endereço" (nome, endereço e telefone) e "Remover" com confirmação; "NOTA EXPLICATIVA" (uma por UF, compartilhada entre os Masters, até 1000 caracteres, com a data da última gravação). Nota vazia apaga.
- Rotas novas `POST /master/seccionais/{uf}/subsecoes`, `POST /master/seccionais/{uf}/subsecoes/{id}/remover` e `POST /master/seccionais/{uf}/nota` (só Master, CSRF `master_seccionais` no header, auditoria de plataforma na trilha do Master). O `GET /master/dados/seccionais` passa a trazer as subseções e a nota de cada UF. Migration `Version20261020148800`: tabelas `master_subsecao_oab` e `master_nota_seccional`.
- Painel do Master, seção "Contas e escritórios": bloco "Pedidos de exclusão de conta" (desenho 05 Perfis 1.2) com os pedidos pendentes de todas as contas (escritório, quem pediu, data e motivo). Só aparece com pedido pendente. "Reativar" e "Excluir conta" abrem as mesmas confirmações do menu da conta (a exclusão é a quarentena de 365 dias) e a linha sai do bloco depois da decisão. Os dados vêm em `/master/dados/contas` (`pedidosExclusao`), só para o Master.
- Tabela "Contas e escritórios": a conta com pedido de exclusão pendente aparece como "Suspensa a pedido", e não "Ativa" (desvio pelo dado: protótipo mostrava Ativa). Cada conta de `/master/dados/contas` leva `pedidoPendente`.
- Painel do Master, mapa "Onde estamos atuando" (desenho 05, Perfis 1.2, VS 21.10.26, F8; spec `docs/specs/master-seccionais-oab.md`): bloco "SECCIONAIS VISÍVEIS" embaixo da tabela de UFs no Brasil + Pessoas, com os 27 chips (clique abre o cartão da sede; botão direito mostra ou oculta a seccional no mapa, guardado no navegador), "Mostrar todas" / "Ocultar todas" e ponto colorido pela última divulgação.
- Cartão da sede com usuários inscritos na seccional (inscrição principal e suplementar, uma vez por pessoa, só com vínculo ativo), endereço, telefone, site, link oficial do CFOAB, "Editar sede" e as 5 últimas divulgações. Sem endereço cadastrado, o cartão diz "Endereço não cadastrado. Confira no CFOAB.".
- Mapa do Brasil: marcador da seccional no centro de cada estado e "Registrar divulgação" (Material enviado, Reunião, Parceria, com nota e data) no menu do botão direito, acima das cores.
- Rotas novas `GET /master/dados/seccionais`, `POST /master/seccionais/{uf}/sede` e `POST /master/seccionais/{uf}/divulgacoes` (só Master, CSRF `master_seccionais` no header, auditoria de plataforma). Migration `Version20261020148400`: tabelas `master_seccional_oab` (carga das 27 UFs, só UF e nome) e `master_divulgacao_seccional`.
- Meu Perfil: a preferência "Notificações no sistema" passa a valer. Desligada, o sininho fica em silêncio (sem contador, sem lista e sem o salto e o som da Central), mas as notificações continuam em "Ver todas"; publicações do DJEN, movimentos de pasta, pedidos de acesso e a resposta a eles, renovação do link externo e pedidos de exclusão de conta continuam avisando.
- Modal "Alterar senha" no padrão do Meu Perfil (cabeçalho azul, SENHA ATUAL, NOVA SENHA, CONFIRMAR NOVA SENHA).
- Menu do Master: "Central de vagas e currículos" abre o Trabalho Externo na aba de vagas.
- Pasta: "Destacar comentário" no botão direito (e no ⋮) dos registros de Dados da pasta, Detalhes e Financeiro, com a paleta de 15 cores do desenho e "Sem cor". Um destaque por pasta e aba: o último prevalece e o aviso diz de quem era o anterior. O destaque é compartilhado com quem vê a pasta, só quem pode editar a pasta destaca, e excluir o comentário apaga o destaque. Tabela `pasta_comentario_destaque`, auditada.
- Meu Perfil: campos Gênero e Atuação no "Editar informações" (desenho 05 de 21/10), preenchidos pela pessoa, com a atuação sugerida pelo sistema (OAB confirmada sugere advogado; vínculo de estágio sugere estagiário); o selo do papel ganha o nome do escritório na dica. Colunas user_profiles.genero e user_profiles.atuacao (migration Version20261020141000), sem backfill. Leitor em lote para os filtros do Comercial.
- Push processual: "Editar" a Análise IA (menu e rodapé do cartão) com o selo "editado". A versão do advogado fica em colunas próprias (`resumo_editado`, `pontos_editados`, `editada_em`, `editada_por_id`) ao lado da saída do modelo, que não muda; o cartão, o .txt e o link externo mostram a versão editada e o próximo pedido à IA continua lendo o original. Exige editar a pasta; pasta excluída recusa.
- Pasta, aba Push processual: "Encaminhar via Chat I.A" na movimentação, no teor (entre "Criar tarefa" e "Marcar como lida") e no menu do botão direito do cartão, como no desenho 02 (FPN-016). Só com a Central na página e fora da pasta excluída.
- Resumo diário por e-mail (Meu Perfil): todo dia útil, às 8h, quem deixou a preferência ligada recebe os prazos e as audiências do dia das pastas de que é responsável e da sua agenda, e as metas que vencem hoje. Dia sem nada não envia; pasta oculta pelo cadeado não aparece; uma vez por dia. Comando app:perfil:resumo-diario (cron no DEPLOY.md) e tabela resumo_diario_envio (migration Version20261020148900).
- Temas comemorativos: nas 11 datas do catálogo (Dia da Mulher, Mães, Pais, Advogado, Independência, Crianças, Outubro Rosa, Novembro Azul, Justiça, Natal e Réveillon) o sistema muda a cor do cabeçalho e a primária, mostra uma faixa no topo, ícones no cabeçalho e uma mensagem no canto que cada pessoa pode fechar.
- Painel do Master, aba "Telas e recursos": card "Temas comemorativos" com o modo (automático pelo calendário, tema escolhido ou desligado), interruptor por tema e prévia de 30 segundos só no navegador do Master.
- Migration `Version20261020147400`: tabela `tema_config` (linha única, configuração da plataforma).
- Trabalho Externo: candidatura às vagas (F2b, spec §4.6). O usuário externo com currículo se candidata ("Recebida", com "Candidatura de {nome}" no histórico da vaga); sem currículo, a tela abre o formulário e "Salvar e candidatar-se" (`candidatarA` em `POST /api/curriculos/meu`). O servidor recusa o interno, a vaga própria, a vaga fechada e o prazo de inscrição vencido.
- Aceite da oferta com tempo sob trava da linha da vaga (`SELECT ... FOR UPDATE`): nasce "Aprovado", conta os aceites da rodada atual contra a quantidade e, ao completar, a vaga fica preenchida com o tempo da rodada. "Ofertar novamente" e "Reabrir" contam do zero. Aceite em vaga de escritório entra direto nos enviados.
- Central com `talentos`: muda o andamento do candidato (Recebida, Em análise, Entrevista, Aprovado, Contratado, Não selecionado) e envia candidatos ao escritório dono da vaga. O dono vê só os enviados e abre o currículo deles sem a nota interna, sem a situação no banco e sem as outras candidaturas.
- Linha do tempo da candidatura, compatibilidade com o currículo (ordem das vagas do externo e selo "N% compatível"), "Minhas candidaturas" com marcações pessoais, e importância das vagas e dos currículos com as candidaturas.
- Rotas novas: `trabalho_externo_vaga_candidatura`, `trabalho_externo_vaga_enviar`, `trabalho_externo_candidatura_status`, `trabalho_externo_candidaturas_marcacoes`. Migration `Version20261019231700`: tabela `trabalho_externo_candidatura` (FKs CASCADE para vaga e currículo) e `rodada`, `inicio_da_rodada` na vaga.
- Trabalho Externo: currículos e banco de talentos (F3a, spec §4.5). O usuário externo (Solicitante ou Convidado) cadastra "Meu currículo", um por usuário, com consentimento LGPD (data e versão do texto), percentual de preenchimento e "Complete: ..." calculados no servidor.
- Arquivos do currículo (foto, carteira da OAB, comprovante do curso, currículo): tipo conferido pelo conteúdo, até 1,5 MB (foto até 5 MB, regravada em JPG 256x256), só depois do primeiro salvar. Download sempre pela rota, com a permissão, como anexo (a foto abre na tela) e `nosniff`. Categoria de arquivo nova `trabalho_externo_curriculo`, escopo global, em `trabalho-externo/curriculos/`.
- Banco de talentos da Central: lista com importância, marcações pessoais (estrela, lixeira, visto), situação no banco (Novo, Em análise, Entrevista, Favorito, Arquivado) e nota interna, que nunca sai para o dono. Mudar situação, escrever nota e exportar CSV exigem a chave `talentos`; excluir o currículo de outra pessoa é só do Master.
- Currículo formatado em HTML (pré-visualização, inclusive de dados ainda não salvos) e em PDF pelo Dompdf. CSV `curriculos-bluejus.csv` com as colunas do desenho, da lista filtrada.
- Rotas novas em `/trabalho-externo/api/curriculos` e `/trabalho-externo/curriculos/...`. Migration `Version20261019213000`: tabela `trabalho_externo_curriculo`.
- Trabalho Externo: visão de engajamento (F4, spec §4.7). `GET /trabalho-externo/api/engajamento` devolve os selos das abas, o banner (saudação pelo horário de Brasília, subtítulo e chips do interno e do externo), o estado do aviso de vaga nova, o lembrete diário do externo (cadastrar, completar, revisar ou em dia), as boas-vindas de quem chega pelo link de vagas (`?vagas=` e `?cadastro=`), o `motiv` e a situação das ofertas acompanhadas (`?ofertas=`, só das vagas já publicadas). Aceita `?como=` da prévia do Master, só para leitura.
- Aviso de vaga nova por usuário no servidor: `POST /trabalho-externo/api/vagas/alerta` `{ligado}`, com CSRF, só para o externo e só com o sino ligado pelo Master. A escolha guarda o escritório do contexto (`PreferenciaDoUsuario` `vagas.alerta`).
- Avisos no sino da Central (`AvisosDoTrabalhoExterno`, tipos `trabalho_externo_*` em `Notificacao` e `TiposDeAvisoDaCentral`): pedido de divulgação novo ou reenviado e candidatura para a Central (Master e Equipe com `talentos`, na sede); aceite em vaga de escritório, candidatos enviados, vaga aprovada e não aprovada (com o motivo) para o dono; mudança de andamento para o candidato, no escritório gravado na candidatura; vaga nova, reaberta ou ofertada de novo para quem ligou o aviso, com área em comum; "Solicitar informações" numa demanda para quem solicitou. Sem sede ou sem escritório, nenhum aviso; o aviso não lido do mesmo link não se repete; o título nunca leva nome nem contato de candidato.
- Banco de currículos ordenado pela última atualização ("Currículos atualizados aparecem primeiro"); a coluna RECEBIDO e "Novos na semana" seguem pela data de recebimento.
- Rotas novas: `trabalho_externo_engajamento`, `trabalho_externo_vagas_alerta`. Migration `Version20261019235800`: coluna `escritorio_do_candidato` na candidatura (FK para o escritório, SET NULL). A tela ganha `data-url-engajamento`, `data-url-vagas-alerta` e `data-eu-id`.

### Alterado

- Cadastro por e-mail exige a confirmação antes de usar o sistema (spec `cadastro-exige-confirmacao.md`). `POST /cadastro/criar` cria a conta e manda o link, mas não faz mais login: responde `{ok, confirmar, email}` e o modal mostra "Confirme seu e-mail" com o reenvio do link e o "Ir para o login".
- Login de conta com o e-mail a confirmar (formulário e lembrar-me) recusado no `UserChecker::checkPostAuth`, depois da senha conferida: "Confirme o seu e-mail para entrar. Enviamos o link para {email}." e o botão "Reenviar o link de confirmação". Senha errada continua com o erro de credencial comum.
- Reenvio público `POST /login/reenviar-confirmacao` (`auth_confirmacao_reenviar_publico`): CSRF, conta lida só da sessão (`conta_a_confirmar`, gravada pelo cadastro, pelo login com a senha certa ou pela sessão encerrada; vale 30 minutos e sai quando outra conta entra), os mesmos tetos da rota logada (2 minutos e 5 por 24 h, agora no `TetoDoReenvioDeConfirmacao`). Formulário recebe flash; o `fetch` do modal recebe JSON.
- Sessão já aberta de conta a confirmar termina no próximo pedido (`SessaoDeContaAConfirmarListener`, `kernel.request` prioridade 7): a navegação volta ao login com o aviso, o pedido de dados recebe o 401 em JSON. Liberadas as rotas do próprio fluxo (login, logout, link do e-mail, reenvio, senha, Política).
- Convites (escritório, plataforma, Trabalho Externo) continuam criando contas confirmadas; as recusas por e-mail a confirmar nos convites e no link do Push ficam como defesa.
- Cobrança, Objeto: selo "Cobrança ativa" com o ponto na cobrança em curso; contador "N obrigações" ao lado de "Dívida em aberto" e rodapé "N obrigações em aberto" (a lista continua completa, sem "Carregar mais", pela decisão de 28/08 do Histórico); subtítulo "registra no histórico da cobrança" e a dica das 48 horas na Nova anotação.
- Cobrança, Carteira: área "Arraste o arquivo ou clique para escolher" no modal Adicionar documento, com os limites reais (PDF ou planilha até 10 MB, imagem até 3 MB).
- Drawer da BlueJus IA: o resultado de cada comando, relatório ou índice ganhou o botão "Criar tarefa" logo abaixo da análise, como no desenho 02. Ele abre a nova meta da pasta já preenchida com a providência e o resumo; quem confirma é a pessoa, no próprio modal. Antes a opção ficava escondida no menu do cartão.
- Painel do Master, mapa "Onde estamos atuando": a seta de tendência por estado passa a ser o saldo de entradas menos saídas da equipe (`saida_da_equipe`), nos últimos 30 dias e nos 30 anteriores, nos modos "Geral" e "Só primários" (este conta só `era_primario`). Leitura nova `PainelMasterRepository::saidasRecentes`; o JSON segue `{ag, an}`, agora podendo ser negativo. Sem migration.
- Não conta como saída quem continua ativo em outro escritório; escritório em quarentena fica fora; a UF da saída é a da OAB e, sem ela (ou sem usuário), a do escritório; saída sem UF é ignorada; a mesma pessoa conta uma saída só.
- O título da seta deixa de dizer "só entradas" e mostra o saldo com sinal, como no desenho.
- Minhas Metas (desenho 04): a aba Criei agrupa por prazo, com os mesmos grupos, nomes, ordem e cores das outras abas (Atrasadas, Vencem em 7 dias, Depois, Sem prazo, Enviadas para revisão, Concluídas recolhido). Sai o agrupamento por etapa da revisão (`AgrupadorDeMetas::porEtapaDaRevisao`, `AbaMetas::agrupaPorEtapaDaRevisao`). Na aba Criei, a nota de "Enviadas para revisão" passa a "o responsável terminou e enviou para você revisar".
- Trilho: o cartão se chama sempre "Seu andamento" e o "X de Y concluídas", a barra e a legenda (com "em aberto") contam todas as metas da pessoa (universo da aba Todas, concluídas dos últimos 30 dias, sem as pastas do cadeado), sem depender da aba nem dos filtros da tela, também na recarga parcial. Consulta agregada nova `TarefaRepository::contarAndamento` e DTO `AndamentoDasMetasOutput`.
- "Precisa de atenção": as atrasadas de todas as metas da pessoa, da que venceu primeiro, no máximo 4 (`MinhasMetasOutput::TETO_ATENCAO`), sem "Ver todas as N atrasadas" e sem a frase de rodapé. Consulta nova `TarefaRepository::findAtrasadasParaAtencao`, em duas idas ao banco.
- Filtro de prazo com os rótulos do desenho ("Atrasadas", "Vencem em 7 dias", "Sem prazo"; os valores `vencidas`, `proximas` e `sem` não mudam) e botão "Limpar filtros" de texto na linha dos selects, só nesta tela (CSS local; `filtro-tabela.js` e `filtro-tabela.css` sem mudança). Os chips dos filtros ativos não aparecem mais nesta barra.
- Pasta: os erros da tela (prioridade, situação, administrativo sem processo, cliente e processo vinculados, responsável, Financeiro, arquivos, apensados e pedidos de acesso) aparecem no aviso da própria tela, em vermelho, e não mais na caixa do navegador. O conflito de valor no pagamento continua na caixa do navegador, porque a página recarrega em seguida.
- Registro da pasta ganha os cartões do sistema que faltavam (desenho 02, `autoReg`): "Responsável: alterado de "X" para "Y"." (com "Sem responsável" no lado vazio), "Pró-bono: pasta marcada como pró-bono." / "marcação de pró-bono retirada.", "Dados da pasta: dados editados: …" (número, cliente e ação, de → para) e "Contrato: marcado como assinado." / "reaberto como pendente." a cada mudança pelo selo do Financeiro. Cada cartão só sai quando o valor de fato muda, com o tenant da pasta e o autor da ação.
- Responsável e pró-bono saem do `PastaController` legado para `AlterarResponsavelDaPastaUseCase` e `AlterarProBonoDaPastaUseCase` (guarda do escritório no caso de uso); `EditarPastaUseCase` e `AlterarSituacaoContratoUseCase` passam a escrever o cartão. O selo não duplica o cartão do contrato: o "(fase Contrato concluída no andamento)" continua só quando é o andamento que move o contrato.
- Cartões do sistema de pró-bono e de contrato (inclusive os do andamento) são dado financeiro: seguem a aba Financeiro além da Dados (família `registro_financeiro` em `VisibilidadeDasAbasDaPasta`). Somem do Registro e da timeline de quem tem o Financeiro oculto, e as anotações do contexto da I.A. não os levam sem o financeiro (`FonteDeDadosDaPasta::anotacoesDaPasta`, parâmetro `$comFinanceiro`).
- Cartões gravados no mesmo instante saem em ordem de id (`PastaMensagemRepository::findByPasta`). O cartão do responsável nunca leva e-mail: colaborador sem nome aparece como "Usuário sem nome".
- Ícones dos cartões novos no Registro: `bi-person-badge`, `bi-heart`, `bi-folder2-open` e `bi-lock-fill` no cadeado (antes caía no megafone).
- Registros de Detalhes ganham a tag fixa "Observação" (roxo, caixa alta) depois do autor, nos dois moldes do cartão, e o "· Observação" no cabeçalho do menu, na linha da impressão e no PDF do registro (antes "Atendimento"). O "editado" entra depois da tag. A etiqueta variável (Combinado, Ligação, Atendimento) segue pendente (PAS-029).
- Perfis do Escritório: os quatro números do resumo (perfis, usuários, fixos do sistema e personalizados) ficam num cartão só, com o rótulo em cima, o número grande embaixo e o ícone à direita, como no desenho de 21/10.
- Aba Processo (desenho 02): faixa do cartão "Ação · Classe · Tribunal · Situação"; "Copiar/Imprimir resumo" com as linhas do desenho e "Não informado" no que falta (uma fonte só para a tela e o PDF); vincular e desvincular processo escrevem o cartão do sistema na timeline.
- Janela de vincular processo: valor da causa, jurisdição e as flags (segredo, 100% digital, gratuita, tutela, prioridade) gravados como dados manuais do processo; listas de situação, instância e tipos de parte do desenho; textos da busca no CNJ.
- Segurança: os dados do Datajud são escapados antes de entrar nas linhas de partes e movimentações da janela de vincular.
- Pasta, aba Processo: o cadastro de processo novo pela janela "Vincular processo" passa a ser validado no servidor (`CadastrarProcessoPelaPastaUseCase`): número completo no padrão CNJ, órgão julgador, classe e assunto obrigatórios ("Preencha: ..."), situação e instância só nas opções da janela, datas válidas e limites das colunas. A recusa responde 422 com a mensagem e não grava nada.
- Número que já é de um processo do escritório: vincula o existente, não sobrescreve nada e avisa "Este processo já estava cadastrado no escritório. Os dados digitados não foram aplicados.".
- "Buscar no CNJ": o resultado fica guardado no servidor por 30 minutos (por escritório, pessoa, sessão e número) e o cadastro aplica o que a janela não leva (assuntos, sigilo, formato, sistema, códigos, id e o bruto do Datajud). O que a pessoa editou na janela vale mais; nada disso é aceito vindo do navegador.
- "Buscar no CNJ" dentro da pasta vale para quem pode vincular processo nela (rota `POST /pasta/{id}/processo/buscar-cnj`), mesmo sem o módulo de processos. Fora da pasta continua exigindo o módulo.
- "Encaminhar via Chat I.A" no menu (⋮) do cartão do processo.

### Corrigido

- Encaminhar via Chat I.A: o cartão do sistema de pró-bono ou de contrato no Registro da aba Dados passa a seguir a regra do registro do Financeiro (`ItensEncaminhaveisDaPasta::tipoDoAcesso`). Quem envia e quem recebe precisam ver o financeiro da pasta, e a referência do despacho grava `registro_financeiro`, então quem perde o financeiro depois lê "Item de pasta sem acesso". Antes, o cartão chegava a um colega com o Financeiro oculto, pelo próprio ↪ da tela ou por um POST montado à mão.
- A prévia do item (`GET /central/encaminhar/item`) passa a conferir o financeiro, também para o registro do Financeiro: sem ele, 404.
- Processo: o nome do órgão julgador vindo do CNJ (processo e movimentações) não tem mais a acentuação estragada ("1ª Vara Cível" virava "1Âª VARA CÃ­VEL"). O `DatajudProcessoMapper` só converte o texto quando ele não é UTF-8 válido.
- Comando `app:processo:corrigir-acentuacao-do-orgao` para reverter os nomes já gravados (simula por padrão; grava com `--aplicar`).
- Resumo diário por e-mail: a chave do Meu Perfil passa a seguir o descadastro do rodapé do e-mail. Quem se descadastra pelo link vê a chave desligada; religar pelo Meu Perfil volta a receber (só o resumo, mesmo com "não quero receber nada" do escritório); desligar descadastra.

### Segurança

- Link externo do Push: deixa de abrir quando o escritório está suspenso pelo Master, em quarentena ou "suspenso a pedido". Antes, terceiros com o link continuavam vendo o andamento de conta fora do ar.
- Hierarquia de perfis (spec perfis-1.2-permissoes-e-hierarquia, parte C): fecha a escalada em que um secundário com `admin.roles.manage` editava o próprio perfil, marcava qualquer permissão, criava perfis com tudo e excluía o perfil de um colega. Serviço novo `App\Tenant\Service\HierarquiaDePerfis` (níveis: Master 3, primário 2, secundário 1), aplicado no servidor no criar, editar e excluir perfil. O secundário com `admin.roles.manage` fica só com a leitura da lista de secundários; o perfil de sistema sai da lista dele.
- Na lista de Perfis, a lixeira some para quem não pode excluir; o lápis, a linha e "Novo Perfil" de quem não pode mostram o aviso "Seu perfil não pode editar um perfil do mesmo nível ou acima."
- Quem não tem acesso aos Perfis vê a tela "Acesso restrito" (continua 403) com "Pedir acesso": avisa os primários ativos do escritório pela Central, com link para a lista de Perfis, um pedido por pessoa por dia (rota `app_tenant_role_pedir_acesso`, tipo de aviso `perfis_pedido_acesso`). Sem tabela nova: o próprio aviso guarda o pedido.
- Edit-role (`admin.users.manage`) e convite de escritório (`admin.users.invite`): quem não é primário nem Master não troca o próprio perfil, só atribui perfil cujas permissões estejam contidas nas dele e não troca o perfil nem a senha de quem tem permissões que ele não tem, nem o remove do escritório. Quem não é Master também não troca a senha de quem usa outro escritório (a senha vale em todos). Primário e Master sem mudança.
- Painel do Master, Contas e escritórios (parte A): selo com o número da conta (o mesmo "conta Nº 000123" do Contribua e do Pix, agora num ponto comum, `App\Tenant\Service\NumeroDaConta`) e busca "Buscar nº, conta ou primário", que acha o número exato, com ou sem zeros à esquerda.
- Sem migration.

## [2.10.0] - 2026-10-21

### Adicionado

- Google Agenda: os prazos e audiências abertos das pastas vão também à agenda do escritório no Google de quem tem a permissão "Ver prazos na agenda" (de 30 dias atrás a um ano à frente, respeitando o cadeado da pasta). Lá são só leitura: o que for mudado volta como está no BlueJus, e o que for apagado fica apagado até o prazo mudar. Saem do Google quando são cumpridos, excluídos ou quando a pessoa perde a permissão. Tabela nova `agenda_google_prazo`.
- Agenda: sincronia com o Google Agenda nos dois sentidos, numa agenda com o nome do escritório criada na conta Google de cada pessoa (escopo `calendar.app.created`: a agenda principal não é lida nem escrita). OAuth com PKCE, refresh token cifrado, e-mail da conta pelo `id_token`, o do cadastro só sugerido; rotas `/agenda/google/conectar`, `/agenda/google/retorno` e `/agenda/google/desconectar`; sincronia a cada 5 minutos pelo Messenger e logo depois de cada mudança; comando `app:agenda:google-varredura`.
- O compromisso vai também à agenda do escritório de cada participante conectado (cópia só de leitura); criado no Google entra visível à equipe, com os convidados da equipe como participantes; cancelado no Google fica aqui como "cancelado". A mesma conta Google pode ser ligada em vários escritórios.
- Desconectar pergunta se apaga também a agenda do escritório no Google ("Não, manter" marcado) e revoga a autorização quando a conta não está ligada em outro escritório.
- Tabelas `agenda_google_conexao`, `agenda_google_ligacao`, `agenda_google_exclusao` e `agenda_google_varredura`; coluna `evento.importado_do_google` ("Importado do Google Agenda." no detalhe).
- Agenda: permissão de perfil "Ver prazos na agenda" (`resources.agenda.ver_prazos`). Os prazos e audiências das pastas na grade, nos lembretes, no push e no "Avisar no Chat" do prazo passam a seguir essa permissão, e não mais o módulo Pastas; vincular e mostrar a pasta de um compromisso continua com o módulo Pastas. A migration concede a permissão a todo perfil que vê pastas e aos perfis de sistema.
- Aba "Minha conta" no modal "Conta do escritório" (desenho bj-contas.js, VS 18.10.26), só para o usuário primário ou o Master: equipe da conta com PRIMÁRIO/SECUNDÁRIO e a situação de cada pessoa (APROVADO, EM ANÁLISE, SUSPENSO), menu pelo ⋮ ou botão direito para aprovar, voltar para análise, suspender o acesso e demitir (a mesma remoção da tela de equipe), e o formulário de convite. "Convites do escritório" no menu e nas abas do Meu Perfil abre essa aba.
- Coluna nova user_tenant.situacao (migration Version20261020132000); quem está em análise ou suspenso não entra no escritório e vê o motivo na tela de seleção. O acesso passa a conferir as barreiras em ordem (escritório, pedido de exclusão, vínculo, situação). O primário e o Master não têm a situação alterada.
- Drawer da BlueJus IA na pasta com as abas Análise e Relatórios: dez comandos (Raio-X, Prazos, Próximos passos e os demais do desenho 02) e cinco relatórios, cada um rodando no clique e guardando o próprio histórico.
- Cada comando tem a própria fila: pedir de novo com uma análise em andamento ou sem nada novo desde a última não cria outra nem gasta o limite de pedidos.
- As análises dos agentes antigos aparecem no histórico do comando que os substituiu; as rotas por agente continuam funcionando sem misturar com as dos comandos.
- Várias inscrições na OAB por pessoa (desenho 07, VS 18.10.26): uma principal e suplementares, no máximo uma por seccional; card "Registro OAB" com o tipo e a situação de cada uma (Pendente, Confirmada, Não confirmada) e modal "Inscrição na OAB" para adicionar, editar, trocar a principal e remover suplementares.
- Tabela nova inscricao_oab com backfill da OAB atual como principal (migration Version20261020131500); os campos de OAB do usuário passam a ser a cópia da principal. A revisão de OAB do Master continua igual e também atualiza a principal; leitor e UseCases por inscrição prontos para a fila do Master mostrar as suplementares.
- Pasta, aba Documentos: cobrança automática do checklist (desenho 02). Todo dia útil o responsável é cobrado dos documentos pendentes, com no máximo 2 avisos por pasta por dia; procuração e contrato são urgentes; o tom sobe a cada aviso e a controladoria acompanha a partir do 4º.
- Item marcado como entregue sem o documento anexado avisa quem marcou e a controladoria (auditoria).
- Desativar o checklist avisa a controladoria; desativado há 30 dias, o responsável recebe o lembrete de revisar.
- Selo "cobrado Nx" nos itens e a pendência da aba conta os documentos cobrados e ainda não anexados.
- Rotina diária `app:pasta:cobrar-checklist` (cron no `DEPLOY.md`).
- Meu Perfil: a preferência "Sons de alerta" (`perfil.sons`) passa a valer. Desligada, silencia o toque da Central flutuante, o bipe de entrada e saída da presença no cabeçalho e o som do calendário do Dashboard. Ligada, continuam valendo as opções de som de cada um.
- Profile: função Twig `perfil_sons()` (padrão ligado, por usuário e escritório, memória por requisição) e atributo `data-perfil-sons` no elemento raiz de cada um dos três componentes.
- Meu Perfil: ponto de inclusão do selo de apoiador do Contribua (`contribua/_selo_apoiador.html.twig`, opcional).
- Pasta, aba Processo: botão "Vincular apensado" abre o modal de vínculo em modo apenso, com o "Tipo de apenso" (Embargos, Agravo de instrumento, Cumprimento de sentença, Execução, Impugnação, Recurso, Cautelar, Outro); o cartão do apensado mostra "Apensado · Tipo" e o X que o desvincula, com confirmação (desenho 02 VS 18.10.26).
- Pasta: nova coluna `pasta_processo.tipo_apenso`; o vínculo que não é o principal é apensado (sem tipo gravado, "Outro") e apensado nunca vira principal por omissão.
- Pasta, timeline de Dados: cartões do sistema "apensado X (Tipo) vinculado ao processo principal Y." e "apensado X desvinculado.".
- Pasta, aba Dados: a pílula do Processo vinculado passa a contar e listar os apensados, com o tipo, a ação e "classe · tribunal · situação".
- Pasta, aba Push: chips por processo (Todos os processos, Principal e um por apensado, com contagem) antes de Todas/Novas/Geram prazo, e a fonte da movimentação de apensado ganha " · Apensado · Tipo número".
- Pasta: a confirmação de marcar "Administrativo sem processo" com processo vinculado avisa que o andamento passa para a via administrativa.
- Aba Processo: "Editar dados do processo" no próprio cartão (classe, assuntos, jurisdição, órgão julgador, última distribuição, valor da causa e as flags Sim/Não/Não informado de segredo de justiça, juízo 100% digital, justiça gratuita, tutela/liminar e prioridade). O valor manual prevalece sobre o do Datajud, com o selo "manual"; as flags "Sim" viram marcas no cartão; a linha de fonte diz que a integração com o PJe não está configurada. Colunas `*_manual` no `processo` (o Datajud não as sobrescreve) e registro no `audit_log`.
- Segredo de justiça marcado como "Sim" no cartão bloqueia a IA e o link externo do Push, como o sigilo informado pelo tribunal.
- Tabela saida_da_equipe (migration Version20261020136500): toda remoção de pessoa do escritório (tela de equipe, "Demitir" da equipe da conta e "Sair do escritório") grava a data, o motivo e se ela era primária, na mesma transação. Suspender não conta. É a base das saídas do painel do Master.
- Trabalho Externo: "Compartilhar vagas" gera um link público (`/vagas-juridicas/{token}`, só o hash do token é gravado) com as vagas abertas escolhidas, e o modal monta a mensagem para WhatsApp, e-mail, LinkedIn ou copiar.
- Página pública de vagas, sem login: mostra só cargo, local, tipo e áreas das vagas abertas do link; remuneração, escritório, contatos e requisitos não saem do servidor. Visões "Procuro vaga" e "Quero contratar", perguntas frequentes.
- Inscrição "Receba vagas da sua área por e-mail" com consentimento LGPD (data e versão do texto), CSRF e limite de tentativas por IP. Nenhum e-mail é enviado por esta entrega.
- `security.yaml`: `^/vagas-juridicas` com `PUBLIC_ACCESS`. `framework.yaml`: limitador `vagas_alertas`. Migration `Version20261019160801`: tabelas `trabalho_externo_link_vagas` e `trabalho_externo_interessado`.
- "Divulgar vaga(s)": qualquer pessoa que vê a vaga aberta divulga; "Indicadas por" leva o primeiro nome de quem gerou o link. Cada canal usado (WhatsApp, E-mail, LinkedIn, mensagem copiada, link) soma uma divulgação e entra no histórico da vaga (`POST /trabalho-externo/api/vagas/divulgacao`).
- Trabalho Externo: aba Vagas, ao lado de Demandas. A Central publica vagas na hora; o escritório usa "Divulgar uma vaga" e a vaga espera a aprovação da Central (aprovar, não aprovar com motivo, pausar, retomar, marcar como preenchida, encerrar), com histórico da oferta.
- Trabalho Externo: oferta relâmpago com prazo em minutos e cronômetro, visível só para a Central; o período de divulgação e a oferta vencem sozinhos, sem tarefa agendada.
- Trabalho Externo: quem oferece pode esconder dados de contato da vaga; o que fica escondido não sai para os outros escritórios.
- Trabalho Externo: configuração interna das vagas (tempo padrão, divulgação máxima de vagas de escritório, mínimo de candidatos enviados e avisos).
- Migration `Version20261019132051`: tabelas `trabalho_externo_vaga` e `trabalho_externo_vaga_historico` e a coluna `trabalho_externo_configuracao.vagas`.

### Alterado

- Revisão de OAB do Master (`/admin/platform/oab`) passa a listar por inscrição (principal e suplementares), com o selo PRINCIPAL ou SUPLEMENTAR, número/UF, usuário, situação e data da verificação.
- Confirmar, reverter e re-verificar agem pelo id da inscrição (`ConfirmarInscricaoOabUseCase`, `ReverterInscricaoOabUseCase`, `VerificarInscricaoOabUseCase`); a principal segue espelhada no usuário. Id inexistente devolve 404.
- Confirmar e reverter valem para o número e a UF exibidos na fila: se a inscrição mudou depois, a ação é recusada com aviso.
- Ficam sem uso, para remover depois: `UserRepository::buscarParaRevisaoOab` e `contarParaRevisaoOab`, `ConfirmarOabManualmenteUseCase` e `ReverterOabUseCase`.
- Pasta: os prazos estimados lidos dos registros ("prazo de N dias") passam a usar o calendário do sistema (`CalendarioDoSistema` da Agenda) e a UF do escritório (`Tenant::estado`), pelo serviço `DiasUteisDoEscritorio`. Não é dia útil: fim de semana, feriado nacional (inclui Sexta-feira Santa, que faltava), feriado estadual da UF e o recesso. Ponto facultativo (Carnaval, Corpus Christi), dias de tribunal, eleições e comemorativas continuam úteis.
- Prazo em dias corridos que termina em dia não útil passa para o próximo dia útil (CPC art. 224, §1º). Data escrita pelo advogado, audiência, "amanhã" e "hoje" não mudam.
- A regra nova só vale para registros criados a partir de `PRAZOS_CALENDARIO_DESDE` (variável de ambiente, data `AAAA-MM-DD`). Vazia ou inválida, nada muda: o cálculo é o de antes, inclusive na releitura automática dos prazos já gravados. Parâmetro `prazos_calendario_desde` em `config/services.yaml`; linha comentada no `.env`. Sem migration.
- Só passa a valer quando `PRAZOS_CALENDARIO_DESDE` for definida no deploy (o dia seguinte ao deploy); valor inválido desliga e avisa no log.

### Corrigido

- Seletores de responsável (Chamado, Pasta, Meta e Kanban) passam pelo ColaboradoresAtribuiveis: quem está suspenso ou em análise na equipe da conta não é oferecido nem aceito como atribuição nova, e editar um registro mantém quem já estava atribuído (antes o chamado perdia a responsável suspensa ao salvar, e a meta e o Kanban ofereciam suspensos).
- Login: o Master com mais de um escritório volta a cair na seleção do escritório depois de entrar (pelo formulário ou pelo lembrar-me), em vez de receber acesso negado no Expediente.

### Segurança

- Google Agenda: a conexão pede só os escopos da agenda (sem herdar outras autorizações) e recusa e revoga token com permissões além das pedidas; o `id_token` tem cliente, emissor e validade conferidos; sem a chave que cifra o token a integração fica desligada e um retorno sem como guardar revoga a autorização em vez de dar erro; desconectar respeita a trava da sincronia; limitador nas rotas `/agenda/google/*`.

## [2.9.0] - 2026-10-20

### Adicionado

- Página Meu Perfil conforme o desenho 07 (VS 18.10.26): nome em caixa alta com os selos MASTER e USUÁRIO PRIMÁRIO/SECUNDÁRIO, aviso de cadastro incompleto com percentual e o que falta, grade de dados conforme o vínculo (CLT, associado, PJ, sócio, estagiário), copiar e-mail, CPF, CNPJ e telefone.
- Modal "Editar informações" com vínculo com o escritório (só o usuário primário ou o Master troca o tipo), frase do perfil, telefone/WhatsApp e as datas do contrato conforme o vínculo; tabela nova vinculo_no_escritorio e telefone/revisado_em no perfil (migration Version20261020131000). Alterações auditadas.
- Card Preferências (idioma, notificações no sistema, sons de alerta e resumo diário por e-mail, gravadas por pessoa) e revisão mensal do cadastro.
- Trabalho Externo, aba Demandas: marcações pessoais por demanda (seleção em lote, estrela, importância calculada com escolha manual, lixeira, marcar como lida ou não lida, excluir da própria lista e desfazer em 8 segundos). Nada disso muda a demanda para os outros participantes.
- Trabalho Externo, chat da demanda: seleção de mensagens, favoritas, lixeira pessoal que se esvazia sozinha em 30 dias, excluir definitivamente e apagar para todos (pelo autor ou pelo Master).
- Migration `Version20261019120126`: tabelas `trabalho_externo_marcacao` e `trabalho_externo_marcacao_mensagem` e a coluna `trabalho_externo_mensagem.apagada_em`.

## [2.8.0] - 2026-10-20

### Adicionado

- Agenda nova: acertos finais contra o desenho 09: dica ao passar o mouse nos compromissos do Mês, da Semana e do Dia; contagem por calendário em qualquer data; lista de @ reabre ao clicar no campo; menu do dia pelo teclado (Menu, Shift+F10) e por toque longo no celular; botão direito só no Mês, como no desenho; lembretes refeitos em outras abas na hora e clique no push foca a aba aberta; avisos da Agenda na Central com o tipo azul do desenho.
- Agenda nova: a grade mostra também os prazos e audiências cumpridos das pastas, riscados como concluídos; os lembretes continuam só com os abertos.
- Agenda nova: "Avisar no Chat" também no prazo e na audiência de pasta, com o atalho para a pasta (só para quem vê as pastas).
- Agenda: o aviso do colega no Chat sai com o título "Agenda: <compromisso>" e o resumo no corpo (antes, os dois saíam trocados).
- Master: bloco "Nova campanha de e-mail" do desenho 05 na seção "Comercial e e-mails", com os modelos do desenho (convite, vagas, agradecimento, novidades, newsletter e as cópias em blocos dos e-mails das automações) e os modelos próprios do Master: "Novo modelo", "Duplicar", "Importar HTML", "Salvar modelo" e "Excluir", com trilha de auditoria sem o conteúdo.
- Master: editor de blocos (título, texto, imagem, botão, notícias, 2 colunas e divisor), prévia do e-mail que atualiza enquanto se digita, "Baixar HTML" e "Enviar teste" (só para o próprio Master, até 10 por hora).
- E-mails: o HTML importado é sanitizado ao salvar e em toda montagem (sem script, eventos, links que não sejam http(s) ou mailto, e estilos que buscam recursos de fora) e sai sempre com o rodapé legal.
- E-mails: o Carteiro ganha o layout do conteúdo (padrão, linhas e cru); automações e demais consumidores seguem no padrão, sem mudança no que enviam.
- Master: no bloco "Nova campanha de e-mail" do desenho 05, a escolha do público (Base de contatos, Usuários primários, Usuários secundários, Todos os cadastrados, Importar lista CSV e Individual), a contagem de destinatários sem repetidos e sem descadastrados, a frequência (envio único, semanal, quinzenal ou mensal), o agendamento e o botão "Enviar campanha", com confirmação.
- Master: bloco "Monitoramento" com a lista das 12 últimas campanhas (nome, modelo, público, data, total e estado); os números de entregas, aberturas e cliques ficam para a próxima fatia.
- E-mails: as campanhas saem pelo servidor em lotes de até 10 por minuto, com teto diário próprio (1.000 por padrão) e sem acumular fila; nada atrasado é recuperado (agendamento com mais de 24 h de atraso é cancelado, a recorrente pula para a próxima data).
- E-mails: no CSV e no Individual só entra quem tem conta ativa ou confirmou o endereço na lista de campanhas; a regra vale de novo a cada envio da recorrente.
- E-mails: a chave `COMERCIAL_CAMPANHAS_LIGADAS` nasce desligada (recusa o envio e, desligada, cancela as campanhas ativas) e o comando `app:comercial:encerrar-campanha <id>` encerra uma campanha sem deploy; o que já estava na fila não sai.
- LGPD: destinatários de campanha com mais de 24 meses ficam com o endereço em hash e sem o nome.
- Indicar o BlueJus: a conta criada pelo "Criar minha conta" por quem chegou pelo link curto `/i/{codigo}` fica ligada a quem indicou (colunas novas `indicacao.indicado_user_id`, uma vez por conta com índice único parcial, e `indicacao.por_cadastro`, que mantém a atribuição fora dos envios mesmo se a conta nova for apagada).
- Ouvinte do evento `ContaCriadaPeloCadastro` no domínio Indicação: lê o código da sessão, tira a chave depois de usar e nunca derruba o cadastro (falha só vai para o log). Código inexistente, de pessoa inativa ou da própria conta nova é ignorado; a pausa não impede, porque atribuir não envia nada.
- A atribuição conta em "Viraram conta" e em "Suas indicações" (cada conta uma vez só), mas não nos limites, no alerta de disparo alto nem nas contagens de envio do painel.
- Indicar o BlueJus: item no menu do usuário (para todos os logados, com ou sem escritório) que abre a janela do desenho, com convite por e-mail (modelo fixo pelo Carteiro, lista `indicacao`, com descadastro), WhatsApp e cópia do link curto `/i/{codigo}`, e a lista "Suas indicações" com "Conta criada" ou "Enviada".
- Regras: cadastro completo para indicar (nome com duas palavras e CPF; o telefone passa a valer quando o Meu Perfil tiver o campo), pausa global, pausa por pessoa, limite de 20 por dia e 200 por mês em janela móvel, contagem travada por pessoa contra envio simultâneo.
- Alerta "Disparo alto de convites" no sino dos Masters quando a contagem de 24h de alguém cruza o alerta configurado.
- Domínio novo `App\Indicacao` (tabelas `indicacao`, `indicacao_codigo`, `indicacao_config`, `indicacao_pausa`, `indicacao_alerta`) e os UseCases do card "Indicações do BlueJus" do Painel do Master (a tela do card chega em outra entrega).
- Link curto `/i/{codigo}` público: guarda o código na sessão e leva ao cadastro.
- Relatório mensal de pastas paradas (GET /expediente/pastas-paradas e /pdf, módulo Expediente): as pastas ativas sem movimentação há mais de 30 dias, da mais parada para a menos, com quatro cartões (pastas paradas, mais de 90 dias, sem contrato, sem processo), a tabela-resumo e um cartão por pasta com nível (Acompanhar, Atenção, Crítico), pré-análise (abertura, última movimentação, andamento, processo, contrato, documentos e financeiro) e sugestão. A última movimentação é a mais recente entre as movimentações dos processos, o Push, os registros de pessoas e a entrada na fase atual do andamento; sai da lista a pasta com andamento encerrado ou, sem andamento, com o processo arquivado. Cada leitor vê só as pastas que pode ver, e o financeiro só aparece para quem pode vê-lo.
- Envio automático pelo comando app:pastas:relatorio-pastas-paradas (primeira segunda-feira do mês, a partir das 10h, uma vez por escritório; --dry-run e --tenant): avisa no sino e na Caixa da Central (tipo relatorio_pastas_paradas) cada responsável com as pastas dele e a Controladoria e os primários com a lista, só quem tem o módulo Expediente. O mês é gravado antes dos avisos (tabela relatorio_pastas_paradas_envio, INSERT com ON CONFLICT), então duas execuções não duplicam. Linha do cron em DEPLOY.md.

## [2.7.0] - 2026-10-20

### Adicionado

- Agenda: lembretes por push com o navegador fechado (Service Worker `sw-lembretes.js`, inscrição em `POST /agenda/push/inscrever`, varredura a cada minuto pelo Messenger sem cron, envio sem repetição); comando `app:agenda:push-varredura`; tabelas `agenda_push_inscricao`, `agenda_push_enviado` e `agenda_push_varredura`; dependência `minishlink/web-push`.
- Master: seção "Comercial e e-mails", com o bloco "Automações" do desenho 05: ligar e desligar cada automação, escolher o atraso, "Simular novo cadastro", "Últimos disparos" (com o destinatário mascarado) e a prévia de cada modelo.
- E-mails: envio pela fila própria do Comercial, com limite por minuto e por dia, rodapé legal em todo e-mail, link "Não quero mais receber" e cabeçalhos de descadastro em um clique.
- E-mails: boas-vindas ao confirmar o cadastro e ao aceitar um convite, uma vez só por pessoa e escritório; dicas 7 dias depois (nascem desligadas).
- LGPD: confirmação de endereço (double opt-in) reaproveitável por qualquer lista, com a prova do consentimento guardada; o rastreio de aberturas e cliques fica desligado até a Política de Privacidade citá-lo.
- Explorador de documentos da pasta: o menu de um item ganha "Encaminhar via Chat I.A" (desenho 02, D:5071), logo depois de "Copiar caminho". Numa pasta do explorador encaminha a seção; num arquivo, o documento. Abre a tela "Despachar via Chat I.A" da Central. Só aparece com a Central na página e fora da pasta excluída.
- "Encaminhar via Chat I.A" nos registros da pasta (desenho 02, D:1405, D:1936, D:2463, D:6305, D:6869 e D:6958): botão ↪ espelhado no cartão de registro das abas Dados, Detalhes e Financeiro, item no menu do registro (Dados e Financeiro, depois de Copiar texto), no ⋮ da observação de Detalhes (entre Copiar texto e Citar no novo registro) e no ⋮ do arquivo do Financeiro (depois de Copiar nome do arquivo). O clique dispara `bj-central:despachar` com `{pastaId, tipo, itemId}` (`public/js/pasta-encaminhar.js`); só aparece com a Central disponível e fora da pasta excluída.
- "Encaminhar via Chat I.A" nas metas e nos prazos (desenho 02, D:3737 e D:6561): item no ⋮ da meta da aba Metas (depois de Editar nome, antes de Copiar link), no ⋮ do prazo do trilho "Próximos prazos" da aba Dados (logo depois de Ver nas metas; a meta vai como `meta`, o prazo registrado como `prazo`). O clique dispara `bj-central:despachar` com `{pastaId, tipo, itemId}`; só aparece com a Central disponível e fora da pasta excluída.
- Minhas Metas: item "Encaminhar via Chat I.A" por último no ⋮ de cada cartão (R223). O clique dispara `bj-central:despachar` com a pasta e a meta; só aparece com a Central disponível e fora da pasta excluída.
- Pasta, aba Metas: em "Responsáveis nas metas", cada pessoa vira um botão que abre a conversa 1:1 no Chat I.A (desenho 02, L.1686; `bj-central:conversar`). O resumo agrupa pelo usuário, não mais pelo nome.
- Tela "Despachar via Chat I.A" na janela da Central (desenho BC:6218-6238): cartão do item relido pelo servidor (`GET /central/encaminhar/item`), instrução, prioridade Normal, Urgente ou Para hoje e "Para quem?" só com quem vê a pasta; ao escolher, envia, abre a conversa e avisa "Despachado para NOME.".
- API da janela `window.BJCentral` (`abrir`, `despachar`, `conversar`) e os eventos `bj-central:despachar` e `bj-central:conversar`, onde o lançador flutuante está na página. Os itens de menu nas telas da pasta vêm nos próximos PRs.
- Mensagem de despacho mostra o chip "Pasta N" (BC:6041), que abre a pasta, a partir da referência do servidor; despacho de pasta sem acesso aparece apagado como "Item de pasta sem acesso".

### Corrigido

- Login: o painel de contas do menu e os mapas do Master não viram mais destino depois de entrar; um quadro interno com a sessão vencida mostra a tela de login em vez de uma mensagem técnica.
- Login: depois de entrar, o sistema só volta para uma página de verdade (Expediente, Agenda, pasta, Clientes, Cobrança e as demais telas); endereço de dados, download ou exportação leva à página inicial.
- Login com várias abas abertas: um aviso automático de outra aba não apaga mais a página que a pessoa tentava abrir.
- Sessão vencida: o sino de notificações e o alerta do ponto param de consultar o servidor até a pessoa entrar de novo.
- Cadastro do cliente: o seletor de autores da pasta tem ordem fixa (o principal primeiro, depois o nome e, no empate, o id). Antes a ordem vinha da tabela de ligação sem ordenação e podia trocar entre aberturas, o que também deixava instável o teste `ClienteCadastroControllerTest::testAutores`.

## [2.6.0] - 2026-10-20

### Adicionado

- Agenda: botão direito nas datas do sistema (feriados, recesso, tribunais, comemorativas, aniversários) com Editar nome, Ocultar da agenda, Acrescentar feriado ou data e Restaurar datas do sistema; vale para o escritório e exige a permissão de Feriados e Folgas. Não altera a tabela de feriados do Ponto nem o cálculo da jornada.
- Banco: tabela `agenda_data_ajuste`.
- Agenda: lembretes com som em qualquer tela (cartão no canto com "Ver na agenda" ou "Abrir pasta" e "Lembrar em 10 min", e notificação do navegador quando permitida), para os compromissos da pessoa e os prazos e audiências de hoje com hora; endpoint `GET /agenda/lembretes`; "Testar lembretes" na lateral da Agenda.
- Busca rápida (Ctrl + K) em toda página logada, não só na pasta: a janela, o CSS e o JS entram pelo parcial global `layout/_globais/busca_rapida.html.twig` (para quem tem o módulo Pastas e um escritório atual) e saíram do `pasta/show.html.twig`. Abrir leva para a pasta; pasta trancada continua com o aviso de sigilo e o "Pedir acesso".
- Única exceção: com o foco na descrição ou no comentário do cartão do Kanban (Quill com botão de link, que usa Ctrl + K para inserir link), o atalho fica com o editor.
- Busca rápida na página da pasta (Ctrl + K): janela do desenho 02 Expedientes que acha pasta pelo número (ou "Pasta <número>"), cliente pelo nome ou CPF/CNPJ (com ou sem pontuação) e processo pelo número (todos os vinculados), sem acento e sem caixa. Até 8 resultados, só das pastas do alcance da pessoa. Pasta trancada pelo cadeado para quem busca aparece com o cadeado e só com número, cliente e CPF/CNPJ: casa só por eles (nunca pelo processo nem pela ação) e abre na tela "Pasta trancada", com o pedido de acesso de lá.
- Rota nova `GET /expediente/busca-rapida?q=` (`expediente_busca_rapida`), JSON, exige o módulo Pastas.
- Cabeçalho: no painel "quem está on-line", o usuário primário escolhe depois de quanto tempo sem atividade a equipe aparece ausente (15 min, 30 min, 1 h ou 2 h), como no desenho 03. Sem escolha, continua 1 hora.

### Corrigido

- Dashboard da equipe com cadeado de pasta (spec pasta-cadeado, D1 e D3): as metas de pasta Oculta para quem olha saem do card "Metas ativas", da "Meta global batida" e das colunas de metas da tabela (total, ativas, vencidas, prazo próximo, período anterior, "Em revisão" e "Tempo médio"), como já saíam da lista /tarefas/equipe a que os números levam. Os ids das pastas ocultas vêm de AcessoAPasta::idsOcultosPara, numa consulta por requisição. O primário e quem tem nível na pasta continuam contando tudo.
- Dashboard da equipe com cadeado de pasta (D1): as pastas Ocultas para quem olha também saem do card "Demandas urgentes", das colunas "Total demandas" e "Demandas ativas" (e do período anterior), do extra "Pastas urgentes" e do histórico do card "Pastas criadas", como já saíam das listas do Expediente a que os números levam. A foto diária (comando de fotografia) continua contando o escritório inteiro.
- Quem tem ao menos uma pasta Oculta não recebe as setas de Vencidas e Prazo próximo (nem as pílulas do Total) que comparam com a foto diária do escritório inteiro: a diferença revelaria a meta oculta. Quem não tem pasta oculta segue vendo as setas como antes.
- Tarefa::getPrazoInfo conta os dias pela RegraDoPrazo (dias de calendário, sem a hora gravada no prazo): um prazo de ontem às 23:59 não aparece mais como "Vence hoje" na tela da meta enquanto a Pasta mostra "Vencido há 1 dia". O formato do retorno (dias, cor, texto) não muda.
- Login: depois de entrar, o sistema não leva mais a uma página de dados (como o contador do sino); com a sessão vencida, os pedidos automáticos da tela recebem aviso de sessão terminada em vez de virar o destino do login.

## [2.5.0] - 2026-10-20

### Adicionado

- Agenda nova (`/agenda/nova`): modal de criar e editar compromisso do desenho 09, com tipo (Compromisso, Audiência, Reunião, Prazo), dia inteiro, "Equipe do escritório" ou "Só eu", pasta pelo número, lembrete, repetição, participantes e "Avisar no Chat I.A" com @colega; pergunta "Compartilhar com a equipe?" ao criar em Minha agenda; "Avisar no Chat" e "Excluir" no detalhe.
- Agenda: endpoints `POST /agenda/compromissos/novo`, `/{id}/salvar`, `/{id}/excluir` e `/{id}/avisar`.
- Agenda: a entidade Evento passa ao domínio `App\Agenda\Entity`; o histórico da auditoria acompanha a troca de nome da classe.
- Banco: colunas `tipo`, `pasta_id`, `lembrete_minutos` e `avisados` na tabela `evento`.
- Tela de entrada refeita pelo desenho 10: painel "Segurança e privacidade", selo de criptografia, frase do dia, aviso de Caps Lock e "Manter conectado".
- Recuperação de senha por código de 6 números enviado por e-mail, válido por 15 minutos, com 5 tentativas; trocar a senha encerra as outras sessões.
- "Criar minha conta e escritório" na própria tela: a conta nasce já logada, sem OAB; o e-mail de confirmação segue em paralelo e a conta fica com o e-mail "a confirmar" até o clique.
- O cadastro grava o aceite dos Termos de Uso e a ciência da Política de Privacidade, cada um com versão e data.
- "Falar com suporte" na tela de entrada: a mensagem fica registrada e avisa no sino quem o Master escolheu.
- Ferramentas só do Master na tela de entrada: editar, ocultar e restaurar os links do rodapé e escolher quem recebe o suporte.
- Depois do login, a pessoa volta para a página que tentou abrir (endereços de fora do sistema são recusados).
- Cadeado completo da pasta (spec docs/specs/pasta-cadeado.md): o Master e o primário escolhem, pelo ⋮ da pasta ("Acesso · Primário"), ocultar a pasta para toda a equipe ou dar Ocultar, Visualizar ou Editar por pessoa. Substitui a tranca binária da Lista (`pasta.trancada_em/por`), migrada para o cadeado "Ocultar para todos" e removida.
- Teto do cadeado no `PermissionChecker::canAccessResource` para `pasta` (depois dos bypasses e antes do `ResourceAccess`): um pedido de acesso genérico aprovado não fura o cadeado. Barreira de rota (`BarreiraDoCadeadoListener`) com o resolvedor de pasta compartilhado (`PastaDaRota`) e teste de arquitetura das rotas de pasta.
- Tela "Pasta trancada" para quem está oculto, faixa de somente visualização com "Pedir para editar" e pedido de acesso com estados (pendente, liberado para visualizar ou editar, recusado), janela de 24 horas e avisos no sino para os primários e para quem pediu.
- Fora da pasta: a Lista, a busca, o CSV, a tela do processo e a busca do agente de IA mostram da pasta oculta só o número e o cliente; o Push global e as Minhas Metas deixam de mostrar o que é dela; a auditoria do escritório esconde o conteúdo das linhas dela; a imagem embutida em peça dela é recusada; pasta com cadeado sai do sync do Drive.
- Modal Marcadores da pasta: a busca ganha a linha "Criar marcador" quando o texto não bate com nenhum marcador; cria pela rota `expediente_marcador_criar` (módulo Expediente e CSRF), e o novo marcador já entra marcado. A busca passa a ignorar acento.
- Aba Detalhes da pasta: card "Pontos do relatório inicial" (objetivos do cliente, acordos iniciais, resultado esperado), com selo e botão "Completar no relatório", calculado por `PontosDoRelatorioInicial` sobre todas as observações do Relatório inicial de Atendimento.
- O card se atualiza sozinho quando a pessoa envia, responde, edita ou exclui uma observação (rota GET `pasta_detalhes_pontos_relatorio`, mesma permissão de ver a pasta), e acende ou apaga a pendência da aba Detalhes.
- Linha vermelha da aba Detalhes quando falta algum ponto do relatório inicial (`PastaPendenciasOutput`); a mesma pendência entra no resumo impresso da pasta. Decisão do dono (T2, 20/10): a linha vermelha fica como no desenho, mesmo acendendo em cerca de 83% das pastas ativas.
- Sai da aba Detalhes o card "Como usar esta aba", que o desenho não tem.
- Cabeçalho: atalho de bater ponto na sua linha do painel de presença (desenho 03 VS 18.10.26): "Bater ponto", "Em intervalo desde", "Em jornada desde" e "Jornada X às Y". Usa a batida de sempre (`POST /ponto/batida`), com a mesma cerca permissiva, prazos e avisos da tela do ponto; não aparece na própria tela do ponto.
- Atalho de ponto: "Regularizar ponto de ontem" quando ontem ficou com entrada e sem saída num dia em que a folha oferece o "+" (leva ao pedido de esquecimento já preenchido); a confirmação da saída avisa o descanso mínimo do escritório antes da próxima entrada, quando a validação de interjornada está ligada.
- Ponto: rota de leitura `GET /ponto/estado-do-dia` com o estado do ponto de hoje da própria pessoa (a escolha da folha, tenant explícito).
- Ponto: a lógica pura da batida (posição com prazo, cerca, atraso, envio e leitura da resposta) saiu do script da tela para `public/js/ponto-batida.js`, sem mudar o comportamento; a tela avisa se o módulo não carregar.
- Aba Push da pasta: cartão "Avisar cliente" na coluna direita (desenho de 18/10), com os e-mails do cliente principal da pasta (lista por cliente, vale em todas as pastas dele): até 5, um principal (estrela), rótulos Pessoal, Trabalho, Familiar e Outro, switch "Recebendo avisos" / "Pausado" e remover com confirmação. O e-mail da ficha do cliente aparece como "Cadastro · principal" até a primeira alteração. E-mail descadastrado pelo cliente (assunto push_cliente) aparece com o selo "Descadastrado pelo cliente" e o switch travado. Histórico de envios da pasta (6 mais recentes). Rotas em /pasta/{id}/push/cliente (exigem editar a pasta e CSRF).
- Cartão da Análise IA: "Enviar ao cliente" / "Reenviar ao cliente" e "Enviado dd/mm às HH:MM", só na análise concluída e não interna. Modal "Enviar ao cliente" com Para, Cópia (CC) da Controladoria travada, Assunto, Mensagem padrão editável e o checkbox obrigatório "Revisei e corrigi o conteúdo". O envio sai um e-mail por destinatário (cópia da Controladoria só no primeiro), Responder para o responsável da pasta, remetente com o nome do escritório e o link "Não quero mais receber estes avisos" (List-Unsubscribe). Sem Controladoria cadastrada, envia e avisa o primário no sino. Limites: assunto até 200 caracteres, mensagem até 20.000, no máximo 10 envios por pasta por hora, e a mesma análise ao mesmo e-mail em 2 minutos não sai de novo. Exige editar a pasta e a BlueJus IA.
- Controladoria e envio isolados atrás de ControladoriaDoEscritorioInterface (provisória: ninguém, até o #75) e EnvioDeEmailAoClienteInterface (provisória: Symfony Mailer síncrono, espelhando a MensagemDeEmail do Carteiro da frente Comercial e e-mails).
- Migration: tabelas cliente_email e envio_ao_cliente (incluídas na purga do escritório).
- Aba Push da pasta, cartão "Avisar cliente": bloco "Envio automático" (desenho de 18/10) com as chaves "Novas movimentações", "Audiências e intimações" e "Resumo semanal", por cliente (valem em todas as pastas de que ele é o cliente principal) e desligadas por padrão, e a linha fixa "Análise da BlueJus IA" com o selo "Só manual". Sem e-mail cadastrado, as chaves ficam esmaecidas e o clique abre o cadastro. Rota POST /pasta/{id}/push/cliente/automatico (editar a pasta e CSRF).
- Ao fim de cada captação do DJEN, o cliente com "Novas movimentações" ligada recebe por e-mail as movimentações novas da pasta (tipo, data, órgão e o texto oficial até 4.000 caracteres); com "Audiências e intimações", só as intimações e as designações de audiência. Um e-mail por e-mail ativo do cliente (pausado e descadastrado ficam de fora), cópia da Controladoria na primeira mensagem, Responder para o responsável da pasta, remetente com o nome do escritório e o "Não quero mais receber estes avisos". Segredo de justiça não leva conteúdo. A mesma movimentação não sai duas vezes para o mesmo cliente. Sem Controladoria, envia e avisa o primário uma vez por execução.
- Comando app:push:resumo-semanal-cliente (--tenant, --dry-run): toda segunda-feira, o resumo das movimentações da semana anterior de cada pasta cujo cliente ligou a chave, uma vez por semana. Linha de cron no DEPLOY.md.
- Histórico de envios da pasta: "Envio automático: intimação de dd/mm", "…: movimentação de dd/mm", "…: resumo semanal de dd/mm a dd/mm".
- Migration: tabela cliente_envio_automatico (auditada; incluída na purga do escritório).

### Alterado

- Agenda: `/agenda` passa a abrir a tela nova (desenho 09); o calendário antigo (FullCalendar) sai. Lista, detalhe, novo e editar antigos continuam no ar.
- Agenda: arrastar e soltar compromissos na grade (Mês, Semana, Dia) e botões Concluir, Cancelar compromisso (avisa os participantes) e Reabrir no detalhe.
- Agenda: o editor de legendas de cor sai, substituído pelos calendários com cor fixa do desenho; a cor dos eventos antigos é preservada.
- Ponto: quem está com o ponto aberto hoje em outro escritório não bate a entrada neste; a resposta diz em qual escritório registrar a saída antes. Só valem os escritórios com vínculo ativo e módulo de ponto; a virada do dia solta a trava, e o pedido de esquecimento pendente não solta (decisão do dono, 19/10).
- Ponto: a interjornada e o repouso mínimo passam a ser contados com o escritório explícito na consulta, sem depender do filtro de escritório.

## [2.4.0] - 2026-10-20

### Adicionado

- Carteira (desenho 1B): item "Exportar lista (.xlsx)" no menu "⋮" do cabeçalho (rota GET `cobranca_carteira_exportar`). A planilha traz a lista de cobranças da tela inteira, sem paginação, com a busca, o filtro de Estado e a ordenação atuais; colunas da tela (identificação e descrição do objeto, pessoa cobrada, estado, pronto para encerrar, saldo, vencido, tem documentos), valores em número e nome de arquivo `carteira-{id}-{data}.xlsx`. Teto de 5.000 linhas: acima disso, volta para a carteira com aviso para recortar a lista. Mesma guarda da tela da carteira; o "⋮" passa a aparecer também para quem só lê a carteira, só com o exportar.
- Objeto (desenho 1A): a área vazia da aba Documentos mostra os chips de exemplo do desenho (Boletos, Notificações, Acordos assinados, Comprovantes).
- Contribua C2: página "Quem somos e contribua" (/contribua) com espaço e planos, apoio voluntário por PIX (QR e copia e cola gerados no servidor), pergunta anônima de motivo, Quem somos, Suporte e Sugestões (o Master atende e responde).
- Item "Contribua · PIX" no menu do avatar e título na barra azul.
- Aviso de espaço no topo de toda tela para o usuário primário, a partir da faixa Alerta (padrão 90%), uma vez por dia.
- Contribua C1: planos de espaço (Free 10 GB, Essencial 20 GB, Profissional 50 GB, Avançado 100 GB), espaço por escritório com limite próprio do Master ou sem limite, e faixas de uso 70/90/95/100.
- Bloqueio de novos envios quando o escritório passa do limite, num ponto único do armazenamento; consultar, baixar e excluir continuam liberados. O bloqueio nasce desligado e o Master o liga quando quiser. O escritório do dono do sistema (id 1 em produção) nasce sem limite.
- A importação do Drive interrompe a pasta ao encontrar o espaço esgotado, em vez de baixar os arquivos seguintes à toa.
- Pasta, aba Detalhes: item "Enviar no Chat I.A" no menu da observação (desenho 02, L.6872). Ele abre a Central de Comunicação flutuante (evento `bj-central:abrir`) e copia "Pasta N · autor · data" e o texto (até 900 caracteres) para colar na conversa.
- Toda janela, menu ou pop-up sem botão de fechar ganha um X no canto (protótipo do Designer, "X de fechar em toda janelinha"): fecha pelo botão próprio da janela, ou com Esc e um clique fora. Reconhece o fechar do Bootstrap e respeita `data-sem-x="1"`. Script e CSS globais em `public/js/fechar-janelas.js` e `public/css/fechar-janelas.css`, pelo parcial `layout/_globais/fechar.html.twig`.
- Pasta, trilho de Clientes: selo "CPF duplicado" (ou "CNPJ duplicado" para PJ) quando outro cliente vinculado à mesma pasta tem o mesmo documento, comparado só pelos dígitos (serviço `ClientesDuplicadosDaPasta`, desenho 02 VS 18.10.26).
- Pasta, cartões do Registro, do Financeiro e de Detalhes: presença do autor (ponto no avatar e rótulo Disponível, Ocupado, Ausente ou Off-line), a partir do batimento da Central; clicar no próprio rótulo abre o Chat I.A.
- Ocultar aba da pasta: o usuário primário (ou o Master) clica com o botão direito em qualquer aba da pasta e escolhe "Ocultar para toda a equipe", "Ocultar para…" (marca quem deixa de ver) ou "Mostrar para todos". A regra vale só para aquela pasta.
- Para quem está oculto, a aba e o conteúdo dela não aparecem e as ações daquela aba são recusadas pelo servidor. Com o Financeiro oculto, o financeiro também sai do resumo impresso, das pendências e da análise; com o Push oculto, sai o link externo do Push.
- Quem configura vê um ícone de olho cortado na aba com regra, com quantas pessoas ela está oculta.
- Painel do Master, "Planos e limites": cartões com os planos do catálogo (Free, Essencial, Profissional e Avançado), preço por mês, espaço, usuários e quantas contas usam cada um; "Editar plano" muda nome, espaço, preço, limite de usuários, descrição e situação (o Free continua grátis e ativo).
- Menu da conta: "Editar limite de armazenamento" (ou sem limite) e "Definir limite de usuários", com justificativa obrigatória que vai para a auditoria da conta.
- "Contas e escritórios" e "Armazenamento" mostram o plano, o limite, a % da cota, a faixa e a previsão de cada conta; o ranking ganha "Editar limite".
- Faixas de alerta configuráveis (Atenção, Alerta, Crítico, Bloqueio) e a chave do bloqueio de envio, desligada, com o aviso ao lado.
- Visão geral: o KPI de armazenamento mostra o espaço contratado, o livre e a barra pela faixa; o botão "Segurança e auditoria" já abre com o total de registros.
- Trilha do Master: "Limite de armazenamento", "Limite de usuários", "Plano alterado", "Faixas de alerta alteradas" e o "Alerta de consumo" do Sistema.
- Convite do escritório: com o bloqueio ligado, o escritório que chegou ao limite de usuários não convida mais ninguém.
- Painel do Master, nova aba "Telas e recursos" (desenho Perfis 1.2): o Master liga e desliga, para todas as contas, 19 itens do catálogo (10 telas, 7 itens do menu do usuário e 2 funções). Desligar pede o motivo exibido aos usuários e, opcionalmente, a data em que volta sozinho; religar é um clique. Expediente (lista de pastas) e Meu Perfil são essenciais e não desligam.
- Nova tabela global recurso_estado (uma linha por chave; sem linha = ativo). Desligado com data volta a valer como ativo no dia seguinte, sem tarefa agendada.
- Quem não é Master deixa de ver o item desligado (menu lateral, barra de atalhos, menu do usuário, botão Peticionar, BlueJus Intelligence da pasta) e, ao abrir a rota de uma tela desligada, recebe a página "em preparação" (503); chamadas de API da mesma função recebem 503 em JSON. O link público de convite do Trabalho Externo e a Política de Privacidade continuam abertos.
- O Master continua vendo tudo: o item desligado aparece apagado com contorno vermelho tracejado e a tela desligada mostra uma faixa vermelha fixa.
- Cada desligar e religar vai para a trilha de auditoria do painel como "Desativou X" e "Reativou X".
- Peticionar (desenho 07): botão "Voltar à pasta" no cabeçalho; menu de três pontos e de botão direito em cada documento (Abrir, Renomear, Baixar, Classificar e Excluir para a lixeira), pelas rotas que a aba Documentos já usa (`pasta_documento_edit` e `pasta_documentos_excluir_lote`).
- Peticionar: barra do documento selecionado com nome (duplo clique renomeia), tamanho e data, Baixar e Excluir; tamanho do arquivo e ícone por tipo em cada linha.
- Peticionar: soltar arquivos na lista envia pela rota do "Adicionar peça" (`pasta_peticionar_upload`), com os mesmos formatos, token e categoria padrão do modal; dica do desenho na lista vazia.
- Peticionar: a lista mostra o nome do arquivo da aba Documentos (o que o Renomear grava), e não mais o título antigo.
- Aba Push da pasta: cartão "Avisar quando chegar" na coluna direita (desenho 1.2.3), com três chaves por pasta: "Responsável da pasta", "Por e-mail" e "Análise da BlueJus IA" (POST /pasta/{id}/push/avisos com a chave e o estado desejado, exige editar a pasta). Por e-mail só vale com o aviso ao responsável ligado; a IA só com a IA da plataforma e do escritório ligadas e com o responsável da pasta podendo usá-la. Processo sob segredo de justiça: o e-mail sai só com uma linha genérica. Padrões: responsável e e-mail ligados, IA desligada.
- Ao fim de cada captação do DJEN (comando diário e "Buscar agora"), cada pasta viva com publicação nova vinculada avisa o responsável ativo: um aviso no sino por pasta (tipo push_publicacao_pasta) e, se ligado, um e-mail com a lista das movimentações (tipo, data, órgão e resumo de até 220 caracteres), o botão "Abrir a pasta" e o link "Não quero mais receber estes avisos". Com a chave da IA ligada, pede o resumo do Push da pasta. O aviso sai uma vez por execução (no comando diário, uma vez por escritório ao fim das duas fases). Falha de e-mail ou de IA vai ao log e não interrompe a captação.
- Descadastro de e-mail reaproveitável em Shared (DescadastroDeEmailInterface: verificar, registrar e gerar o link assinado), por remetente (escritório, ou a plataforma), endereço e assunto, com o opt-out total "todos" no mesmo escopo. Rota pública /email/descadastro: o GET só mostra o pedido (endereço mascarado, botão "Confirmar" e a opção de não receber nenhum e-mail do remetente); o POST na URL assinada grava, inclusive pelo one-click do List-Unsubscribe-Post.
- Migration: tabelas pasta_aviso_push e email_descadastro.
- Aba Push da pasta em duas colunas (desenho 1.2.3): à direita, o cartão de Monitoramento com o switch do processo principal e um switch para cada outro processo da pasta (POST /pasta/{id}/push/monitoramento com o id do processo, exige editar a pasta), os números com máscara CNJ, quem pausou e quando, e a última verificação no DJEN.
- "Buscar agora" (POST /pasta/{id}/push/buscar, exige ver a pasta): consulta o DJEN pelo número de cada processo da pasta com monitoramento ativo, nos últimos 30 dias, com a mesma deduplicação e reconciliação da captação; uma busca por pasta a cada minuto (429) e parada no limite do DJEN.
- A captação do DJEN pula os processos com monitoramento pausado e grava a última verificação de cada número consultado. Migration: colunas monitoramento_pausado_em, monitoramento_alterado_por_id, monitoramento_alterado_em e ultima_verificacao_em em processo; tabela previsao_processual (por pasta).
- "Situação atual": previsão por regras (porte das REGRAS_PROC do desenho) com fase, próximo ato, prazo em dias úteis nacionais (feriados do calendário do sistema e recesso de 20/12 a 20/01), data provável, confiança e a taxa de acertos das previsões anteriores, guardada no servidor.
- Relatório geral de processos das pastas (aba Processo, menu ⋮ do cabeçalho e de cada processo): analisa registros, documentos, metas e checklist de cada pasta ativa e separa as que deveriam ter processo, as administrativas que merecem revisão, as sem classificação e as administrativas coerentes, com sugestão, selo de confiança, metas em dias úteis, resumo para despacho e evolução mês a mês. Prévia com cabeçalho e tamanho do texto, impressão, cópia do texto e PDF gerado no servidor (GET /expediente/relatorio-processos e /pdf). Cada leitor vê só as pastas que pode ver.
- "Enviar à Controladoria agora" (POST /expediente/relatorio-processos/enviar, quem edita a pasta): avisa no sino e na Caixa da Central (tipo relatorio_sem_processo) a Controladoria e os primários com o resumo, e cada responsável com as pastas dele que pedem atenção; só quem tem o módulo Expediente recebe, e o envio manual tem teto de um a cada 30 minutos por escritório.
- Envio automático pelo comando app:pastas:relatorio-sem-processo (primeira segunda-feira do mês, uma vez por escritório; --dry-run e --tenant), com histórico para a evolução. Linha do cron em DEPLOY.md.
- Marcação "Controladoria" na edição do colaborador do escritório (coluna user_tenant.controladoria), só pelo Master ou por um primário.
- Marcar ou desmarcar "Administrativo sem processo" numa pasta com termos judiciais grava a decisão da equipe, que ajusta a leitura do relatório.
- Geração de PDF (Dompdf) extraída para o serviço compartilhado GeradorDePdf, usado também pelo resumo da pasta.

### Alterado

- A opção "Animações" do Guia visual (reduzidas) passa a valer no sistema inteiro: o `base.html.twig` põe `jp-sem-anim` no `<html>` pela preferência do usuário (`animacoes_reduzidas()`), e o `app.css` desliga transições e animações por ela.
- Quem pede movimento reduzido no sistema operacional (`prefers-reduced-motion`) ganha o mesmo em todas as telas.
- Trocar a opção no Dashboard aplica na hora, sem recarregar.
- Objeto (desenho 1A): o botão "⋯" e o botão direito na linha da obrigação abrem o mesmo menu, com a descrição no topo e os itens Receber, Marcar para cobrança em lote, Copiar valor e descrição (com aviso "Copiado"), Ver memória de cálculo, Editar (corrigir) e Excluir lançamento. Editar e Excluir seguem abrindo os modais de antes.
- Carteira (desenho 1B de 19/10): cantos de 4px em cartões, botões, campos, menus, modais e selos; o selo do topo mostra "CARTEIRA" com o número; o rodapé do popover de frescor diz qual relatório importar (o de emissão mais antiga); novo menu "⋮" no cabeçalho com "Editar configuração".
- Cantos de até 4px (padrão PJe) nas telas que ainda tinham cartões, botões e campos mais arredondados: Sedes, criar escritório, Kanban, Notificações, lista antiga de pastas, Demandas, aceite do termo, painel da plataforma, Política de privacidade e aviso de ZIP recusado. Pílulas de contador e etiqueta continuam pílulas.
- Expediente: dicas do desenho 03 no cabeçalho (Menu, Notificações, Tela cheia), na paginação ("Página N de M") e no responsável da linha ("NOME · clique para alterar").
- Expediente: o menu de responsável da linha segue o desenho 03, com "Filtrar responsável", X de fechar, ✓ na opção atual e "Nenhum responsável encontrado".
- Expediente: com um menu aberto, clicar numa linha só fecha o menu, sem abrir a pasta.
- Expediente: depois de salvar a Nova Pasta, a lista volta ao número mais recente e avisa "Pasta N aberta para CLIENTE", em vez de abrir a pasta.
- Expediente: o Limpar dos filtros não zera mais a Situação da pasta, como no desenho.
- Expediente: de 901 a 1280px a tabela segue o desenho 03: saem Ação, Responsável e Metas, e o Réu aparece (decisão do dono de 19/10, que substitui a de 15/10). O piso da tabela cai de 1262px para 742px.
- Expediente: nas larguras menores, NUP, Prioridade e Situação mantêm a largura do desenho, e até 900px a coluna do Réu sai junto com a célula (antes a Prioridade herdava a largura do Réu).
- Expediente (desenho 03, L.64 e L.67): o nome do escritório e o selo de presença no cabeçalho usam a dica do desenho (`data-tip`) dentro do Expediente; nas outras telas continua a dica do navegador.
- Expediente (desenho 03): o campo de busca ganha a dica "Buscar por número da pasta, nome do cliente, ação ou número do processo" (dc L.144). No filtro Responsável, o avatar mostra a foto de quem tem foto, no menu e no botão (dc L.146-148 e L.652, `avBg`); sem foto, ficam as iniciais.
- Documentos sugeridos da pasta: a fase do processo usada na sugestão passa a vir da última movimentação do Push Processual quando ela indica a fase (como o cálculo de prazo do Push); sem isso, segue pela classe processual, como antes.
- Motor da análise do prazo da meta (sem tela ainda): lê a data escrita na meta ("dd/mm", "hoje", "amanhã", "em N dias", "até sexta"), conta a publicação como o Push e conta "N dias" sem qualificador em dias úteis (CPC art. 219); só "dias corridos" escrito conta corridos.
- Minhas Metas (desenho 04 Minhas Metas 1.0 de 19/10): cada grupo vira um cartão próprio, com cabeçalho 15/20 em #f5f8fa, contador em #e2e9ee e ponto de 7px; Atrasadas em #a3232b e "Vencem em 7 dias" (antes "Próximos 7 dias") em #c08a12, com tokens próprios do grupo. A ordem dos grupos não mudou.
- Minhas Metas: a linha inteira da meta abre a página da meta (o título continua sendo o link; marcador, menu e link da pasta seguem com a ação deles). A pasta aparece com o nº em negrito azul e o nome inteiro do cliente; "criada dd/mm/aaaa" sem a data de modificação.
- Minhas Metas: lista vazia numa caixa só ("Nenhuma meta com esses filtros." quando há filtro), com o trilho ao lado. "Precisa de atenção" aparece sempre, e cada item é um link de largura inteira para a meta.
- Minhas Metas: grade lista + trilho de 340px com 16px; H1 de 36px sem ícone, subtítulo novo; busca e selects da barra com 36px, raio 4 e borda #e2e9ee (só nesta tela); marcador #98a9b4/#0a6fa0 com as dicas "Acompanhar esta meta" e "Parar de acompanhar".
- Minhas Metas: a busca passa a achar a meta também pelo nº da pasta e pelo nome do cliente, sem acento (a descrição continua entrando); "%" e "_" digitados são procurados como texto.
- Minhas Metas: "Precisa de atenção" lista as atrasadas pela regra do prazo, e na aba Criei passa a mostrar as metas delegadas que estão atrasadas.
- Minhas Metas: Ctrl, Cmd, Shift ou o botão do meio na linha abrem a meta em outra aba; busca, Status, Prioridade e Prazo ficam numa linha só em tela larga.
- Link externo do Push com a tela "Push compartilhado" desligada pelo Master: revogar um link continua liberado (tirar acesso nunca fica travado); gerar e renovar seguem barrados.
- Com a tela desligada, o menu do botão direito da aba Push some para quem não é Master, como o item do menu ⋮ da pasta.
- O Master que abre o link público com a tela desligada vê a faixa vermelha "Só o Master está vendo", como nas telas internas.

### Corrigido

- Auditoria: migration `Version20261019235500` tira o título, a descrição e o local dos registros ANTIGOS (anteriores ao #81) de compromissos "Só eu" da Agenda e marca `conteudo_particular`, como os registros novos. Vale para o registro que mostra a visibilidade "Só eu" e para todos os registros de um compromisso que foi ou é "Só eu"; os dois nomes da classe do `Evento` (antes e depois do #63). Irreversível; autorizada pelo dono em 19/10/2026 (87 registros em produção nesta data, um escritório: 77 com o conteúdo e 10 de mudança de participantes com o título no rótulo do dono).
- Corrige o nome da classe da migration do Contribua C2 (Version20261019235600): o arquivo tinha sido renomeado, mas a classe continuava com o nome antigo, e o Doctrine a registrava fora da ordem da fila.
- Menu do usuário: "Instalar aplicativo" sem o pedido de instalação do navegador mostra como instalar ("no Chrome ou Edge, use o ícone de instalar na barra de endereço; no celular, Adicionar à tela inicial"), como no desenho 03, em vez de não fazer nada.
- Dashboard: as colunas "Vencidas" e "Prazos próximos" passam a contar por dia, com a mesma regra da Pasta. A meta que vence hoje conta como prazo próximo o dia inteiro (antes, a partir de 00:01 ela já contava como vencida), e a janela de prazos próximos vai de hoje até daqui a 7 dias. A lista "Metas da equipe" aberta por esses números segue a mesma regra.
- Dashboard: metas de pasta excluída deixam de entrar nas colunas e nas listas de metas, e meta em revisão deixa de contar como vencida ou prazo próximo, como em Minhas Metas.

## [2.3.1] - 2026-10-20

### Corrigido

- O convite de plataforma abria o formulário de convite de escritório: o tipo era gravado como "platform" e lido como "plataforma".
- "Meus convites" nunca listava convite de escritório: o tipo era gravado como "office" e filtrado como "escritorio". Os dois lados usam agora as mesmas constantes.
- O aceite de convite (plataforma e escritório) recusa senha com menos de 8 caracteres também no servidor; os dois aparam e exigem o nome; o de plataforma recusa convite de outro tipo; senha longa demais vira mensagem, não erro.
- Documento renomeado com barra no nome (por exemplo "Contrato 01/2026") não abre mais com erro ao baixar ou visualizar. O nome novo é gravado com hífen no lugar da barra ("Contrato 01-2026"), e os documentos que já estavam com barra no nome voltam a baixar e abrir normalmente. Vale para a aba Documentos e para o Peticionar.

### Segurança

- Janela de vincular processo ("Buscar no CNJ"): os dados que vêm do Datajud (nome, documento e papel das partes; data, descrição, tipo e órgão das movimentações) passam a ser escapados antes de entrar no HTML das linhas. Antes, um texto com `"><script>` vindo da base externa virava HTML na tela.
- Escritório suspenso ou excluído não pode mais ser alterado por quem tem acesso a outro escritório. Antes, o administrador de um escritório suspenso que também tinha outro escritório continuava mexendo na equipe, no ponto manual, nas justificativas, nas horas pagas e nas sedes do escritório suspenso, pelas telas de administração. Agora essas telas recusam com o aviso de conta suspensa. O Master continua com acesso, e sair do escritório continua liberado.

## [2.3.0] - 2026-10-19

### Adicionado

- Agenda: novo endpoint `GET /agenda/datas` com as datas calculadas pelo sistema (feriados nacionais com os móveis pela Páscoa, pontos facultativos, feriados estaduais pela lotação e pelo estado do escritório, datas dos tribunais e eleições, recesso forense e datas comemorativas), cruzadas em modo só leitura com os feriados do Ponto do escritório. Base da Agenda nova (desenho 09 - Agenda - VS 18.10.26); a tela vem na próxima entrega.
- Agenda: tela nova em `/agenda/nova` (desenho 09 - Agenda - VS 18.10.26) com cartões de prazos e audiências, mini calendário, dez calendários que se ligam e desligam, Minha agenda e Equipe do escritório, visões Dia, Semana, Mês e Lista, busca, faixa de aniversário, próximos feriados com aviso de ponte, detalhe do item e menu de botão direito. A `/agenda` antiga continua até a próxima entrega.
- Agenda: endpoint `GET /agenda/compromissos` com os compromissos visíveis, os prazos e audiências abertos das pastas e os aniversários da equipe.
- Faixa de abas: aba "Agenda" para quem tem acesso ao módulo.
- Expediente: o realce do título da barra (Acervo geral, filtro ou marcador) fica no tamanho do texto, em vez de esticar até o botão Nova Pasta.
- Expediente: o menu de botão direito da pasta também funciona nos modos Lista, Cartões e Cartões grandes (abrir, nova aba, editar nome, copiar, trancar); F2 numa linha da Lista abre o editor do nome.
- Expediente: nome editado e cadeado de pasta trancada passam a valer nos três modos de visualização ao mesmo tempo.
- Expediente: erro ao gravar marcadores da pasta não devolve mais o stack trace ao navegador; vai para o log.
- Expediente: os avisos de erro do duplo clique na situação usam o aviso da página, não o alert do navegador.
- Busca livre das pastas encontra também pelo réu: o cadastrado na pasta ou, na pasta sem réu cadastrado, o polo passivo dos processos (desenho do Expediente VS 18.10.26). Vale em todas as telas que usam a busca do acervo.
- Expediente: a coluna Réu passa a ordenar, pelo nome que a coluna mostra.
- Expediente: a escolha de colunas da tabela fica guardada por usuário e escritório, com a subfrase "Ajuste só seu" do desenho.
- Expediente: textos e hover do botão do responsável alinhados ao desenho VS 18.10.26.
- Expediente: conferido no navegador contra o desenho VS 18.10.26 e ajustado: larguras das colunas e cabeçalho da tabela (rótulo com reticências, seta em todas as colunas), proporções da barra de filtros, passo da paginação, menu de colunas à esquerda do botão, altura de cartões, lista e título dos menus.
- Painel do Master, "Contas e escritórios" (desenho Perfis 1.2): o menu da conta ganha "Suspender conta" ou "Reativar conta", conforme a situação, com a confirmação do desenho. A conta suspensa fica sem acesso para os usuários no request seguinte, sem apagar nenhum dado; reativar devolve o acesso.
- Novas rotas POST /master/contas/{id}/suspender e /master/contas/{id}/reativar (só Master, CSRF por conta, resposta JSON para o painel). A lista /master/dados/contas passa a dizer se a conta foi criada por um Master (ehDoMaster).
- A conta criada por um Master (ou, sem criador registrado, com algum Master de vínculo ativo) não pode ser suspensa nem excluída: a recusa vale no painel e nas rotas antigas de exclusão (escritorio_excluir e app_tenant_delete).
- Suspender e reativar ficam na trilha de auditoria com a conta afetada ("Conta suspensa" ou "Conta reativada", detalhe "Ação confirmada pelo Master"), e não no escritório em que o Master está. A exclusão de conta passa a aparecer como "Conta excluída", não mais como suspensão.
- A conta suspensa continua ocupando vaga no limite de escritórios próprios; só a excluída libera a vaga.
- Conta suspensa barra o acesso com o aviso "A conta do escritório {nome} está suspensa. Fale com o responsável pela conta.", no redirecionamento e na tela de seleção de escritório (para quem só tem vínculo com conta suspensa). As barreiras de acesso ao escritório ficam em métodos próprios: primeiro a conta, depois o vínculo.
- Painel do Master: "Excluir conta" no menu da conta (oculto na conta do Master), com confirmação que exige digitar EXCLUIR, conferida também no servidor (POST /master/contas/{id}/excluir). A conta sai do ar na hora e fica em quarentena pela carência configurada (365 dias), depois da qual a purga automática a apaga; os usuários nunca são apagados. Excluir também vale para conta suspensa.
- "Contas e escritórios" ganha no filtro a opção "Em quarentena", com a data prevista da purga. "Reativar conta" recupera a conta da quarentena; a trilha registra "Conta excluída" e "Exclusão de conta cancelada", com "Ação confirmada pelo Master".
- Painel do Master, aba Permissões (desenho Perfis 1.2): passa a haver Master primário e Masters secundários. O Master primário promove um usuário secundário do escritório em que está a Master secundário e remove Masters secundários, sempre com confirmação na tela; o Master primário nunca é removido pela tela (cadeado). Master secundário vê a lista sem as ações.
- Promoção e remoção de Master ficam na trilha de auditoria (troca de papéis do usuário).
- Novo papel ROLE_MASTER_PRIMARIO, que só marca o Master primário. A migration o dá ao Master atual quando ele é o único; com zero ou mais de um, o dono escolhe com app:master:definir.
- app:master:definir passa a definir o Master primário (os demais Masters perdem o papel, como antes) e app:create-super-admin cria o primeiro Master já primário.
- O painel do Master abre direto na aba e na seção indicadas no endereço (#aba=perm, #sec=contas).
- Cabeçalho: selo de presença no avatar com quantos estão on-line e painel "quem está on-line" (On-line, Ausente, Não perturbe, Desligado), com aviso de entrada e saída, som e horas on-line de hoje só suas (desenho 03 VS 18.10.26).
- Cabeçalho: painel de presença conferido no navegador contra o desenho (altura das linhas, X de fechar, texto do desligado, posição do selo no avatar).
- Central: ausente por falta de atividade (60 min sem mexer em nada vira "sem atividade há N min" para os colegas), com o novo status `inativo`; o batimento de presença passa a responder quem está on-line no escritório.
- Link externo do Push Processual: a pasta gera um link público (/p/...) que mostra só as movimentações do processo, sem login, válido por 30 dias, com código de acesso opcional de 6 dígitos, nome do cliente e Análises IA liberadas opcionais.
- Lista "Links desta pasta" com estado (ativo, expirado, revogado, renovação pedida), contagem de acessos por dia, revogar, renovar por 30 dias e recusar renovação; painel "Acessos ao link do Push".
- Menu do botão direito na aba Push Processual (copiar link ativo, ver acessos, gerar link) e item "Link externo do Push" no menu da pasta.
- Página pública com proteção contra cópia, impressão e captura, marca d'água, bloqueio de 15 minutos após 5 códigos errados e pedido de renovação que vira aviso no sino para quem criou o link.
- O link não pode ser gerado (e o existente deixa de abrir) com pasta cancelada, arquivada, trancada ou excluída, ou com processo em segredo de justiça.

### Alterado

- Menu do usuário reorganizado conforme o desenho 03 EXPEDIENTE (VS 18.10.26): cabeçalho com selos MASTER e USUÁRIO PRIMÁRIO/SECUNDÁRIO, iniciais de nome e sobrenome no avatar, Convites do escritório só para o usuário primário (ou o Master), seção "Exclusivo do Master" com 8 atalhos (Central de vagas e Campanha por e-mail abrem o aviso "em preparação"), tema escuro com chave liga/desliga, seletor de Idioma (só Português por enquanto) e Ajuda e atalhos.
- Novo modal "Conta do escritório" com as abas Abrir conta (primário) e Trocar conta; a aba Trocar conta é carregada sob demanda (GET /escritorio/contas) e mostra a equipe, o primário e a conta atual. O nome do escritório no cabeçalho abre esse modal; Sair deste escritório passou para dentro dele.
- Meu Perfil ganhou a faixa de abas do desenho 07: Meu Perfil, Convites do escritório, Trocar de conta e Master.
- Perfis do Escritório (desenho Perfis 1.2): a lista ganha o resumo com 4 contadores (perfis, usuários, fixos do sistema, personalizados) e passa para 5 colunas com ícone no cabeçalho (PERFIL, CLASSIFICAÇÃO, PERMISSÕES, USUÁRIOS, AÇÕES). Saem as colunas DESCRIÇÃO e SISTEMA: a descrição vai para baixo do nome e o selo "FIXO" marca os perfis do sistema. PERMISSÕES mostra "N permissões" de TOTAL com uma barra proporcional ("Acesso total" no Master). O "Ver como Primário" também troca os números do resumo. A linha passa a destacar em azul claro no hover.
- Descrição da linha Master deixa de dizer "Único": agora cita o Master primário e os secundários.

### Corrigido

- Auditoria: compromisso "Só eu" da Agenda não expõe mais título, descrição e local no registro de auditoria (antes e depois, inclusive na troca de visibilidade nos dois sentidos); o registro mantém a ação, quem e quando, e o rótulo vira "Compromisso particular". Contrato `App\Shared\Contract\ConteudoParticular`, implementado pelo `Evento`. A tela antiga da Agenda não avisa mais os participantes de um "Só eu" (eles não o veem, e o aviso levava o título à auditoria pela Notificacao). Registros de auditoria já gravados não mudam.
- Segurança: o IP do cliente em produção podia ser forjado pelo cabeçalho X-Forwarded-For, o que furava os limitadores por IP (login, cadastro, aceite de convite, "esqueci a senha", PDF da política) e gravava o IP forjado na auditoria. O nginx de produção passa a mandar ao PHP só o IP que ele viu; o exemplo de produção e o DEPLOY.md deixam de confiar em REMOTE_ADDR e em private_ranges. Passo a passo da VPS em docs/guias/ip-do-cliente-em-producao.md.

## [2.2.2] - 2026-10-18

### Corrigido

- Central: o aviso resolvido sai da Caixa 30 minutos depois da baixa mesmo com a Central aberta e parada; com a lista à vista, ela se redesenha a cada minuto (sem nova consulta ao servidor) e o "sai da caixa em N min" deixa de congelar.

## [2.2.1] - 2026-10-18

### Corrigido

- Editar escritório: removida a aba "Alterar Senha", que nunca funcionou na v2 (o envio dava erro 500 sem trocar senha nenhuma) e, se consertada, deixaria quem só administra o escritório trocar a senha de um sócio sem passar pela regra dos primários. A troca de senha de outra pessoa continua em editar colaborador, com as guardas de sempre.

## [2.2.0] - 2026-10-18

### Adicionado

- Central de Comunicação: aviso resolvido sai da Caixa de entrada 30 minutos depois da baixa, para todos (a escolha de 1 hora, 1 dia ou 1 semana saiu do menu).
- Central de Comunicação: botão direito num aviso ganhou "Excluir", que apaga só a notificação de quem clicou (a meta, a pasta ou a menção de origem não mudam).
- Central de Comunicação: botão direito numa conversa ganhou "Excluir conversa", que limpa a conversa só para quem pediu (coluna `central_participante.limpa_ate_id`); o colega continua vendo tudo e mensagem nova traz a conversa de volta.

## [2.1.0] - 2026-10-18

### Adicionado

- Página Novidades (`/novidades`) no menu do usuário, com o que cada versão trouxe em linguagem de escritório e um selo de "novo" até a pessoa abrir; o texto vem de `app/config/novidades.yaml`.
- Versionamento automático: cada PR descreve a mudança em `mudancas/`, e um robô mantém o PR "Lança a vX.Y.Z" com o número calculado, o CHANGELOG e as novidades montados.
- Deploy automático depois do merge do PR de release, com backup conferido, versão anterior guardada, guarda contra migration destrutiva, conferência e volta automática (`scripts/vps/deploy-automatico.sh`).

### Segurança

- Dependências atualizadas, zerando os alertas do `composer audit` (eram 61): Symfony 7.4.21 (entre eles o bypass do `register_argc_argv` corrigido na origem), Twig 3.30, PhpSpreadsheet 2.4.8, Dompdf 3.1.6, PhpWord 1.4 com PhpOffice Math 0.3, Guzzle 7.15.5 e mcp/sdk 0.7.1.
- Na suíte de testes, a página de erro é a de produção (com as mensagens da exceção num comentário): a de depuração do Symfony 7.4.21 mostrava o código do próprio teste e gerava falso vazamento nos testes de isolamento entre escritórios.

## [2.0.0] - 2026-10-17

Primeira versão desde a `v1.0.0`. Reúne cerca de 2.200 commits, a maior parte feita antes de existir
este registro: a lista cobre o que dá para comprovar pelo histórico (o commit ou o PR de origem vem
entre parênteses), não cada correção. É MAJOR porque saíram funcionalidades e endereços que existiam
na `v1.0.0` (ver "Removido") e o jeito de entrar no sistema mudou (identidade global). A
justificativa está em `docs/versionamento.md`.

### Adicionado

- Expediente: listagem de pastas e processos (`c172e047`).
- Kanban com quadros, cartões, checklists e marcadores (`daf8b2a8`).
- Dashboard com indicadores agregados do escritório (`f8dcc817`).
- Termos de Uso com aceite versionado exigido antes do acesso (`e2372ce9`).
- Cadastro público de novos escritórios (`22fcfc21`).
- Sincronização de pastas com o Google Drive (`7103dfa8`).
- Captação de publicações do DJEN por escritório (`b044c0c1`).
- Módulo de Cobranças (`475aeeb9`).
- Atualização monetária por índices do Banco Central na simulação de acordo (`35475d00`).
- Política de Privacidade como página própria e em PDF (`69e5da9c`).
- Fundação da BlueJus IA, ainda sem provedor de linguagem ligado (`f05bf1f8`).
- Agente de Pastas, Fase 1: ferramentas de leitura em `/api/agente/*` (buscar e contar pastas com
  os filtros da Lista do Expediente, listar documentos de uma pasta, vocabulário do escritório).
- BlueJus IA: adaptador da API da Anthropic (Claude) na porta de provedor existente, dormente até haver
  chave e modelo configurados no ambiente.
- Central de Comunicação, A1: conversas individuais entre colegas do escritório, gravadas no servidor,
  com histórico, não lidas e atualização por polling, na página `/central`.
- Central de Comunicação, A2: janela com o título "Central de Comunicação"; @menção de quem participa
  da conversa, com aviso no sino (sem o texto da mensagem); responder citando a mensagem; marcar
  conversa como não lida; menus de botão direito da conversa (abrir, lida/não lida) e da mensagem
  (responder, copiar, mencionar).
- Central de Comunicação, B: conversas em grupo (criar, adicionar e remover participantes pelo administrador do
  grupo, sair, renomear, linhas de sistema, menção e aviso de "adicionou você"); fixar, silenciar e arquivar por
  pessoa; polling que não perde mensagem confirmada fora de ordem.
- Central de Comunicação: ícone flutuante em todas as telas (contador de não lidas, menções, animações do desenho) com
  a janela de conversas, que se move, encaixa, redimensiona, minimiza e maximiza.
- Central de Comunicação: balão de dica no padrão do desenho (azul-claro) em todos os botões da Central.
- Portões de CI em todo pull request: guarda de segredos (#5) e lints com testes unitários e de
  arquitetura (#9).
- Versionamento semântico, este CHANGELOG e o workflow Release, que só cria a tag num commit do
  master aprovado no CI; tags de versão protegidas por um App próprio (#10, #11).
- Pasta no desenho de 13/10, entre outros: janela de cadastro do cliente com as abas Documentos e
  Réu, coluna Réu na Lista, cadastro em toda pasta com novo cliente e seletor de autores, as 4
  situações da pasta com carimbo e cartão, datas escritas nos registros lidas como prazos e
  sugestões de fase pelo tipo do documento (#15, #19).
- Push Processual: processos monitorados e cadastro de processo na própria tela, e captação do
  DJEN também pelo número de cada processo cadastrado sem baixa (#22).
- Trabalho Externo: central nacional de advocacia correspondente. Escritórios abrem solicitações
  (com rascunho e documentos) e só a Central recebe: análise, pedido de informações, propostas com
  versões, aceite, execução com checklist e andamento, validação, conclusão, pagamento, arquivamento e
  reabertura, com chat próprio e histórico. Configuração do Master (visibilidade, disponibilidade,
  equipe e privacidade). Uma migration (`Version20261015210000`, só cria tabelas).
- Trabalho Externo: aba WhatsApp com contatos que autorizaram, mensagens prontas por fase e envio
  manual pelo `wa.me` (sem API externa).
- Trabalho Externo: profissional Convidado por e-mail (conta sem escritório, acesso só à demanda do
  convite e com as permissões dele, reenviar e revogar). O convidado não recebe nada da negociação
  anterior ao aceite.
- Trabalho Externo: pré-visualização de perfil para o Master (Solicitante, Equipe, Convidado), só
  leitura; o Master abre solicitação como usuário de um escritório dele e age como Solicitante nas
  demandas desses escritórios.

### Alterado

- Identidade global: uma conta por pessoa e login único por e-mail, com o escritório escolhido
  depois do login (refatoração em etapas, de `1e6ffb67` a `55bfeed5`; seletor de escritórios no
  cabeçalho em `576c093b`).
- Tarefas vinculadas a pastas, com o ciclo Pendente → Revisão → Concluída (`84e69c8a`).
- E-mails do sistema com identidade institucional BlueJus (#2).
- Pasta e Dashboard no padrão visual PJe, Trilha A (`4d1d054a` a `6de3b60d`).
- Fidelidade das telas ao desenho aprovado no Claude Designer, lotes 1 e 2 do Engineering Loop
  (#6, #7).
- Ícones de tipo de arquivo no padrão do Guia visual BlueJus (família preenchida, cores únicas por
  tipo), iguais aos da aba Documentos: Dados da Pasta, Financeiro e documentos da Cobrança.
- Menus: Processos sai do menu lateral e passa a ficar dentro do Push Processual (perfil que só tem
  Processos mantém o item), e Minhas Metas entra na barra superior no lugar dele (#22).
- Cabeçalho da pasta sem a faixa de dados, como no desenho (#21).
- O perfil de sistema aparece como "Usuário Primário" em todas as telas e nos convites pendentes, e
  o titular não vê mais "Sair do escritório" (#16).
- A busca no CNJ explica o motivo quando não encontra o processo (#17).
- Textos de tela sem travessão, e zero hora aparece como 0:00 na folha de ponto (#17, #20).

### Removido

- Módulo de Pré-cadastro, com suas telas e permissão (`e790cf87`).
- Página avulsa de Clientes e o seu item de menu (`c264fa06`).
- Telas e endereços do fluxo antigo de Tarefas: nova, admin, encerrar, enviar para revisão e enviar
  pendência (`84e69c8a`).
- Upload legado de documentos da Pasta (`b575428d`).

### Segurança

- Credencial de e-mail retirada do repositório e guarda de segredos no commit e no CI (#5).
- Requisições web não conseguem mais trocar o ambiente da aplicação pela query string
  (CVE-2026-47767; #8).
- O perfil Master fica protegido também na promoção e na remoção de sócios, e o convite com perfil
  de usuário primário é revalidado no aceite (#16).

## [1.0.0] - 2026-03-31

Primeira versão marcada no repositório (tag `v1.0.0`, commit `4940cc87`). Não há registro
detalhado do que ela continha.

[Não lançado]: https://github.com/sfbdata/Prime/compare/v3.45.0...HEAD
[3.45.0]: https://github.com/sfbdata/Prime/compare/v3.44.0...v3.45.0
[3.44.0]: https://github.com/sfbdata/Prime/compare/v3.43.0...v3.44.0
[3.43.0]: https://github.com/sfbdata/Prime/compare/v3.42.0...v3.43.0
[3.42.0]: https://github.com/sfbdata/Prime/compare/v3.41.1...v3.42.0
[3.41.1]: https://github.com/sfbdata/Prime/compare/v3.41.0...v3.41.1
[3.41.0]: https://github.com/sfbdata/Prime/compare/v3.40.0...v3.41.0
[3.40.0]: https://github.com/sfbdata/Prime/compare/v3.39.0...v3.40.0
[3.39.0]: https://github.com/sfbdata/Prime/compare/v3.38.0...v3.39.0
[3.38.0]: https://github.com/sfbdata/Prime/compare/v3.37.0...v3.38.0
[3.37.0]: https://github.com/sfbdata/Prime/compare/v3.36.0...v3.37.0
[3.36.0]: https://github.com/sfbdata/Prime/compare/v3.35.0...v3.36.0
[3.35.0]: https://github.com/sfbdata/Prime/compare/v3.34.0...v3.35.0
[3.34.0]: https://github.com/sfbdata/Prime/compare/v3.33.0...v3.34.0
[3.33.0]: https://github.com/sfbdata/Prime/compare/v3.32.0...v3.33.0
[3.32.0]: https://github.com/sfbdata/Prime/compare/v3.31.0...v3.32.0
[3.31.0]: https://github.com/sfbdata/Prime/compare/v3.30.0...v3.31.0
[3.30.0]: https://github.com/sfbdata/Prime/compare/v3.29.0...v3.30.0
[3.29.0]: https://github.com/sfbdata/Prime/compare/v3.28.0...v3.29.0
[3.28.0]: https://github.com/sfbdata/Prime/compare/v3.27.0...v3.28.0
[3.27.0]: https://github.com/sfbdata/Prime/compare/v3.26.0...v3.27.0
[3.26.0]: https://github.com/sfbdata/Prime/compare/v3.25.0...v3.26.0
[3.25.0]: https://github.com/sfbdata/Prime/compare/v3.24.1...v3.25.0
[3.24.1]: https://github.com/sfbdata/Prime/compare/v3.24.0...v3.24.1
[3.24.0]: https://github.com/sfbdata/Prime/compare/v3.23.0...v3.24.0
[3.23.0]: https://github.com/sfbdata/Prime/compare/v3.22.0...v3.23.0
[3.22.0]: https://github.com/sfbdata/Prime/compare/v3.21.0...v3.22.0
[3.21.0]: https://github.com/sfbdata/Prime/compare/v3.20.0...v3.21.0
[3.20.0]: https://github.com/sfbdata/Prime/compare/v3.19.0...v3.20.0
[3.19.0]: https://github.com/sfbdata/Prime/compare/v3.18.0...v3.19.0
[3.18.0]: https://github.com/sfbdata/Prime/compare/v3.17.0...v3.18.0
[3.17.0]: https://github.com/sfbdata/Prime/compare/v3.16.0...v3.17.0
[3.16.0]: https://github.com/sfbdata/Prime/compare/v3.15.0...v3.16.0
[3.15.0]: https://github.com/sfbdata/Prime/compare/v3.14.0...v3.15.0
[3.14.0]: https://github.com/sfbdata/Prime/compare/v3.13.0...v3.14.0
[3.13.0]: https://github.com/sfbdata/Prime/compare/v3.12.0...v3.13.0
[3.12.0]: https://github.com/sfbdata/Prime/compare/v3.11.0...v3.12.0
[3.11.0]: https://github.com/sfbdata/Prime/compare/v3.10.0...v3.11.0
[3.10.0]: https://github.com/sfbdata/Prime/compare/v3.9.1...v3.10.0
[3.9.1]: https://github.com/sfbdata/Prime/compare/v3.9.0...v3.9.1
[3.9.0]: https://github.com/sfbdata/Prime/compare/v3.8.0...v3.9.0
[3.8.0]: https://github.com/sfbdata/Prime/compare/v3.7.0...v3.8.0
[3.7.0]: https://github.com/sfbdata/Prime/compare/v3.6.0...v3.7.0
[3.6.0]: https://github.com/sfbdata/Prime/compare/v3.5.0...v3.6.0
[3.5.0]: https://github.com/sfbdata/Prime/compare/v3.4.0...v3.5.0
[3.4.0]: https://github.com/sfbdata/Prime/compare/v3.3.0...v3.4.0
[3.3.0]: https://github.com/sfbdata/Prime/compare/v3.2.0...v3.3.0
[3.2.0]: https://github.com/sfbdata/Prime/compare/v3.1.0...v3.2.0
[3.1.0]: https://github.com/sfbdata/Prime/compare/v3.0.0...v3.1.0
[3.0.0]: https://github.com/sfbdata/Prime/compare/v2.63.2...v3.0.0
[2.63.2]: https://github.com/sfbdata/Prime/compare/v2.63.1...v2.63.2
[2.63.1]: https://github.com/sfbdata/Prime/compare/v2.63.0...v2.63.1
[2.63.0]: https://github.com/sfbdata/Prime/compare/v2.62.0...v2.63.0
[2.62.0]: https://github.com/sfbdata/Prime/compare/v2.61.0...v2.62.0
[2.61.0]: https://github.com/sfbdata/Prime/compare/v2.60.0...v2.61.0
[2.60.0]: https://github.com/sfbdata/Prime/compare/v2.59.0...v2.60.0
[2.59.0]: https://github.com/sfbdata/Prime/compare/v2.58.1...v2.59.0
[2.58.1]: https://github.com/sfbdata/Prime/compare/v2.58.0...v2.58.1
[2.58.0]: https://github.com/sfbdata/Prime/compare/v2.57.0...v2.58.0
[2.57.0]: https://github.com/sfbdata/Prime/compare/v2.56.0...v2.57.0
[2.56.0]: https://github.com/sfbdata/Prime/compare/v2.55.0...v2.56.0
[2.55.0]: https://github.com/sfbdata/Prime/compare/v2.54.0...v2.55.0
[2.54.0]: https://github.com/sfbdata/Prime/compare/v2.53.0...v2.54.0
[2.53.0]: https://github.com/sfbdata/Prime/compare/v2.52.1...v2.53.0
[2.52.1]: https://github.com/sfbdata/Prime/compare/v2.52.0...v2.52.1
[2.52.0]: https://github.com/sfbdata/Prime/compare/v2.51.0...v2.52.0
[2.51.0]: https://github.com/sfbdata/Prime/compare/v2.50.0...v2.51.0
[2.50.0]: https://github.com/sfbdata/Prime/compare/v2.49.0...v2.50.0
[2.49.0]: https://github.com/sfbdata/Prime/compare/v2.48.0...v2.49.0
[2.48.0]: https://github.com/sfbdata/Prime/compare/v2.47.0...v2.48.0
[2.47.0]: https://github.com/sfbdata/Prime/compare/v2.46.0...v2.47.0
[2.46.0]: https://github.com/sfbdata/Prime/compare/v2.45.1...v2.46.0
[2.45.1]: https://github.com/sfbdata/Prime/compare/v2.45.0...v2.45.1
[2.45.0]: https://github.com/sfbdata/Prime/compare/v2.44.0...v2.45.0
[2.44.0]: https://github.com/sfbdata/Prime/compare/v2.43.0...v2.44.0
[2.43.0]: https://github.com/sfbdata/Prime/compare/v2.42.1...v2.43.0
[2.42.1]: https://github.com/sfbdata/Prime/compare/v2.42.0...v2.42.1
[2.42.0]: https://github.com/sfbdata/Prime/compare/v2.41.0...v2.42.0
[2.41.0]: https://github.com/sfbdata/Prime/compare/v2.40.1...v2.41.0
[2.40.1]: https://github.com/sfbdata/Prime/compare/v2.40.0...v2.40.1
[2.40.0]: https://github.com/sfbdata/Prime/compare/v2.39.1...v2.40.0
[2.39.1]: https://github.com/sfbdata/Prime/compare/v2.39.0...v2.39.1
[2.39.0]: https://github.com/sfbdata/Prime/compare/v2.38.0...v2.39.0
[2.38.0]: https://github.com/sfbdata/Prime/compare/v2.37.2...v2.38.0
[2.37.2]: https://github.com/sfbdata/Prime/compare/v2.37.1...v2.37.2
[2.37.1]: https://github.com/sfbdata/Prime/compare/v2.37.0...v2.37.1
[2.37.0]: https://github.com/sfbdata/Prime/compare/v2.36.0...v2.37.0
[2.36.0]: https://github.com/sfbdata/Prime/compare/v2.35.0...v2.36.0
[2.35.0]: https://github.com/sfbdata/Prime/compare/v2.34.0...v2.35.0
[2.34.0]: https://github.com/sfbdata/Prime/compare/v2.33.1...v2.34.0
[2.33.1]: https://github.com/sfbdata/Prime/compare/v2.33.0...v2.33.1
[2.33.0]: https://github.com/sfbdata/Prime/compare/v2.32.0...v2.33.0
[2.32.0]: https://github.com/sfbdata/Prime/compare/v2.31.0...v2.32.0
[2.31.0]: https://github.com/sfbdata/Prime/compare/v2.30.0...v2.31.0
[2.30.0]: https://github.com/sfbdata/Prime/compare/v2.29.0...v2.30.0
[2.29.0]: https://github.com/sfbdata/Prime/compare/v2.28.0...v2.29.0
[2.28.0]: https://github.com/sfbdata/Prime/compare/v2.27.0...v2.28.0
[2.27.0]: https://github.com/sfbdata/Prime/compare/v2.26.0...v2.27.0
[2.26.0]: https://github.com/sfbdata/Prime/compare/v2.25.0...v2.26.0
[2.25.0]: https://github.com/sfbdata/Prime/compare/v2.24.0...v2.25.0
[2.24.0]: https://github.com/sfbdata/Prime/compare/v2.23.0...v2.24.0
[2.23.0]: https://github.com/sfbdata/Prime/compare/v2.22.0...v2.23.0
[2.22.0]: https://github.com/sfbdata/Prime/compare/v2.21.0...v2.22.0
[2.21.0]: https://github.com/sfbdata/Prime/compare/v2.20.0...v2.21.0
[2.20.0]: https://github.com/sfbdata/Prime/compare/v2.19.0...v2.20.0
[2.19.0]: https://github.com/sfbdata/Prime/compare/v2.18.0...v2.19.0
[2.18.0]: https://github.com/sfbdata/Prime/compare/v2.17.0...v2.18.0
[2.17.0]: https://github.com/sfbdata/Prime/compare/v2.16.0...v2.17.0
[2.16.0]: https://github.com/sfbdata/Prime/compare/v2.15.0...v2.16.0
[2.15.0]: https://github.com/sfbdata/Prime/compare/v2.14.0...v2.15.0
[2.14.0]: https://github.com/sfbdata/Prime/compare/v2.13.0...v2.14.0
[2.13.0]: https://github.com/sfbdata/Prime/compare/v2.12.0...v2.13.0
[2.12.0]: https://github.com/sfbdata/Prime/compare/v2.11.1...v2.12.0
[2.11.1]: https://github.com/sfbdata/Prime/compare/v2.11.0...v2.11.1
[2.11.0]: https://github.com/sfbdata/Prime/compare/v2.10.0...v2.11.0
[2.10.0]: https://github.com/sfbdata/Prime/compare/v2.9.0...v2.10.0
[2.9.0]: https://github.com/sfbdata/Prime/compare/v2.8.0...v2.9.0
[2.8.0]: https://github.com/sfbdata/Prime/compare/v2.7.0...v2.8.0
[2.7.0]: https://github.com/sfbdata/Prime/compare/v2.6.0...v2.7.0
[2.6.0]: https://github.com/sfbdata/Prime/compare/v2.5.0...v2.6.0
[2.5.0]: https://github.com/sfbdata/Prime/compare/v2.4.0...v2.5.0
[2.4.0]: https://github.com/sfbdata/Prime/compare/v2.3.1...v2.4.0
[2.3.1]: https://github.com/sfbdata/Prime/compare/v2.3.0...v2.3.1
[2.3.0]: https://github.com/sfbdata/Prime/compare/v2.2.2...v2.3.0
[2.2.2]: https://github.com/sfbdata/Prime/compare/v2.2.1...v2.2.2
[2.2.1]: https://github.com/sfbdata/Prime/compare/v2.2.0...v2.2.1
[2.2.0]: https://github.com/sfbdata/Prime/compare/v2.1.0...v2.2.0
[2.1.0]: https://github.com/sfbdata/Prime/compare/v2.0.0...v2.1.0
[2.0.0]: https://github.com/sfbdata/Prime/compare/v1.0.0...v2.0.0
[1.0.0]: https://github.com/sfbdata/Prime/releases/tag/v1.0.0
