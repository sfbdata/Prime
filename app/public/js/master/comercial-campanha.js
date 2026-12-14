/* BlueJus · Painel do Master, seção "Comercial e e-mails", bloco "Nova campanha de e-mail", fatias 2a e 2b e o filtro da F3b
   (desenho docs/design/perfis-1.2/05 - Perfis 1.2 - VS 18.10.26.dc.html, markup L.229-260 e lógica L.530-560;
   spec docs/specs/comercial-e-emails.md §8.2 a §8.6).
   - A grade de modelos vem do servidor (os fixos do dc e os próprios do Master, em comercial_modelo).
   - Editar um modelo (fixo ou próprio) vale para a prévia e o teste, sem guardar no servidor; trocar de modelo descarta a
     edição (dc L.542, `cmEd: null`), mas pergunta antes (M5.15). A edição fica como rascunho no navegador e volta ao
     recarregar. "Salvar modelo" vale para o próprio e para o padrão do sistema (M5.8: grava a versão do Master); no padrão
     editado aparece "Voltar ao padrão" (com confirmação), que apaga a versão e devolve o texto do sistema.
   - A prévia é o HTML do servidor (o mesmo montador do envio) num iframe sandbox="" (srcdoc), pedida com 400 ms de
     espera entre teclas. "Baixar HTML" baixa o mesmo e-mail como email-CHAVE.html (dc L.558), sempre com o exemplo fixo.
   - "Enviar teste" manda ao Master logado; as recusas (teto, descadastro) vêm do servidor.
   - 2b: o público (dc L.237-239; o CSV é lido no servidor, com a regra do dc L.545), a contagem e a linha de
     destinatários (L.252), a frequência (L.253), "Agendar" ou "Primeiro envio" (L.254, L.557) e "Enviar campanha"
     com o confirm literal do dc (L.560) e uma chave de idempotência por campanha (clique duplo não cria duas).
     A prévia na tela usa o primeiro destinatário do público (L.537), que vem da contagem; o arquivo baixado, não.
   Nenhuma regra mora só aqui: o servidor escapa o texto, sanitiza o HTML e recusa o que não vale.
   F3h (spec §10, "F3h: modo venda"; dc 05 VS 21.10.26 L627-645 e L846): não é mais um singleton. Cada raiz
   [data-mc-campanha] roda à parte, com o modo da caixa [data-modo] em volta (`com` na seção Comercial, `venda` na seção
   Indicações), o token e as URLs dela e o estado só dela. O script entra nos dois parciais; cada execução só inicia as
   raízes ainda não iniciadas. Os ganchos globais (window.McCampanha) são só da instância `com`.
   F3i (spec §12; dc 05 VS 21.10.26 L274, L596 e L659): a imagem do modo simples. O navegador reduz a no máximo 1080 px
   e converte em JPEG 0,85 num canvas, como o dc, e envia por FormData; o servidor confere, regrava e devolve o token,
   que fica no modelo em edição (`imagem`). A prévia mostra a imagem porque vem do servidor.
   M5.3 (pedido do Farlei, 23/11/2026): o modo edição. O "Editar campanha" do menu do Relatório dispara `mc:editar-campanha`
   (document, detail { id }); só a instância `com` atende. O editor carrega a cópia congelada (GET data-url-edicao), mostra a faixa
   "Editando a campanha", troca "Enviar campanha" por "Salvar alterações" (POST data-url-editar {modelo, agendar, frequencia}), deixa
   data e frequência editáveis e trava o público e os modelos. Em modo edição o rascunho automático não grava nem apaga. */
(() => {
  'use strict';
  // O último estado da chave do envio (evento `mc:envio` do comercial-envio.js); null até chegar.
  let envioLigado = null;
  // O marcador de id das URLs da edição (casa com o requisito da rota; o JS o troca pelo id da campanha).
  const MARCADOR_DO_ID = '999999999';
  document.addEventListener('mc:envio', e => { if (e.detail && typeof e.detail.ligada === 'boolean') envioLigado = e.detail.ligada; });
  /* A tabela única dos modos (dc L627-645): os modelos (null = todos; na venda os quatro do dc, mais os próprios), os
     públicos, as chaves do filtro que a tela manda, os números dos passos (`cmNPara`/`cmNMsg`), a seção do painel que
     carrega a instância e se ela responde pelos ganchos globais. */
  const MODOS = {
    com: {
      secao: 'com', modelos: null, publicos: ['leads', 'contatos', 'prim', 'sec', 'todos', 'csv', 'indiv'],
      filtros: ['q', 'gen', 'id', 'uf', 'papel', 'cargo', 'oab', 'plano', 'aniv'], passos: { para: 2, msg: 3 }, ganchos: true,
    },
    venda: {
      secao: 'ind', modelos: ['convite', 'vagas', 'news', 'novidades'], publicos: ['leads', 'csv', 'indiv'],
      filtros: ['q', 'uf'], passos: { para: 1, msg: 2 }, ganchos: false,
    },
  };

  function iniciar(raiz) {
    const caixa = raiz.closest('[data-modo]');
    if (!caixa || raiz.dataset.mcIniciada) return;
    raiz.dataset.mcIniciada = '1';
    const MODO = Object.prototype.hasOwnProperty.call(MODOS, caixa.dataset.modo) ? caixa.dataset.modo : 'com';
    const M = MODOS[MODO];
    // PR 9c: a Central aberta pelo Master Med (`/master?central=med`) marca a raiz com `data-central="med"`; o envio leva `central: 'med'`.
    const CENTRAL_DO_MED = MODO === 'com' && caixa.dataset.central === 'med';

    const TOKEN = caixa.dataset.token || '';
    const ROTAS = raiz.dataset;
    const el = seletor => raiz.querySelector(seletor);
    const elModelos = el('[data-mc-cp-modelos]');
    const elLista = el('[data-mc-cp-lista]');
    const elPrevia = el('[data-mc-cp-previa]');
    const elAviso = el('[data-mc-cp-aviso]');
    // Os 7 tipos de bloco do dc (L.533), na ordem dos botões "+ TIPO" (L.548).
    const TIPOS = {
      titulo: [BJ_T.t('comercial.js.tipo_titulo'), 'bi-type-h2'], texto: [BJ_T.t('comercial.js.tipo_texto'), 'bi-text-paragraph'], imagem: [BJ_T.t('comercial.js.tipo_imagem'), 'bi-image'],
      botao: [BJ_T.t('comercial.js.tipo_botao'), 'bi-hand-index'], noticias: [BJ_T.t('comercial.js.tipo_noticias'), 'bi-list-ul'], colunas: [BJ_T.t('comercial.js.tipo_colunas'), 'bi-layout-split'],
      divisor: [BJ_T.t('comercial.js.tipo_divisor'), 'bi-hr'],
    };
    // Os placeholders literais do dc (L.547).
    const PH_A = { noticias: BJ_T.t('comercial.js.ph_noticias'), imagem: BJ_T.t('comercial.js.ph_imagem'), botao: BJ_T.t('comercial.js.ph_botao'), colunas: BJ_T.t('comercial.js.ph_colunas') };
    const PH_B = { botao: BJ_T.t('comercial.js.ph_botao_link'), colunas: BJ_T.t('comercial.js.ph_colunas_direita') };

    let modelos = [];
    let mk = 'convite';
    let ed = null;
    let carregado = false;
    let espera = null;
    let pedidoDaPrevia = 0;
    // 2b: o público escolhido (dc L.530, `pub = s.cmP || 'leads'`), as listas informadas, a frequência e a contagem.
    let publico = 'leads';
    let csvTexto = '';
    let csvNome = '';
    let individual = '';
    let frequencia = 'unica';
    let contagem = null;
    // F3b: o "Filtrar destinatários" (dc 05 VS 21.10.26, L260-264 e L662-664), nas chaves do dc; vazio = todos.
    let filtro = {};
    // F3a: o nome só da prévia (dc 21.10 L270) e o aparelho do "Ver como vai chegar" (L670).
    let nomeDaPrevia = '';
    let ultimaPrevia = '';
    let pedidoDaContagem = 0;
    let esperaDaContagem = null;
    let chave = '';
    // M5.3: a campanha em edição ({ id, nome, antes }), ou null no uso normal.
    let edicao = null;
    // Prefixo dos ids desta instância (M5.13): `mc` na seção Comercial, `mc-venda` no modo venda.
    const P = raiz.dataset.ids || 'mc';
    // Parte estável de um id: só letras minúsculas, números e hífen.
    const slug = t => String(t == null ? '' : t).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');

    /* M5.15 (pedido do Farlei, 23/11/2026): o rascunho automático. A mensagem em edição (o modelo escolhido e as edições
       por cima dele) fica no navegador, por modo (`mc` e `mc-venda`), e volta ao recarregar. Só a mensagem: as listas de
       e-mails (CSV, individual) não ficam guardadas no aparelho. Sem armazenamento (janela privada, bloqueio), segue sem
       rascunho. Nada grava antes do primeiro carregamento, para o `ed = null` dele não apagar o rascunho que vai voltar.
       A Central do Med (PR 9c) tem o rascunho dela: o texto escrito para médicos nunca volta na Central do BlueJus. */
    const CHAVE_DO_RASCUNHO = 'bj-mc-rascunho-' + P + (CENTRAL_DO_MED ? '-med' : '');
    let rascunhoLido = false;
    let esperaDoRascunho = null;
    // Se a edição tem algo a perder: liga ao editar e no rascunho recuperado, desliga quando a campanha é confirmada.
    let sujo = false;
    // A primeira carga em voo: os gatilhos (endereço, troca de seção, "Ver mensagem") dividem a mesma, para uma segunda
    // não zerar a edição que a primeira acabou de recuperar.
    let primeiraCarga = null;
    function lerRascunho() {
      try {
        const r = JSON.parse(window.localStorage.getItem(CHAVE_DO_RASCUNHO) || 'null');
        return r && typeof r.mk === 'string' && r.ed && typeof r.ed === 'object' ? r : null;
      } catch (x) { return null; }
    }
    function gravarRascunho() {
      clearTimeout(esperaDoRascunho);
      esperaDoRascunho = null;
      if (!rascunhoLido || edicao) return;
      try {
        if (ed && sujo) window.localStorage.setItem(CHAVE_DO_RASCUNHO, JSON.stringify({ mk, ed, em: Date.now() }));
        else window.localStorage.removeItem(CHAVE_DO_RASCUNHO);
      } catch (x) { /* sem armazenamento: segue sem rascunho */ }
    }
    function agendarRascunho() {
      sujo = true;
      clearTimeout(esperaDoRascunho);
      esperaDoRascunho = setTimeout(gravarRascunho, 800);
    }
    // Antes de qualquer troca que descarta a edição (outro modelo, "Ver mensagem", "Novo modelo"): pergunta.
    // Janela de confirmação do painel do Master (masters.js): devolve Promise<boolean>; Cancelar e Esc resolvem false.
    const perguntar = op => window.BJMasterConf.perguntar(op);
    const PERIGO = '#a3232b';
    const podeDescartar = () => (!ed || !sujo ? Promise.resolve(true) : perguntar({
      titulo: BJ_T.t('comercial.js.rascunho_titulo'), icone: 'bi-exclamation-triangle', cor: PERIGO,
      texto: BJ_T.t('comercial.js.rascunho_confirmar_troca'), botao: BJ_T.t('comercial.js.rascunho_botao'),
    }));

    const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    const base = () => modelos.find(m => m.chave === mk) || modelos[0] || null;
    // O modelo em edição: o escolhido com as edições por cima (dc L.530).
    const atual = () => Object.assign({}, base(), ed || {});
    const blocos = () => (atual().blocos || []).map(b => Object.assign({}, b));
    const icone = ic => (/^bi-[a-z0-9-]{1,40}$/.test(ic || '') ? ic : 'bi-file-earmark');

    // Linha de retorno fixa (M5.14): `tipo` 'ok' ou 'erro' (sem tipo = informação); fica até a próxima ação.
    function avisar(texto, tipo) {
      el('[data-mc-cp-msg]').textContent = texto;
      elAviso.hidden = !texto;
      elAviso.classList.toggle('is-ok', tipo === 'ok');
      elAviso.classList.toggle('is-erro', tipo === 'erro');
      elAviso.setAttribute('role', tipo === 'erro' ? 'alert' : 'status');
    }

    function editar(campo, valor) {
      ed = Object.assign({}, ed, { [campo]: valor });
      agendarRascunho();
      agendarPrevia();
    }

    /* dc 21.10 L659: "Trocar imagem" quando já há uma, e o "Remover" só então. */
    function desenharImagem() {
      const tem = !!atual().imagem;
      const texto = el('[data-mc-cp-img-txt]');
      if (texto) texto.textContent = tem ? BJ_T.t('comercial.js.imagem_trocar') : BJ_T.t('comercial.js.imagem_adicionar');
      const remover = el('[data-mc-cp-img-rm]');
      if (remover) remover.hidden = !tem;
    }

    function trocarImagem(token) {
      editar('imagem', token);
      desenharImagem();
    }

    /* dc 21.10 L659: no máximo 1080 px de largura, em JPEG 0,85, desenhado num canvas. */
    function lerImagem(arquivo) {
      const leitor = new FileReader();
      leitor.onload = () => {
        const im = new Image();
        im.onload = () => {
          const W = Math.min(1080, im.width), H = Math.round(im.height * W / im.width), cv = document.createElement('canvas');
          cv.width = W;
          cv.height = H;
          cv.getContext('2d').drawImage(im, 0, 0, W, H);
          cv.toBlob(blob => (blob ? enviarImagem(blob) : avisar(BJ_T.t('comercial.js.imagem_invalida'), 'erro')), 'image/jpeg', 0.85);
        };
        im.onerror = () => avisar(BJ_T.t('comercial.js.imagem_invalida'), 'erro');
        im.src = String(leitor.result);
      };
      leitor.readAsDataURL(arquivo);
    }

    // O envio é multipart (o arquivo), com o mesmo CSRF no header; a recusa do servidor vai à mensagem.
    function enviarImagem(blob) {
      avisar(BJ_T.t('comercial.js.imagem_enviando'));
      const dados = new FormData();
      dados.append('imagem', blob, 'imagem.jpg');
      fetch(ROTAS.urlImagem, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-Token': TOKEN }, body: dados })
        .then(r => r.json().catch(() => ({})).then(j => (r.ok && j.token ? j : Promise.reject(new Error(j.erro || BJ_T.t('comercial.js.erro_concluir'))))))
        .then(r => trocarImagem(r.token))
        .then(() => avisar(BJ_T.t('comercial.js.imagem_ok'), 'ok'))
        .catch(e => avisar(e.message, 'erro'));
    }

    /* dc 21.10 L659: o emoji entra no fim do texto, com um espaço antes se faltar. */
    function inserirEmoji(emoji) {
      const corpo = String(atual().corpo || '');
      const novo = corpo + (corpo === '' || corpo.endsWith(' ') ? '' : ' ') + emoji;
      editar('corpo', novo);
      const caixaDeTexto = el('[data-mc-cp-campo="corpo"]');
      if (caixaDeTexto) { caixaDeTexto.value = novo; caixaDeTexto.focus(); }
    }

    function postar(url, corpo) {
      return fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': TOKEN },
        body: JSON.stringify(corpo || {}),
      }).then(r => r.json().then(j => (r.ok ? j : Promise.reject(new Error(j.erro || BJ_T.t('comercial.js.erro_concluir'))))));
    }

    // O que o servidor recebe: o modelo em edição, como o dc passa ao emailHTML (L.537).
    function pedido() {
      const m = atual();
      return {
        chave: m.chave, modo: m.modo, nome: m.nome, icone: m.icone, assunto: m.assunto || '', selo: m.selo || '', titulo: m.titulo || '',
        corpo: m.corpo || '', itens: m.itens || [], cta: m.cta || '', link: m.link || '', blocos: m.blocos || [], html: m.html || '',
        imagem: m.modo === 'simples' ? m.imagem || '' : '',
        // Pedido do Farlei M1 (A6): o texto do {nome} de quem não tem nome; vazio, o servidor usa "colega".
        semNome: m.semNome || '',
      };
    }

    /* Pedido do Farlei M1 (C1): a base legal que o Master declara na confirmação do Enviar, obrigatória; o botão só libera
       com uma escolhida. Os valores são os do servidor (BaseLegalDoEnvio). */
    const escolhaDaBaseLegal = () => ({
      rotulo: BJ_T.t('comercial.js.base_legal_rotulo'), vazio: BJ_T.t('comercial.js.base_legal_vazio'),
      opcoes: [
        ['consentimento', BJ_T.t('comercial.js.base_legal_consentimento')],
        ['execucao_de_contrato', BJ_T.t('comercial.js.base_legal_execucao_de_contrato')],
        ['legitimo_interesse', BJ_T.t('comercial.js.base_legal_legitimo_interesse')],
      ],
    });

    // A chave de idempotência da campanha: nova depois de cada envio aceito; a mesma se o pedido se repetir.
    function novaChave() {
      if (window.crypto && window.crypto.randomUUID) return window.crypto.randomUUID();
      const bytes = new Uint8Array(16);
      window.crypto.getRandomValues(bytes);
      return Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
    }

    /* dc 21.10 L665: "N destinatário(s) · X descadastrado(s) retirado(s) · Y repetido(s) removido(s) · Z inválido(s)
       ignorado(s)", ou " · lista limpa". O B1 (sem autorização) é regra do sistema que o dc não tem: entra no mesmo tom.
       A2: no CSV com relatório, os repetidos e os inválidos ficam só no relatório da importação (que conta também a linha
       sem "@"), para a tela não mostrar dois números de inválidos diferentes para o mesmo arquivo. */
    function linhaDeDestinatarios(c) {
      const noRelatorio = publico === 'csv' && !!c.importacao;
      const partes = [
        c.puladosPeloIntervalo ? BJ_T.t('comercial.js.dest_pulados_intervalo', { n: c.puladosPeloIntervalo }) : '',
        c.descadastrados ? BJ_T.t('comercial.js.dest_descadastrados', { n: c.descadastrados }) : '',
        c.repetidos && !noRelatorio ? BJ_T.t('comercial.js.dest_repetidos', { n: c.repetidos }) : '',
        c.invalidos && !noRelatorio ? BJ_T.t('comercial.js.dest_invalidos', { n: c.invalidos }) : '',
        c.semAutorizacao ? BJ_T.t('comercial.js.dest_sem_autorizacao', { n: c.semAutorizacao }) : '',
      ].filter(Boolean);

      return BJ_T.t('comercial.js.dest_total', { n: c.destinatarios }) + partes.map(x => ' · ' + x).join('') + (partes.length ? '' : ' · ' + BJ_T.t('comercial.js.dest_lista_limpa'));
    }

    function desenharPublicos() {
      if (!M.publicos.includes(publico)) publico = 'leads';
      raiz.querySelectorAll('[data-mc-cp-publico]').forEach(b => {
        b.setAttribute('aria-pressed', String(b.dataset.mcCpPublico === publico));
        const n = b.querySelector('[data-mc-cp-n]');
        if (contagem && n) n.textContent = String(contagem.publicos[b.dataset.mcCpPublico] || 0);
      });
      el('[data-mc-cp-csv]').hidden = publico !== 'csv';
      el('[data-mc-cp-individual]').hidden = publico !== 'indiv';
      // dc L.545: "NOME · N e-mail(s)" depois de ler o arquivo.
      el('[data-mc-cp-csv-txt]').textContent = csvNome ? BJ_T.t('comercial.js.csv_lido', { nome: csvNome, n: contagem ? contagem.publicos.csv : 0 }) : BJ_T.t('comercial.js.csv_selecionar');
      el('[data-mc-cp-dest]').textContent = contagem ? linhaDeDestinatarios(contagem) : '';
      desenharRelatorioDoCsv();
      desenharFiltro();
    }

    /* A2 (teste do Farlei, 27/11/2026): "N linha(s) lida(s), X válida(s), Y repetida(s), Z inválida(s)" do CSV lido, e o
       botão das linhas recusadas só quando há alguma. O relatório vem do servidor, a partir do arquivo enviado. */
    function desenharRelatorioDoCsv() {
      const caixa = el('[data-mc-cp-csv-rel]');
      if (!caixa) return;
      const rel = publico === 'csv' && csvNome && contagem && contagem.importacao ? contagem.importacao : null;
      caixa.hidden = !rel;
      if (!rel) return;
      el('[data-mc-cp-csv-rel-txt]').textContent = BJ_T.t('comercial.js.csv_relatorio', { lidas: rel.lidas, validas: rel.validas, repetidas: rel.repetidas, invalidas: rel.invalidas })
        + (rel.vazias ? ', ' + BJ_T.t('comercial.js.csv_relatorio_vazias', { n: rel.vazias }) : '');
      el('[data-mc-cp-csv-baixar]').hidden = !(rel.recusadas && rel.recusadas.length);
    }

    /* A2: o CSV das linhas recusadas, montado na hora a partir do relatório (nada é guardado): o número da linha no
       arquivo, o texto da linha e o motivo, separados por ";" e com o BOM para o Excel abrir os acentos. A célula que
       começa com = + - @ ganha um apóstrofo na frente, para a planilha não ler a linha como fórmula. */
    function baixarRecusadas() {
      const rel = contagem && contagem.importacao;
      if (!rel || !rel.recusadas || !rel.recusadas.length) return;
      const motivos = { invalido: 'csv_motivo_invalido', repetido: 'csv_motivo_repetido', vazia: 'csv_motivo_vazia' };
      const celula = v => {
        let t = String(v == null ? '' : v);
        if (/^[=+\-@\t\r]/.test(t)) t = "'" + t;
        return '"' + t.replace(/"/g, '""') + '"';
      };
      const linhas = rel.recusadas.map(r => [r.linha, r.conteudo, BJ_T.t('comercial.js.' + (motivos[r.motivo] || 'csv_motivo_invalido'))].map(celula).join(';'));
      const texto = '\uFEFF' + [BJ_T.t('comercial.js.csv_recusadas_cabecalho'), ...linhas].join('\r\n') + '\r\n';
      const nome = BJ_T.t('comercial.js.csv_recusadas_arquivo', { nome: String(csvNome || 'lista.csv').replace(/\.(csv|txt)$/i, '') }) + '.csv';
      const a = document.createElement('a');
      a.href = window.URL.createObjectURL(new Blob([texto], { type: 'text/csv;charset=utf-8' }));
      a.download = nome;
      document.body.appendChild(a);
      a.click();
      a.remove();
      window.setTimeout(() => window.URL.revokeObjectURL(a.href), 1000);
    }

    const filtroLimpo = () => Object.fromEntries(Object.entries(filtro).filter(([k, v]) => v && M.filtros.includes(k)));
    const mesmoFiltro = (a, b) => { const ka = Object.keys(a).sort(); return ka.length === Object.keys(b).length && ka.every(k => a[k] === b[k]); };

    /* dc L662-663: fechado, o selo com quantos campos estão preenchidos (a busca conta) e "N de M com filtro" ou "Todos
       (M)"; aberto, "N de M atendem ao filtro · K sem essa informação no cadastro (ficam de fora)" ou "Enviando para
       todos da lista (M)". Os números vêm do servidor (F2). */
    function desenharFiltro() {
      const caixa = el('[data-mc-cf]');
      if (!caixa) return;
      const ativo = filtroLimpo();
      const quantos = Object.keys(ativo).length;
      const f = contagem && contagem.filtro ? contagem.filtro : null;
      const selo = el('[data-mc-cf-selo]');
      selo.hidden = quantos === 0;
      selo.textContent = String(quantos);
      const m = f ? f.base : 0;
      el('[data-mc-cf-curto]').textContent = !f ? '' : quantos ? BJ_T.t('comercial.js.filtro_curto', { n: f.atendem, m }) : BJ_T.t('comercial.js.filtro_todos', { m });
      el('[data-mc-cf-resultado]').textContent = !f ? '' : quantos
        ? BJ_T.t('comercial.js.filtro_atendem', { n: f.atendem, m }) + (f.semInformacao ? ' · ' + BJ_T.t('comercial.js.filtro_sem_info', { n: f.semInformacao }) : '')
        : BJ_T.t('comercial.js.filtro_todos_lista', { m });
      el('[data-mc-cf-limpar]').hidden = quantos === 0;
      caixa.querySelectorAll('[data-mc-cf-campo]').forEach(c => { if (c.value !== (filtro[c.dataset.mcCfCampo] || '')) c.value = filtro[c.dataset.mcCfCampo] || ''; });
      caixa.querySelectorAll('[data-mc-cf-atalho]').forEach(b => {
        let o = {};
        try { o = JSON.parse(b.dataset.mcCfAtalho) || {}; } catch (x) { o = {}; }
        if (Array.isArray(o)) o = {};
        b.setAttribute('aria-pressed', String(mesmoFiltro(o, ativo)));
      });
    }

    function abrirFiltro() {
      const painelDoFiltro = el('[data-mc-cf-painel]');
      const aberto = painelDoFiltro.hidden;
      painelDoFiltro.hidden = !aberto;
      const botao = el('[data-mc-cf-abrir]');
      botao.setAttribute('aria-expanded', String(aberto));
      el('[data-mc-cf-seta]').className = 'bi ' + (aberto ? 'bi-chevron-up' : 'bi-chevron-down') + ' mc-cf-seta';
    }

    /* dc L664: o atalho troca o filtro inteiro (a busca também sai). */
    function usarAtalho(botao) {
      let o = {};
      try { o = JSON.parse(botao.dataset.mcCfAtalho) || {}; } catch (x) { o = {}; }
      filtro = Array.isArray(o) ? {} : Object.assign({}, o);
      desenharFiltro();
      contar();
    }

    /* dc 21.10 L656: "Programar envio" no botão quando há data; o relógio da linha de destinatários com a data e a
       repetição. */
    function desenharFrequencia() {
      raiz.querySelectorAll('[data-mc-cp-freq]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.mcCpFreq === frequencia)));
      const agenda = el('[data-mc-cp-agenda]').value;
      el('[data-mc-cp-enviar-txt]').textContent = edicao ? BJ_T.t('comercial.js.edicao_salvar') : agenda ? BJ_T.t('comercial.js.programar_envio') : BJ_T.t('comercial.js.enviar');
      const quando = agenda ? new Date(agenda).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' }) : '';
      const repete = { semanal: BJ_T.t('comercial.js.freq_semanal'), quinzenal: BJ_T.t('comercial.js.freq_quinzenal'), mensal: BJ_T.t('comercial.js.freq_mensal') }[frequencia] || '';
      const texto = [quando, repete].filter(Boolean).join(' · ');
      el('[data-mc-cp-ag]').hidden = texto === '';
      el('[data-mc-cp-ag-txt]').textContent = texto;
    }

    function programar(abrir) {
      const janela = el('[data-mc-cp-programar]');
      janela.hidden = !abrir;
      el('[data-mc-cp-mais]').setAttribute('aria-expanded', String(abrir));
    }

    /* dc 21.10 L499-501, L670: o e-mail como chega, no computador (100%) ou no celular (375 px), com o assunto, o
       remetente real, o primeiro destinatário e o resumo de 110 caracteres. */
    function verComoChega(aparelho) {
      const janela = el('[data-mc-cp-ver-janela]');
      if (!aparelho) { janela.hidden = true; return; }
      const m = atual();
      const nome = nomeDaPrevia || (contagem && contagem.exemplo && contagem.exemplo.nome ? String(contagem.exemplo.nome).split(' ')[0] : BJ_T.t('comercial.js.exemplo_nome'));
      const texto = String(m.corpo || ((m.blocos || []).find(b => b.t === 'texto') || {}).a || '');
      el('[data-mc-cp-ver-assunto]').textContent = m.assunto || '';
      el('[data-mc-cp-ver-para]').textContent = contagem && contagem.exemplo ? contagem.exemplo.email : 'destinatario@exemplo.com.br';
      el('[data-mc-cp-ver-resumo]').textContent = texto.replace(/\{nome\}/g, nome).slice(0, 110);
      el('[data-mc-cp-ver-quadro]').dataset.dev = aparelho;
      raiz.querySelectorAll('[data-mc-cp-ver-dev]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.mcCpVerDev === aparelho)));
      const quadro = el('[data-mc-cp-ver-iframe]');
      if (quadro.srcdoc !== ultimaPrevia) quadro.srcdoc = ultimaPrevia;
      janela.hidden = false;
    }

    /* dc 21.10 L653: no modelo fixo, pede o nome e guarda a cópia em "Meus modelos" no mesmo modo. */
    function salvarComoMeu() {
      const m = atual();
      const nome = window.prompt(BJ_T.t('comercial.js.salvar_como_pergunta'), BJ_T.t('comercial.js.modelo_meu', { nome: m.nome || BJ_T.t('comercial.js.modelo') }));
      if (!nome || !nome.trim()) return;
      postar(ROTAS.urlCriar, { acao: 'salvar_como', modelo: pedido(), nome: nome.trim() }).then(aposSalvar).catch(e => avisar(e.message, 'erro'));
    }

    function pedidoDoPublico() {
      /* spec §11: a chave do modelo em edição (a mesma que o envio manda, nos dois modos); com `vagas`, a Base de
         contatos inclui quem autorizou os alertas de vagas. */
      const corpo = { publico, csv: publico === 'csv' ? csvTexto : '', individual: publico === 'indiv' ? individual : '', filtro: filtroLimpo(), modelo: atual().chave || '' };
      // F3h: o servidor confere o modo venda (público, modelo e filtro) na contagem e no envio.
      return MODO === 'venda' ? Object.assign(corpo, { modo: 'venda' }) : corpo;
    }

    /* F3h, dc L644 (`cmLeadAdd`): pede os e-mails com o texto do dc; cada um recebe a confirmação dupla da Base de
       contatos, e o servidor responde quantos pedidos saíram, quantos já existiam e quantos foram barrados. */
    function cadastrarContatos() {
      const texto = window.prompt(BJ_T.t('comercial.js.contatos_pergunta'), '');
      if (!texto || !texto.trim()) return;
      postar(ROTAS.urlContatos, { emails: texto })
        .then(r => { publico = 'leads'; avisar(r.mensagem, 'ok'); desenharPublicos(); contar(); })
        .catch(e => avisar(e.message, 'erro'));
    }

    function contar() {
      if (edicao) return Promise.resolve(false); // o público não muda na edição: nada a contar
      clearTimeout(esperaDaContagem);
      esperaDaContagem = null;
      const numero = ++pedidoDaContagem;
      // Devolve se a contagem vale (a recusa do servidor, como o CSV grande demais, vai à mensagem).
      return postar(ROTAS.urlContagem, pedidoDoPublico()).then(c => {
        if (numero !== pedidoDaContagem) return false;
        contagem = c;
        desenharPublicos();
        atualizarPrevia();
        return true;
      }).catch(e => {
        if (numero !== pedidoDaContagem) return false; // resposta de um arquivo/pedido que já não é o atual
        if (publico === 'csv') { csvTexto = ''; csvNome = ''; }
        contagem = null;
        desenharPublicos();
        avisar(e.message, 'erro');
        return false;
      });
    }

    function agendarContagem() {
      clearTimeout(esperaDaContagem);
      esperaDaContagem = setTimeout(contar, 400);
    }

    /* D1 (teste do Farlei, 27/11/2026): o resumo na confirmação do Enviar, abaixo da pergunta: o modelo, a origem do
       público (o nome do cartão escolhido, com o arquivo no CSV) e até 3 endereços de amostra, com "e mais N". */
    function resumoDoEnvio(m, c) {
      const cartao = raiz.querySelector('[data-mc-cp-publico="' + publico + '"] .mc-cp-publico-rot');
      const origem = (cartao ? cartao.textContent.trim() : publico) + (publico === 'csv' && csvNome ? ' · ' + csvNome : '');
      const amostra = (c.amostra || []).map(d => d.email);
      const resto = c.destinatarios - amostra.length;
      const linhas = [
        BJ_T.t('comercial.js.confirmar_modelo', { nome: m.nome || BJ_T.t('comercial.js.modelo') }),
        BJ_T.t('comercial.js.confirmar_publico', { origem }),
      ];
      if (amostra.length) linhas.push(BJ_T.t('comercial.js.confirmar_amostra', { lista: amostra.join(', ') + (resto > 0 ? ' ' + BJ_T.t('comercial.js.confirmar_amostra_mais', { n: resto }) : '') }));

      return linhas.join('\n');
    }

    // dc L.560: sem destinatário, a mensagem; senão o confirm literal e o pedido ao servidor.
    function enviarCampanha() {
      if (edicao) { salvarEdicao(); return; }
      const pronto = esperaDaContagem !== null || !contagem ? contar() : Promise.resolve(true);
      pronto.then(valeu => {
        if (!valeu) return;
        if (!contagem || !contagem.destinatarios) { avisar(BJ_T.t('comercial.js.sem_destinatario'), 'erro'); return; }
        const agenda = el('[data-mc-cp-agenda]').value;
        const m = atual();
        const pergunta = agenda
          ? BJ_T.t('comercial.js.confirmar_envio_em', { assunto: m.assunto || '', n: contagem.destinatarios, quando: agenda.replace('T', ' ') })
          : BJ_T.t('comercial.js.confirmar_envio_agora', { assunto: m.assunto || '', n: contagem.destinatarios });
        // Chave desligada: não bloqueia, só avisa que a campanha fica esperando.
        const aviso = envioLigado === false ? BJ_T.t('comercial.js.envio_campanha_esperando') + '\n\n' : '';
        return perguntar({
          titulo: BJ_T.t(agenda ? 'comercial.js.enviar_titulo_agendar' : 'comercial.js.enviar_titulo'), icone: 'bi-send',
          texto: aviso + pergunta + '\n\n' + resumoDoEnvio(m, contagem), botao: BJ_T.t(agenda ? 'comercial.js.enviar_botao_agendar' : 'comercial.js.enviar_botao'),
          escolha: escolhaDaBaseLegal(),
        }).then(baseLegal => {
          if (!baseLegal) return;
          if (!chave) chave = novaChave();
          const botao = el('[data-mc-cp-enviar]');
          botao.disabled = true;
          avisar(BJ_T.t('comercial.js.enviando'));
          // O que outras partes da Central acrescentam ao envio (ex.: a confirmação de leitura da F3g, do 0d): os ganchos
          // globais, só na instância `com` (F3h), e os desta instância, pendurados na raiz (`raiz.mcExtrasDoEnvio`).
          const globais = (M.ganchos && window.McCampanha && window.McCampanha.extrasDoEnvio) || [];
          const extras = [...globais, ...(raiz.mcExtrasDoEnvio || [])].map(f => { try { return f() || {}; } catch (x) { return {}; } });
          postar(ROTAS.urlCampanha, Object.assign(pedidoDoPublico(), ...extras, { chave, modelo: pedido(), frequencia, agendar: agenda, baseLegal }, CENTRAL_DO_MED ? { central: 'med' } : {}))
            .then(r => {
              chave = '';
              el('[data-mc-cp-agenda]').value = '';
              desenharFrequencia();
              avisar(r.mensagem, 'ok');
              // A mensagem já saiu (ou está programada): nada a perder, e o rascunho dela não volta ao recarregar.
              sujo = false;
              gravarRascunho();
              document.dispatchEvent(new CustomEvent('mc:campanha-confirmada'));
            })
            .catch(e => avisar(e.message, 'erro'))
            .finally(() => { botao.disabled = false; });
        });
      });
    }

    /* M5.3: "Salvar alterações". O servidor confere de novo que a campanha ainda não começou a sair; a recusa vai à mensagem e o
       editor continua em edição. */
    function salvarEdicao() {
      if (!edicao) return;
      const botao = el('[data-mc-cp-enviar]');
      botao.disabled = true;
      avisar(BJ_T.t('comercial.js.salvando'));
      postar(ROTAS.urlEditar.replace(MARCADOR_DO_ID, String(edicao.id)), { modelo: pedido(), frequencia, agendar: el('[data-mc-cp-agenda]').value })
        .then(r => {
          sairDaEdicao();
          avisar(r.mensagem, 'ok');
          // O Relatório recarrega na aba em que está (a editada continua à vista); `mc:relatorio-recarregar` iria para Enviadas.
          document.dispatchEvent(new CustomEvent('mc:campanha-confirmada'));
        })
        .catch(e => avisar(e.message, 'erro'))
        .finally(() => { botao.disabled = false; });
    }

    // O público fica travado (desabilitado, sem seleção) com o motivo escrito ao lado; sair da edição o devolve.
    function travarPublico(travar) {
      raiz.querySelectorAll('[data-mc-cp-publico], [data-mc-cf-abrir], [data-mc-cf-campo], [data-mc-cf-atalho], [data-mc-cf-limpar], [data-mc-cp-csv-arquivo], [data-mc-cp-individual], [data-mc-cp-lead-add]').forEach(x => { x.disabled = travar; });
      if (travar) {
        raiz.querySelectorAll('[data-mc-cp-publico]').forEach(b => { b.setAttribute('aria-pressed', 'false'); const n = b.querySelector('[data-mc-cp-n]'); if (n) n.textContent = ''; });
        el('[data-mc-cp-dest]').textContent = '';
        const relatorio = el('[data-mc-cp-csv-rel]');
        if (relatorio) relatorio.hidden = true;
      }
      const motivo = el('[data-mc-cp-publico-motivo]');
      if (motivo) motivo.hidden = !travar;
    }

    function entrarNaEdicao(id, d) {
      const m = d.modelo || {};
      clearTimeout(esperaDoRascunho);
      esperaDoRascunho = null;
      edicao = { id: id, nome: d.nome || m.assunto || '', antes: { mk: mk } };
      if (modelos.some(x => x.chave === m.chave)) mk = m.chave;
      // O modelo próprio não é o desta cópia: sem `proprio`, os botões de salvar e excluir modelo não aparecem.
      ed = Object.assign({}, m, { proprio: false, editado: false });
      sujo = false;
      frequencia = ['unica', 'semanal', 'quinzenal', 'mensal'].includes(d.frequencia) ? d.frequencia : 'unica';
      el('[data-mc-cp-agenda]').value = d.agendar || '';
      contagem = null;
      pedidoDaContagem++;
      clearTimeout(esperaDaContagem);
      esperaDaContagem = null;
      raiz.classList.add('mc-cp-em-edicao');
      el('[data-mc-cp-edicao-txt]').textContent = BJ_T.t('comercial.js.edicao_faixa', { nome: edicao.nome });
      el('[data-mc-cp-edicao]').hidden = false;
      travarPublico(true);
      programar(false);
      desenhar();
      desenharFrequencia();
      avisar(BJ_T.t('comercial.js.edicao_aberta'));
      raiz.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    // Volta ao editor normal: sem campanha em edição, sem mensagem a perder, o modelo de antes e o público de volta.
    function sairDaEdicao() {
      const antes = edicao ? edicao.antes : { mk: mk };
      edicao = null;
      raiz.classList.remove('mc-cp-em-edicao');
      el('[data-mc-cp-edicao]').hidden = true;
      travarPublico(false);
      programar(false);
      frequencia = 'unica';
      el('[data-mc-cp-agenda]').value = '';
      mk = modelos.some(x => x.chave === antes.mk) ? antes.mk : 'convite';
      ed = null;
      sujo = false;
      desenhar();
      desenharFrequencia();
      desenharPublicos();
      contar();
    }

    function cancelarEdicao() {
      if (!edicao) return;
      const sair = () => { sairDaEdicao(); avisar(BJ_T.t('comercial.js.edicao_cancelada')); };
      if (!sujo) { sair(); return; }
      perguntar({
        titulo: BJ_T.t('comercial.js.edicao_titulo_sair'), icone: 'bi-exclamation-triangle', cor: PERIGO,
        texto: BJ_T.t('comercial.js.edicao_confirmar_sair'), botao: BJ_T.t('comercial.js.edicao_botao_sair'),
      }).then(ok => { if (ok) sair(); });
    }

    /* A1/B4: outro arquivo zera a contagem do anterior (resumo, filtro e cartão) antes de contar de novo; a resposta
       atrasada de uma contagem antiga é descartada por `pedidoDaContagem`. Lê em UTF-8; se vier caractere inválido
       (U+FFFD, CSV salvo pelo Excel em Windows-1252), relê como windows-1252. */
    let leituraDoCsv = 0;
    function lerCsv(arquivo) {
      // Dois arquivos trocados depressa: só o último lido vale (a leitura do anterior pode terminar depois).
      const leitura = ++leituraDoCsv;
      const aplicar = texto => { if (leitura === leituraDoCsv) aplicarCsv(texto, arquivo.name); };
      const leitor = new FileReader();
      leitor.onload = () => {
        const texto = String(leitor.result);
        if (texto.indexOf('\uFFFD') !== -1 && leitor.encodingUsado !== 'windows-1252') {
          const novo = new FileReader();
          novo.encodingUsado = 'windows-1252';
          novo.onload = () => aplicar(String(novo.result));
          novo.readAsText(arquivo, 'windows-1252');
          return;
        }
        aplicar(texto);
      };
      leitor.readAsText(arquivo, 'UTF-8');
    }

    function aplicarCsv(texto, nome) {
      pedidoDaContagem++;
      contagem = null;
      csvTexto = texto;
      csvNome = nome;
      desenharPublicos();
      contar();
    }

    function desenharGrade() {
      if (!elModelos) return; // modo venda: sem o seletor de modelo (dc `cmMostraModelo`)
      elModelos.innerHTML = modelos.map(m => '<button type="button" class="mc-cp-modelo" id="' + P + '-cp-modelo-' + slug(m.chave) + '" name="' + P + '-cp-modelo-' + slug(m.chave) + '" data-mc-cp-modelo="' + esc(m.chave) + '" aria-pressed="' + (m.chave === mk) + '">'
        + '<i class="bi ' + esc(icone(m.icone)) + '" aria-hidden="true"></i>' + esc(m.nome) + '</button>').join('');
      elModelos.removeAttribute('aria-busy');
    }

    function desenharBlocos() {
      elLista.innerHTML = blocos().map((b, i) => {
        const [rot, ic] = TIPOS[b.t] || ['', 'bi-square'];
        const temA = b.t !== 'divisor';
        const temB = b.t === 'botao' || b.t === 'colunas' || b.t === 'imagem';
        const ib = P + '-cp-bloco-' + i;
        return '<div class="mc-cp-bloco" data-mc-cp-bloco="' + i + '">'
          + '<div class="mc-cp-bloco-cabeca"><i class="bi ' + esc(ic) + '" aria-hidden="true"></i><span class="mc-cp-bloco-rot">' + esc(rot) + '</span>'
          + '<button type="button" class="mc-cp-bloco-btn" id="' + ib + '-subir" name="' + ib + '-subir" title="' + esc(BJ_T.t('comercial.js.bloco_subir')) + '" aria-label="' + esc(BJ_T.t('comercial.js.bloco_subir')) + '" data-mc-cp-mover="-1"><i class="bi bi-arrow-up" aria-hidden="true"></i></button>'
          + '<button type="button" class="mc-cp-bloco-btn" id="' + ib + '-descer" name="' + ib + '-descer" title="' + esc(BJ_T.t('comercial.js.bloco_descer')) + '" aria-label="' + esc(BJ_T.t('comercial.js.bloco_descer')) + '" data-mc-cp-mover="1"><i class="bi bi-arrow-down" aria-hidden="true"></i></button>'
          + '<button type="button" class="mc-cp-bloco-btn mc-cp-bloco-rm" id="' + ib + '-remover" name="' + ib + '-remover" title="' + esc(BJ_T.t('comercial.js.bloco_remover')) + '" aria-label="' + esc(BJ_T.t('comercial.js.bloco_remover')) + '" data-mc-cp-remover><i class="bi bi-x-lg" aria-hidden="true"></i></button></div>'
          + (temA ? '<textarea class="mc-cp-bloco-a" id="' + ib + '-a" name="' + ib + '-a" rows="2" data-mc-cp-lado="a" aria-label="' + esc(BJ_T.t('comercial.js.bloco_campo_a', { n: i + 1, tipo: rot })) + '" placeholder="' + esc(PH_A[b.t] || '') + '">' + esc(b.a || '') + '</textarea>' : '')
          + (temB ? '<textarea class="mc-cp-bloco-b" id="' + ib + '-b" name="' + ib + '-b" rows="1" data-mc-cp-lado="b" aria-label="' + esc(BJ_T.t('comercial.js.bloco_campo_b', { n: i + 1, tipo: rot })) + '" placeholder="' + esc(PH_B[b.t] || BJ_T.t('comercial.js.ph_imagem_descricao')) + '">' + esc(b.b || '') + '</textarea>' : '')
          + '</div>';
      }).join('');
    }

    function desenharNovos() {
      el('[data-mc-cp-novos]').innerHTML = Object.keys(TIPOS).map(k => '<button type="button" class="mc-cp-novo" id="' + P + '-cp-novo-bloco-' + slug(k) + '" name="' + P + '-cp-novo-bloco-' + slug(k) + '" data-mc-cp-novo-bloco="' + esc(k) + '">'
        + '<i class="bi bi-plus" aria-hidden="true"></i><i class="bi ' + esc(TIPOS[k][1]) + '" aria-hidden="true"></i>' + esc(TIPOS[k][0]) + '</button>').join('');
    }

    // Os campos do modelo em edição (dc L.546, L.555): simples, blocos ou HTML importado; o nome só no próprio.
    function desenharEditor() {
      const m = atual();
      raiz.querySelectorAll('[data-mc-cp-campo]').forEach(c => { c.value = m[c.dataset.mcCpCampo] || ''; });
      raiz.querySelectorAll('[data-mc-cp-so-proprio]').forEach(x => { x.hidden = !m.proprio; });
      raiz.querySelectorAll('[data-mc-cp-so-fixo]').forEach(x => { x.hidden = !!m.proprio; });
      // M5.8: "Voltar ao padrão" só no modelo padrão que o Master já editou.
      raiz.querySelectorAll('[data-mc-cp-so-editado]').forEach(x => { x.hidden = !m.editado; });
      el('[data-mc-cp-simples]').hidden = m.modo !== 'simples';
      el('[data-mc-cp-blocos]').hidden = m.modo !== 'blocos';
      el('[data-mc-cp-html]').hidden = m.modo !== 'html';
      desenharImagem();
      desenharBlocos();
    }

    function desenhar() {
      desenharGrade();
      desenharEditor();
      atualizarPrevia();
      gravarRascunho();
    }

    function agendarPrevia() {
      clearTimeout(espera);
      espera = setTimeout(atualizarPrevia, 400);
    }

    function atualizarPrevia() {
      clearTimeout(espera);
      espera = null;
      if (!base()) return Promise.resolve('');
      const numero = ++pedidoDaPrevia;
      // O público escolhido vai junto do exemplo, para o rodapé da prévia dizer por que a pessoa recebe (a mesma frase do envio).
      const exemplo = contagem && contagem.exemplo ? { exemplo: Object.assign({}, contagem.exemplo, { publico }) } : {};
      return postar(ROTAS.urlPrevia, Object.assign(pedido(), exemplo, { nomeDaPrevia })).then(r => {
        if (numero === pedidoDaPrevia) { elPrevia.srcdoc = r.html; ultimaPrevia = r.html; }
        return r.html;
      }).catch(e => { avisar(e.message, 'erro'); return ''; });
    }

    function trocarBlocos(lista) {
      ed = Object.assign({}, ed, { blocos: lista });
      desenharBlocos();
      agendarRascunho();
      agendarPrevia();
    }

    function carregarPrimeira() {
      if (carregado) return Promise.resolve();
      if (!primeiraCarga) primeiraCarga = carregar().finally(() => { primeiraCarga = null; });
      return primeiraCarga;
    }

    function carregar(escolher) {
      return fetch(ROTAS.urlModelos, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then(r => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
        .then(d => {
          carregado = true;
          modelos = (d.modelos || []).filter(m => !M.modelos || m.proprio || M.modelos.includes(m.chave));
          if (escolher) mk = escolher;
          if (!modelos.some(m => m.chave === mk)) mk = 'convite';
          ed = null;
          const recuperado = rascunhoLido ? null : lerRascunho();
          rascunhoLido = true;
          if (recuperado && modelos.some(m => m.chave === recuperado.mk)) {
            mk = recuperado.mk;
            ed = recuperado.ed;
            sujo = true;
          }
          desenhar();
          if (ed && recuperado) {
            const quando = new Date(Number(recuperado.em) || Date.now()).toLocaleString(document.documentElement.lang || 'pt-BR', { dateStyle: 'short', timeStyle: 'short' });
            avisar(BJ_T.t('comercial.js.rascunho_recuperado', { quando }));
          }
          // spec §11: a contagem depende do modelo, que o carregamento pode ter trocado.
          contar();
        })
        .catch(() => avisar(BJ_T.t('comercial.js.modelos_erro_carregar'), 'erro'));
    }

    function aposSalvar(r) {
      avisar(r.mensagem || BJ_T.t('comercial.js.modelo_salvo'), 'ok');
      return carregar(r.modelo.chave);
    }

    function salvar() {
      const m = atual();
      avisar(BJ_T.t('comercial.js.salvando'));
      // M5.8: o próprio salva pelo id; o padrão (editado ou não) pelo código dele, e o servidor grava a versão do Master.
      postar(ROTAS.urlSalvar.replace('xidx', encodeURIComponent(m.proprio ? m.id : m.chave)), pedido()).then(aposSalvar).catch(e => avisar(e.message, 'erro'));
    }

    // M5.8: apaga a versão do Master de um modelo padrão (com confirmação); o texto do sistema volta.
    function voltarAoPadrao() {
      const m = atual();
      if (m.proprio || !m.editado) return;
      perguntar({
        titulo: BJ_T.t('comercial.js.voltar_padrao_titulo'), icone: 'bi-arrow-counterclockwise', cor: PERIGO,
        texto: BJ_T.t('comercial.js.confirmar_voltar_padrao', { nome: m.nome }), botao: BJ_T.t('comercial.js.voltar_padrao_botao'),
      }).then(ok => {
        if (!ok) return;
        avisar(BJ_T.t('comercial.js.salvando'));
        postar(ROTAS.urlPadrao.replace('xchavex', encodeURIComponent(m.chave)))
          .then(() => { ed = null; avisar(BJ_T.t('comercial.js.modelo_voltou_padrao', { nome: m.nome }), 'ok'); return carregar(m.chave); })
          .catch(e => avisar(e.message, 'erro'));
      });
    }

    function excluir() {
      const m = atual();
      if (!m.proprio) return;
      perguntar({
        titulo: BJ_T.t('comercial.js.excluir_modelo_titulo'), icone: 'bi-trash3', cor: PERIGO,
        texto: BJ_T.t('comercial.js.confirmar_excluir_modelo', { nome: m.nome }), botao: BJ_T.t('comercial.js.botao_excluir'),
      }).then(ok => {
        if (!ok) return;
        avisar(BJ_T.t('comercial.js.salvando'));
        postar(ROTAS.urlExcluir.replace('xidx', encodeURIComponent(m.id))).then(() => { avisar(BJ_T.t('comercial.js.modelo_excluido', { nome: m.nome }), 'ok'); return carregar('convite'); }).catch(e => avisar(e.message, 'erro'));
      });
    }

    function importar(arquivo) {
      const leitor = new FileReader();
      leitor.onload = () => postar(ROTAS.urlCriar, { acao: 'importar', arquivo: arquivo.name, html: String(leitor.result) })
        .then(aposSalvar).catch(e => avisar(e.message, 'erro'));
      leitor.readAsText(arquivo);
    }

    // dc L.558: o HTML do e-mail num arquivo email-CHAVE.html, SEMPRE com o exemplo fixo ("Dra. Ana",
    // teste@bluejus.com.br): o arquivo baixado não leva o endereço nem o link de descadastro de uma pessoa real.
    function baixar() {
      postar(ROTAS.urlPrevia, pedido()).then(r => r.html).catch(e => { avisar(e.message, 'erro'); return ''; }).then(html => {
        if (!html) return;
        avisar(BJ_T.t('comercial.js.baixar_ok', { arquivo: 'email-' + (atual().chave || 'campanha') + '.html' }), 'ok');
        const a = document.createElement('a');
        a.href = window.URL.createObjectURL(new Blob([html], { type: 'text/html' }));
        a.download = 'email-' + (atual().chave || 'campanha') + '.html';
        document.body.appendChild(a);
        a.click();
        a.remove();
        window.setTimeout(() => window.URL.revokeObjectURL(a.href), 1000);
      });
    }

    raiz.addEventListener('click', e => {
      if (e.target.closest('[data-mc-cp-edicao-cancelar]')) { cancelarEdicao(); return; }
      // M5.3: na edição, o modelo da campanha não troca e os modelos não são mexidos (a troca zeraria a cópia em edição).
      if (edicao && e.target.closest('[data-mc-cp-modelo], [data-mc-cp-novo], [data-mc-cp-duplicar], [data-mc-cp-salvar], [data-mc-cp-salvar-como], [data-mc-cp-voltar-padrao], [data-mc-cp-excluir]')) { avisar(BJ_T.t('comercial.js.edicao_bloqueio'), 'erro'); return; }
      const modelo = e.target.closest('[data-mc-cp-modelo]');
      // dc L.542: trocar de modelo não limpa a mensagem.
      if (modelo) {
        podeDescartar().then(ok => { if (ok) { mk = modelo.dataset.mcCpModelo; ed = null; desenhar(); contar(); } });
        return;
      }
      const botaoDoPublico = e.target.closest('[data-mc-cp-publico]');
      if (botaoDoPublico) { publico = botaoDoPublico.dataset.mcCpPublico; desenharPublicos(); contar(); return; }
      if (e.target.closest('[data-mc-cp-lead-add]')) { cadastrarContatos(); return; }
      const botaoDaFrequencia = e.target.closest('[data-mc-cp-freq]');
      if (botaoDaFrequencia) { frequencia = botaoDaFrequencia.dataset.mcCpFreq; if (edicao) sujo = true; desenharFrequencia(); return; }
      if (e.target.closest('[data-mc-cp-enviar]')) { enviarCampanha(); return; }
      if (e.target.closest('[data-mc-cf-abrir]')) { abrirFiltro(); return; }
      if (e.target.closest('[data-mc-cp-descad]')) { document.dispatchEvent(new CustomEvent('mc:descadastrados-abrir')); return; }
      if (e.target.closest('[data-mc-cp-img-rm]')) { trocarImagem(''); return; }
      const emoji = e.target.closest('[data-mc-cp-emoji]');
      if (emoji) { inserirEmoji(emoji.dataset.mcCpEmoji); return; }
      if (e.target.closest('[data-mc-cp-mais]')) { programar(el('[data-mc-cp-programar]').hidden); return; }
      if (e.target.closest('[data-mc-cp-concluir]')) { programar(false); return; }
      if (e.target.closest('[data-mc-cp-ver]')) { verComoChega('pc'); return; }
      const aparelho = e.target.closest('[data-mc-cp-ver-dev]');
      if (aparelho) { verComoChega(aparelho.dataset.mcCpVerDev); return; }
      if (e.target.closest('[data-mc-cp-ver-fechar]')) { verComoChega(null); return; }
      if (e.target.closest('[data-mc-cp-salvar-como]')) { salvarComoMeu(); return; }
      const atalho = e.target.closest('[data-mc-cf-atalho]');
      if (atalho) { usarAtalho(atalho); return; }
      if (e.target.closest('[data-mc-cf-limpar]')) { filtro = {}; desenharFiltro(); contar(); return; }
      const bloco = e.target.closest('[data-mc-cp-bloco]');
      const i = bloco ? parseInt(bloco.dataset.mcCpBloco, 10) : -1;
      const mover = e.target.closest('[data-mc-cp-mover]');
      if (mover && i >= 0) {
        const lista = blocos();
        const j = i + parseInt(mover.dataset.mcCpMover, 10);
        if (j < 0 || j >= lista.length) return;
        [lista[i], lista[j]] = [lista[j], lista[i]];
        trocarBlocos(lista);
        return;
      }
      if (e.target.closest('[data-mc-cp-remover]') && i >= 0) { trocarBlocos(blocos().filter((_, j) => j !== i)); return; }
      const novo = e.target.closest('[data-mc-cp-novo-bloco]');
      if (novo) { trocarBlocos(blocos().concat({ t: novo.dataset.mcCpNovoBloco, a: '', b: '' })); return; }
      if (e.target.closest('[data-mc-cp-novo]')) { podeDescartar().then(ok => { if (ok) postar(ROTAS.urlCriar, { acao: 'novo' }).then(aposSalvar).catch(err => avisar(err.message, 'erro')); }); return; }
      if (e.target.closest('[data-mc-cp-duplicar]')) { postar(ROTAS.urlCriar, { acao: 'duplicar', modelo: pedido() }).then(aposSalvar).catch(err => avisar(err.message, 'erro')); return; }
      if (e.target.closest('[data-mc-cp-salvar]')) { salvar(); return; }
      if (e.target.closest('[data-mc-cp-voltar-padrao]')) { voltarAoPadrao(); return; }
      if (e.target.closest('[data-mc-cp-excluir]')) { excluir(); return; }
      if (e.target.closest('[data-mc-cp-baixar]')) { baixar(); return; }
      if (e.target.closest('[data-mc-cp-csv-baixar]')) { baixarRecusadas(); return; }
      // O ícone de teste abre o modal do comercial-teste.js (F3f, dc L497-498); o envio é feito lá.
    });

    raiz.addEventListener('input', e => {
      const campo = e.target.closest('[data-mc-cp-campo]');
      if (campo && campo.dataset.mcCpCampo === 'selo') {
        // dc 21.10 L660: o selo em maiúsculas ao digitar.
        const posicao = campo.selectionStart;
        campo.value = campo.value.toUpperCase();
        if (posicao !== null) campo.setSelectionRange(posicao, posicao);
      }
      if (campo) { editar(campo.dataset.mcCpCampo, campo.value); return; }
      if (e.target.closest('[data-mc-cp-nome-previa]')) { nomeDaPrevia = e.target.value.trim(); agendarPrevia(); return; }
      if (e.target.closest('[data-mc-cp-individual]')) { individual = e.target.value; agendarContagem(); return; }
      const campoDoFiltro = e.target.closest('input[data-mc-cf-campo]');
      if (campoDoFiltro) { filtro[campoDoFiltro.dataset.mcCfCampo] = campoDoFiltro.value; agendarContagem(); return; }
      const lado = e.target.closest('[data-mc-cp-lado]');
      const bloco = e.target.closest('[data-mc-cp-bloco]');
      if (lado && bloco) {
        const lista = blocos();
        const i = parseInt(bloco.dataset.mcCpBloco, 10);
        if (!lista[i]) return;
        lista[i][lado.dataset.mcCpLado] = lado.value;
        ed = Object.assign({}, ed, { blocos: lista });
        agendarRascunho();
        agendarPrevia();
      }
    });

    raiz.addEventListener('change', e => {
      if (e.target.closest('[data-mc-cp-agenda]')) { if (edicao) sujo = true; desenharFrequencia(); return; }
      const selectDoFiltro = e.target.closest('select[data-mc-cf-campo]');
      if (selectDoFiltro) { filtro[selectDoFiltro.dataset.mcCfCampo] = selectDoFiltro.value; desenharFiltro(); contar(); return; }
      const csv = e.target.closest('[data-mc-cp-csv-arquivo]');
      if (csv) {
        if (csv.files && csv.files[0]) lerCsv(csv.files[0]);
        csv.value = '';
        return;
      }
      const imagem = e.target.closest('[data-mc-cp-img-arquivo]');
      if (imagem) {
        if (imagem.files && imagem.files[0]) lerImagem(imagem.files[0]);
        imagem.value = '';
        return;
      }
      const entrada = e.target.closest('[data-mc-cp-importar]');
      if (!entrada || !entrada.files || !entrada.files[0]) return;
      if (edicao) { avisar(BJ_T.t('comercial.js.edicao_bloqueio'), 'erro'); entrada.value = ''; return; }
      // Importar abre o modelo novo no editor: com edição a perder, pergunta antes (M5.15).
      const arquivo = entrada.files[0];
      entrada.value = '';
      podeDescartar().then(ok => { if (ok) importar(arquivo); });
    });

    /* O N do botão "Descadastrados (N)" vem do resumo da F3c (0d). */
    document.addEventListener('mc:resumo', e => {
      const n = el('[data-mc-cp-descad-n]');
      if (n && e.detail && Number.isFinite(e.detail.descadastrados)) n.textContent = String(e.detail.descadastrados);
    });
    /* dc 21.10 L293: um fundo de tela inteira fecha o PROGRAMAR ENVIO; aqui, o clique fora dele e do botão da seta. */
    document.addEventListener('click', e => {
      const janela = el('[data-mc-cp-programar]');
      if (janela.hidden || janela.contains(e.target) || e.target.closest('[data-mc-cp-mais]')) return;
      programar(false);
    });
    document.addEventListener('keydown', e => {
      if (e.key !== 'Escape') return;
      if (!el('[data-mc-cp-ver-janela]').hidden) verComoChega(null);
      if (!el('[data-mc-cp-programar]').hidden) programar(false);
    });
    /* Para as outras partes da Central: o modal de teste da F3f (7d) lê o modelo que o editor mostra, no formato que o POST
       de teste recebe; a F3g (0d) registra o que vai junto no envio. Cada raiz também expõe o próprio modelo
       (`raiz.mcModeloAtual`), para quem atende um clique ler o da instância de onde ele veio, não o da seção Comercial. */
    raiz.mcModeloAtual = () => pedido();
    if (M.ganchos) {
      window.McCampanha = Object.assign(window.McCampanha || {}, {
        modeloAtual: () => pedido(),
        // F3g (0d): funções que devolvem um objeto para mesclar no corpo do "Enviar campanha".
        extrasDoEnvio: (window.McCampanha && window.McCampanha.extrasDoEnvio) || [],
      });
      /* F4 (dc 05 VS 21.10.26 L680): o "Ver mensagem" das Datas comemorativas abre o modelo `data-<id>` aqui, com o
         aviso, como o `cmM` + `cmMsg` do dc. Antes da grade carregar, carrega já com ele escolhido. */
      document.addEventListener('mc:modelo-abrir', e => {
        const d = e.detail || {};
        if (typeof d.chave !== 'string' || !d.chave) return;
        // M5.15: "Ver mensagem" não substitui o editor sem avisar; com edição (ou rascunho recuperado), pergunta antes.
        const abrir = () => {
          if (!modelos.some(m => m.chave === d.chave)) return;
          if (edicao) { avisar(BJ_T.t('comercial.js.edicao_bloqueio'), 'erro'); return; }
          podeDescartar().then(ok => {
            if (!ok) { avisar(BJ_T.t('comercial.js.rascunho_mantido')); return; }
            mk = d.chave;
            ed = null;
            desenhar();
            contar();
            avisar(String(d.aviso || ''));
            raiz.scrollIntoView({ behavior: 'smooth', block: 'start' });
          });
        };
        // Antes da grade carregar, carrega primeiro (o rascunho volta) e só então pergunta e abre.
        if (carregado) abrir(); else carregarPrimeira().then(abrir);
      });
    }

    if (M.ganchos) {
      /* M5.3: o "Editar campanha" do Relatório. Antes de entrar, a regra do rascunho (M5.15): com mensagem a perder, pergunta. */
      document.addEventListener('mc:editar-campanha', e => {
        const id = e.detail ? Number(e.detail.id) : 0;
        if (!Number.isInteger(id) || id <= 0) return;
        const abrir = () => {
          podeDescartar().then(ok => {
            if (!ok) { avisar(BJ_T.t('comercial.js.rascunho_mantido')); return; }
            fetch(ROTAS.urlEdicao.replace(MARCADOR_DO_ID, String(id)), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
              .then(r => r.json().catch(() => ({})).then(j => (r.ok ? j : Promise.reject(new Error(j.erro || BJ_T.t('comercial.js.erro_concluir'))))))
              .then(d => entrarNaEdicao(id, d))
              .catch(err => { avisar(err.message, 'erro'); raiz.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
          });
        };
        if (carregado) abrir(); else carregarPrimeira().then(abrir);
      });
    }

    // dc L258/L268: os números dos passos do modo (o Twig já escreve os mesmos; aqui a tabela manda).
    raiz.querySelectorAll('[data-mc-cp-passo-n]').forEach(n => { n.textContent = String(M.passos[n.dataset.mcCpPassoN] || n.textContent); });
    desenharNovos();
    desenharFrequencia();
    const painel = document.getElementById('master-painel');
    if (painel) {
      painel.addEventListener('mp:secao', e => { if (e.detail && e.detail.sec === M.secao && !carregado) carregarPrimeira(); });
    }
    if (new RegExp('[#&]sec=' + M.secao + '\\b').test(location.hash)) carregarPrimeira();
    // Recarregar ou fechar logo depois da última tecla: grava o que o atraso de 800 ms ainda não gravou.
    window.addEventListener('pagehide', () => { if (esperaDoRascunho) gravarRascunho(); });
  }

  document.querySelectorAll('[data-mc-campanha]').forEach(iniciar);
})();
