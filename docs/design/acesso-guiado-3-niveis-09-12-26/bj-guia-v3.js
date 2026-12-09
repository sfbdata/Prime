/* BlueJus · Acesso guiado: balões que apresentam o sistema e um treinamento guiado.
   Duas trilhas: "base", onde fica cada ferramenta, e "av", uma simulação de atendimento
   do começo ao fim, com cliente fictícia. Abre pelo menu do perfil, em Acesso guiado,
   e também em Configurações. Preferências e progresso em 'bj-guia-v1'. */
(function () {
  if (window.BJGuia) return;
  const K = 'bj-guia-v1', AZ = '#0a6fa0', VD = '#1d7a5f', FS = [14.5, 16.5, 19];
  const vazia = () => ({ fim: false, passo: 0, vezes: 0 });
  function ler() {
    let p = {}; try { p = JSON.parse(localStorage.getItem(K)) || {}; } catch (e) {}
    const base = Object.assign(vazia(), p.base || (p.fim || p.passo ? { fim: !!p.fim, passo: p.passo || 0 } : {}));
    return { nao: !!p.nao, fonte: [0, 1, 2].includes(p.fonte) ? p.fonte : 0, trat: p.trat || '',
      base: base, av: Object.assign(vazia(), p.av || {}), pro: p.pro || {}, sessao: p.sessao || null, fim: base.fim };
  }
  const gravar = p => { try { localStorage.setItem(K, JSON.stringify(p)); } catch (e) {} };
  const salvar = patch => { const p = ler(); gravar(Object.assign(p, patch)); };
  const salvarTrilha = (t, patch) => { const p = ler(); p[t] = Object.assign(p[t], patch); gravar(p); };

  /* quem está usando: primeiro nome e tratamento escolhido na abertura do treinamento */
  function pessoa() {
    let us = {};
    try { us = (window.BJContas && window.BJContas.usuario && window.BJContas.usuario()) || {}; } catch (e) {}
    const nome = String(us.nome || 'Farlei Assis da Rocha').trim();
    const primeiro = (nome.split(/\s+/)[0] || '').replace(/^./, c => c.toUpperCase());
    const t = ler().trat || (/a$/i.test(primeiro) ? 'Dra.' : 'Dr.');
    const trat = t === 'nome' ? '' : t;
    return { nome: primeiro, trat: trat, chamada: (trat ? trat + ' ' : '') + primeiro,
      pronto: t === 'Dra.' ? 'pronta' : t === 'Dr.' ? 'pronto' : '', vindo: t === 'Dra.' ? 'bem-vinda' : t === 'Dr.' ? 'bem-vindo' : 'boas-vindas' };
  }

  const vis = e => { if (!e) return null; const r = e.getBoundingClientRect(); return r.width > 4 && r.height > 4 && getComputedStyle(e).visibility !== 'hidden' ? e : null; };
  const q = s => { for (const e of document.querySelectorAll(s)) if (vis(e)) return e; return null; };
  const nz = x => (x || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
  const nav = t => () => { for (const a of document.querySelectorAll('nav a')) if (nz(a.textContent) === nz(t) && vis(a)) return a; return null; };
  const txt = (sel, t) => () => { for (const e of document.querySelectorAll(sel)) if (nz(e.textContent).indexOf(nz(t)) === 0 && vis(e)) return e; return null; };
  const hd = () => document.querySelector('header');
  const perfilBt = () => q('#bjtr-av') || (hd() && vis(hd().lastElementChild));

  /* telas do protótipo, para o treinamento levar a pessoa até cada uma */
  const T = {
    painel: '01 - Dashboard - VS 29.10.26.dc.html', pasta: '02 - EXPEDIENTES - VS 31.10.26.dc.html',
    lista: '03 - EXPEDIENTE - VS 30.10.26.dc.html', metas: '04 - Minhas Metas - VS 29.10.26.dc.html',
    externo: '06 - Trabalho Externo -25.10.26.dc.html', peticionar: '07 - Peticionar 1.0.dc.html',
    agenda: '09 - Agenda - VS 18.10.26.dc.html', push: '11 - Push Processual - VS 25.10.26.dc.html',
    desk: '12 - Service Desk - VS 25.10.26.dc.html', escritorio: '13 - Meu Escritorio - VS 28.10.26.dc.html',
    calculo: '14 - Calculo - VS 30.10.26.dc.html', demandas: '15 - Demandas - VS 30.10.26.dc.html',
    ponto: '16 - Ponto Eletronico - VS 08.11.26.dc.html', assinatura: '17 - Assinatura - VS 08.11.26.dc.html'
  };

  /* ---- trilha base: onde fica cada ferramenta ---- */
  const PASSOS = [
    [null, () => pessoa().chamada + ', ' + pessoa().vindo + ' ao BlueJus',
      () => 'Em poucos passos eu mostro onde fica cada ferramenta. Use Próximo para avançar e Anterior para rever. Dá para parar quando quiser: o guia fica guardado no seu perfil, em Acesso guiado.'],
    [() => q('[data-mn-btn],[aria-label="Menu do sistema"],header .bi-list'), 'Menu do sistema', 'As três linhas abrem o menu completo, com todos os módulos e a área de administração do escritório.'],
    [nav('Expediente'), 'Expediente', 'A lista de pastas do escritório. Aqui você busca, filtra, abre e cria pastas. É o ponto de partida do dia a dia.'],
    [txt('button,a', 'Nova Pasta'), 'Nova pasta', 'Cria uma pasta para o cliente. A pasta recebe um número, o NUP, e reúne processos, documentos, prazos e o financeiro básico.'],
    [() => q('input[placeholder*="pasta" i]'), 'Busca de pastas', 'Digite o número, o cliente ou a parte para localizar uma pasta sem percorrer a lista.'],
    [txt('button', 'Lixeira'), 'Lixeira', 'Pastas excluídas ficam aqui e podem ser restauradas. Nada some de imediato.'],
    [nav('Demandas'), 'Demandas', 'As tarefas do escritório distribuídas por responsável, com prazo e situação.'],
    [nav('Minhas Metas'), 'Minhas Metas', 'O que está sob a sua responsabilidade: metas das pastas, prazos e o que falta responder.'],
    [nav('Push Processual'), 'Push Processual', 'Acompanha os processos nos tribunais e as publicações das OABs monitoradas, e avisa quando há novidade.'],
    [nav('Assinatura'), 'Assinatura', 'Envia documentos para assinatura eletrônica e acompanha quem já assinou.'],
    [nav('Agenda'), 'Agenda', 'Audiências, prazos e compromissos do escritório, com lembretes.'],
    [nav('Trabalho Externo'), 'Trabalho Externo', 'Diligências e serviços feitos fora do escritório, com profissionais parceiros.'],
    [() => q('[data-conta-btn],#bjtr [data-bjtr-conta],#bjtr > *:first-child'), 'Conta do escritório', 'Mostra em qual escritório você está. Clique para ver a conta ou trocar, se você participa de mais de um.'],
    [() => q('[data-bj-share],[aria-label="Indicar o BlueJus"]'), 'Indicar o BlueJus', 'Compartilhe o BlueJus com um colega. Quem recebe a indicação cria a própria conta, separada da sua.'],
    [() => { const b = q('[aria-label="Notificações"]') || q('header .bi-bell-fill,header .bi-bell'); return b && (b.closest('button') || b); }, 'Notificações', 'O sino reúne os avisos: prazos, pastas recebidas, publicações e mensagens do sistema.'],
    [perfilBt, 'Seu perfil', 'Clique no seu nome para abrir Meu Perfil, Configurações, Acesso guiado e Sair.'],
    [null, 'Agora o treinamento',
      () => 'Você já sabe onde fica cada coisa, ' + pessoa().chamada + '. O próximo passo é ver o sistema trabalhando: no seu perfil, em Acesso guiado, escolha a simulação de atendimento e acompanhe um caso do começo ao fim. Bom trabalho.']
  ];

  /* ---- trilha avançada: simulação de um atendimento, do primeiro contato ao recebimento ---- */
  const CENAS = [
    { cena: 'Antes de começar', pergunta: 1,
      tit: () => 'Vamos treinar juntos, ' + pessoa().nome + '?',
      txt: () => 'Em vez de explicar tela por tela, a gente vai acompanhar um caso do começo ao fim, como acontece no escritório de verdade. A nossa cliente se chama Maria Alves de Souza, é fictícia, e nada aqui mexe nos seus dados. Antes de começar, como prefere que eu te chame?' },

    { cena: 'A cliente chega', tela: T.lista, alvo: txt('button,a', 'Nova Pasta'),
      tit: 'Maria liga para o escritório',
      txt: () => pessoa().chamada + ', Maria foi cobrada por uma dívida que já pagou e quer entrar com ação. O primeiro movimento é sempre o mesmo: abrir a pasta. Em Nova Pasta você cadastra Maria e o sistema entrega um número a ela, o NUP. A partir daí, tudo o que for de Maria mora nesse número.',
      dica: 'Pasta aberta no primeiro contato é pasta que não se perde.' },

    { cena: 'A pasta por dentro', tela: T.pasta, alvo: nav('Expediente'),
      tit: 'Tudo de Maria em um lugar só',
      txt: 'Esta é a pasta por dentro: qualificação, processos vinculados, documentos, andamentos, prazos e o financeiro. Quando Maria ligar perguntando como está o caso, é esta tela que responde em dez segundos.',
      dica: 'Quem encontra rápido atende melhor, e cliente bem atendido indica outro.' },

    { cena: 'Procuração e contrato', tela: T.assinatura, alvo: nav('Assinatura'),
      tit: 'Maria assina sem sair de casa',
      txt: 'Procuração e contrato de honorários vão daqui para a assinatura eletrônica, e o sistema mostra quem já assinou e quem ainda não. Enquanto não voltar assinado, o pendente aparece para você, em vez de ficar esquecido numa pasta de papel.',
      dica: 'Contrato assinado antes da primeira petição evita noventa por cento das discussões de honorários.' },

    { cena: 'O processo nos tribunais', tela: T.push, alvo: nav('Push Processual'),
      tit: 'O Push vigia enquanto você trabalha',
      txt: 'Distribuída a ação, o Push Processual acompanha o processo de Maria nos tribunais e as publicações das OABs monitoradas. Quando alguma coisa se move, o aviso chega antes de o prazo apertar.',
      dica: 'Este é o módulo que mais devolve tempo: configure as OABs do escritório logo no começo.' },

    { cena: 'Prazo e audiência', tela: T.agenda, alvo: nav('Agenda'),
      tit: 'Da publicação nasce um prazo',
      txt: 'O prazo vira compromisso com lembrete, ao lado da audiência de Maria. Agenda, prazos e audiências ficam na mesma tela, porque na prática eles disputam o mesmo dia.',
      dica: 'Prazo que mora no sistema não depende da memória de ninguém.' },

    { cena: 'Quem faz o quê', tela: T.demandas, alvo: nav('Demandas'),
      tit: 'O trabalho se divide',
      txt: 'Em Demandas você distribui as tarefas da pasta de Maria para a equipe, com responsável, prazo e situação. Cada pessoa passa a saber o que é dela sem precisar perguntar.',
      dica: 'É aqui que o escritório deixa de depender só de você.' },

    { cena: 'O que é seu', tela: T.metas, alvo: nav('Minhas Metas'),
      tit: 'A lista do seu dia',
      txt: 'Cada pessoa abre Minhas Metas e vê só o que está na mão dela: metas da pasta, prazos e o que falta responder. É a tela por onde vale a pena começar o dia.',
      dica: 'Dez minutos aqui pela manhã evitam duas horas de corrida à tarde.' },

    { cena: 'A peça', tela: T.peticionar, alvo: nav('Peticionar'),
      tit: 'Hora de escrever',
      txt: 'Em Peticionar você monta a peça de Maria aproveitando o que já está na pasta: qualificação, número do processo e documentos. Você escreve a tese, o sistema cuida do repetitivo.',
      dica: 'Menos digitação é menos erro de qualificação, que é o erro mais caro de corrigir depois.' },

    { cena: 'A conta', tela: T.calculo, alvo: nav('Cálculo'),
      tit: 'Quanto Maria tem a receber',
      txt: 'Atualização, juros e liquidação, com os índices aplicados e a memória de cálculo pronta para juntar aos autos, sem planilha paralela.',
      dica: 'Cálculo conferido no sistema é cálculo que você defende na audiência.' },

    { cena: 'A diligência', tela: T.externo, alvo: nav('Trabalho Externo'),
      tit: 'O que acontece fora do escritório',
      txt: 'Faltou uma cópia no fórum de outra cidade. Em Trabalho Externo você publica a diligência e um correspondente parceiro assume, com prazo e valor combinados.',
      dica: 'Atender fora da sua comarca deixa de ser problema e vira serviço.' },

    { cena: 'Os honorários', alvo: () => q('[data-bj-finblue],[aria-label*="FinBlue" i]'),
      tit: 'Ganhar o caso e receber por ele',
      txt: 'O FinBlue controla honorários, contas e o balanço do escritório, lançamento por lançamento, com comentário em cada alteração. Ele abre pelo menu do sistema.',
      dica: 'Escritório que não controla o caixa trabalha de graça sem perceber.' },

    { cena: 'A equipe', tela: T.ponto, alvo: nav('Ponto Eletrônico'),
      tit: 'Quem trabalhou, e quando',
      txt: 'O Ponto Eletrônico guarda as batidas da equipe e emite a folha do mês com código de validação. Serve de controle interno e de prova, se um dia for preciso.',
      dica: 'Registro de jornada em dia é uma das economias mais silenciosas do escritório.' },

    { cena: 'O escritório inteiro', tela: T.painel, alvo: nav('Painel'),
      tit: 'Um caso vira número',
      txt: 'No Painel do Escritório os casos aparecem somados: pastas por fase, prazos da semana, produtividade da equipe e faturamento. É a visão que sustenta decisão, e não palpite.',
      dica: 'Olhe este painel uma vez por semana, no mesmo dia e no mesmo horário.' },

    { cena: 'Quando travar', tela: T.desk, alvo: nav('Service Desk'),
      tit: 'Você não fica sozinho',
      txt: 'Se algo não sair como esperado, abra um chamado no Service Desk: a resposta e o histórico ficam registrados, e melhorias pedidas por você entram na fila de desenvolvimento.',
      dica: 'Boa parte do que existe hoje no BlueJus nasceu de um chamado como esse.' },

    { cena: 'O caso de Maria', tit: 'Ciclo completo',
      txt: 'Pasta aberta, procuração assinada, processo monitorado, prazo cumprido, peça protocolada, cálculo feito, diligência resolvida e honorário recebido. Tudo isso passou por uma ferramenta só, sem papel solto e sem nada digitado duas vezes.',
      dica: 'Esse é o ciclo que se repete em cada cliente novo.' },

    { cena: 'Fim do treinamento', semNumero: 1,
      tit: () => 'Pronto, ' + pessoa().chamada,
      txt: () => 'Você acabou de percorrer o caminho que o escritório faz todo dia. Comece pelo que mais incomoda hoje: se for prazo, vá ao Push e à Agenda; se for dinheiro, ao FinBlue; se for equipe, a Demandas. E pode repetir esta simulação quantas vezes quiser, inteira ou voltando só na cena que ficou em dúvida.' }
  ];

  /* ---- trilha aprofundada: um módulo por fase, botão a botão ----
     Cada passo traz o essencial em uma frase; onde há mais a dizer,
     o balão oferece Detalhar mais, para quem quiser o passo completo. */
  const algum = (...fns) => () => { for (const f of fns) { let e = null; try { e = f(); } catch (x) {} if (e) return e; } return null; };
  const bt = t => txt('button,a,[role="button"]', t);
  const CLICAVEL = 'button,a,[role="button"],[role="tab"],summary,label,select,input,th,[data-a],[data-k],[data-f]';
  /* Procura o comando pelo que a pessoa lê na tela: texto do botão, rótulo
     acessível, dica, texto de exemplo do campo. Ignora blocos grandes, para
     não destacar a tela inteira no lugar do botão. */
  function cmd() {
    const alvos = [].slice.call(arguments).map(nz);
    return function () {
      const cand = document.querySelectorAll(CLICAVEL);
      for (let fase = 0; fase < 3; fase++) {
        for (const e of cand) {
          if (!vis(e)) continue;
          const r = e.getBoundingClientRect();
          if (r.width > 520 || r.height > 180) continue;
          const t = nz(e.textContent || '').slice(0, 80);
          const extra = nz((e.getAttribute('aria-label') || '') + ' ' + (e.getAttribute('title') || '') + ' ' + (e.getAttribute('placeholder') || ''));
          for (const a of alvos) {
            if (!a) continue;
            if (fase === 0 && (t === a || extra === a)) return e;
            if (fase === 1 && (t.indexOf(a) === 0 || extra.indexOf(a) === 0)) return e;
            if (fase === 2 && (t.indexOf(a) >= 0 || extra.indexOf(a) >= 0)) return e;
          }
        }
      }
      return null;
    };
  }

  const FASES = [
    { id: 'exp', nome: 'Expediente', ic: 'bi-folder2-open', tela: T.lista,
      sub: 'A lista de pastas e tudo o que se faz a partir dela.',
      passos: [
        { alvo: nav('Expediente'), tit: 'A tela de trabalho do escritório',
          txt: 'O Expediente lista todas as pastas da conta. Daqui saem a abertura de pasta, a busca, os filtros, a visualização e o acesso a cada caso.',
          mais: 'A lista respeita o seu acesso: quem é secundário vê apenas as pastas em que foi incluído. O contador no alto mostra quantas pastas existem no total e quantas estão na página, e o número da pasta, o NUP, é o identificador que acompanha o caso em todos os módulos.' },
        { alvo: algum(() => q('input[placeholder*="pasta" i]'), cmd('buscar pasta', 'buscar'), () => q('input[type="search"]')), tit: 'Busca',
          txt: 'Um campo só procura por número da pasta, nome do cliente, parte contrária, ação e número do processo.',
          mais: 'Não é preciso escolher o tipo de busca: digite o que lembrar e o sistema compara com todos esses campos ao mesmo tempo. Trechos parciais funcionam, acentos são ignorados, e a busca convive com os filtros, ou seja, ela procura dentro do que já estiver filtrado.' },
        { alvo: cmd('responsável', 'responsavel'), tit: 'Filtro por responsável',
          txt: 'Mostra apenas as pastas de uma pessoa da equipe. Serve para cobrar, redistribuir e conferir carga de trabalho.',
          mais: 'Use junto com o filtro de prioridade para encontrar o que está parado e urgente na mão de alguém. Para redistribuir, abra a pasta e troque o responsável: a alteração aparece em Demandas e em Minhas Metas da pessoa no mesmo instante.' },
        { alvo: cmd('prioridade'), tit: 'Prioridade',
          txt: 'Classifica a pasta em normal, alta ou urgente, e o filtro separa o que precisa de atenção hoje.',
          mais: 'A prioridade é um critério do escritório, não do processo. Combine com o período para montar a fila do dia: prioridade alta mais prazo próximo é a primeira coisa a resolver pela manhã.' },
        { alvo: algum(() => q('input[type="date"]'), cmd('dd/mm/aaaa', 'período', 'periodo')), tit: 'Período',
          txt: 'Limita a lista a pastas abertas ou movimentadas entre duas datas.',
          mais: 'É o filtro que responde perguntas de gestão: quantas pastas entraram no mês, o que foi aberto desde a última reunião, o que não se move há mais de noventa dias. Combinado com a exportação, vira relatório.' },
        { alvo: cmd('visualizar', 'colunas', 'exibição'), tit: 'Visualizar',
          txt: 'Escolhe quais colunas aparecem, a ordem delas e a densidade da lista.',
          mais: 'Cada pessoa tem a sua configuração, salva na própria conta, e os nomes das colunas podem ser trocados para o vocabulário do escritório em Configurações. Quem trabalha em tela pequena costuma deixar só NUP, cliente, responsável e metas.' },
        { alvo: cmd('nova pasta', 'nova pasta'), tit: 'Nova Pasta',
          txt: 'Abre o cadastro da pasta: cliente, parte contrária, ação e responsável. A pasta nasce com o NUP.',
          mais: 'O cadastro do processo é feito dentro da pasta, não aqui: abra a pasta criada e inclua o número no padrão do CNJ, o tribunal, a vara e o valor da causa. Com o número salvo, o Push passa a monitorar aquele processo e os andamentos chegam sozinhos. Uma pasta pode ter mais de um processo vinculado, útil quando há cautelar, execução e recurso correndo juntos. Se a pasta ainda for consulta, deixe sem processo: o restante do sistema funciona do mesmo jeito.' },
        { alvo: algum(() => q('[data-marcador]'), cmd('marcador', 'marcadores'), () => q('aside button')), tit: 'Marcadores',
          txt: 'A coluna da esquerda agrupa pastas por etiqueta, com a contagem de cada grupo.',
          mais: 'Marcadores são do escritório, não do processo: fase, carteira de cliente, origem, o que fizer sentido. Aceitam submarcadores e podem ser reordenados. Clicar em um marcador filtra a lista; clicar de novo volta ao acervo geral.' },
        { alvo: algum(() => q('tbody tr'), () => q('table tr')), tit: 'A linha da pasta',
          txt: 'Clicar abre a pasta. O clique direito abre o menu de ações sem sair da lista.',
          mais: 'Pelo menu do clique direito dá para abrir em outra guia, copiar o NUP, trocar responsável, mudar prioridade, etiquetar e enviar para a lixeira. A lixeira guarda o que foi excluído, com restauração, então nada se perde por engano.' }
      ] },

    { id: 'dem', nome: 'Demandas', ic: 'bi-list-check', tela: T.demandas,
      sub: 'A distribuição do trabalho entre as pessoas do escritório.',
      passos: [
        { alvo: nav('Demandas'), tit: 'Para que serve',
          txt: 'Demandas é a lista de tarefas do escritório, separada por responsável, prazo e situação.',
          mais: 'A diferença para Minhas Metas é o ponto de vista: aqui você enxerga a equipe inteira, lá cada pessoa enxerga apenas o que é dela. Quem coordena trabalha nesta tela; quem executa, na outra.' },
        { alvo: cmd('nova demanda', 'nova tarefa'), tit: 'Nova demanda',
          txt: 'Cria a tarefa com título, responsável, prazo e vínculo com a pasta.',
          mais: 'Vincular à pasta é o que faz a demanda aparecer no histórico do caso e nas metas da pessoa. Prazo processual e tarefa interna convivem: marque o tipo para o sistema tratar o prazo com a antecedência certa. Demanda sem responsável fica no grupo sem responsável, que é justamente a lista que não pode crescer.' },
        { alvo: algum(cmd('marcador', 'marcadores'), () => q('[data-marcador]')), tit: 'Agrupar por marcador',
          txt: 'Os mesmos marcadores do Expediente organizam as demandas por frente de trabalho.',
          mais: 'Serve para separar o que é rotina do que é projeto: cobrança, audiências da semana, implantação de um cliente novo. O agrupamento é visual e não muda o responsável nem o prazo.' },
        { alvo: algum(cmd('concluir', 'concluída', 'situação'), () => q('input[type="checkbox"]')), tit: 'Concluir e reabrir',
          txt: 'Marcar como concluída tira a demanda da fila e registra quem concluiu e quando.',
          mais: 'Demanda concluída não é apagada: continua no histórico da pasta e nos relatórios de produtividade. Se foi concluída por engano, reabrir devolve a situação anterior, com o registro das duas ações.' }
      ] },

    { id: 'met', nome: 'Minhas Metas', ic: 'bi-bullseye', tela: T.metas,
      sub: 'O que está na sua mão hoje.',
      passos: [
        { alvo: nav('Minhas Metas'), tit: 'A sua lista',
          txt: 'Reúne metas das pastas, prazos e pendências atribuídas a você, em ordem de urgência.',
          mais: 'É a tela por onde vale a pena começar o dia. Cada pessoa vê a própria lista, inclusive quem é secundário, e a ordem leva em conta prazo e prioridade, não a data de criação.' },
        { alvo: cmd('concluir etapa', 'concluir'), tit: 'Concluir etapa',
          txt: 'Dá baixa na etapa e move a meta para o próximo passo previsto.',
          mais: 'Metas com etapas encadeadas avançam sozinhas: concluída a primeira, a seguinte entra na sua lista com o prazo recalculado. Quando a etapa depende de outra pessoa, a meta sai da sua lista e entra na dela, sem você precisar avisar.' },
        { alvo: algum(cmd('limpar filtros', 'filtro'), () => q('select')), tit: 'Filtros',
          txt: 'Separe por pasta, tipo de meta e período quando a lista crescer.',
          mais: 'Em semanas cheias, filtre por vencimento nos próximos sete dias: é o recorte que mostra o que realmente não pode esperar. Limpar filtros devolve a lista completa.' }
      ] },

    { id: 'push', nome: 'Push Processual', ic: 'bi-rss', tela: T.push,
      sub: 'O acompanhamento automático dos processos e das publicações.',
      passos: [
        { alvo: nav('Push Processual'), tit: 'O que o Push faz',
          txt: 'Acompanha os processos nos tribunais e as publicações das OABs cadastradas, e avisa quando há movimento.',
          mais: 'São duas fontes diferentes: o andamento, que vem do tribunal e conta o que aconteceu nos autos, e a publicação, que vem do diário oficial e costuma iniciar prazo. O sistema separa as duas, porque a conduta é diferente.' },
        { alvo: cmd('nova oab', 'cadastrar', 'monitorar', 'adicionar', 'novo monitoramento'), tit: 'Cadastrar o monitoramento',
          txt: 'Informe a OAB do escritório ou o número do processo para iniciar o acompanhamento.',
          mais: 'Monitorar pela OAB é o que dá cobertura: tudo o que for publicado em nome daquele advogado chega, inclusive de processo que ainda não está no sistema. Monitorar pelo número serve para processos de terceiros que você acompanha sem ser o patrono. Cadastre todas as OABs do escritório logo no começo, inclusive as dos parceiros, se eles atuam em nome da banca.' },
        { alvo: cmd('vincular', 'vincular à pasta', 'pasta'), tit: 'Vincular à pasta',
          txt: 'Ligue a publicação ou o processo à pasta do cliente para o histórico ficar completo.',
          mais: 'Vinculado, o andamento aparece dentro da pasta, a demanda pode ser criada já com o prazo e o cliente passa a ter um histórico único. Publicação sem vínculo fica em uma fila à parte, que é onde se descobre processo que ninguém cadastrou.' },
        { alvo: cmd('marcar como lida', 'lida', 'tratada', 'tratar'), tit: 'Tratar o que chegou',
          txt: 'Marque como tratada depois de ler e tomar a providência, para separar o novo do já resolvido.',
          mais: 'Esse é o ritual diário do Push: abrir, ler, criar a demanda ou o prazo quando houver, e marcar como tratada. A fila do dia seguinte começa limpa, e o que sobrar sem tratamento aparece destacado.' }
      ] },

    { id: 'ass', nome: 'Assinatura', ic: 'bi-pen', tela: T.assinatura,
      sub: 'Envio e acompanhamento de documentos assinados eletronicamente.',
      passos: [
        { alvo: nav('Assinatura'), tit: 'Para que serve',
          txt: 'Envia procuração, contrato e declaração para assinatura eletrônica e acompanha quem já assinou.',
          mais: 'Evita a ida do cliente ao escritório para assinar papel, e deixa a prova do aceite guardada junto do documento, com data, hora e identificação de quem assinou.' },
        { alvo: cmd('novo envio', 'enviar para assinatura', 'enviar', 'novo documento'), tit: 'Novo envio',
          txt: 'Escolha o documento, informe os signatários e envie.',
          mais: 'Vale definir a ordem quando a assinatura de um depende da do outro, por exemplo cliente primeiro e advogado depois. Cada signatário recebe o próprio link, e dá para reenviar a um que não assinou sem incomodar os demais. Modelos de documento poupam esse trabalho: o contrato sai preenchido com os dados da pasta.' },
        { alvo: algum(cmd('acompanhar', 'situação', 'pendente'), () => q('tbody tr')), tit: 'Acompanhamento',
          txt: 'A lista mostra a situação de cada envio: pendente, parcialmente assinado ou concluído.',
          mais: 'Envio parado é tarefa, não espera: pelo próprio acompanhamento dá para lembrar o signatário. Concluído, o documento assinado volta para a pasta do cliente e entra no histórico.' }
      ] },

    { id: 'age', nome: 'Agenda', ic: 'bi-calendar-event', tela: T.agenda,
      sub: 'Audiências, prazos e compromissos, com lembretes.',
      passos: [
        { alvo: nav('Agenda'), tit: 'Três coisas na mesma tela',
          txt: 'Audiência, prazo processual e compromisso interno convivem aqui, porque disputam o mesmo dia.',
          mais: 'Separar agenda de prazo é o erro mais comum de organização: o prazo é o que determina o que você pode e não pode marcar na semana. Por isso eles ficam juntos, com cores distintas.' },
        { alvo: cmd('novo compromisso', 'novo evento', 'novo', 'adicionar'), tit: 'Novo compromisso',
          txt: 'Informe tipo, data, horário, pasta vinculada e lembrete.',
          mais: 'Para prazo, marque o tipo prazo e deixe o lembrete com folga, dois ou três dias, não para o dia do vencimento. Vinculando à pasta, o compromisso aparece no histórico do caso e na lista de quem é responsável. Audiência aceita local e link, útil quando é por videoconferência.' },
        { alvo: cmd('semana', 'mês', 'dia', 'mes'), tit: 'Visões',
          txt: 'Mês para planejar, semana para trabalhar, dia para executar.',
          mais: 'A visão de semana é a que mais rende no escritório: mostra a carga real e deixa evidente o dia que está sobrecarregado, antes de você aceitar mais um compromisso nele.' }
      ] },

    { id: 'ext', nome: 'Trabalho Externo', ic: 'bi-briefcase', tela: T.externo,
      sub: 'Diligências e serviços feitos fora do escritório.',
      passos: [
        { alvo: nav('Trabalho Externo'), tit: 'Para que serve',
          txt: 'Publica a diligência e conecta você a profissionais parceiros em outras comarcas.',
          mais: 'É o que permite atender cliente de fora da sua praça sem recusar o caso nem viajar: cópia de processo, protocolo físico, audiência de conciliação, constatação. O serviço fica registrado na pasta, com quem fez e quanto custou.' },
        { alvo: cmd('publicar', 'nova diligência', 'solicitar', 'nova solicitação'), tit: 'Publicar a diligência',
          txt: 'Descreva o serviço, a comarca, o prazo e o valor que você paga.',
          mais: 'Descrição objetiva recebe proposta melhor: diga o que precisa ser feito, onde, até quando e o que deve voltar como comprovação. Anexe o que o parceiro precisa levar. Valor claro desde a publicação evita negociação longa.' },
        { alvo: algum(cmd('propostas', 'proposta', 'candidatos'), () => q('tbody tr')), tit: 'Escolher o parceiro',
          txt: 'As propostas chegam na própria tela, com o perfil de quem se candidatou.',
          mais: 'Olhe histórico e avaliação antes do preço: diligência refeita custa duas vezes. Escolhido o parceiro, combine o comprovante exigido; ele anexa o documento ao concluir, e o arquivo vai direto para a pasta.' }
      ] }
  ];

  const TRI = {
    base: { lista: PASSOS, rot: 'ACESSO GUIADO', nome: 'Acesso guiado' },
    av: { lista: CENAS, rot: 'TREINAMENTO', nome: 'Simulação de atendimento' },
    pro: { rot: 'APROFUNDADO', nome: 'Domínio por módulo', fases: FASES }
  };
  const fase = id => FASES.find(f => f.id === id) || FASES[0];
  const comoTexto = v => typeof v === 'function' ? v() : v;

  let i = 0, L = [], ov = null, tr = 'base', mais = false;
  const item = p => Array.isArray(p) ? { alvo: p[0], tit: p[1], txt: p[2] } : p;
  /* Na trilha base cada passo aponta um elemento, então passo sem alvo visível sai fora.
     No treinamento cada cena é um capítulo da história e nunca sai: o alvo só destaca
     quando existe nesta tela, e o botão Abrir esta tela leva ao resto. */
  let faseAtual = 'exp';
  function elegiveis(t, idFase) {
    if (t === 'pro') return fase(idFase || faseAtual).passos.map(item);
    const l = (TRI[t] || TRI.base).lista.map(item);
    return t === 'av' ? l : l.filter(p => !p.alvo || p.alvo());
  }
  const estFase = id => Object.assign(vazia(), (ler().pro || {})[id] || {});
  function salvarFase(id, patch) { const p = ler(); p.pro = p.pro || {}; p.pro[id] = Object.assign(estFase(id), patch); gravar(p); }
  const fasesFeitas = () => FASES.filter(f => estFase(f.id).fim).length;
  function cenasDe(t) { return elegiveis(t).filter(p => p.cena && !p.semNumero).length; }

  function fechar(apaga) {
    if (ov) { ov.remove(); ov = null; const st = document.getElementById('bjguia-css'); if (st) st.textContent = '';
      removeEventListener('resize', pos); removeEventListener('scroll', pos, true); removeEventListener('keydown', tecla, true); }
    if (apaga) salvar({ sessao: null });
  }
  function tecla(e) { if (!ov) return; if (e.key === 'Escape') depois(); else if (e.key === 'ArrowRight' || e.key === 'Enter') { e.preventDefault(); ir(1); } else if (e.key === 'ArrowLeft') ir(-1); }
  const guardar = patch => { if (tr === 'pro') salvarFase(faseAtual, patch); else salvarTrilha(tr, patch); };
  function depois() { try { sessionStorage.setItem('bj-guia-depois', '1'); } catch (e) {} guardar({ passo: i }); fechar(1); }
  function ir(d) {
    const n = i + d; if (n < 0) return;
    if (n >= L.length) {
      const anterior = tr === 'pro' ? estFase(faseAtual) : ler()[tr];
      guardar({ fim: true, passo: 0, vezes: (anterior.vezes || 0) + 1 });
      fechar(1);
      if (tr === 'base' && !ler().av.fim) setTimeout(() => escolher('Quer ver o sistema em ação agora?'), 420);
      else if (tr === 'pro') setTimeout(() => escolherFase(), 420);
      return;
    }
    i = n; mais = false; guardar({ passo: i }); salvar({ sessao: { tr: tr, passo: i, fase: faseAtual } }); desenhar();
  }
  function pos() {
    if (!ov) return;
    const p = L[i], el = p.alvo ? p.alvo() : null, foco = ov.querySelector('[data-foco]'), b = ov.querySelector('[data-balao]');
    const bico = ov.querySelector('[data-bico]'), W = innerWidth, H = innerHeight;
    let r = null; if (el) { r = el.getBoundingClientRect(); if (r.bottom < 0 || r.top > H || r.right < 0 || r.left > W) r = null; }
    if (r) foco.style.cssText += ';left:' + (r.left - 6) + 'px;top:' + (r.top - 6) + 'px;width:' + (r.width + 12) + 'px;height:' + (r.height + 12) + 'px;border-width:3px;opacity:1';
    else foco.style.cssText += ';left:50%;top:50%;width:0;height:0;border-width:0;opacity:0';
    if (bico) bico.style.display = 'none';
    if (W < 620) { b.style.cssText += ';left:10px;right:10px;width:auto;top:' + (r && r.top > H / 2 ? '10px' : 'auto') + ';bottom:' + (r && r.top > H / 2 ? 'auto' : '10px'); return; }
    const bw = b.offsetWidth, bh = b.offsetHeight; let x, y, lado = '';
    if (!r) { x = (W - bw) / 2; y = (H - bh) / 2; }
    else if (r.bottom + bh + 20 < H) { lado = 'cima'; x = r.left + r.width / 2 - bw / 2; y = r.bottom + 18; }
    else if (r.right + bw + 20 < W) { lado = 'esq'; x = r.right + 18; y = Math.max(10, r.top - 10); }
    else if (r.left - bw - 20 > 0) { lado = 'dir'; x = r.left - bw - 18; y = Math.max(10, r.top - 10); }
    else { lado = 'baixo'; x = r.left; y = r.top - bh - 18; }
    x = Math.max(10, Math.min(W - bw - 10, x)); y = Math.max(10, Math.min(H - bh - 10, y));
    b.style.left = x + 'px'; b.style.top = y + 'px'; b.style.right = 'auto'; b.style.bottom = 'auto';
    /* bico: um triângulo na borda do balão, apontando para o comando */
    if (!bico || !r || !lado) return;
    const base = 'position:fixed;width:0;height:0;display:block;z-index:1;border:11px solid transparent;';
    const cx = Math.max(x + 18, Math.min(r.left + r.width / 2, x + bw - 18));
    const cy = Math.max(y + 18, Math.min(r.top + r.height / 2, y + bh - 18));
    if (lado === 'cima') bico.style.cssText = base + 'border-bottom-color:#fff;border-top:0;left:' + (cx - 11) + 'px;top:' + (y - 11) + 'px';
    else if (lado === 'baixo') bico.style.cssText = base + 'border-top-color:#fff;border-bottom:0;left:' + (cx - 11) + 'px;top:' + (y + bh) + 'px';
    else if (lado === 'esq') bico.style.cssText = base + 'border-right-color:#fff;border-left:0;left:' + (x - 11) + 'px;top:' + (cy - 11) + 'px';
    else bico.style.cssText = base + 'border-left-color:#fff;border-right:0;left:' + (x + bw) + 'px;top:' + (cy - 11) + 'px';
  }
  function desenhar() {
    const p = L[i], cf = ler(), f = FS[cf.fonte], el = p.alvo ? p.alvo() : null;
    if (el && el.scrollIntoView) { try { el.scrollIntoView({ block: el.closest('header,nav') ? 'nearest' : 'center', inline: 'center' }); } catch (e) {} }
    const lk = 'border:none;background:none;padding:0;font:' + (f - 1.5) + 'px Arial,Helvetica,sans-serif;color:#4a6373;text-decoration:underline;cursor:pointer';
    const ab = (k, r, t, on) => '<button data-g="' + k + '" title="' + t + '" aria-label="' + t + '"' + (on ? '' : ' disabled') + ' style="width:30px;height:28px;border:1px solid #c9d6df;border-radius:4px;background:#fff;color:' + (on ? AZ : '#b3c0c9') + ';font:bold 13px Arial,Helvetica,sans-serif;cursor:' + (on ? 'pointer' : 'default') + '">' + r + '</button>';
    const num = p.cena && !p.semNumero ? (() => { const ns = L.filter(x => x.cena && !x.semNumero); return 'CENA ' + (ns.indexOf(p) + 1) + ' DE ' + ns.length; })() : '';
    const rot = tr === 'pro'
      ? TRI.pro.rot + ' · ' + fase(faseAtual).nome.toUpperCase() + ', ' + (i + 1) + ' DE ' + L.length
      : TRI[tr].rot + (p.cena ? ' · ' + (num || p.cena.toUpperCase()) : ', PASSO ' + (i + 1) + ' DE ' + L.length);
    const botao = (k, r, prim) => '<button data-g="' + k + '" style="height:36px;padding:0 ' + (prim ? 16 : 12) + 'px;border:' + (prim ? 'none' : '1px solid #c9d6df') + ';border-radius:4px;background:' + (prim ? AZ : '#fff') + ';color:' + (prim ? '#fff' : '#12242f') + ';font:bold ' + (f - .5) + 'px Arial,Helvetica,sans-serif;cursor:pointer">' + r + '</button>';
    const perg = p.pergunta ? '<div style="display:flex;gap:8px;flex-wrap:wrap;margin:12px 0 0">'
      + ['Dr.', 'Dra.', 'nome'].map(o => '<button data-g="trat" data-v="' + o + '" style="height:34px;padding:0 15px;border:1px solid ' + (cf.trat === o ? AZ : '#c9d6df') + ';border-radius:18px;background:' + (cf.trat === o ? '#e8f3f9' : '#fff') + ';color:#12242f;font:' + (cf.trat === o ? 'bold ' : '') + (f - 1) + 'px Arial,Helvetica,sans-serif;cursor:pointer">' + (o === 'nome' ? 'Só pelo nome' : o) + '</button>').join('')
      + '</div><div style="margin:8px 0 0;font-size:' + (f - 1.5) + 'px;color:#4a6373">Vou te chamar de <b style="color:#12242f">' + pessoa().chamada + '</b>. Dá para trocar depois, é só voltar nesta cena.</div>' : '';
    const det = p.mais ? (mais
      ? '<div style="margin-top:11px;padding:11px 12px;background:#f4f8fb;border-left:3px solid ' + AZ + ';border-radius:0 4px 4px 0;font-size:' + (f - 1) + 'px;line-height:1.55;color:#1f3644">' + comoTexto(p.mais)
        + '<div style="margin-top:9px"><button data-g="menos" style="border:none;background:none;padding:0;font:bold ' + (f - 2) + 'px Arial,Helvetica,sans-serif;color:' + AZ + ';cursor:pointer">Mostrar menos</button></div></div>'
      : '<div style="margin-top:9px"><button data-g="mais" style="display:inline-flex;align-items:center;gap:6px;height:30px;padding:0 11px;border:1px solid #c9d6df;border-radius:15px;background:#fff;font:bold ' + (f - 2) + 'px Arial,Helvetica,sans-serif;color:' + AZ + ';cursor:pointer"><i class="bi bi-plus-circle"></i>Detalhar mais</button></div>') : '';
    const dica = p.dica ? '<div style="display:flex;gap:8px;margin-top:12px;padding:9px 11px;background:#eef6f2;border-left:3px solid ' + VD + ';border-radius:0 4px 4px 0"><i class="bi bi-lightbulb" style="color:' + VD + ';font-size:' + (f - 1) + 'px"></i><span style="font-size:' + (f - 1.5) + 'px;line-height:1.5;color:#1f4738">' + comoTexto(p.dica) + '</span></div>' : '';
    const semAlvo = !!p.alvo && !el;
    const aviso = semAlvo ? '<div style="display:flex;gap:7px;align-items:flex-start;margin-top:11px;padding:8px 10px;background:#fff7e6;border-left:3px solid #d99f14;border-radius:0 4px 4px 0;font-size:' + (f - 2) + 'px;line-height:1.45;color:#6b4e07"><i class="bi bi-info-circle"></i><span>Este comando não está nesta tela. Use Abrir esta tela para ver o botão destacado no lugar certo.</span></div>' : '';
    const telaDoPasso = p.tela || (tr === 'pro' ? fase(faseAtual).tela : '');
    const telaBt = telaDoPasso && decodeURIComponent(location.pathname.split('/').pop() || '').indexOf(telaDoPasso.slice(0, 6)) !== 0 ? botao('tela', '<i class="bi bi-box-arrow-up-right" style="margin-right:6px"></i>Abrir esta tela') : '';
    const fim = i === L.length - 1;
    ov.innerHTML = '<div data-foco style="position:fixed;border:solid #ffcf4a;border-radius:5px;box-shadow:0 0 0 9999px rgba(15,32,43,.58),0 0 0 4px rgba(255,207,74,.35);pointer-events:none;transition:all .2s;animation:bjgpulso 1.5s ease-in-out infinite"></div>'
      + '<div data-bico style="display:none"></div>'
      + '<div data-balao role="dialog" aria-label="Acesso guiado" style="position:fixed;width:min(446px,calc(100vw - 20px));background:#fff;border-radius:4px;box-shadow:0 14px 40px rgba(15,32,43,.35);padding:18px 20px 14px;font-family:Arial,Helvetica,sans-serif;color:#12242f;box-sizing:border-box">'
      + '<div style="display:flex;align-items:center;gap:6px"><span style="flex:1;font-size:11px;font-weight:bold;letter-spacing:1.4px;color:' + AZ + '">' + rot + '</span>' + ab('menor', 'A-', 'Diminuir a letra', cf.fonte > 0) + ab('maior', 'A+', 'Aumentar a letra', cf.fonte < 2) + '<button data-g="depois" title="Fechar" aria-label="Fechar" style="width:28px;height:28px;border:none;background:none;color:#4a6373;font-size:15px;cursor:pointer"><i class="bi bi-x-lg"></i></button></div>'
      + '<div style="font-size:' + (f + 5.5) + 'px;font-weight:bold;margin:8px 0 6px">' + comoTexto(p.tit) + '</div>'
      + '<div style="font-size:' + f + 'px;line-height:1.55;color:#1f3644">' + comoTexto(p.txt) + '</div>' + perg + det + dica + aviso
      + '<div style="height:3px;background:#e3eaef;border-radius:2px;margin:14px 0 12px"><div style="height:3px;border-radius:2px;background:' + AZ + ';width:' + Math.round((i + 1) / L.length * 100) + '%"></div></div>'
      + '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">' + telaBt + '<span style="flex:1"></span>'
      + (fim ? botao('zero', 'Repetir') : '') + (i ? botao('ant', 'Anterior') : '') + botao('prox', fim ? 'Concluir' : 'Próximo', 1) + '</div>'
      + '<div style="display:flex;gap:18px;flex-wrap:wrap;border-top:1px solid #e3eaef;margin-top:12px;padding-top:10px"><button data-g="depois" style="' + lk + '">Ver depois</button><button data-g="nao" style="' + lk + '">Não quero ver mais</button><span style="flex:1"></span><span style="font-size:' + (f - 3) + 'px;color:#8296a3">setas do teclado navegam</span></div></div>';
    pos(); setTimeout(pos, 220); const b = ov.querySelector('[data-g=prox]'); if (b) b.focus({ preventScroll: true });
  }
  function abrir(trilha, passo, idFase) {
    fechar(); if (window.BJConfig && window.BJConfig.fechar) window.BJConfig.fechar();
    tr = TRI[trilha] ? trilha : 'base';
    if (tr === 'pro') faseAtual = (FASES.find(f => f.id === idFase) || fase(faseAtual)).id;
    L = elegiveis(tr); if (!L.length) return;
    i = Math.max(0, Math.min(passo == null ? 0 : passo, L.length - 1));
    mais = false;
    salvar({ sessao: { tr: tr, passo: i, fase: faseAtual } });
    ov = document.createElement('div'); ov.id = 'bjguia'; ov.style.cssText = 'position:fixed;inset:0;z-index:2147483300';
    ov.addEventListener('click', e => {
      const t = e.target.closest('[data-g]'); if (!t || t.disabled) return; const a = t.dataset.g, p = ler();
      if (a === 'prox') ir(1); else if (a === 'ant') ir(-1); else if (a === 'zero') { i = 0; mais = false; desenhar(); }
      else if (a === 'mais') { mais = true; desenhar(); } else if (a === 'menos') { mais = false; desenhar(); }
      else if (a === 'depois') depois();
      else if (a === 'nao') { p.nao = true; p.sessao = null; gravar(p); fechar(); }
      else if (a === 'trat') { p.trat = t.dataset.v; gravar(p); desenhar(); }
      else if (a === 'tela') { const al = L[i].tela || (tr === 'pro' ? fase(faseAtual).tela : ''); if (al) { salvar({ sessao: { tr: tr, passo: i, fase: faseAtual } }); location.href = './' + al; } }
      else if (a === 'maior' || a === 'menor') { p.fonte = Math.max(0, Math.min(2, p.fonte + (a === 'maior' ? 1 : -1))); gravar(p); desenhar(); }
    });
    document.body.appendChild(ov);
    let st = document.getElementById('bjguia-css'); if (!st) { st = document.createElement('style'); st.id = 'bjguia-css'; document.head.appendChild(st); }
    st.textContent = '#bjp-bar{display:none!important}@keyframes bjgpulso{0%,100%{box-shadow:0 0 0 9999px rgba(15,32,43,.58),0 0 0 4px rgba(255,207,74,.35)}50%{box-shadow:0 0 0 9999px rgba(15,32,43,.58),0 0 0 9px rgba(255,207,74,.18)}}';
    addEventListener('resize', pos); addEventListener('scroll', pos, true); addEventListener('keydown', tecla, true); desenhar();
  }

  /* cartão de escolha das duas trilhas, sempre disponível */
  function escolher(chamada) {
    const velho = document.getElementById('bjguia-esc'); if (velho) velho.remove();
    fechar(1); if (window.BJConfig && window.BJConfig.fechar) window.BJConfig.fechar();
    const cf = ler(), pe = pessoa(), d = document.createElement('div'); d.id = 'bjguia-esc';
    d.style.cssText = 'position:fixed;inset:0;z-index:2147483300;background:rgba(15,32,43,.5);display:flex;align-items:center;justify-content:center;padding:16px;font-family:Arial,Helvetica,sans-serif';
    const op = (t, rot, desc, ic) => {
      const st = cf[t], n = t === 'av' ? cenasDe(t) + ' cenas' : elegiveis(t).length + ' passos';
      const marca = st.fim ? '<span style="height:19px;padding:0 8px;border-radius:3px;background:#e4f3ec;color:#1d6b52;font-size:10.5px;font-weight:bold;line-height:19px">CONCLUÍDO' + (st.vezes > 1 ? ' ' + st.vezes + 'X' : '') + '</span>'
        : st.passo ? '<span style="height:19px;padding:0 8px;border-radius:3px;background:#fdf1dc;color:#8a5a00;font-size:10.5px;font-weight:bold;line-height:19px">PAROU NO ' + (st.passo + 1) + 'º</span>'
        : '<span style="height:19px;padding:0 8px;border-radius:3px;background:#eef2f5;color:#4a6373;font-size:10.5px;font-weight:bold;line-height:19px">NÃO VISTO</span>';
      return '<div style="border:1px solid #e3eaef;border-radius:5px;padding:14px 15px;margin-top:12px">'
        + '<div style="display:flex;align-items:center;gap:9px"><i class="bi ' + ic + '" style="color:' + AZ + ';font-size:17px"></i><b style="flex:1;font-size:15.5px">' + rot + '</b>' + marca + '</div>'
        + '<p style="margin:7px 0 11px;font-size:13.5px;line-height:1.5;color:#4a6373">' + desc + ' ' + n + '.</p>'
        + '<div style="display:flex;gap:8px;flex-wrap:wrap">'
        + (st.passo && !st.fim ? '<button data-e="' + t + '" data-m="segue" style="height:34px;padding:0 14px;border:none;border-radius:4px;background:' + AZ + ';color:#fff;font:bold 13.5px Arial;cursor:pointer">Continuar do ' + (st.passo + 1) + 'º</button>' : '')
        + '<button data-e="' + t + '" data-m="zero" style="height:34px;padding:0 14px;border:' + (st.passo && !st.fim ? '1px solid #c9d6df' : 'none') + ';border-radius:4px;background:' + (st.passo && !st.fim ? '#fff' : AZ) + ';color:' + (st.passo && !st.fim ? '#12242f' : '#fff') + ';font:bold 13.5px Arial;cursor:pointer">' + (st.fim ? 'Ver de novo' : 'Começar') + '</button></div></div>';
    };
    d.innerHTML = '<div role="dialog" aria-label="Acesso guiado" style="width:min(470px,100%);max-height:calc(100vh - 32px);overflow:auto;background:#fff;border-radius:5px;box-shadow:0 18px 50px rgba(15,32,43,.4);padding:18px 20px 16px;color:#12242f;box-sizing:border-box">'
      + '<div style="display:flex;align-items:center;gap:8px"><span style="flex:1;font-size:11px;font-weight:bold;letter-spacing:1.4px;color:' + AZ + '">ACESSO GUIADO</span><button data-e="x" aria-label="Fechar" title="Fechar" style="width:28px;height:28px;border:none;background:none;color:#4a6373;font-size:15px;cursor:pointer"><i class="bi bi-x-lg"></i></button></div>'
      + '<div style="font-size:19px;font-weight:bold;margin:6px 0 4px">' + (chamada || pe.chamada + ', por onde começamos?') + '</div>'
      + '<p style="margin:0;font-size:13.5px;line-height:1.5;color:#4a6373">Os três ficam guardados no ponto em que você parar, e dá para voltar, pular e repetir quantas vezes quiser.</p>'
      + op('base', 'Conhecer o sistema', 'Onde fica cada ferramenta, com balões apontando na tela.', 'bi-signpost-2')
      + op('av', 'Simulação de atendimento', 'Um caso do primeiro contato ao recebimento, com cliente fictícia, cena por cena.', 'bi-mortarboard')
      + (() => {
        const feitas = fasesFeitas();
        const marca = feitas === FASES.length ? '<span style="height:19px;padding:0 8px;border-radius:3px;background:#e4f3ec;color:#1d6b52;font-size:10.5px;font-weight:bold;line-height:19px">CONCLUÍDO</span>'
          : feitas ? '<span style="height:19px;padding:0 8px;border-radius:3px;background:#fdf1dc;color:#8a5a00;font-size:10.5px;font-weight:bold;line-height:19px">' + feitas + ' DE ' + FASES.length + '</span>'
          : '<span style="height:19px;padding:0 8px;border-radius:3px;background:#eef2f5;color:#4a6373;font-size:10.5px;font-weight:bold;line-height:19px">NÃO VISTO</span>';
        return '<div style="border:1px solid #e3eaef;border-radius:5px;padding:14px 15px;margin-top:12px">'
          + '<div style="display:flex;align-items:center;gap:9px"><i class="bi bi-diagram-3" style="color:' + AZ + ';font-size:17px"></i><b style="flex:1;font-size:15.5px">Domínio por módulo</b>' + marca + '</div>'
          + '<p style="margin:7px 0 11px;font-size:13.5px;line-height:1.5;color:#4a6373">O mais completo: cada aba do sistema em uma fase curta, botão por botão, com a opção de detalhar o que for mais complexo. ' + FASES.length + ' fases.</p>'
          + '<div style="display:flex;gap:8px;flex-wrap:wrap"><button data-e="pro" data-m="zero" style="height:34px;padding:0 14px;border:none;border-radius:4px;background:' + AZ + ';color:#fff;font:bold 13.5px Arial;cursor:pointer">' + (feitas ? 'Escolher módulo' : 'Começar') + '</button></div></div>';
      })()
      + '<div style="border-top:1px solid #e3eaef;margin-top:14px;padding-top:11px;display:flex;align-items:center;gap:14px;flex-wrap:wrap"><button data-e="x" style="border:none;background:none;padding:0;font:13px Arial;color:#4a6373;text-decoration:underline;cursor:pointer">Ver depois</button><span style="flex:1"></span><span style="font-size:11.5px;color:#8296a3">fica no seu perfil, em Acesso guiado</span></div></div>';
    d.addEventListener('click', e => {
      if (e.target === d) return d.remove();
      const b = e.target.closest('[data-e]'); if (!b) return;
      const k = b.dataset.e; d.remove(); if (k === 'x') return;
      if (k === 'pro') return escolherFase();
      const st = ler()[k];
      abrir(k, b.dataset.m === 'segue' ? st.passo : 0);
    });
    document.body.appendChild(d);
  }


  /* cartão das fases: o aprofundado é feito módulo a módulo, na ordem que a pessoa quiser */
  function escolherFase() {
    const velho = document.getElementById('bjguia-esc'); if (velho) velho.remove();
    fechar(1); if (window.BJConfig && window.BJConfig.fechar) window.BJConfig.fechar();
    const cf = ler(), feitas = fasesFeitas(), d = document.createElement('div'); d.id = 'bjguia-esc';
    d.style.cssText = 'position:fixed;inset:0;z-index:2147483300;background:rgba(15,32,43,.5);display:flex;align-items:center;justify-content:center;padding:16px;font-family:Arial,Helvetica,sans-serif';
    const linha = f => {
      const st = estFase(f.id), n = f.passos.length;
      const marca = st.fim ? '<span style="height:19px;padding:0 8px;border-radius:3px;background:#e4f3ec;color:#1d6b52;font-size:10.5px;font-weight:bold;line-height:19px">CONCLUÍDA</span>'
        : st.passo ? '<span style="height:19px;padding:0 8px;border-radius:3px;background:#fdf1dc;color:#8a5a00;font-size:10.5px;font-weight:bold;line-height:19px">' + (st.passo + 1) + ' DE ' + n + '</span>'
        : '<span style="height:19px;padding:0 8px;border-radius:3px;background:#eef2f5;color:#4a6373;font-size:10.5px;font-weight:bold;line-height:19px">' + n + ' PASSOS</span>';
      return '<button data-f="' + f.id + '" data-m="' + (st.passo && !st.fim ? 'segue' : 'zero') + '" style="display:block;width:100%;text-align:left;border:1px solid ' + (st.fim ? '#d6e7df' : '#e3eaef') + ';border-radius:5px;background:' + (st.fim ? '#f6fbf8' : '#fff') + ';padding:11px 13px;margin-top:9px;cursor:pointer;font-family:inherit">'
        + '<span style="display:flex;align-items:center;gap:9px"><i class="bi ' + f.ic + '" style="color:' + AZ + ';font-size:16px"></i><b style="flex:1;font-size:14.5px;color:#12242f">' + f.nome + '</b>' + marca + '</span>'
        + '<span style="display:block;margin-top:5px;font-size:12.5px;line-height:1.45;color:#4a6373">' + f.sub + '</span></button>';
    };
    d.innerHTML = '<div role="dialog" aria-label="Aprofundado por módulo" style="width:min(500px,100%);max-height:calc(100vh - 32px);overflow:auto;background:#fff;border-radius:5px;box-shadow:0 18px 50px rgba(15,32,43,.4);padding:18px 20px 16px;color:#12242f;box-sizing:border-box">'
      + '<div style="display:flex;align-items:center;gap:8px"><span style="flex:1;font-size:11px;font-weight:bold;letter-spacing:1.4px;color:' + AZ + '">APROFUNDADO POR MÓDULO</span><button data-f="x" aria-label="Fechar" title="Fechar" style="width:28px;height:28px;border:none;background:none;color:#4a6373;font-size:15px;cursor:pointer"><i class="bi bi-x-lg"></i></button></div>'
      + '<div style="font-size:19px;font-weight:bold;margin:6px 0 4px">' + (feitas ? 'Você já concluiu ' + feitas + ' de ' + FASES.length + ' módulos' : pessoa().chamada + ', escolha o módulo') + '</div>'
      + '<p style="margin:0 0 4px;font-size:13.5px;line-height:1.5;color:#4a6373">Cada fase cobre uma aba do sistema, botão por botão, em poucos minutos. Onde houver mais a dizer, o balão oferece Detalhar mais. Faça na ordem que quiser, uma por vez.</p>'
      + '<div style="height:5px;background:#e3eaef;border-radius:3px;margin:12px 0 2px"><div style="height:5px;border-radius:3px;background:' + VD + ';width:' + Math.round(feitas / FASES.length * 100) + '%"></div></div>'
      + FASES.map(linha).join('')
      + '<div style="border-top:1px solid #e3eaef;margin-top:14px;padding-top:11px;display:flex;align-items:center;gap:14px;flex-wrap:wrap"><button data-f="voltar" style="border:none;background:none;padding:0;font:13px Arial;color:' + AZ + ';text-decoration:underline;cursor:pointer">Voltar aos roteiros</button><span style="flex:1"></span><button data-f="x" style="border:none;background:none;padding:0;font:13px Arial;color:#4a6373;text-decoration:underline;cursor:pointer">Fechar</button></div></div>';
    d.addEventListener('click', e => {
      if (e.target === d) return d.remove();
      const b = e.target.closest('[data-f]'); if (!b) return;
      const k = b.dataset.f; d.remove();
      if (k === 'x') return;
      if (k === 'voltar') return escolher();
      abrir('pro', b.dataset.m === 'segue' ? estFase(k).passo : 0, k);
    });
    document.body.appendChild(d);
  }

  function resumo(t) {
    const st = ler()[t === 'av' ? 'av' : 'base'], total = t === 'av' ? cenasDe('av') : elegiveis('base').length;
    return { fim: st.fim, passo: st.passo, vezes: st.vezes, total: total };
  }
  window.BJGuia = { abrir, escolher, escolherFase, fases: FASES, fechar, ler, resumo, elegiveis, cenas: cenasDe,
    automatico: v => { const p = ler(); p.nao = !v; if (v) p.base.fim = false; gravar(p); } };

  /* O item "Acesso guiado" do menu do perfil é escrito pelo bj-topo.js. Se aquele
     arquivo vier de cache antigo, o item é inserido aqui, logo abaixo de Configurações,
     para a pessoa nunca ficar sem o caminho. */
  function itemNoMenu(m) {
    if (!m || m.querySelector('[data-k="guia"]')) return;
    const cfg = m.querySelector('[data-k="cfg"]'); if (!cfg) return;
    const b = document.createElement('button');
    b.className = cfg.className; b.setAttribute('role', 'menuitem'); b.dataset.k = 'guia';
    b.innerHTML = '<i class="bi bi-mortarboard"></i><span>Acesso guiado</span><small>treinamento</small>';
    b.addEventListener('click', e => { e.stopPropagation(); m.remove(); escolher(); });
    cfg.insertAdjacentElement('afterend', b);
  }
  /* O mesmo vale para o botão fixo da barra superior, ao lado do sino. */
  function botaoNaBarra(r) {
    if (!r || r.querySelector('[data-a="guia"]')) return;
    const sino = r.querySelector('[data-a="sino"]'); if (!sino) return;
    const b = document.createElement('button');
    b.className = sino.className; b.dataset.a = 'guia';
    b.setAttribute('aria-label', 'Acesso guiado');
    b.title = 'Acesso guiado: conhecer o sistema e treinar um atendimento';
    b.innerHTML = '<i class="bi bi-mortarboard"></i>';
    b.addEventListener('click', e => { e.stopPropagation(); escolher(); });
    sino.insertAdjacentElement('beforebegin', b);
  }
  function olhar(n) {
    if (!n || n.nodeType !== 1) return;
    if (n.id === 'bjtr-m') return itemNoMenu(n);
    if (n.id === 'bjtr') return botaoNaBarra(n);
    if (!n.querySelector) return;
    const m = n.querySelector('#bjtr-m'); if (m) itemNoMenu(m);
    const r = n.querySelector('#bjtr'); if (r) botaoNaBarra(r);
  }
  try {
    new MutationObserver(ms => { for (const x of ms) for (const n of x.addedNodes) olhar(n); })
      .observe(document.documentElement, { childList: true, subtree: true });
    itemNoMenu(document.getElementById('bjtr-m'));
    botaoNaBarra(document.getElementById('bjtr'));
  } catch (e) {}

  /* Retoma na mesma cena depois de trocar de tela, e abre sozinho na primeira visita. */
  setTimeout(() => {
    const p = ler(); let d = false; try { d = !!sessionStorage.getItem('bj-guia-depois'); } catch (e) {}
    if (p.sessao && TRI[p.sessao.tr] && !document.getElementById('bjcf-ov')) return abrir(p.sessao.tr, p.sessao.passo, p.sessao.fase);
    const noExp = /^03 - EXPEDIENTE/.test(decodeURIComponent(location.pathname.split('/').pop() || ''));
    if (noExp && !p.nao && !p.base.fim && !d && !document.getElementById('bjcf-ov') && document.querySelector('nav a')) abrir('base', 0);
  }, 2200);
})();
