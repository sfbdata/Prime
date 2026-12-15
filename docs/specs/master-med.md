# Master Med: painel do Master do Sistema Med BlueJus (desenho 21, VS 07.12.26)

Risco: **ALTO** no perfil novo (identidade e papel de Master) e na entrada de dados (dado de saúde ao lado);
**MÉDIO** nas abas. Pedido M3 do Farlei (07/12/2026). Itens M3.1 a M3.9 de
`bluejus-coordenacao/pedidos-farlei-0712.md`.

Este documento é só especificação. Nenhum código, tabela ou rota existe ainda.

## Estado da frente

- 07/12: spec escrita (frente 34). Nada implementado.
- 07/12, decisões já tomadas pelo Coordenador (`decisoes-0712.md`):
  - Master Med é **papel novo e separado**, não uma marca no Master do BlueJus. O Master Med vê só o Med; o
    Master do BlueJus vê os dois (lista "prods" do desenho 05).
  - A casca do `/master/med` entra antes dos dados: abas com estado vazio, **sem** os dados de demonstração do
    protótipo.
  - Nada que grava em `localStorage` vai ao ar como sistema.
- 07/12, complemento do Samuel: o **Med BlueJus é um sistema diferente** do BlueJus, do mesmo grupo. O painel
  Master Med mora no Master do BlueJus para o Farlei centralizar o controle. O Med é o dono das contas.
- 07/12, Coordenador: D3 (aviso de patrocínio 15 dias antes do fim), D4 (365 dias), D5 (simular painel desligado
  até o Med existir) e D6 (nova conta é pedido ao Med) decididas. Papel `ROLE_MASTER_MED` definido na frente 33.
- 07/12, Samuel: **D2 = A**, com duas APIs (o BlueJus recebe os números do Med com chave e assinatura; o Med
  serve a conferência diária e as ordens do Master). **D1 = tabelas novas no banco do BlueJus**, só metadados.
- 07/12, frente 33: papel e linha fixa no #1061 (mergeado). A entrada do painel é o item MASTER MED no menu de
  cima, como no desenho 21, no PR 2.
- 07/12, Samuel: **D7 = o BlueJus guarda** patrocínio, campanha, aviso aos médicos, recompensa e configuração
  global do Med. O Master cadastra no BlueJus e o BlueJus manda ao Med pela API do Med. Tabelas novas aprovadas.
- 07/12, Coordenador: perguntas da seção 12 decididas pela recomendação (indicador de sites publicados, frase
  do alerta A1, custo estimado, recompensas). O desenho se contradiz no indicador e na frase, então não conta
  como desvio.
- 07/12: **domínio dos sites** decidido pelo desenho 21: `med.bluejus.com.br`, cada conta em
  `nome.med.bluejus.com.br` (seção 12, item 7). **Substituído em 08/12** (abaixo).
- 08/12, Samuel, depois de falar com o Farlei: plataforma e painel em `med.bluejus.com.br`; **site de cada médico em
  `nome.bluejus.com.br`**, como no protótipo (ESPEC do Med, seção 1). Vale também para o campo "endereço do site"
  que o Med manda pela API 1.
- 08/12, Coordenador (PR 19 do Med): contrato da API 1 fechado nas seções 7.0 e 7.1 (cabeçalhos, texto assinado,
  vetor de teste, um fato por mensagem) e o fato `usuario.atualizado` acrescentado.
- 14/12, PRs do `/master/med`: **P4 (#1134)** feito (conferência diária). **P5a (#1136)** feito: leitura das abas Visão
  geral, Contas, Usuários e CRMs e Revisão de CRM. **P5b** (esta entrega): ações de Contas e da Revisão de CRM.
  Decisões que valem daqui:
  - CRM e RQE ficam vazios até o Med mandar as inscrições (a seção `inscricoes` do retrato responde `itens: []`).
  - Alertas A4 e I8 (receita) sem fonte até o PR 8. Atendimentos e documentos somam os meses guardados; o armazenamento
    é o do mês mais recente.
  - A Revisão de CRM lista as contas vivas com inscrição; o contador da aba conta só as pendentes.
  - Suspender não pergunta o motivo: a ordem leva `{"motivo":"decisao_do_master"}` (R10).
  - Suspender, reativar e excluir só PEDEM ao Med (ordem); o espelho muda na confirmação. Med não conectado, conta fora
    do estado certo ou pedido aberto da conta: recusa, nada é gravado (R13). A linha mostra "Pedido enviado, aguardando
    o Med", o motivo da recusa ou "não respondeu a tempo".
  - A ordem confirmada continua segurando a conta (linha aguardando, clique recusado) até a mudança chegar ao espelho,
    chegar um fato mais novo da conta ou vencer o prazo de 24 h. Excluir só é aceito com a confirmação da janela.
  - "Marcar como conferido" grava só no BlueJus (`conferidaEm` e `conferidaPor`, auditado como "Plataforma (sem
    conta)"); o envio ao Med espera um tipo de ordem novo (R11). Selo "Conferido" na linha (R12).
  - "Nova conta" segue desligada: depende de um tipo de ordem novo no Med (D6). Simular segue desligado (D5) (R8).
    Exportar dados e Exportar CSV ligaram no PR 10 (ver abaixo).
- 14/12, **P7a** (esta entrega): leitura das abas Planos, Financeiro, Desempenho e Auditoria, sem migration. Decisões:
  - Planos, Financeiro e Desempenho têm uma linha por conta viva. Armazenamento é o do mês mais recente; usuários são só
    os ativos do espelho; limite nulo ou zero vira "sem limite informado" (sem barra). "Ajustar limite" fica desligado
    até o Med aceitar a ordem.
  - Custo e ajustes do Financeiro são "-" (sem fonte), nunca R$ 0,00. O Med ainda não mede o desempenho: "Sem medição",
    nunca "Saudável" nem "Observar".
  - A trilha de Auditoria sai do que o BlueJus guarda (ordens e respostas, conferências de CRM, contas criadas, mensagens
    recusadas), sem decifrar a ordem (o `audit_log` só entra no P10, para as três exportações); 12 meses, 1000 linhas, teto de 200 nas mensagens recusadas. A
    aba tem conteúdo mesmo sem conta viva.
- 14/12, **P7b** (esta entrega): Métricas, Configurações globais e custo do Med no Financeiro. Uma migration
  (`med_site_do_dia` e `med_configuracao`). Decisões:
  - `site.visitas_do_dia` entra no espelho (`MedSiteDoDia`, único por conta, dia e origem; fato mais antigo é
    descartado). Outros `site.*` seguem sem espelho. Métricas: janela de 30 dias, conversão = contatos sobre visitas
    com uma casa; duas origens com mais visitas (empate pela ordem do enum); sem fato aparece "-".
  - Configurações é um HISTÓRICO: cada salvamento é uma linha em `med_configuracao` e a vigente é a última. Sem linha,
    os campos mostram o padrão sugerido (`bluejus.com.br`, modelo de fábrica, 2 GB, 3 usuários, agenda fechada, as duas
    travas ligadas). O primeiro salvamento grava sempre (confirma o padrão);
    depois, salvar sem mudança não cria linha. Domínio vazio mantém o atual. A trilha de auditoria mostra uma
    linha por salvamento ("Todas as contas").
  - `EnvioDaConfiguracaoAoMed` existe e fica DESLIGADO (`$ligado = false` no construtor, sem env). Para ligar: passar
    `$ligado: true` na definição do serviço, só depois de o Med confirmar o tipo de ordem. As chaves de
    `configuracao.definir` (`dominio`, `modelo`, `armazenamentoPadraoBytes`, `usuariosPorConta`, `agendaPadrao`,
    `exigeQuestionario`, `exigeConferenciaDeCrm`) são PROPOSTA do BlueJus: o PR do Med precisa confirmá-las.
  - `PainelDoMasterMedOutput::DOMINIO_DOS_SITES` segue `bluejus.com.br` até o Med confirmar (regra 8).
  - Custo: categoria `CategoriaDeCusto::Med` ("Med BlueJus"). Fica fora de todos os números e do quadro por categoria
    da tela de Custos (condição a); a lista de lançamentos mostra todos, com a marca "soma só no Med". O Financeiro
    do painel usa o total do mês corrente da categoria; resultado = custo com sinal negativo, receita e ajustes zero.
- 14/12, **P8a** (esta entrega): abas Chamados e orçamentos e Indicações, alerta A4 e "Ajustes aprovados" do
  Financeiro. Uma migration (`med_chamado` e `med_indicacao`). Decisões:
  - Entram no espelho `chamado.aberto`, `chamado.atualizado`, `orcamento.respondido`, `indicacao.criada` e
    `indicacao.atualizada`. Fato mais velho é descartado e o mesmo instante aplica. `orcamento.respondido` só grava ou
    zera a data de aprovação e avança o instante do chamado: retrato anterior à resposta que chegue atrasado não apaga
    a aprovação, e o `chamado.atualizado` que o Med manda junto (instante igual ou maior) ainda aplica. Conta fora do espelho: `conta_desconhecida`; chamado desconhecido no orçamento:
    `chamado_desconhecido`; registro de outra conta: `conta_divergente`.
  - O Med manda `minutos` (não `horas`) e `valorDaHoraCentavos`, e NÃO manda a data de conclusão: por isso `MedChamado`
    guarda `minutos`, `valorDaHoraCentavos` e `aprovadoEm`, e `concluidoEm` não existe (chamado concluído é só a
    situação). `MedIndicacao` não tem coluna `premio`: o prêmio (Destaque na vitrine por 30 dias) é regra da situação
    "conta criada".
  - Conferência diária ganhou as seções `chamados` e `indicacoes`: cria, corrige (só o nome do campo, nunca o assunto
    nem o nome do indicado) e remove; a trava `remocoes_demais` olha também as duas seções (o maior entre 10 e 5%).
    Retrato igual ao espelho não gera nenhuma correção.
  - Orçar e concluir só PEDEM ao Med (`chamado.orcar` com `minutos` e `valorDaHoraCentavos`; `chamado.concluir`). A
    ordem fica ligada ao chamado (`ultima_ordem_id`, no mesmo flush) e segura o chamado como a da conta segura a conta
    (aberta, ou confirmada até chegar fato mais novo, ou 24 h). Pedido do chamado nunca aparece na aba Contas nem
    segura as ações da conta. Concluir só vale com a confirmação da janela; concluir NÃO aprova o orçamento.
  - Horas: maiores que 0 e até 1.000, até duas casas (viram minutos); valor da hora: maior que 0 e até R$ 100.000,00.
    "1.000" sem decimais é recusado, para não virar R$ 1,00.
  - A4 (Visão geral, depois do A3): chamado aguardando orçamento ou com orçamento enviado, de conta viva. O contador
    da aba Chamados é o das linhas listadas (não concluídas, de conta viva).
  - Ajustes aprovados (Financeiro) = soma de minutos x valor da hora / 60 dos chamados com `aprovadoEm` no mês
    corrente, de contas vivas; o mês aparece escrito (pt_BR e en). Resultado = ajustes menos custo.
- 14/12, **P8b** (esta entrega): aba Patrocínio e publicidade, receita do mês, alerta A5 e recompensas automáticas das
  indicações. Uma migration (`med_patrocinio` e `med_recompensa_concedida`). Decisões:
  - `MedPatrocinio` é cadastro do BlueJus (id próprio, que vai ao Med): patrocinador, segmento (Farmácia, Hospital ou
    Laboratório), peça, início, fim opcional, UFs (nulo = todas as contas), valor mensal em centavos, `noAr`,
    `ultimaOrdem`, quem cadastrou. "Novo patrocínio" nasce DESLIGADO e nunca manda ordem; ligar (`patrocinio.publicar`,
    com o cadastro inteiro) e desligar (`patrocinio.pausar`, só o `id`) só PEDEM ao Med, sem conta. `noAr` só muda
    quando o Med confirma a ordem, pela resposta na hora ou pelo fato `ordem.confirmada`, e só se a ordem for a última
    do patrocínio (resposta atrasada de ordem antiga não muda nada). Pedido aberto segura o patrocínio (aguardando).
  - Selo: Encerrado se o fim passou (o fim é inclusive); No ar se ligado e já começou; senão Programado. Encerrado
    não pode ser ligado; desligar o que está no ar sempre cabe.
  - Receita do mês = soma do valor mensal dos patrocínios no ar cujo período toca o mês corrente (do dia 1 ao último dia;
    sem fim não termina). A mesma conta alimenta I8, Financeiro e o rodapé da aba, com o mês escrito.
  - A5 (depois dos A4): no ar com fim de hoje até hoje+15, inclusive; sem fim não alerta.
  - Recompensas: catálogo fixo no código (`RecompensaDoMed`): destaque na vitrine (1ª indicação convertida), fila
    prioritária (3ª) e identidade visual revisada (5ª). A tarefa do worker concede, uma ordem `recompensa.conceder`
    (com conta, pedida pelo "Sistema"), só a contas ativas ou em teste. `med_recompensa_concedida` tem índice único
    (conta, recompensa) e trava por concessão. Recusada pelo Med: fica "aguardando o Med", sem repetir. Expirada sem
    resposta: repete, no máximo 5 pedidos. A concessão não volta atrás se a indicação ou a conta mudar depois.
  - Aba Indicações: o prêmio aparece só na 1ª, 3ª e 5ª convertida da conta, com "aguardando o Med" até a concessão ser
    confirmada.
- Nenhuma pergunta da spec está pendente. Criar o DNS do domínio é ação do Samuel, quando o Med for ao ar. Seguem
  com os advogados, sem travar a implementação, os itens J1 a J4 da seção 6 (inclui o prazo de guarda do nome do
  médico indicado).
- 14/12, PR 9a (aba Artigos e conteúdo, migration `Version20261214160000`, tabela `med_artigo`): fatos `artigo.enviado` e
  `artigo.atualizado` (retrato completo, o mais antigo é descartado), conferência diária na seção `artigos`, aba `blog` com a
  grade `.gh` e a janela "Liberar ou bloquear" (ordens `artigo.liberar` e `artigo.bloquear`, ligadas por `ultima_ordem`).
  Decisões: o rascunho é guardado e não aparece; rascunho ausente da conferência é removido como qualquer ausente; o motivo
  do bloqueio é uma lista fixa (promessa de resultado, superlativo, sensacionalismo, autopromoção, imagem que identifica
  paciente, outro motivo); liberar artigo "A revisar" ou "Não conforme" avisa e é permitido; o título do artigo não vai à
  trilha nem aos logs; `resultado_da_conferencia` tem 40 e `motivo` 60 caracteres, e o fato com código fora do formato
  da lista fechada é recusado.
- 14/12, PR 9b (aba Central de Notificações, migration `Version20261214170000`, tabela `med_aviso`): "Novo aviso" é uma
  janela do painel (título até 80, texto até 500 com quebra de linha, "Some em" opcional a partir de amanhã, válido até o fim do
  dia no fuso do sistema e enviado em UTC) que grava o aviso e pede `aviso.publicar` (sem conta) no MESMO flush; `publicadoEm`
  só muda no ponto único da confirmação (`ConfirmadorDaOrdemDoMed`, pelos dois caminhos), e só para a ordem que o aviso guarda.
  Situação: "Enviada" (Med confirmou) ou "Programada" (pedido aberto, recusado ou sem resposta, com o estado do pedido na linha).
  Aviso publicado não pode ser retirado (o Med não tem ordem para isso) e a janela avisa antes. Proteção contra envio duplicado:
  trava pelo conteúdo e recusa do mesmo título e texto criados nos últimos 5 minutos ou ainda esperando o Med (o recusado pelo Med não conta). O alvo da spec NÃO virou coluna: hoje só
  existe "Todas as contas", porque o Med manda o questionário sempre vazio; o alvo por questionário espera o Med mandar o dado.
  O "Some em" aceita até 5 anos à frente. A aba não tem contador nem busca (o desenho não tem). Trilha: "Aviso criado" com o
  responsável, "Todas as contas" e o título, e a resposta do Med; o texto nunca vai para a trilha nem para o log.
- 14/12, PR 9c (aba Comercial e e-mails, SEM migration): reaproveita `comercial_campanha` com a central `med`
  (`CentralDaCampanha::Med`), sem tabela nova. "Nova campanha" leva o Master do BlueJus a `/master?central=med#sec=com`: a
  mesma Central de envios da seção Comercial, com uma faixa no alto, o envio e o teste marcados `med` e o Relatório da seção
  `med` (lista, contagens, busca, CSV, cancelar, editar e excluir só do Med; editar não muda a central e encaminhar a
  preserva). Isolamento nos dois sentidos: Comercial e Indicações seguem listando a central nula; o Med NÃO lista a nula; pedido
  sem central (conector da I.A.) deixa o Med de fora; o KPI "Campanhas" e os testes do Comercial não contam o Med. A caixa de
  e-mail é uma só: fila, expansor, cota diária, chave do envio, teto de testes por hora e descadastro são compartilhados, e a
  campanha do Med gasta a mesma cota. Servidor: lista fechada (só `med`; outro valor, "Pedido inválido."; `med` com o modo
  venda é recusado). A aba lista as 100 mais novas (sem testes, sem as que o Master removeu do Relatório) com situação
  Enviada, Programada (agendada, na fila, recorrente), Enviando e Cancelada; abertura = lidos / enviados arredondada, "-"
  sem abertura, sem rastreio ou sem envio (duas consultas, sem N+1). Quem é só Master Med vê o botão desligado e o servidor
  recusa (403). Nenhum e-mail de destinatário, HTML de campanha ou nome de contato chega ao painel do Med.
- 14/12, **P10** (Relatório, Exportar CSV e Exportar os dados desta conta, SEM migration): três saídas GET no servidor,
  em `ExportacoesDoPainelMasterMedController`, com a mesma guarda das ações (`podeAdministrarOMed`; 403 aos demais, login
  ao anônimo), `Cache-Control: private, no-store` e `nosniff`. `/master/med/contas.csv` (`med-contas.csv`),
  `/master/med/contas/{idNoMed}/dados.csv` (`med-conta-{idNoMed}.csv`) e `/master/med/relatorio` (página própria para
  imprimir, sem a moldura, em outra aba; o script externo `med-relatorio.js` chama a impressão 400 ms depois de carregar;
  CSP restrita igual à dos mapas, `noindex`). Sempre TODAS as contas vivas, sem depender do filtro da tela; conta que não
  existe ou não está viva: 404 sem registro. CSV em UTF-8 com BOM e `;`, com a célula segura contra fórmula de planilha
  (`Shared/Formato/CelulaDeCsv`, a mesma do Comercial), rótulos e valores pela tradução (pt_BR e en), "sem RQE" e
  "1,5 GB" como o desenho, ausente como na janela "Ver detalhes" ("não informado", "sem acesso"). Nunca e-mail,
  telefone, dado de paciente nem conteúdo clínico. O Relatório diz "Gerado em dd/mm/aaaa hh:mm por {quem gerou} (Master
  do Sistema Med BlueJus) · N conta(s)". Leitura: `LeitorDasContasDoPainel` (contas, inscrições, totais e armazenamento,
  quatro consultas) é dividido com o painel, e as três saídas não montam o painel inteiro; consultas constantes com 1 ou
  com 30 contas (teste). Registro no `audit_log`, sem escritório ("Plataforma (sem conta)"), com autor, rota e data:
  `med_export` (a conta, `entity_class` MedConta, `entity_id` o id interno, sem nome nem valor), `med_lista` e `med_relat`
  (`{"linhas": N}`). Se o registro falha, a exportação não sai. A trilha de Auditoria do Master Med passa a ler essas três
  ações do `audit_log` (uma consulta com teto, `AuditoriaDasExportacoesDoMedRepository`): "Dados da conta exportados" com o
  nome da conta e "Portabilidade pedida pelo titular", "Lista de contas exportada" e "Relatório de contas gerado" em "Todas
  as contas" com a quantidade; o responsável é o nome de quem exportou ou "Usuário não identificado". A trilha geral do
  `/master` mostra as três com rótulo legível (`RotuloDeAuditoria`). Simular, Nova conta e Ajustar limite seguem desligados.
- 14/12, Samuel (desvio do desenho aprovado): **suspender conta pede confirmação**, na mesma janela do excluir (campo
  `confirmada`). Reativar continua com um clique. O servidor recusa suspender sem `confirmada` (nenhuma ordem gravada).
- 14/12, fidelidade ao desenho (L349): a coluna Site de Contas mostra só o subdomínio de um endereço do BlueJus
  (`teste-um`); domínio próprio do médico aparece inteiro. O endereço completo fica no `title`, em "Ver detalhes" e na busca.

## 1. O que é, em uma página

- O **Med BlueJus** é outro produto: cria para cada médico um site (em `nome.bluejus.com.br`, decisão de 08/12) e um painel de
  consultório (agenda, pacientes, prontuário, documentos, financeiro). O modelo de fábrica é o site da
  Dra. Geovanna (artefato `A6q8jm3PKtfD4unJ9jam3w`: `med.html` é a página de divulgação, `index.html` o site do
  médico, `admin.html` o painel). Hoje esse artefato é protótipo: grava só no navegador e ainda não está no ar.
- O **Master Med** é uma tela dentro do Master do BlueJus (`/master/med`) com 17 abas, 8 indicadores e o bloco
  "Precisa da sua atenção". Fonte do desenho: `21 - Master MED - VS 07.12.26.html` no projeto de desenho
  `3c9fe618-65e4-457f-8d3d-c31bb68901c8` (protótipo de 738 linhas; a função `semente()` mostra a estrutura de dados
  que o desenho supõe).
- **Quem é dono de quê:**
  - O **Med** é dono das contas dos médicos, dos usuários, dos sites, dos chamados, dos artigos e de todo dado
    clínico. A verdade sobre "esta conta está suspensa" mora no Med.
  - O **BlueJus** guarda um **espelho de metadados** (quantidade, consumo, situação, publicidade) recebido por
    contrato, e nunca dado clínico.
  - As **ações do Master** (suspender, liberar site, responder chamado, ligar patrocínio) não mudam o espelho
    direto: viram uma **ordem ao Med**, que executa e confirma (na resposta da ordem, num fato enviado depois ou na
    conferência diária, seção 7.2).
- O painel precisa ficar pronto para receber os dados **antes** de o Med existir. Por isso os dois contratos são a
  peça central desta spec (seções 7 e 8).

### Os dois sentidos do contrato

| Sentido | O que trafega | Exemplos |
|---|---|---|
| **Med → BlueJus** (fatos) | metadados e confirmações | conta criada, questionário em 80%, site publicado, consumo do mês, chamado aberto, artigo enviado para conferência, "suspensão executada" |
| **BlueJus → Med** (ordens do Master, pela API do Med) | ordens administrativas | suspender ou reativar conta, liberar ou reter site, mudar limite, responder chamado, enviar orçamento, liberar ou bloquear artigo, ligar ou desligar patrocínio, aviso no painel do médico, configurações globais |

Regra de tela que decorre disso: depois de um clique do Master, a linha mostra **"pedido enviado, aguardando o
Med"** até a confirmação chegar. Sem confirmação, o espelho não muda. Se o Med recusar, a linha mostra o motivo.

## 2. Decisões

Nenhuma aberta. **Decididas pelo Samuel em 07/12: D1, D2 e D7.** **Decididas pelo Coordenador em 07/12: D3, D4, D5 e D6** (`decisoes-0712.md`).

| # | Decisão | Opções | Recomendação registrada |
|---|---|---|---|
| D1 | **Decidida pelo Samuel em 07/12.** Tabelas novas e onde ficam | (a) tabelas no banco do BlueJus; (b) banco ou esquema separado; (c) sem espelho | **(a) tabelas novas no banco do BlueJus, só metadados.** A lista de tabelas de cada migration ainda passa por ele, PR a PR (seção 9) |
| D2 | **Decidida pelo Samuel em 07/12.** Contrato de dados | A: push assinado; B: pull; C: banco separado | **A, com duas APIs**: o BlueJus recebe os números do Med (chave e assinatura HMAC, com janela e anti-repetição); o Med serve a conferência diária e as ordens do Master (seção 7) |
| D3 | Decidida pelo Coordenador em 07/12 (`decisoes-0712.md`); no pedido inicial era **DECISÃO DO SAMUEL**. Antecedência do aviso de patrocínio que vai encerrar | 7, 15, 30 dias, ou "até o fim do mês" | **15 dias** antes do fim |
| D4 | Decidida pelo Coordenador em 07/12. Prazo de retenção ao excluir conta | 30 dias (desenho 21) ou 365 dias (regra do BlueJus) | **365 dias**, igual ao BlueJus, sem a frase "como prevê a LGPD". O prazo é executado pelo Med. Ver J2 na seção 6 |
| D5 | Decidida pelo Coordenador em 07/12. "Simular o painel deste médico" | link que abre o Med em modo leitura, ou fora até o Med existir | **desligado até o Med existir**; depois abre o próprio Med em modo leitura. O BlueJus nunca recebe nem repassa tela do painel do médico |
| D6 | Decidida pelo Coordenador em 07/12. "Nova conta" pelo Master | pedido ao Med, ou fora até o Med existir | **pedido ao Med** (ordem, não gravação local), desligado até a conexão |
| D7 | **Decidida pelo Samuel em 07/12.** Dono de patrocínio, campanha, aviso, recompensa e configuração global | BlueJus ou Med | **BlueJus guarda**: o Master cadastra no BlueJus e o BlueJus manda ao Med pela API do Med (seção 7.2). Tabelas novas aprovadas; a lista de cada migration passa pelo Samuel no PR dela |

## 3. Cabeçalho, aviso e navegação

- Título: "Master do Sistema Med BlueJus" (versão curta "Master MED" em tela estreita). Botões: "Perfis" (volta ao
  desenho 05) e "Relatório" (imprime a lista de contas: médico com CRM e RQE, especialidade, cidade, modalidade,
  situação, consumo; com data, hora e nome de quem gerou).
- Aviso fixo abaixo do título, em todas as abas: "Painel exclusivo do Master do Med. Mostra metadados das contas
  dos médicos (quantidade, consumo, situação, publicidade), nunca prontuário, receita ou dado de paciente."
- As 17 abas ficam em faixa; em tela estreita viram uma lista suspensa. A aba atual vai no endereço (`#sec=chave`).
- Contador ao lado do nome em 7 abas: Contas (total), Usuários e CRMs (total), Chamados (abertos), Patrocínio
  (total), Revisão de CRM (pendentes), Artigos (total), Auditoria (total). Contador zero não aparece.
- Estado vazio de qualquer tabela: "Nada para mostrar aqui ainda." É o estado de **todas** as abas na casca (PR 2).

## 4. As 17 abas

"Origem" diz de onde vem o dado: **Med** (fato recebido), **BlueJus** (cadastrado pelo Master, D7) ou
**calculado**. "Ações" são sempre **ordens ao Med** e só valem
depois da confirmação (seção 7.2). Quando a origem é BlueJus (patrocínio, aviso, configuração, campanha, recompensa;
D7), o cadastro fica guardado no BlueJus na hora, mas só conta como "no ar", "enviado" ou "em vigor" depois
que o Med confirmar. A regra é uma só: nada muda no Med, nem aparece como feito, sem a confirmação.

| # | Chave | Aba | O que mostra | Ações | Origem |
|---|---|---|---|---|---|
| 1 | `visao` | Visão geral | 8 indicadores (seção 5), gráfico "Crescimento" (contas acumuladas e atendimentos, mês a mês), "Precisa da sua atenção" (seção 6) | clicar em indicador ou alerta leva à aba responsável | calculado |
| 2 | `contas` | Contas e consultórios | por conta: médico (nome, CRM/UF, RQE), especialidade, cidade, modalidade, site (endereço ou "retido" com o motivo), atendimentos e documentos (só quantidade), situação. Busca, filtros (Todas, Ativas, Em teste, Suspensas, Sites retidos), "Fila de publicação" | ver detalhes, simular painel (D5), exportar dados da conta, suspender ou reativar, excluir, Nova conta (D6), Exportar CSV | Med |
| 3 | `crm` | Usuários e CRMs | por usuário: nome, papel (titular ou secretária), inscrição (CRM e RQE), publicidade ("Pode anunciar", "Sem RQE", "Acesso de apoio"), situação. Aviso de CRM repetido entre contas | mandar para a Revisão de CRM | Med |
| 4 | `planos` | Planos e armazenamento | por conta: armazenamento usado e limite (barra), usuários e limite, modalidade, agenda aberta ou fechada | ajustar limite de armazenamento | Med; limite pedido pelo Master |
| 5 | `fin` | Financeiro | 4 números (receita de patrocínio, ajustes aprovados, custo estimado, resultado) e, por conta: mensalidade (sempre R$ 0,00), custo estimado, ajustes aprovados, consumo | nenhuma | calculado |
| 6 | `desemp` | Desempenho dos sites | por conta: disponibilidade (30 dias), tempo de abertura do site, erros em 24h, situação (Saudável, Observar, Suspensa) | nenhuma | Med |
| 7 | `audit` | Segurança e auditoria | trilha: quando, responsável, ação, conta, detalhe. Busca. Texto fixo com o limite de projeto (seção 6, L1) | nenhuma | BlueJus |
| 8 | `config` | Configurações globais | domínio dos sites, modelo de fábrica, armazenamento padrão (1, 2 ou 5 GB), usuários por conta (2, 3 ou 5), agenda padrão, travas de publicação (questionário completo; conferência de CRM e RQE) | salvar | BlueJus, enviado ao Med |
| 9 | `com` | Comercial e e-mails | campanhas: nome, público, envio, enviados, abertura, situação (Programada, Enviada) | Nova campanha | BlueJus |
| 10 | `ind` | Indicações do Med | quem indicou, indicado, data, prêmio, situação (Convite enviado, Conta criada) | nenhuma | Med |
| 11 | `sd` | Chamados e orçamentos | chamado (assunto e conta), tipo (Dúvida, Problema, Ajuste personalizado), abertura, esforço (horas e valor da hora), valor. Busca | lançar ou revisar orçamento, concluir chamado | Med; orçamento e resposta pedidos pelo Master |
| 12 | `recomp` | Recompensas | catálogo: Destaque na vitrine (indicação que virou conta), Fila prioritária de chamados (3 indicações), Identidade visual revisada (5 indicações) | nenhuma no desenho | BlueJus |
| 13 | `notif` | Central de Notificações | avisos para dentro do painel do médico: texto, alvo, data, situação | Novo aviso | BlueJus, enviado ao Med |
| 14 | `metr` | Métricas e cookies | por conta ativa: visitas (30 dias), conversão em contato, origem, selo "Sem rastreio sensível" | nenhuma | Med |
| 15 | `blog` | Artigos e conteúdo | título, autor, data, resultado da conferência de publicidade, situação (Publicado, Bloqueado) | liberar ou bloquear | Med; liberação pedida pelo Master |
| 16 | `rcrm` | Revisão de CRM | por conta: inscrição principal e secundária, RQE por especialidade, publicidade ("Pode anunciar", "Bloquear anúncio"), situação | marcar como conferido (com confirmação extra quando não há RQE) | Med; conferência registrada no BlueJus e enviada ao Med |
| 17 | `pub` | Patrocínio e publicidade | patrocinador e segmento, peça, período, contas alcançadas, valor por mês, situação (No ar, Programado). Busca. "Receita do mês" | ligar ou desligar, Novo patrocínio | BlueJus, enviado ao Med |

### Regras por aba

1. **Visão geral.** O gráfico usa a data de criação das contas (acumulado por mês) e a soma de atendimentos
   por mês. No protótipo a série é fixa; no sistema sai do espelho. Sem dado, o cartão mostra o estado vazio.
2. **Contas.**
   - Situações da conta: `Ativa`, `Teste`, `Suspensa` (e `Excluída`, fora da lista, só na auditoria).
   - **Trava de publicação** (o que retém o site): (i) questionário abaixo de 100%, quando a trava "Exigir
     questionário completo" está ligada; (ii) RQE não conferido, quando a trava "Exigir conferência de CRM e RQE"
     está ligada; (iii) conta suspensa. Conta suspensa não entra em "Sites retidos" nem na fila.
   - Quem **decide** se o site está publicado ou retido é o Med, que aplica as travas. O BlueJus mostra o que
     recebeu e o motivo, não recalcula (ver I2 na seção 5).
   - Conta nova nasce em `Teste`, agenda no padrão das Configurações globais, limite no padrão.
   - "Ver detalhes" mostra só: nome, CRM e RQE, especialidade, cidade, modalidade, agenda, endereço do site,
     questionário (%), criada em, último acesso, e a frase "O painel do Master não abre conteúdo clínico desta
     conta."
   - "Exportar os dados desta conta" exporta **os metadados** (os mesmos campos acima mais quantidades). A
     portabilidade do dado clínico é pedido do titular ao médico, dentro do Med, e não passa pelo BlueJus.
   - Toda ação registra auditoria (seção 9).
3. **Usuários e CRMs.** Secretária não tem inscrição ("não é médico", "Acesso de apoio"). Situação: `Regular`,
   `Sem RQE`, `A conferir`. CRM repetido = mesma UF e mesmo número em duas contas.
4. **Planos.** O plano do médico é gratuito; controla-se consumo. Limite maior que zero. O ajuste registra o
   valor antigo e o novo.
5. **Financeiro.**
   - Receita de patrocínio = soma do valor mensal dos patrocínios no ar.
   - Ajustes aprovados = soma de horas × valor da hora dos chamados com orçamento aceito pelo médico.
   - Custo estimado = soma do custo por conta. O desenho avisa "a confirmar com o T.I.": não existe fonte hoje.
     Decidido pelo Coordenador em 07/12: lançamento manual pelo Master, no padrão do Custos do Master
     (`LancamentoDeCusto`). Fica em zero até alguém lançar.
   - Resultado = receita + ajustes − custo. Conta suspensa: "Sem custo".
   - Nenhuma cobrança é feita ao médico pelo uso do sistema.
6. **Desempenho.** Suspensa: "fora do ar". Com erro em 24h: "Observar". Sem erro: "Saudável". Até o Med medir
   disponibilidade, tempo e erros (10/12: `site.desempenho_do_dia` fora da lista), só a situação "fora do ar" tem
   fonte (a situação da conta); o resto da aba fica no estado vazio da casca. O que a aba mostra nesse meio tempo se
   decide no PR 7 deste plano.
7. **Auditoria.** Ver seção 9.
8. **Configurações globais.** Valem para todas as contas. Mudança = uma ordem ao Med; só vale depois da
   confirmação. O "modelo de fábrica" exige autorização do titular do modelo (texto do desenho).
9. **Comercial.** O disparo é do BlueJus; a conta do médico não envia e-mail a paciente por aqui. O público
   "CRMs com até 2 anos de inscrição" supõe uma lista de médicos que o BlueJus não tem: de onde vem a lista e
   com que base legal é item J3 da seção 6.
10. **Indicações.** Médico indica médico. Prêmio não é dinheiro nem desconto (não há preço): é posição na vitrine
    e prioridade nos chamados.
11. **Chamados.** Fluxo do desenho: chamado aberto → análise técnica → orçamento (horas × valor da hora) →
    aprovação do médico → execução só naquela conta → registro na auditoria. Situações: `Em análise`,
    `Respondido`, `Aguardando orçamento`, `Orçamento enviado`, `Concluído`. Só "Ajuste personalizado" tem
    orçamento. O sistema é gratuito; o ajuste sob medida é pago.
12. **Recompensas.** Catálogo fixo de três itens no desenho. Decidido pelo Coordenador em 07/12: a concessão é
    **automática** quando a conta atinge o critério (1, 3 ou 5 indicações que viraram conta), com registro na
    auditoria; o BlueJus manda a ordem `recompensa.conceder` e o Med aplica (vitrine, fila, identidade visual).
13. **Notificações.** Aparecem dentro do painel do médico. Nunca chegam ao paciente e nunca levam conteúdo
    clínico. Alvo: "Todas as contas" ou um filtro (ex.: "Contas com questionário incompleto").
14. **Métricas.** Fonte: `site.visitas_do_dia` (visitas, contatos e origem por dia; os 30 dias são a soma dos
    fatos diários, a conversão é contatos sobre visitas, `google` aparece como "busca"). Mede visita, origem e
    contato. Nada que indique condição de saúde do visitante é gravado nem usado para direcionar patrocínio. Os números do protótipo nesta aba são inventados por fórmula; no sistema
    vêm do Med, agregados por conta e por dia.
15. **Artigos.** O médico escreve no Med. Antes de publicar, o texto passa por conferência de publicidade médica
    (feita no Med, que é quem tem o texto). O BlueJus recebe título, autor, data, resultado e motivo, não o corpo.
16. **Revisão de CRM.** Confere: número e UF do CRM, situação da inscrição, inscrição secundária e RQE de cada
    especialidade anunciada. Pendente = sem RQE, ou com inscrição secundária, ou conta em teste. Sem RQE, o site
    publica a formação, não a especialidade.
17. **Patrocínio.** Travas do produto: nunca aparece como recomendação do médico; não entra em receita,
    atestado ou documento clínico; não é direcionado por dado de paciente; a peça vai sempre marcada como
    publicidade. A receita é 100% do BlueJus. Patrocínio novo nasce desligado.

## 5. Os 8 indicadores

| # | Indicador | Regra | Linha de baixo | Clicar leva a |
|---|---|---|---|---|
| I1 | MÉDICOS | total de contas no espelho (não excluídas) | "N ativos · N em teste · N suspensa" | Contas |
| I2 | SITES PUBLICADOS | contas cujo site o Med informa como publicado (decidido pelo Coordenador em 07/12; nota abaixo) | "em <domínio dos sites>" | Contas |
| I3 | SECRETÁRIAS | usuários com papel de secretária | "usuários sem acesso clínico" | Usuários e CRMs |
| I4 | CRMs ÚNICOS | pares distintos (UF, número) entre as contas | "N com inscrição secundária" | Usuários e CRMs |
| I5 | ATENDIMENTOS | soma da quantidade de atendimentos das contas | "registrados pelas contas" | Contas |
| I6 | DOCUMENTOS | soma da quantidade de documentos das contas | "receitas, atestados e relatórios" | Contas |
| I7 | ARMAZENAMENTO | soma do espaço usado, em GB com uma casa | "de X GB liberados" (soma dos limites) | Planos e armazenamento |
| I8 | RECEITA MENSAL | soma do valor mensal dos patrocínios no ar | "patrocínio · 100% BlueJus" | Patrocínio e publicidade |

Notas:

- **I2, divergência do protótipo.** O protótipo conta como publicado "não suspensa e questionário ≥ 60%", mas a
  trava de publicação retém abaixo de 100%. As duas regras não batem dentro do próprio desenho.
  Decidido pelo Coordenador em 07/12: uma regra só, o indicador usa a situação do site que o Med informa.
- **I6**: a legenda "receitas, atestados e relatórios" é texto do desenho; o número é o total de documentos, sem
  recorte por tipo (proibido 9 da seção 8).
- **I5 e I6** são só contagens por conta. O BlueJus não recebe a lista, a data, o tipo nem o paciente de cada
  atendimento ou documento (seção 8).
- **I8** não soma os ajustes aprovados; eles aparecem só na aba Financeiro.
- Na casca (PR 2) os 8 indicadores mostram zero e o estado vazio, sem números de exemplo.

## 6. "Precisa da sua atenção" e as regras de CFM e LGPD

### Os 5 alertas

Cada item tem ícone, título, uma frase e leva à aba responsável. Sem item: "Nada pendente."

| # | Alerta | Quando aparece | Frase | Leva a |
|---|---|---|---|---|
| A1 | Questionário | conta não suspensa com questionário abaixo de 100% | "<médico> · questionário em N%". "O site publica com lacunas enquanto o questionário não é concluído." | Contas |
| A2 | RQE | conta que anuncia especialidade sem RQE registrado | "<médico> · anuncia especialidade sem RQE". "A Resolução CFM nº 2.336/2023 só permite anunciar especialidade com o RQE registrado no CRM." | Revisão de CRM |
| A3 | Site retido | conta não suspensa com alguma trava de publicação | "<médico> · site retido". "Falta: <motivos>." | Contas |
| A4 | Chamado | chamado em "Aguardando orçamento" ou "Orçamento enviado" | "Chamado de <médico> · <situação>" e o assunto | Chamados e orçamentos |
| A5 | Patrocínio encerrando | patrocínio no ar cujo fim cai em até **15 dias** (D3). Sem data de fim, não alerta | "<patrocinador> · patrocínio encerra em dd/mm/aaaa". "Renovar ou liberar o espaço na grade." | Patrocínio e publicidade |

Notas: uma conta pode gerar A1 e A3 ao mesmo tempo (o desenho mostra os dois). A frase do A1 ("publica com
lacunas") só é verdadeira com a trava de questionário desligada; com ela ligada o site fica retido. Decidido
pelo Coordenador em 07/12: a frase muda conforme a trava. Desligada, a do desenho. Ligada: "O site fica retido até o
questionário ser concluído."

### Limites de projeto (LGPD)

- **L1. O Master só vê metadados.** O Master do Med não abre prontuário, receita, atestado, anotação de consulta
  nem dado de paciente. Dado de saúde é dado pessoal sensível (Lei nº 13.709/2018, art. 5º, II, e art. 11), e
  sigilo médico não comporta acesso administrativo. Isto vale para a tela, para o banco do BlueJus e para o
  contrato: o dado clínico **não chega**, então não há o que esconder.
- **L2. Minimização.** O espelho guarda o mínimo para as 17 abas. Do médico: nome, CRM, RQE, especialidade,
  cidade, que já são públicos no site dele. Da secretária: nome e papel. Sem CPF, sem e-mail pessoal, sem
  telefone, salvo se uma aba vier a precisar e o Samuel aprovar. Na aba Indicações o desenho mostra o nome do
  médico indicado, que é terceiro e ainda não tem conta: guardar só o nome, e apagar se o convite não virar conta
  (prazo a definir com o jurídico).
- **L3. Contagem não é inocente.** Contagem muito fina identifica gente (um atendimento, num dia, numa cidade
  pequena). Por isso: quantidade por conta e por mês, sem recorte por dia, por tipo de documento ou por
  diagnóstico.
- **L4. Métricas e patrocínio.** Nada que indique condição de saúde do visitante é gravado. Patrocínio não é
  direcionado por dado de paciente. O alcance é por conta ou por UF, nunca por perfil de paciente.
- **L5. Texto livre é o ponto fraco.** Assunto de chamado, título de artigo e motivo de bloqueio são texto do
  médico e podem trazer nome de paciente. Regra: campos curtos (limite de tamanho), aviso no Med para não citar
  paciente, e o corpo do chamado e do artigo **não** vem ao BlueJus.
- **L6. Auditoria.** Toda ação do Master fica registrada com data, responsável e conta atingida.

### Resolução CFM nº 2.336/2023 (publicidade médica)

O que o desenho aplica, e onde:

- A peça traz o nome do profissional, o número do CRM e a palavra MÉDICO (sites; aba 3).
- Especialidade só aparece com o RQE registrado no CRM. Sem RQE, o site publica a formação, não a especialidade
  (abas 3 e 16; alerta A2; trava de publicação).
- Pós-graduação lato sensu sai como "com pós-graduação em [área], NÃO ESPECIALISTA" (aba 3).
- A conferência de artigos barra promessa de resultado, sensacionalismo, autopromoção e imagem que identifique
  paciente; libera conteúdo educativo com nome, CRM e, quando houver especialidade, o RQE (aba 15).
- O patrocínio não aparece como recomendação do médico e vai marcado como publicidade (aba 17).

### Resolução CFM nº 2.314/2022 (telemedicina)

- Conta com telemedicina ativa: o paciente autoriza o atendimento e a transmissão de imagens e dados por termo de
  consentimento; o atendimento é registrado em prontuário ou em Sistema de Registro Eletrônico em Saúde (aba 4).
- O Med guarda o aceite do termo; o registro clínico fica com o médico. O BlueJus recebe, no máximo, a modalidade
  da conta. Nem o termo, nem a sala, nem a gravação.

### Para o pacote jurídico (não trava a implementação)

Anotar em `bluejus-coordenacao/pacote-juridico.md`:

- **J1.** Conferir a redação das duas resoluções contra os textos fixos do desenho (acima) antes de irem ao ar.
- **J2.** O desenho diz que a exclusão "guarda os dados por 30 dias antes de eliminar, como prevê a LGPD". A LGPD
  não fixa esse prazo, e o prontuário tem dever de guarda próprio do médico (20 anos, Lei nº 13.787/2018).
  Excluir a conta no Med não pode apagar prontuário sem dar ao médico a saída dos dados. É regra do Med, mas o
  texto aparece no painel do Master (liga com a D4).
- **J3.** Base legal e origem da lista de médicos das campanhas da aba Comercial.
- **J4.** Papéis na LGPD: o médico é controlador do dado do paciente; o Med é operador; o BlueJus, no Master,
  trata só dado do médico e da equipe dele. Conferir se o contrato com o médico diz isso.

## 7. Contrato de dados: duas APIs (D2 decidida pelo Samuel em 07/12)

Decisão do Samuel (`decisoes-0712.md`): são **duas APIs**.

1. **O BlueJus recebe.** O Med envia os números ao BlueJus, com chave e assinatura (seção 7.1).
2. **O Med serve.** O BlueJus chama a API do Med para a **conferência diária** (confere e corrige o espelho) e
   para as **ordens do Master** (suspender, liberar site, chamado, patrocínio) (seção 7.2).

As opções B (só pull) e C (banco separado) foram descartadas. Da B ficou a conferência diária, como complemento.

Vale para as duas: contrato **versionado** (`v1` no caminho), só metadados, lista fechada de campos (seção 8),
fora da sessão do navegador (firewall próprio e sem estado, como o `finblue_api`), resposta de erro no formato
`{"erro","mensagem"}`, `Cache-Control: no-store` e limite de pedidos por chave e por IP.

### 7.0 Assinatura (igual nos dois sentidos)

Peça **nova**. Não é o token Bearer do FinBlue: aquele não tem janela de tempo nem proteção contra repetição. Aqui a
mensagem suspende conta e libera site em outro sistema. Precedente de HMAC no código:
`app/src/ServiceDesk/Service/ReferenciaAssinadaDeRecarga.php` e `app/src/Ponto/Service/SeloDaFolhaHmac.php`.

- Quatro cabeçalhos em toda chamada (fechados em 08/12, PR 19 do Med):
  - `X-Bluejus-Chave`: identificador da chave (diz qual segredo usar, permite trocar de chave sem parar);
  - `X-Bluejus-Instante`: instante do envio, em UTC, no formato `AAAA-MM-DDTHH:MM:SSZ` (sem fração, com `Z`);
  - `X-Bluejus-Mensagem`: identificador único da mensagem (UUID v4, minúsculas);
  - `X-Bluejus-Assinatura`: HMAC-SHA256, em hexadecimal minúsculo, do texto assinado abaixo.
- **Texto assinado:** cinco linhas unidas por `\n` (sem `\n` no fim), nesta ordem: o instante (igual ao cabeçalho),
  o identificador da mensagem (igual ao cabeçalho), o método em maiúsculas, o caminho com a consulta exatamente como
  foi pedido (sem decodificar nem codificar de novo; sem consulta, só o caminho) e o SHA-256 do corpo cru em
  hexadecimal minúsculo (corpo vazio: o SHA-256 da cadeia vazia).
- **Vetor de teste** (os dois lados têm um teste que confere exatamente estes valores):
  - segredo `segredo-de-teste-nao-usar-em-producao`, chave `med-1`;
  - instante `2026-12-08T12:00:00Z`, mensagem `0b7c2e9a-1f3d-4c5e-8a6b-9d0e1f2a3b4c`, `POST /api/med/v1/fatos`;
  - corpo (uma linha, bytes exatos):
    `{"versao":1,"id":"0b7c2e9a-1f3d-4c5e-8a6b-9d0e1f2a3b4c","tipo":"usuario.criado","aconteceuEm":"2026-12-08T11:59:58Z","dados":{"id":34,"conta":12,"nome":"Ana Exemplo","papel":"secretaria","situacao":"ativo"}}`
  - SHA-256 do corpo: `e82bd27d426c69950002964f1d5dd6eb460d21f5c26dcc6ab1d97860a3df5dde`;
  - assinatura: `72548a4420582526091eadfe6bea76f9460e5f433448df2776a26da970788216`.
- **Janela de tempo:** instante fora de mais ou menos 5 minutos do relógio de quem recebe é recusado (fechado em
  08/12 com o PR 19 do Med; quem envia usa o relógio do servidor em UTC).
- **Anti-repetição:** quem recebe guarda o identificador da mensagem. Identificador já visto não executa de
  novo: responde "repetido", sem regravar.
- Comparação da assinatura em tempo constante (`hash_equals`). Corpo com tamanho máximo.
- **Segredos:** um por sentido (o segredo com que o Med assina não é o mesmo com que o BlueJus assina). Ficam em
  variável de ambiente, nunca em tabela nem em log. Criar e trocar segredo em produção é ação do Samuel. Duas
  chaves podem valer ao mesmo tempo, para a troca.
- Assinatura errada, chave desconhecida, instante fora da janela: 401, com registro de segurança (sem o corpo).

### 7.1 API 1: o BlueJus recebe (Med → BlueJus)

- O Med chama o BlueJus a cada fato ("conta criada", "site publicado"); o "consumo do mês" sai como um fato por conta.
- Rota proposta: `POST /api/med/v1/fatos`, firewall `med_api`. **Um fato por mensagem** (08/12): o corpo é
  `{"versao":1,"id","tipo","aconteceuEm","dados"}`, com `id` igual ao `X-Bluejus-Mensagem` (é ele que a
  anti-repetição guarda), `aconteceuEm` no formato do instante e `dados` só com os campos da lista fechada daquele
  tipo. Cada fato é o **retrato completo** do registro naquele instante, nunca a diferença (a regra de ordem abaixo
  descarta o mais velho sem perder campo). O "consumo do mês" vai como um fato por conta.
- Respostas: 200 aceito; 200 repetido; 401 assinatura; 422 campo fora da lista (a mensagem inteira é recusada,
  seção 8); 429 limite.
- **Ordem no tempo:** fato mais velho que o já gravado para aquele registro é descartado.
- **Confirmação de ordem** também chega por aqui (`ordem.confirmada`, `ordem.recusada`).
- Fica pronta antes de o Med existir: sem chamada, o painel mostra o estado vazio.
- **Nada de dado de paciente** (auditoria de 11/12/2026): nem a entrada (`dados` de cada fato) nem a coluna
  `dados` da `MedOrdem` (texto livre hoje, `MedOrdem.php`) guardam nome, documento, contato ou qualquer dado de saúde
  de paciente. A entrada (P2) aceita só os campos da lista fechada da seção 8 e recusa o resto (422), com assinatura
  em tempo constante, janela e anti-repetição; ela não grava o `dados` da ordem. Quem grava é o P3 (ordens do Master),
  com lista fechada por tipo de ordem (seção 7.3) e teto de tamanho.

### 7.2 API 2: o Med serve (BlueJus → Med)

O BlueJus chama, assinado como na seção 7.0. O endereço da API do Med fica em variável de ambiente; enquanto estiver
vazio, a conferência não roda, as ações do painel ficam desligadas e a tela diz "O Med ainda não está conectado."
Esta seção é também o **requisito para quem construir o Med**: a API não existe hoje.

**(a) Conferência diária**

- Uma vez por dia (tarefa agendada, horário a definir), o BlueJus pede ao Med o **retrato** dos metadados: contas,
  usuários, inscrições, consumo do mês, chamados abertos, artigos, indicações. Rota proposta:
  `GET /api/bluejus/v1/retrato`, paginada.
- O retrato usa a **mesma lista fechada** da seção 8. Resposta do Med com campo proibido ou desconhecido: a
  conferência do dia é abandonada inteira, nada é gravado, e fica o registro de segurança.
- O BlueJus compara com o espelho e **corrige**: na diferença, vale o Med, que é o dono. Registro que o Med não
  tem mais sai do espelho.
- Cada correção fica registrada (qual registro e qual campo diferia), e o total do dia aparece na aba Segurança e
  auditoria ("Conferência diária: N correções").
- Serve para três coisas: fato que se perdeu no caminho, ordem cuja confirmação não chegou, e a primeira carga
  quando o Med for ligado.
- Falha da conferência (Med fora do ar) não apaga nada: o espelho fica como estava e o painel mostra a data da
  última conferência boa.

**(b) Ordens do Master**

- Cada clique do Master grava uma **ordem** (a entidade `MedComando`) e a envia ao Med. Rota proposta:
  `POST /api/bluejus/v1/ordens`. A ordem leva: identificador, tipo, conta alvo, dados mínimos, quem pediu (nome
  do Master), quando.
- O Med responde na hora: recebida, executada ou recusada (com motivo). O identificador torna a ordem
  idempotente: a mesma ordem enviada duas vezes executa uma vez.
- O **espelho só muda** quando chega a confirmação: na resposta "executada", no fato `ordem.confirmada` da
  API 1, ou na conferência diária. Até lá a linha mostra "pedido enviado, aguardando o Med".
- Estados da ordem: `pendente` → `entregue` → `confirmada` ou `recusada` (com motivo); `expirada` se o Med não
  responder num prazo a definir. Sem resposta, novas tentativas com intervalo crescente.
- **Limite de alcance da chave:** a chave do BlueJus só pode abrir, no Med, estas rotas administrativas. Ela não
  pode servir para ler prontuário, agenda ou paciente. É requisito do Med e condição para ligar a API 2.

### 7.3 API 2 em detalhe (v1, fechada em 09/12 no PR 20 do Med)

Vale tudo da seção 7.0. No Med, as rotas ficam num firewall próprio (`^/api/bluejus/`, sem sessão): a chave do
BlueJus não abre rota do painel, e a sessão do painel não abre estas rotas. Nas páginas dos médicos
(`nome.bluejus.com.br`) as rotas respondem 404.

- **Segredo do Med (só os nomes):** `BLUEJUS_ORDENS_CHAVE_ID` e `BLUEJUS_ORDENS_SEGREDO`, mais
  `BLUEJUS_ORDENS_CHAVE_ID_2` e `BLUEJUS_ORDENS_SEGREDO_2` para a troca. Vazias, a API 2 responde 401 a tudo. É um
  segredo diferente do da API 1 (`BLUEJUS_FATOS_*`).
- **Respostas comuns:** 401 (assinatura, chave ou instante), 413 (corpo acima de 64 KB), 429 (120 por minuto por
  chave, 60 por minuto por IP), erro sempre em `{"erro","mensagem"}`.
- **Anti-repetição:** o Med guarda o `X-Bluejus-Mensagem` de cada chamada. No retrato, id repetido responde
  409 `repetido`; nas ordens, devolve o resultado guardado (abaixo).

**Retrato:** `GET /api/bluejus/v1/retrato?secao=<secao>&depois=<id>&limite=<n>`

- `secao`: `contas`, `usuarios`, `inscricoes`, `consumo`, `chamados`, `artigos`, `indicacoes`. Seção desconhecida:
  422. `chamados`, `artigos` e `indicacoes` trazem `chamado.atualizado`, `artigo.atualizado` e
  `indicacao.atualizada` (PR 21 do Med); `consumo` traz um `consumo.do_mes` por conta não eliminada, com o mês
  corrente (10/12, M3 do Med); `inscricoes` responde `itens: []` até o PR do Med que fechar as chaves dela.
- Cursor opaco, crescente: `depois` é o `proximo` devolvido pela página anterior (0 ou ausente no começo), nunca o
  `id` de um item. Em `usuarios` o cursor anda pelo vínculo do usuário com a conta (quem está em duas contas aparece
  duas vezes, com o mesmo `id`), então o `id` do último item não serve de cursor. `limite` padrão 200, máximo 500.
- Resposta 200: `{"versao":1,"secao","itens":[{"tipo","dados"}],"proximo"}`. `tipo` e `dados` são os mesmos dos
  fatos da API 1 (`conta.atualizada` e `usuario.atualizado`, com as chaves desta seção 8); `proximo` é o `depois` da
  próxima página, ou `null` na última.
- O caminho assinado é o pedido cru, com a consulta (seção 7.0).

**Ordens:** `POST /api/bluejus/v1/ordens`

- Corpo: `{"versao":1,"id","tipo","conta","dados","pedidaPor","pedidaEm"}`. `id` igual ao `X-Bluejus-Mensagem`;
  `conta` é o id da conta no Med (inteiro, ou `null` para ordem de todas as contas); `pedidaPor` é o nome do Master
  (até 120 caracteres); `pedidaEm` no formato do instante.
- O Med executa na hora. Resposta 200: `{"resultado":"executada"}` ou
  `{"resultado":"recusada","motivo":"<codigo>"}`. A mesma ordem de novo devolve o resultado guardado, com
  `"repetido":true`, sem executar outra vez. O mesmo `id` com outro corpo: 422 `id_com_outro_corpo`.
- Corpo fora do formato, tipo desconhecido ou campo fora da lista em `dados`: 422, nada é executado.
- O resultado também volta pela API 1 (`ordem.confirmada` ou `ordem.recusada`).

| tipo | `dados` | regra no Med |
|---|---|---|
| `conta.suspender` | `{"motivo"}` (código curto) | a conta fica `suspensa`; ninguém entra |
| `conta.reativar` | `{}` | só de `suspensa` para `ativa`; em quarentena, recusada `em_quarentena` |
| `conta.definir_limite` | `{"usuarios"}` (1 a 50) | abaixo dos acessos ativos, recusada `abaixo_do_uso` |
| `site.reter` | `{"motivo"}` (código curto) | site `retido`, motivo `master` em `motivosDoSite` |
| `site.liberar` | `{}` | tira a retenção do Master; a trava do registro profissional continua |
| `aviso.publicar` | `{"titulo","texto","expiraEm"}` | aviso no painel do Med (`titulo` até 80, `texto` até 500, `expiraEm` instante ou `null`); `conta` `null` = todas |
| `conta.excluir` | `{}` | inicia a quarentena de 365 dias contados da decisão (seção 6 do Med); pedido de exclusão já aberto é adotado, sem segundo pedido nem prazo novo |
| `chamado.responder` | `{"chamado","texto"}` (`texto` até 2000) | guarda a resposta no Med (não volta ao BlueJus); `em_analise` vira `respondido` |
| `chamado.orcar` | `{"chamado","minutos","valorDaHoraCentavos"}` | só ajuste personalizado não concluído (senão recusada `tipo_sem_orcamento`); orçamento novo substitui o anterior; situação `orcamento_enviado` |
| `chamado.concluir` | `{"chamado"}` | situação `concluido` |
| `artigo.liberar` | `{"artigo"}` | artigo `publicado` |
| `artigo.bloquear` | `{"artigo","motivo"}` (código curto) | artigo `bloqueado` com o motivo |
| `patrocinio.publicar` | `{"id","patrocinador","segmento","peca","inicio","fim","ufs"}` | `conta` `null`; cria ou atualiza pelo `id` do BlueJus e põe no ar (`patrocinador` até 80, `segmento` até 60, `peca` até 160, `fim` e `ufs` podem ser `null`) |
| `patrocinio.pausar` | `{"id"}` | tira do ar; id desconhecido, recusada `nao_encontrado` |
| `recompensa.conceder` | `{"recompensa"}` (`destaque_na_vitrine`, `fila_prioritaria`, `identidade_visual_revisada`) | grava a recompensa da conta; repetida não duplica |

Conta `eliminada` (09/12, PR 22.4a do Med): a linha da conta fica como lápide (nome "Conta eliminada", endereço
reservado, sem dado) e toda ordem para ela é recusada com motivo `conta_eliminada`.

Chamado ou artigo inexistente, ou de outra conta que não a da ordem: recusada `nao_encontrado`.

Os outros tipos de ordem respondem `recusada` com `nao_suportada` até o PR do Med que os executar.

### O que vale nos dois contratos

- **O espelho não é a verdade.** Ação do Master = ordem; o estado só muda com a confirmação do Med.
- **Idempotência.** A mesma mensagem recebida duas vezes produz um resultado só.
- **Recusa inteira.** Mensagem com campo fora da lista é recusada por inteiro e registrada, nunca "aceita sem o
  campo" (seção 8). Vale para o que o Med envia e para o que o Med responde.
- **Nenhum sistema entra no banco do outro.**

### Mensagens (nomes dos tipos ainda em rascunho, a fechar nos PRs 4 e 5)

Os cabeçalhos, o corpo e as chaves de `conta.*` e `usuario.*` já estão fechados (seções 7.0, 7.1 e 8). Os demais
tipos podem mudar de nome até o PR que os enviar.


Fatos, Med → BlueJus (API 1): `conta.criada`, `conta.atualizada` (situação, questionário, site, modalidade,
agenda), `usuario.criado`, `usuario.atualizado` (nome, papel, situação; 08/12),
`usuario.removido`, `inscricao.atualizada` (CRM, RQE),
`consumo.do_mes` (atendimentos, documentos, armazenamento, usuários), `site.visitas_do_dia`, `chamado.aberto`,
`chamado.atualizado`, `orcamento.respondido`, `artigo.enviado`,
`artigo.atualizado`, `indicacao.criada`, `indicacao.atualizada`, `ordem.confirmada`, `ordem.recusada`.

Saíram da lista (10/12): `conta.excluida`, porque a exclusão já chega em `conta.atualizada` (`situacaoDaConta`
`excluida_em_quarentena` e `eliminada`); e `site.desempenho_do_dia`, porque o Med ainda não mede disponibilidade,
tempo de abertura nem erros do site. Ele volta, com as chaves, no PR do Med que criar essa medida.

Ordens, BlueJus → Med (API 2): `conta.suspender`, `conta.reativar`, `conta.excluir`, `conta.criar` (D6),
`conta.definir_limite`, `site.liberar`, `site.reter`, `inscricao.conferida`, `chamado.responder`,
`chamado.orcar`, `chamado.concluir`, `artigo.liberar`, `artigo.bloquear`, `patrocinio.publicar`,
`patrocinio.pausar`, `aviso.publicar`, `configuracao.definir`, `recompensa.conceder`. As de patrocínio, aviso,
configuração e recompensa levam ao Med o que o Master cadastrou no BlueJus (D7).

## 8. Campos aceitos e campos proibidos

A entrada é uma **lista fechada**: só passa o que está na lista de aceitos de cada mensagem. A lista de
proibidos abaixo existe para o teste e para a revisão: qualquer campo com estes nomes ou sentidos derruba a
mensagem inteira, com registro de segurança.

### Aceitos (o que as 17 abas precisam)

- **Conta:** identificador no Med, nome do médico, especialidade, cidade e UF, modalidade (presencial,
  telemedicina, as duas), agenda (aberta, fechada), endereço do site, situação do site (publicado, retido, fora do
  ar) e motivos, situação da conta, questionário (0 a 100), criada em, último acesso (só a data).
- **Usuário:** identificador, conta, nome, papel (titular, secretária), situação.
- **Inscrição:** UF e número do CRM, principal ou secundária, situação no conselho; RQE e especialidade.
- **Consumo (por conta, por mês):** quantidade de atendimentos, quantidade de documentos, armazenamento usado e
  limite, quantidade de usuários e limite.
- **Site (por conta, por dia):** disponibilidade, tempo de abertura, quantidade de erros, visitas, contatos
  gerados, origem agregada (ex.: "Instagram", "busca"). Disponibilidade, tempo e erros só quando o Med medir (10/12).
- **Chamado:** identificador, conta, tipo, assunto (curto), abertura, situação, horas, valor da hora, aprovado.
- **Artigo:** identificador, conta, título, autor, data, resultado da conferência e motivo curto, situação.
- **Indicação:** quem indicou (conta), nome do indicado, data, situação.

### Chaves dos `dados` na API 1 (v1, fechadas em 08/12 no PR 19 do Med)

Cada fato leva **todas** as chaves do seu tipo (retrato completo); o que o Med ainda não tem vai como `null`. Chave a
mais ou a menos recusa a mensagem inteira (422).

- `conta.criada`, `conta.atualizada`: `id` (inteiro), `nomeDoMedico`, `especialidade` (texto ou `null`), `cidade` e
  `uf` (`null` até o Med guardar), `modalidade` (`presencial`, `telemedicina`, `as_duas` ou `null`), `agenda`
  (`aberta`, `fechada` ou `null`), `enderecoDoSite` (`nome.bluejus.com.br` ou `null`), `situacaoDoSite` (`publicado`,
  `retido`, `fora_do_ar`), `motivosDoSite` (lista de códigos curtos, pode ser vazia), `situacaoDaConta` (`em_teste`,
  `ativa`, `suspensa`, `excluida_em_quarentena` ou `eliminada`; 09/12, PR 22.4a do Med),
  `questionario` (0 a 100 ou `null`), `criadaEm` (`AAAA-MM-DD`), `ultimoAcesso` (`AAAA-MM-DD` ou `null`).
- `usuario.criado`, `usuario.atualizado`, `usuario.removido`: `id` (inteiro, o usuário no Med), `conta` (inteiro),
  `nome`, `papel` (`titular`, `secretaria`), `situacao` (`ativo`, `inativo`, `removido`). Nunca o e-mail (L2).
- `ordem.confirmada`, `ordem.recusada` (09/12, PR 20 do Med): `ordem` (o `id` da ordem), `tipo` (o tipo da ordem),
  `conta` (inteiro ou `null`), `motivo` (código curto, `null` na confirmada).
- `chamado.aberto`, `chamado.atualizado` (09/12, PR 21 do Med): `id`, `conta`, `tipo` (`duvida`, `problema`,
  `ajuste_personalizado`), `assunto` (até 120), `abertoEm` (instante), `situacao` (`em_analise`, `respondido`,
  `aguardando_orcamento`, `orcamento_enviado`, `concluido`), `minutos` e `valorDaHoraCentavos` (inteiros ou `null`, do
  orçamento), `aprovadoEm` (instante ou `null`). Nunca o texto do chamado nem a resposta.
- `orcamento.respondido`: `chamado` (inteiro), `aceito` (verdadeiro ou falso), `respondidoEm` (instante).
- `artigo.enviado`, `artigo.atualizado`: `id`, `conta`, `titulo` (até 160), `autor` (até 120), `data`
  (`AAAA-MM-DD`), `resultadoDaConferencia` (código ou `null`), `motivo` (código ou `null`), `situacao` (`rascunho`,
  `em_conferencia`, `publicado`, `bloqueado`). Nunca o texto do artigo.
- `indicacao.criada`, `indicacao.atualizada`: `id`, `conta` (quem indicou), `nomeDoIndicado` (até 120), `data`
  (`AAAA-MM-DD`), `situacao` (`convite_enviado`, `conta_criada`). Nunca o e-mail do convite.
- `consumo.do_mes` (10/12, M3 do Med, um fato por conta e mês; o comando diário manda o mês de ontem, então no dia 1
  chega o mês anterior fechado): `conta` (inteiro), `mes` (`AAAA-MM`), `atendimentos` (atendimentos com data no
  mês), `documentos` (documentos não excluídos, relatórios emitidos e ASO não excluídos do mês),
  `armazenamentoUsadoBytes`, `armazenamentoLimiteBytes` (`null`: o Med não tem limite de armazenamento), `usuarios`
  (acessos ativos no momento do envio, sem histórico) e `limiteDeUsuarios`. Contagens aceitam 0. **O armazenamento
  não conta os PDFs gerados** (o Med não guarda o tamanho deles): o número é menor que o real, e a tela deve
  mostrá-lo como aproximado. Conta eliminada não recebe mais fato de consumo nem de visitas.
- `site.visitas_do_dia` (10/12, M3 do Med, um fato por conta, dia e origem; dia sem visita não gera fato): `conta`,
  `dia` (`AAAA-MM-DD`, dia de Maceió), `origem` (`site`, `instagram`, `whatsapp`, `google`, `facebook`, `outro`; a
  tela traduz `google` para "busca"), `visitas`, `contatos`. Sem nada do visitante.
- Os outros tipos (`inscricao.atualizada`) ganham as chaves no PR do Med que os enviar, registradas aqui.

### Proibidos (nunca entram, em nenhuma das duas APIs)

1. **Paciente:** nome, CPF, documento, data de nascimento, telefone, e-mail, endereço, convênio, foto, qualquer
   identificador de paciente, mesmo embaralhado.
2. **Clínico:** prontuário, anamnese, queixa, exame físico, hipótese, diagnóstico, CID, conduta, evolução,
   prescrição, receita, atestado, laudo, exame, imagem ou arquivo clínico, anotação de consulta, restrição de
   exame ocupacional.
3. **Agenda individual:** data e hora de consulta ligada a pessoa, motivo da consulta, observação do agendamento,
   mensagem do paciente pelo site.
4. **Telemedicina:** link ou código de sala, gravação, termo de consentimento com identificação (só a quantidade
   de aceites, se um dia for preciso).
5. **Financeiro do consultório:** receita e despesa do médico, valor de consulta por paciente, recibo, cobrança,
   chave Pix, dado bancário.
6. **Acesso:** senha, resumo de senha, segredo de segunda etapa, token de sessão.
7. **Visitante do site:** IP, identificador de navegador, termo pesquisado, página de sintoma visitada, qualquer
   sinal de condição de saúde.
8. **Corpo de texto:** corpo de chamado, corpo de artigo, anexos, texto livre sem limite de tamanho.
9. **Documento por tipo:** quantidade de receitas, de atestados ou de laudos separada por tipo, por dia ou por
   diagnóstico (ver L3).

Testes obrigatórios do PR de entrada: uma mensagem válida com um campo proibido a mais é recusada inteira; campo
desconhecido é recusado; a recusa fica na auditoria sem gravar o valor do campo.

## 9. Entidades e campos propostos

D1 decidida: **tabelas novas no banco do BlueJus, só metadados**. O que segue é a proposta de quais tabelas; a
lista de cada migration passa pelo Samuel no PR dela (tabela é decisão técnica dele). Domínio novo no código (nome
a fechar: `app/src/MasterMed/`), tabelas com prefixo `med_`, **sem `tenant_id`** (é dado de plataforma, como as
entidades do Master), e uma coluna `produto` onde couber, para o dia em que houver um terceiro produto.

| Entidade | Para quê | Campos principais |
|---|---|---|
| `MedConta` | espelho da conta | idNoMed (único), nomeDoMedico, especialidade, cidade, uf, modalidade, agenda, enderecoDoSite, situacaoDoSite, motivosDaRetencao, situacao, questionario, criadaEm, ultimoAcessoEm, limiteDeArmazenamento, limiteDeUsuarios, instanteDoUltimoFato |
| `MedUsuario` | espelho de usuário | idNoMed, conta, nome, papel, situacao |
| `MedInscricao` | CRM e RQE | conta, uf, numero, tipo (principal, secundária), situacaoNoConselho, rqe, especialidade, conferidaEm, conferidaPor |
| `MedConsumoDoMes` | indicadores I5 a I7 e aba 4 | conta, mes, atendimentos, documentos, armazenamentoUsado (aproximado), usuarios |
| `MedSiteDoDia` | abas 6 e 14 | conta, dia, origem, visitas, contatos (disponibilidade, tempoDeAbertura e erros só quando o Med medir) |
| `MedChamado` | aba 11 | idNoMed, conta, tipo, assunto, abertoEm, situacao, minutos, valorDaHoraCentavos, aprovadoEm, ultimaOrdem (o Med manda minutos e não manda a conclusão: não há `concluidoEm`) |
| `MedArtigo` | aba 15 | idNoMed, conta, titulo, autor, data, resultadoDaConferencia, motivo, situacao (rascunho, em_conferencia, publicado, bloqueado), ultimaOrdem (liga o pedido do Master), instanteDoUltimoFato |
| `MedIndicacao` | aba 10 | idNoMed, contaQueIndicou, nomeDoIndicado, data, situacao (sem coluna `premio`: o prêmio vem da situação) |
| `MedPatrocinio` | aba 17, I8, A5 | patrocinador, segmento, peca, inicio, fim, ufs (nulo = todas), valorMensalCentavos, noAr, ultimaOrdem, criadoPor, criadoPorNome (cadastro do BlueJus, não espelho) |
| `MedCampanha` | aba 9 | nome, publico, envioEm, enviados, abertura, situacao |
| `MedAviso` | aba 13 | titulo, texto, expiraEm, publicadoEm (quando o Med CONFIRMOU), ultimaOrdem, criadoEm, criadoPor, criadoPorNome (cadastro do BlueJus, não espelho; sem `alvo`: hoje só "Todas as contas") |
| `MedRecompensaConcedida` | aba 10 (prêmio) | conta, recompensa (catálogo fixo no código: `RecompensaDoMed`), concedidaEm, pedidos, confirmadaEm, ultimaOrdem; único (conta, recompensa) |
| `MedConfiguracao` | aba 8 | dominio, modelo, armazenamentoPadrao, usuariosPorConta, agendaPadrao, exigeQuestionario, exigeConferenciaDeCrm |
| `MedCustoDaConta` | aba 5 | conta, mes, valor (lançado pelo Master, regra 5; avaliar no PR 7 se basta o `LancamentoDeCusto` com categoria Med, sem tabela nova) |
| `MedFatoRecebido` | anti-repetição e trilha da API 1 | idDaMensagem (único), tipo, versao, aconteceuEm, recebidoEm, resultado (aceito, recusado, repetido), motivo |
| `MedComando` | ordens do Master (API 2) | id, tipo, contaAlvo, dados, pedidoPor, pedidoEm, estado, tentativas, respondidoEm, motivoDaRecusa |
| `MedIntegracao` | estado da ligação | idDaChave, estado, ultimoFatoEm, ultimaConferenciaEm, correcoesDaUltimaConferencia (os segredos e o endereço do Med ficam em variável de ambiente, não na tabela) |

Valores em dinheiro em centavos (inteiro). Armazenamento em bytes. Situações como enum PHP.

Sobre a ordem: `MedConta`, `MedUsuario`, `MedInscricao`, `MedConsumoDoMes`, `MedFatoRecebido`, `MedComando` e
`MedIntegracao` bastam para a entrada e para as abas 1 a 4 e 16. As demais entram com a aba de cada uma, **uma
migration por vez** entre os PRs abertos.

### Papel e acesso (M3.1, PR próprio)

- Perfil fixo "Master do Sistema MED BlueJus" no grupo "MASTERS DA PLATAFORMA" da tela Perfis (desenho 05 VS
  03.11.26): "Mesmos poderes, aplicados ao Med BlueJus: contas dos médicos, sites publicados, chamados e
  patrocínio. Abre a central do Med."
- Papel próprio, de menor privilégio: quem é só Master Med entra em `/master/med` e em mais nada do `/master`.
  O Master do BlueJus entra nos dois.
- Risco ALTO (identidade): spec própria ou seção nova em `perfis-1.2-masters.md`, com revisão e re-revisão.
  Ler `docs/AUTORIZACAO.md` antes.

### Auditoria

- Toda ação do Master Med grava: quando, quem, ação, conta, detalhe (ex.: "2 GB → 5 GB"). É a aba 7.
- O pedido e a resposta do Med são dois registros ("Suspensão pedida", "Suspensão confirmada pelo Med").
- Ações do protótipo que precisam aparecer: conta criada, suspensa, reativada, excluída; limite de
  armazenamento; orçamento enviado; chamado concluído; patrocínio cadastrado, ativado, pausado; artigo liberado,
  bloqueado; CRM conferido; simulação de painel; dados da conta exportados; configurações globais; campanha
  criada; aviso criado. Mais as do contrato: mensagem recusada por campo proibido, assinatura inválida.

## 10. O que reaproveitar do BlueJus

Reaproveitar é **o padrão e, onde der, o componente**. Nenhuma tela existente do Master muda ou sai.

Conferido no código em 07/12/2026. Não existe nada de Med nem de CRM médico em `app/src`, `app/templates` ou
`docs/specs`; `perfis-1.2-masters.md` não cita "Masters da plataforma" nem "prods".

| De onde | O que existe | Como serve ao Master Med |
|---|---|---|
| `app/src/Integracao` (FinBlue) | API fora da sessão: firewall próprio `finblue_api` (`^/api/finblue/`, `stateless`) antes do `main` em `security.yaml`; token Bearer com resumo SHA-256 (`TokenDoFinblue`, `AutenticacaoDoFinblue`, `hash_equals`); erro `{"erro","mensagem"}`, `Cache-Control: no-store`; limites de pedidos em `integracao_finblue.yaml`; contrato versionado escrito em `configuracoes-m8-secoes-e-finblue.md` §4.1; histórico pelo `audit_log`, sem tabela de evento | modelo da casca da API do Med: firewall `med_api` próprio, formato de erro, limites, contrato na spec. **Não** dá a assinatura HMAC nem a proteção contra repetição: são novas |
| `app/src/Master` (painel) | controllers com `#[IsGranted('ROLE_SUPER_ADMIN')]` na classe; não há voter nem `ROLE_MASTER`; seções externas por `<div data-sec-externa>` com `include ... ignore missing` em `master/painel.html.twig` e evento `mp:secao` (`public/js/master/painel.js`) | o Master Med precisa de **papel próprio** (`ROLE_MASTER_MED`, frente 33), porque `ROLE_SUPER_ADMIN` abre tudo. A navegação por seções e o `#sec=` são o mesmo padrão; o visual vem do desenho 21, não do painel atual |
| `RegraDosMasters`, `MastersDoSistemaController`, `perfis-1.2-masters.md` | promover e remover Master, primário e secundários, auditoria de troca de papel com conta nula | base do PR 1: quem promove o Master Med e como a troca é auditada |
| Revisão de OAB (`RevisaoOabDoMasterController`, `Auth/Entity/InscricaoOab`, `StatusOab`, `TipoInscricaoOab`, `oab-revisao-por-inscricao.md`) | lista por inscrição, filtros (Pendentes, Divergentes, Não verificadas, Confirmadas, Todas), ações confirmar, reverter, reverificar; principal e suplementar | modelo direto da Revisão de CRM: principal e secundária, estados, filtros. Diferença: RQE por especialidade, e a conferência vira ordem ao Med. A entidade é nova (`MedInscricao`), não a `InscricaoOab` |
| `app/src/ServiceDesk` | `ChamadoDeSuporte`, `HistoricoDoChamado`, estados aberto, andamento, resolvido, fechado; saldo e preço; chaves de cobrança em `configuracao_global` | padrão de tela e de histórico. **Não há orçamento** (horas × valor da hora): é novo. O chamado do Med é espelho, não `ChamadoDeSuporte` (que é por escritório) |
| `app/src/Recompensa` + `RecompensasDoMasterController` | programa, condição, lançamento, caixa | padrão de catálogo e condição. O prêmio do Med não é dinheiro, então caixa e lançamento não se aplicam |
| `app/src/Indicacao` + `IndicacoesDoMasterController` | indicação, código, configuração, pausa, alerta | padrão da lista e das situações. A indicação do Med nasce no Med e chega como fato |
| `app/src/Comercial` (`CampanhaDeEmail`, `ContatoComercial`, `EnvioDeEmail`, `FatoDeConsentimento`, controllers `*DoMaster`) | campanhas, base de contatos, descadastro, relatório, consentimento | candidato a reuso real: o disparo é do BlueJus. Avaliar no PR 9 se a campanha do Med é uma campanha do Comercial com público "Med" em vez de tabela nova (menos tabela nova). Cota de e-mail da Hostinger vale aqui |
| `app/src/Blog` + `ArtigosDoBlogMasterController` | artigos dos blogs do BlueJus | só o padrão de lista e situação. O artigo do médico mora no Med; o BlueJus recebe o resumo |
| `app/src/Metricas` (`MetricaDia`) e `Legal/Entity/ConsentimentoCookies` | métrica diária global sem dado pessoal; consentimento de cookies | modelo de `MedSiteDoDia` (agregado por dia, sem pessoa). O consentimento do visitante do site do médico é do Med |
| `CentralDeNotificacoesController`, `master-central-de-notificacoes.md` | central que lê mensagens de várias origens | padrão de lista. O aviso do Med é ordem de saída, não mensagem recebida |
| `Master/Entity/MetricaDiariaDoSistema`, `EventoDeDesempenho`, `IncidenteDeDesempenho` | foto diária por métrica; telemetria sem IP; incidente | modelo de tabela global sem conta para consumo e desempenho; gráfico "Crescimento" |
| `Master/Entity/LancamentoDeCusto` (`master-custos.md`) | custo mensal em centavos, mês `AAAA-MM` | resposta provável ao "custo estimado" da aba Financeiro: lançamento manual com categoria Med |
| `Master/Entity/ConfiguracaoGlobal`, `CatalogoDeConfiguracoes` | linha única com padrões, auditável | modelo de `MedConfiguracao`; ou chaves `med.*` na própria `configuracao_global` (menos tabela nova) |
| `Shared/Audit/EscopoDeAuditoriaDePlataforma`, `Shared/Contract/Auditavel`, `audit_log` | `executar()` grava como "Plataforma (sem conta)" | toda ação do Master Med roda em `executar()`. A aba Auditoria lê o `audit_log` filtrado pelas entidades `Med*`, como o histórico do FinBlue, sem tabela nova |
| `app/src/Produto` (`Enum/Produto`, `CatalogoDeProdutos`, `Contratacao`) | produtos contratados por escritório (completo, voto, expediente, ia, ponto, cálculo, kanban, assinatura, cobranças) | **não serve**: é produto dentro do BlueJus, por escritório. O Med é outro sistema. Não acrescentar "med" a esse enum |
| Scheduler (tarefas agendadas, v2.14.0) | cadeias no worker | conferência diária (seção 7.2), reenvio e expiração de ordem |

## 11. Divisão em PRs

A API 2 só pode ser testada de ponta a ponta quando o Med existir; até lá os PRs 5 e 5b vão com testes contra um
Med simulado (cliente HTTP de teste) e sem endereço configurado em produção.

Cada PR é pequeno, com `mudancas/`, revisão antes de abrir e, onde houver migration, uma por vez.

| PR | Entrega | Risco | Depende de |
|---|---|---|---|
| 1 | Perfil fixo "Master do Sistema MED BlueJus" e grupo "Masters da plataforma" na tela Perfis (M3.1) | ALTO | nada |
| 2 | Casca do `/master/med`: cabeçalho, aviso de metadados, 17 abas com estado vazio, 8 indicadores em zero, "Nada pendente." (M3.2) | ALTO (acesso) | PR 1 |
| 3 | Modelo de dados mínimo e migration: conta, usuário, inscrição, consumo, fato recebido, ordem, integração (M3.4) | MÉDIO | PR 2 (D1 decidida) |
| 4 | API 1, o BlueJus recebe: assinatura HMAC com janela e anti-repetição, lista fechada e recusa de campo proibido; testes da seção 8 (M3.5) | ALTO | PR 3 (D2 decidida) |
| 5 | API 2, ordens do Master: fila, envio assinado ao Med, estados, confirmação e recusa, "aguardando o Med" na tela | ALTO | PR 4 |
| 5b | API 2, conferência diária: tarefa agendada, retrato do Med, correção do espelho, registro das correções | ALTO | PR 5 |
| 6 | Abas com dado real, grupo 1: Visão geral (indicadores e alertas A1 a A4), Contas, Usuários e CRMs, Revisão de CRM (M3.6) | MÉDIO | PRs 4 e 5 |
| 7 | Grupo 2: Planos, Financeiro, Desempenho, Métricas, Auditoria, Configurações globais (M3.7) | MÉDIO | PR 6 |
| 8 | Grupo 3: Chamados e orçamentos, Patrocínio (com o alerta A5), Recompensas, Indicações (M3.8) | MÉDIO | PR 6 |
| 9 | Grupo 4: Comercial e e-mails, Central de Notificações, Artigos e conteúdo (M3.9) | MÉDIO | PR 6 |
| 10 | Relatório para impressão, Exportar CSV e exportação dos metadados da conta | BAIXO | PR 6 |

Os PRs 6 a 9 seguem a skill `desenho-fiel` (inventário item a item do desenho 21, valores do CSS do desenho,
conferência ✓/✗). O protótipo usa `prompt()` e `alert()` do navegador para os formulários: o desenho é omisso
sobre a janela, então vale a convenção das janelas do desenho 05 (Perfis 1.2).

## 12. Divergências e perguntas

Além das decisões da seção 2. Nenhum item está aberto.

1. **Indicador "Sites publicados"**: decidido pelo Coordenador em 07/12: conta o site que o Med informa como
   publicado (nota do I2).
2. **Frase do alerta A1**: decidido pelo Coordenador em 07/12: muda conforme a trava (nota da seção 6).
3. **Retenção**: decidida, 365 dias e sem a frase "como prevê a LGPD" (D4). É desvio do texto do desenho 21,
   que diz 30 dias. Segue para os advogados (J2).
4. **Custo estimado**: decidido pelo Coordenador em 07/12: lançamento manual pelo Master (regra 5).
5. **Menu do protótipo**: decidido na frente 33 (07/12): a entrada do painel é o item "MASTER MED" no menu de
   cima, como no desenho 21 (último item, só para o Master do BlueJus e o Master Med), e entra no PR 2.
6. **Nome no cabeçalho** ("FARLEI ASSIS DA ROCHA · MASTER · MED BLUEJUS") é dado de exemplo: sai o nome de quem
   está logado.
7. **Domínio dos sites**: **substituído em 08/12 pelo Samuel** (seção de decisões): o site de cada médico fica
   em `nome.bluejus.com.br`, e a plataforma em `med.bluejus.com.br`. O valor padrão de "Domínio dos sites" nas
   Configurações globais passa a `bluejus.com.br`. O desenho 21 (linhas 217 e 448 do protótipo, "Cada conta publica
   em nome.med.bluejus.com.br") ficou desatualizado nesse ponto, e o `med.html` do modelo da Dra. Geovanna, que fala
   em `nome.bluejus.com.br`, está certo. Histórico: em 07/12 valia `nome.med.bluejus.com.br`, pelo desenho 21. O
   valor continua editável nas Configurações globais. Criar o DNS é ação do Samuel.
8. **Recompensas**: decidido pelo Coordenador em 07/12: concessão automática ao atingir o critério, com
   registro na auditoria; o Med aplica (regra 12 da seção 4).

## 13. Testes esperados (por PR)

- PR 1 e 2: quem é só Master Med abre `/master/med` e recebe recusa em qualquer outra rota de `/master`; Master
  do BlueJus abre os dois; usuário comum, primário e não logado recebem recusa; as 17 abas existem na ordem do
  desenho; nenhum dado de demonstração na página.
- PR 4: assinatura certa aceita; errada, vencida ou repetida recusa; campo proibido ou desconhecido recusa a
  mensagem inteira e registra; fato mais velho não sobrescreve; a mesma mensagem duas vezes grava uma vez.
- PR 5: clique gera ordem pendente e auditoria; confirmação muda o espelho; recusa mostra o motivo e não muda;
  ordem duplicada não executa duas vezes; a chamada ao Med sai assinada; sem endereço configurado nada é enviado.
- PR 5b: campo proibido na resposta do Med abandona a conferência sem gravar; diferença é corrigida a favor do
  Med e registrada; Med fora do ar não apaga o espelho; sem endereço configurado a tarefa não roda.
- PRs 6 a 9: cada indicador e cada alerta com um caso que liga e um que desliga; A5 nos limites dos 15 dias
  (14, 15, 16) e sem data de fim; arranjo conferido por filho direto, como manda o `CLAUDE.md`.
