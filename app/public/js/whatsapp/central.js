/* WhatsApp, Central de atendimento (PR 2.2 e 2.3). O Twig (_central.html.twig) traz o esqueleto; aqui a tela busca o
   JSON do servidor e preenche lista, KPIs, chips, busca e conversa. Comportamento tirado do JS do desenho (22 -
   WhatsApp - VS 17.12.26.dc.html): filtros, ordenação, divisor, atalhos, rascunhos, compositor. Todo texto vindo do
   JSON entra por textContent (nunca innerHTML com dado). PR 2.3: engrenagem (cfgItens L1269), botão direito da
   conversa (cvMenuItens L1415), três pontinhos (keb L1476), transferir e finalizar no cabeçalho, etiquetas, respostas
   rápidas (no "+", na janela e no atalho / da caixa, B9) e as janelas rap, etq e trans (mdOpc L1614). PR 3.1: na
   engrenagem, só do primário, Importar contatos (entrega a planilha à aba Envios) e as três planilhas. Código do
   dia: o selo do balão (F64) e os dois envios do modal (F120, evento whatsapp:seguranca). Fora: emoji,
   menu de mensagem, painel Dados do contato, pasta, bloquear, exportar, auditoria, "digitando". */
(function () {
  'use strict';

  const raiz = document.querySelector('[data-whatsapp-central]');
  if (!raiz) {
    return;
  }

  const URL_CONVERSAS = raiz.dataset.urlConversas;
  const URL_CONVERSA = raiz.dataset.urlConversa;
  const URL_LIDA = raiz.dataset.urlLida;
  const URL_RESPONDER = raiz.dataset.urlResponder;
  const URL_NOTA = raiz.dataset.urlNota;
  const URL_SEGURANCA = raiz.dataset.urlSeguranca;
  const URL_ACAO = raiz.dataset.urlAcao;
  const URL_TRANSFERIR = raiz.dataset.urlTransferir;
  const URL_ETIQUETAR = raiz.dataset.urlEtiquetarConversa;
  const URL_TODAS_LIDAS = raiz.dataset.urlTodasLidas;
  const URL_ETIQUETAS = raiz.dataset.urlEtiquetas;
  const URL_RESPOSTAS = raiz.dataset.urlRespostas;
  const URL_RESPOSTA = raiz.dataset.urlResposta;
  const URL_RESPOSTA_EXCLUIR = raiz.dataset.urlRespostaExcluir;
  const URL_EQUIPE = raiz.dataset.urlEquipe;
  const ESCRITORIO = raiz.dataset.escritorio || '';
  const CSRF = raiz.dataset.csrf;
  // "Ver como colaborador" (F41, js/whatsapp/ver-como.js): a tela é a do colaborador, só para leitura.
  const VENDO_COMO = raiz.dataset.verComo === '1';
  let EU = { id: 0, nome: '', primario: false };
  try {
    EU = JSON.parse(raiz.dataset.eu || '{}') || EU;
  } catch (e) { /* mantém o padrão */ }

  const K = {
    larg: 'bj-wa-larg',
    rasc: 'bj-wa-rascunhos',
    prev: 'bj-wa-prev',
    ord: 'bj-wa-ord',
    verfim: 'bj-wa-verfim',
    som: 'bj-wa-som'
  };
  const LARG_PADRAO = 324;
  const INTERVALO_MS = 5000;
  const ESPERA_BUSCA_MS = 300;

  // ---------- localStorage ----------
  function ler(chave, padrao) {
    try {
      const v = window.localStorage.getItem(chave);
      return v === null ? padrao : JSON.parse(v);
    } catch (e) {
      return padrao;
    }
  }
  function gravar(chave, valor) {
    try {
      window.localStorage.setItem(chave, JSON.stringify(valor));
    } catch (e) { /* sem armazenamento: segue sem lembrar */ }
  }

  // ---------- DOM ----------
  const $ = function (sel) { return raiz.querySelector(sel); };
  const $$ = function (sel) { return Array.from(raiz.querySelectorAll(sel)); };
  const elLista = $('[data-lista]');
  const elBusca = $('[data-busca]');
  const elFaixa = $('[data-filtro-faixa]');
  const elFaixaTxt = $('[data-filtro-txt]');
  const elChipsBarra = $('[data-chips-barra]');
  const elChips = $('[data-chips]');
  const elConvs = $('[data-convs]');
  const elDivisor = $('[data-divisor]');
  const elTopo = $('[data-chat-topo]');
  const elMsgs = $('[data-msgs]');
  const elEnv = $('[data-env]');
  const elVazio = $('[data-vazio]');
  const elAvisos = $('[data-avisos]');
  const elTexto = $('[data-texto]');
  const elEnviar = $('[data-enviar]');
  const elMais = $('[data-mais]');

  function el(tag, cls, texto) {
    const n = document.createElement(tag);
    if (cls) {
      n.className = cls;
    }
    if (texto !== undefined && texto !== null) {
      n.textContent = texto;
    }
    return n;
  }
  function icone(nome, estilo) {
    const i = document.createElement('i');
    i.className = 'bi ' + nome;
    if (estilo) {
      i.setAttribute('style', estilo);
    }
    return i;
  }
  // Dica do desenho (data-tip); o title repete o texto para quando a dica azul não está carregada.
  function dica(no, texto) {
    no.setAttribute('data-tip', texto);
    no.title = texto;
    return no;
  }

  // ---------- estado ----------
  const estado = {
    filtro: 'todas',
    termo: '',
    conversas: [],
    kpis: { abertas: 0, naoresp: 0, sem: 0, minhas: 0 },
    contadores: {},
    busca: null,
    carregouLista: false,
    selId: null,
    conv: null,
    msgs: [],
    nota: false,
    enviando: false,
    erro: '',
    prev: ler(K.prev, false) === true,
    ord: ler(K.ord, true) !== false,
    verfim: ler(K.verfim, true) !== false,
    larg: LARG_PADRAO,
    aba: 'at',
    visiveis: [],
    verArq: false,
    som: ler(K.som, true) !== false,
    etiquetas: [],
    respostas: [],
    equipe: [],
    naoLidaManual: null
  };
  let seqLista = 0;
  let seqConversa = 0;
  let assinaturaLista = '';
  let assinaturaAvisos = '';
  let nosMsgs = new Map();
  let timerBusca = null;

  // ---------- formatação (helpers do desenho) ----------
  function dt(iso) {
    return iso ? new Date(iso) : null;
  }
  function hm(iso) {
    const d = dt(iso);
    return d ? String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0') : '';
  }
  function mesmoDia(a, b) {
    return a.toDateString() === b.toDateString();
  }
  function rotuloDia(iso) {
    const d = dt(iso);
    const hoje = new Date();
    const ontem = new Date(Date.now() - 864e5);
    if (mesmoDia(d, hoje)) {
      return 'Hoje';
    }
    if (mesmoDia(d, ontem)) {
      return 'Ontem';
    }
    return d.toLocaleDateString('pt-BR', { day: '2-digit', month: 'long', year: 'numeric' });
  }
  function quando(iso) {
    const d = dt(iso);
    if (!d) {
      return '';
    }
    if (mesmoDia(d, new Date())) {
      return hm(iso);
    }
    if (Date.now() - d.getTime() < 6 * 864e5) {
      return d.toLocaleDateString('pt-BR', { weekday: 'short' }).replace('.', '');
    }
    return d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' });
  }
  function ts(iso) {
    const d = dt(iso);
    return d ? d.getTime() : 0;
  }
  function nomeDe(c) {
    return c.nome || c.telefone || '';
  }

  // ---------- rede ----------
  function pedir(url, opcoes) {
    const o = Object.assign({ credentials: 'same-origin', headers: { Accept: 'application/json' } }, opcoes || {});
    return fetch(url, o);
  }
  function postar(url, corpo) {
    return pedir(url, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify(Object.assign({ _token: CSRF }, corpo || {}))
    });
  }
  function urlDe(modelo, id) {
    return modelo.replace('__ID__', encodeURIComponent(String(id)));
  }
  // Rotas do atendimento (PR 2.3): o token vai no cabeçalho X-CSRF-Token; a resposta vem como { ok, d }.
  function enviarAtendimento(url, corpo) {
    return pedir(url, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
      body: JSON.stringify(corpo || {})
    }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (d) { return { ok: r.ok && !!d && d.ok === true, d: d }; });
    }).catch(function () {
      return { ok: false, d: { erro: 'Não foi possível concluir. Verifique a conexão e tente de novo.' } };
    });
  }
  function erroDe(res) {
    return (res.d && res.d.erro) ? res.d.erro : 'Não foi possível concluir. Tente de novo.';
  }

  // ---------- filtros ----------
  function passa(c, f) {
    switch (f) {
      case 'nlidas': return c.naoLidas > 0;
      case 'minhas': return !!c.ehMinha && !c.finalizada;
      case 'sem': return !c.responsavel && !c.finalizada;
      case 'atend': return !!c.responsavel && !c.finalizada;
      case 'aguard': return !!c.responsavel && !c.finalizada && c.ultimaDe !== 'cli';
      case 'fim': return !!c.finalizada;
      case 'abertas': return !c.finalizada;
      case 'naoresp': return !c.finalizada && c.ultimaDe === 'cli';
      case 'semnome': return !!c.semNome;
      default:
        if (String(f).indexOf('etq:') === 0) {
          return (c.etiquetas || []).some(function (e) { return 'etq:' + e.id === f; });
        }
        return true;
    }
  }
  function ordenar(lista) {
    const urg = function (c) { return (c.ultimaDe === 'cli' && !c.finalizada) ? 0 : 1; };
    const dia0 = function (c) { return c.ultimaEm ? dt(c.ultimaEm).toDateString() : ''; };
    return lista.slice().sort(function (a, b) {
      const fx = (b.fixada ? 1 : 0) - (a.fixada ? 1 : 0);
      if (fx) {
        return fx;
      }
      if (estado.ord && dia0(a) === dia0(b)) {
        const d = urg(a) - urg(b);
        if (d) {
          return d;
        }
      }
      return ts(b.ultimaEm) - ts(a.ultimaEm);
    });
  }
  function calcularVisiveis() {
    const base = estado.conversas.filter(function (c) { return estado.verfim || !c.finalizada; });
    return ordenar(base).filter(function (c) { return passa(c, estado.filtro); });
  }

  // ---------- lista: KPIs, faixa, chips ----------
  function pintarKpis() {
    $$('[data-kpi]').forEach(function (b) {
      const chave = b.dataset.kpi;
      const ativo = estado.filtro === chave;
      b.classList.toggle('waKpiOn', ativo);
      const v = b.querySelector('.waKpiV');
      const n = String((estado.kpis && estado.kpis[chave]) || 0);
      if (v.textContent !== n) {
        v.textContent = n;
      }
      const r = b.querySelector('.waKpiR').textContent;
      const t = ativo ? 'Filtro aplicado. Clique para ver todas.' : 'Clique para filtrar a lista por ' + r.toLowerCase();
      dica(b, t);
    });
  }
  const ROTULO_FAIXA = {
    abertas: 'Filtro: Conversas abertas',
    naoresp: 'Filtro: Não respondidas',
    semnome: 'Filtro: Contatos sem nome'
  };
  function pintarFiltros() {
    const buscando = estado.termo.trim() !== '';
    const rot = ROTULO_FAIXA[estado.filtro] || '';
    elFaixa.hidden = !(rot && !buscando);
    elFaixaTxt.textContent = rot;
    elChipsBarra.hidden = buscando || !!rot;
    pintarChipsDeEtiqueta();
    $$('[data-chip]').forEach(function (b) {
      const chave = b.dataset.chip;
      b.classList.toggle('waFOn', estado.filtro === chave);
      let fn = b.querySelector('.waFN');
      const n = (estado.contadores && estado.contadores[chave]) || 0;
      if (n > 0 && chave !== 'todas') {
        if (!fn) {
          fn = el('span', 'waFN');
          b.appendChild(fn);
        }
        if (fn.textContent !== String(n)) {
          fn.textContent = String(n);
        }
      } else if (fn) {
        fn.remove();
      }
    });
  }

  // Um chip por etiqueta do escritório, depois dos fixos (desenho 2.7: chave etq:, texto = nome da etiqueta).
  let assinaturaChipsEtq = '';
  function pintarChipsDeEtiqueta() {
    const assin = JSON.stringify(estado.etiquetas);
    if (assin === assinaturaChipsEtq) {
      return;
    }
    assinaturaChipsEtq = assin;
    $$('[data-chip^="etq:"]').forEach(function (b) { b.remove(); });
    estado.etiquetas.forEach(function (e) {
      const b = el('button', 'waF', e.nome);
      b.type = 'button';
      b.dataset.chip = 'etq:' + e.id;
      elChips.appendChild(b);
    });
  }

  // ---------- lista de conversas ----------
  function textoPrevia(c) {
    const rasc = ler(K.rasc, {});
    if (rasc[c.id] && String(rasc[c.id]).trim() !== '' && c.id !== estado.selId) {
      return 'Rascunho: ' + rasc[c.id];
    }
    if (!c.resumo) {
      return 'Sem mensagens';
    }
    if (c.ultimaDe === 'nota') {
      return 'Nota: ' + c.resumo;
    }
    if (c.ultimaDe === 'nos') {
      return 'Você: ' + c.resumo;
    }
    return c.resumo;
  }
  // Avatar do desenho: a foto que a equipe escolheu (img.waAv, PR 2.4b) ou as iniciais na cor do contato.
  function avatarDe(c) {
    if (c.foto) {
      const img = el('img', 'waAv');
      img.src = c.foto;
      img.alt = '';
      return img;
    }
    const av = el('span', 'waAv', c.iniciais || '');
    av.style.background = c.cor || '#0a6fa0';
    return av;
  }
  function itemConversa(c) {
    const b = el('button', 'waConv' + (c.id === estado.selId ? ' waConvOn' : ''));
    b.type = 'button';
    b.dataset.id = String(c.id);
    b.appendChild(avatarDe(c));
    const txt = el('span', 'waConvTxt');
    const l1 = el('span', 'waConvL1');
    if (c.semNome) {
      l1.appendChild(dica(icone('bi-person-exclamation', 'color:#c18a16; font-size:12px;'), 'Contato sem nome. Clique na conversa e use o lápis em Dados do contato para nomear.'));
    }
    if (c.fixada) {
      l1.appendChild(dica(icone('bi-pin-angle-fill', 'color:#5b7383; font-size:11px;'), 'Fixada no topo'));
    }
    l1.appendChild(el('span', 'waConvN', nomeDe(c)));
    l1.appendChild(el('span', 'waConvH', quando(c.ultimaEm)));
    txt.appendChild(l1);
    if (estado.prev) {
      txt.appendChild(el('span', 'waConvP', textoPrevia(c)));
    }
    const l3 = el('span', 'waConvL3');
    const sit = c.situacao || {};
    const tag = el('span', 'waTag', sit.texto || '');
    tag.style.background = sit.fundo || '#eef3f6';
    tag.style.color = sit.cor || '#34505f';
    l3.appendChild(tag);
    if (c.etiquetas && c.etiquetas.length) {
      const etq = el('span', 'waTag', c.etiquetas[0].nome);
      etq.style.background = '#eef3f6';
      etq.style.color = '#34505f';
      l3.appendChild(etq);
    }
    if (c.naoLidas > 0) {
      l3.appendChild(el('span', 'waNL', String(c.naoLidas)));
    }
    txt.appendChild(l3);
    b.appendChild(txt);
    return b;
  }
  const ICONES_BUSCA = {
    conversa: ['bi-person', '#e5f1f7', '#0b4f75'],
    mensagem: ['bi-chat-left-text', '#eef3f6', '#34505f'],
    nota: ['bi-sticky', '#fff6d8', '#7a5200'],
    documento: ['bi-file-earmark-text', '#eef3f6', '#34505f'],
    foto: ['bi-image', '#f1e9f8', '#6a3f9c']
  };
  function itemBusca(z, tipo) {
    const b = el('button', 'waRes');
    b.type = 'button';
    b.dataset.conversa = String(z.conversaId);
    const ic = ICONES_BUSCA[tipo === 'mensagem' && z.nota ? 'nota' : tipo];
    const caixa = el('span', 'waResIc');
    caixa.style.background = ic[1];
    caixa.style.color = ic[2];
    caixa.appendChild(icone(ic[0]));
    b.appendChild(caixa);
    const t = el('span');
    t.style.flex = '1';
    t.style.minWidth = '0';
    t.appendChild(el('span', 'waResT', z.titulo || ''));
    t.appendChild(el('span', 'waResS', z.sub || ''));
    b.appendChild(t);
    b.appendChild(el('span', 'waConvH', quando(z.momento)));
    return b;
  }
  function vazioLista(texto) {
    const d = el('div', null, texto);
    d.style.cssText = 'padding:22px 16px; text-align:center; font-size:13px; color:#5b7383;';
    return d;
  }
  function pintarLista() {
    pintarKpis();
    pintarFiltros();
    const buscando = estado.termo.trim() !== '';
    estado.visiveis = buscando ? [] : calcularVisiveis();
    const rasc = estado.prev ? JSON.stringify(ler(K.rasc, {})) : '';
    const assinatura = JSON.stringify([buscando, buscando ? estado.busca : estado.visiveis, estado.selId, estado.prev, rasc, estado.carregouLista]);
    if (assinatura === assinaturaLista) {
      return;
    }
    assinaturaLista = assinatura;
    const topo = elConvs.scrollTop;
    const filhos = [];
    if (buscando) {
      const b = estado.busca;
      if (b) {
        const grupos = [['Conversas', 'conversas', 'conversa'], ['Mensagens', 'mensagens', 'mensagem'], ['Documentos', 'documentos', 'documento'], ['Fotos e vídeos', 'fotos', 'foto']];
        let achou = false;
        grupos.forEach(function (g) {
          const dados = b[g[1]];
          if (!dados || !dados.itens || !dados.itens.length) {
            return;
          }
          achou = true;
          const bloco = el('div');
          const t = el('div', 'waGrpT', g[0]);
          t.appendChild(el('span', 'waGrpN', String(dados.total !== undefined ? dados.total : dados.itens.length)));
          bloco.appendChild(t);
          dados.itens.slice(0, 14).forEach(function (z) { bloco.appendChild(itemBusca(z, g[2])); });
          filhos.push(bloco);
        });
        if (!achou) {
          filhos.push(vazioLista('Nada encontrado para esta busca, em conversas, mensagens, documentos ou fotos.'));
        }
      }
    } else {
      estado.visiveis.forEach(function (c) { filhos.push(itemConversa(c)); });
      if (!estado.visiveis.length && estado.carregouLista) {
        filhos.push(vazioLista('Nenhuma conversa neste filtro.'));
      }
    }
    elConvs.replaceChildren.apply(elConvs, filhos);
    elConvs.scrollTop = topo;
  }

  // ---------- carregar lista ----------
  function carregarLista() {
    const eu = ++seqLista;
    const termo = estado.termo.trim();
    const params = [];
    if (termo) {
      params.push('busca=' + encodeURIComponent(termo));
    }
    if (estado.verArq) {
      params.push('arquivadas=1');
    }
    const url = URL_CONVERSAS + (params.length ? (URL_CONVERSAS.indexOf('?') >= 0 ? '&' : '?') + params.join('&') : '');
    return pedir(url).then(function (r) {
      return r.ok ? r.json() : null;
    }).then(function (d) {
      if (!d || eu !== seqLista || termo !== estado.termo.trim()) {
        return;
      }
      estado.conversas = Array.isArray(d.conversas) ? d.conversas : [];
      avisarMensagemNova(estado.conversas, d.agora);
      estado.kpis = d.kpis || estado.kpis;
      estado.contadores = d.contadores || estado.contadores;
      estado.busca = termo ? (d.busca || null) : null;
      estado.carregouLista = true;
      pintarLista();
      marcarCaixaAtualizada();
    }).catch(function () { /* falha de rede: mantém o que está na tela */ });
  }

  // Pré-carregamento (A10, C33; precarga.js): a lista carregada marca a hora da caixa, e o topo (F07) mostra
  // "Caixa carregada na entrada do sistema · atualizada às HH:MM". Sem o precarga.js na página, nada muda.
  function horaDaCaixa() {
    return (window.BJWA && typeof window.BJWA.quando === 'function' && window.BJWA.quando()) || 0;
  }

  function pintarCache() {
    const cache = document.querySelector('[data-wa-cache]');
    const em = horaDaCaixa();
    if (!cache) {
      return;
    }
    const d = new Date(em);
    const hm = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
    cache.textContent = (cache.dataset.texto || '') + (em ? String(cache.dataset.atualizada || '').replace('{hora}', hm) : '');
  }

  function marcarCaixaAtualizada() {
    if (window.BJWA && typeof window.BJWA.preload === 'function') {
      window.BJWA.preload('central');
    }
    pintarCache();
  }

  function mudarFiltro(f) {
    estado.filtro = f;
    estado.termo = '';
    estado.busca = null;
    elBusca.value = '';
    pintarLista();
    carregarLista();
  }

  // ---------- conversa aberta ----------
  function tipoArquivo(nome, mime) {
    const e = String(nome || '').toLowerCase().split('.').pop();
    const M = {
      pdf: ['bi-file-earmark-pdf', '#b3261e', 'Documento PDF'],
      doc: ['bi-file-earmark-word', '#1b5fb4', 'Documento do Word'],
      docx: ['bi-file-earmark-word', '#1b5fb4', 'Documento do Word'],
      xls: ['bi-file-earmark-excel', '#1e7b45', 'Planilha do Excel'],
      xlsx: ['bi-file-earmark-excel', '#1e7b45', 'Planilha do Excel'],
      csv: ['bi-file-earmark-spreadsheet', '#1e7b45', 'Planilha CSV'],
      ppt: ['bi-file-earmark-slides', '#c2410c', 'Apresentação'],
      pptx: ['bi-file-earmark-slides', '#c2410c', 'Apresentação'],
      jpg: ['bi-file-earmark-image', '#6a3f9c', 'Imagem'],
      jpeg: ['bi-file-earmark-image', '#6a3f9c', 'Imagem'],
      png: ['bi-file-earmark-image', '#6a3f9c', 'Imagem'],
      webp: ['bi-file-earmark-image', '#6a3f9c', 'Imagem'],
      mp4: ['bi-file-earmark-play', '#6a3f9c', 'Vídeo'],
      mov: ['bi-file-earmark-play', '#6a3f9c', 'Vídeo'],
      mp3: ['bi-file-earmark-music', '#6a3f9c', 'Áudio'],
      ogg: ['bi-file-earmark-music', '#6a3f9c', 'Áudio'],
      zip: ['bi-file-earmark-zip', '#7a5200', 'Arquivo compactado'],
      rar: ['bi-file-earmark-zip', '#7a5200', 'Arquivo compactado'],
      link: ['bi-link-45deg', '#0a6fa0', 'Link seguro'],
      txt: ['bi-file-earmark-text', '#34505f', 'Texto']
    };
    if (M[e]) {
      return M[e];
    }
    const m = String(mime || '');
    if (m.indexOf('image/') === 0) {
      return M.jpg;
    }
    if (m.indexOf('video/') === 0) {
      return M.mp4;
    }
    if (m.indexOf('audio/') === 0) {
      return M.mp3;
    }
    return ['bi-file-earmark', '#34505f', 'Arquivo'];
  }

  let audioTocando = null;
  function pararAudios() {
    if (audioTocando) {
      audioTocando.pause();
      audioTocando = null;
    }
  }
  function formatarDuracao(s) {
    if (!isFinite(s) || s < 0) {
      return '0:00';
    }
    const t = Math.round(s);
    return Math.floor(t / 60) + ':' + String(t % 60).padStart(2, '0');
  }
  function playerAudio(m) {
    const a = m.anexo;
    if (!a || !a.url) {
      return el('div', 'waAudioOff', 'Áudio indisponível');
    }
    const caixa = el('div', 'waAudio');
    const audio = new Audio();
    audio.preload = 'metadata';
    audio.src = a.url;
    const btn = el('button', 'waAudioPlay');
    btn.type = 'button';
    btn.appendChild(icone('bi-play-fill'));
    dica(btn, 'Tocar áudio');
    btn.setAttribute('aria-label', 'Tocar áudio');
    const trilho = el('div', 'waAudioTrilho');
    trilho.setAttribute('role', 'slider');
    trilho.setAttribute('aria-label', 'Posição do áudio');
    trilho.setAttribute('aria-valuemin', '0');
    trilho.setAttribute('aria-valuemax', '100');
    trilho.setAttribute('aria-valuenow', '0');
    trilho.tabIndex = 0;
    const cheio = el('span', 'waAudioCheio');
    trilho.appendChild(cheio);
    const tempo = el('span', 'waAudioT', '0:00');
    caixa.appendChild(btn);
    caixa.appendChild(trilho);
    caixa.appendChild(tempo);

    function trocarIcone(tocando) {
      btn.replaceChildren(icone(tocando ? 'bi-pause-fill' : 'bi-play-fill'));
      const t = tocando ? 'Pausar áudio' : 'Tocar áudio';
      dica(btn, t);
      btn.setAttribute('aria-label', t);
    }
    function pintarProgresso() {
      const total = audio.duration;
      const ok = isFinite(total) && total > 0;
      const frac = ok ? Math.min(1, audio.currentTime / total) : 0;
      cheio.style.width = (frac * 100) + '%';
      trilho.setAttribute('aria-valuenow', String(Math.round(frac * 100)));
      if (audio.paused && audio.currentTime === 0) {
        tempo.textContent = formatarDuracao(ok ? total : 0);
      } else {
        tempo.textContent = formatarDuracao(ok ? total - audio.currentTime : audio.currentTime);
      }
    }
    audio.addEventListener('loadedmetadata', pintarProgresso);
    audio.addEventListener('durationchange', pintarProgresso);
    audio.addEventListener('timeupdate', pintarProgresso);
    audio.addEventListener('play', function () { trocarIcone(true); });
    audio.addEventListener('pause', function () { trocarIcone(false); pintarProgresso(); });
    audio.addEventListener('ended', function () {
      audio.currentTime = 0;
      trocarIcone(false);
      pintarProgresso();
    });
    audio.addEventListener('error', function () {
      caixa.replaceChildren(el('span', 'waAudioOff', 'Áudio indisponível'));
    });
    btn.addEventListener('click', function () {
      if (audio.paused) {
        if (audioTocando && audioTocando !== audio) {
          audioTocando.pause();
        }
        audioTocando = audio;
        const p = audio.play();
        if (p && typeof p.catch === 'function') {
          p.catch(function () { /* o erro do elemento já troca o texto */ });
        }
      } else {
        audio.pause();
      }
    });
    function pular(frac) {
      if (isFinite(audio.duration) && audio.duration > 0) {
        audio.currentTime = Math.max(0, Math.min(1, frac)) * audio.duration;
        pintarProgresso();
      }
    }
    trilho.addEventListener('click', function (e) {
      const r = trilho.getBoundingClientRect();
      if (r.width > 0) {
        pular((e.clientX - r.left) / r.width);
      }
    });
    trilho.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
        e.preventDefault();
        e.stopPropagation();
        audio.currentTime = Math.max(0, audio.currentTime + (e.key === 'ArrowRight' ? 5 : -5));
        pintarProgresso();
      }
    });
    return caixa;
  }

  function cartaoLocalizacao(m) {
    const l = m.localizacao || {};
    const frag = document.createDocumentFragment();
    const topo = el('div', 'waCtt');
    const pino = el('span', 'waLocPino');
    pino.appendChild(icone('bi-geo-alt-fill'));
    topo.appendChild(pino);
    const corpo = el('span');
    corpo.style.flex = '1';
    corpo.style.minWidth = '0';
    corpo.appendChild(el('span', 'waLocT', l.nome || l.endereco || 'Localização compartilhada'));
    if (l.nome && l.endereco) {
      corpo.appendChild(el('span', 'waLocS', l.endereco));
    }
    topo.appendChild(corpo);
    frag.appendChild(topo);
    const lat = Number(l.latitude);
    const lon = Number(l.longitude);
    if (isFinite(lat) && isFinite(lon)) {
      const barra = el('div', 'waCttB');
      const a = el('a');
      a.href = 'https://www.google.com/maps?q=' + encodeURIComponent(String(lat)) + ',' + encodeURIComponent(String(lon));
      a.target = '_blank';
      a.rel = 'noopener noreferrer';
      a.appendChild(icone('bi-box-arrow-up-right'));
      a.appendChild(document.createTextNode('Abrir no mapa'));
      barra.appendChild(a);
      frag.appendChild(barra);
    }
    return frag;
  }

  function cartaoContato(m) {
    const frag = document.createDocumentFragment();
    (m.contato || []).forEach(function (ct) {
      const c = el('div', 'waCtt waCttSo');
      const nome = String(ct.nome || '');
      const av = el('span', 'waAv', nome.trim().split(/\s+/).slice(0, 2).map(function (p) { return p.charAt(0); }).join('').toUpperCase());
      av.style.cssText = 'width:34px; height:34px; font-size:12.5px; background:#0a6fa0;';
      c.appendChild(av);
      const t = el('span');
      t.style.cssText = 'flex:1; min-width:0;';
      const b = el('b', null, nome);
      b.style.cssText = 'display:block; font-size:13.5px;';
      t.appendChild(b);
      const tel = el('span', null, (ct.telefones || []).join(', '));
      tel.style.cssText = 'font-size:12px; color:#5b7383;';
      t.appendChild(tel);
      c.appendChild(t);
      frag.appendChild(c);
    });
    return frag;
  }

  function blocoAnexo(m) {
    const a = m.anexo;
    const info = tipoArquivo(a ? a.nome : '', a ? a.mime : '');
    const disponivel = !!(a && a.url);
    const no = disponivel ? el('a', 'waAnx') : el('div', 'waAnx waAnxOff');
    if (disponivel) {
      no.href = a.url;
      no.target = '_blank';
      no.rel = 'noopener noreferrer';
      dica(no, info[2] + ' · clique para abrir');
    }
    no.appendChild(icone(info[0], 'font-size:20px; color:' + info[1] + ';'));
    const nome = el('span', null, disponivel ? (a.nome || info[2]) : 'Arquivo indisponível');
    nome.style.cssText = 'flex:1; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; text-align:left;';
    no.appendChild(nome);
    if (disponivel) {
      no.appendChild(icone('bi-download', 'font-size:12px; color:#5b7383;'));
    }
    return no;
  }

  function tique(m) {
    if (m.apagada || m.direcao === 'nota') {
      return null;
    }
    if (m.direcao === 'entrada') {
      return m.lidaPelaEquipe ? dica(icone('bi-check2-all', 'color:#1e7b45; font-size:12px;'), 'Lida pela equipe') : null;
    }
    if (m.direcao !== 'saida' || !m.situacao) {
      return null;
    }
    switch (m.situacao) {
      case 'lida': return dica(icone('bi-check2-all', 'color:#1e7b45; font-size:12px;'), 'Lida');
      case 'entregue': return dica(icone('bi-check2-all', 'color:#5b7383; font-size:12px;'), 'Entregue');
      case 'falha': return dica(icone('bi-exclamation-circle', 'color:#a3232b; font-size:12px;'), 'Não entregue' + (m.erroTexto ? '\n' + m.erroTexto : ''));
      default: return dica(icone('bi-check2', 'color:#5b7383; font-size:12px;'), 'Enviada');
    }
  }

  function noMensagem(m, novoDia, mesmo) {
    const saiu = m.direcao !== 'entrada';
    const embrulho = el('div');
    embrulho.dataset.mid = String(m.id);
    if (novoDia) {
      const d = el('div', 'waDia');
      d.appendChild(el('span', null, rotuloDia(m.momento)));
      embrulho.appendChild(d);
    }
    const linha = el('div', 'waLinhaMsg' + (saiu ? ' waLadoNos' : ''));
    if (saiu) {
      if (mesmo) {
        linha.appendChild(el('span', 'waAvM waAvOff'));
      } else {
        const quem = m.autor ? m.autor.nome : '';
        const av = el('span', 'waAvM', m.autor ? (m.autor.iniciais || 'E') : 'E'); // sem autor, o desenho usa ini('Escritório')
        av.style.background = m.direcao === 'nota' ? '#c18a16' : '#0a6fa0';
        dica(av, m.direcao === 'nota' ? 'Nota interna de ' + (quem || 'colega') : (quem || 'Escritório'));
        linha.appendChild(av);
      }
    }
    const figurinha = m.tipo === 'figurinha' && !m.apagada;
    const balao = el('div', 'waB ' + (m.direcao === 'nota' ? 'waBi' : (saiu ? 'waBn' : 'waBc')));
    if (m.apagada) {
      balao.classList.add('waBdel');
    }
    if (figurinha) {
      balao.classList.add('waBfig');
    }
    if (m.reacoes && m.reacoes.length) {
      balao.classList.add('waBrea');
    }
    if (m.direcao === 'nota') {
      balao.appendChild(el('div', 'waAut', 'Nota interna' + (m.autor && m.autor.nome ? ' · ' + m.autor.nome : '')));
    } else if (m.direcao === 'saida' && m.autor && m.autor.nome) {
      balao.appendChild(el('div', 'waAut', m.autor.nome));
    }
    if (m.apagada) {
      const quem = m.apagada.por || '';
      const em = m.apagada.em ? dt(m.apagada.em).toLocaleString('pt-BR') : '';
      balao.appendChild(el('div', null, 'Mensagem apagada por ' + quem + (em ? ' em ' + em : '')));
    } else {
      corpoMensagem(balao, m);
      seloDoCodigo(balao, m);
    }
    const bh = el('div', 'waBh');
    bh.appendChild(document.createTextNode(hm(m.momento)));
    const tq = tique(m);
    if (tq) {
      bh.appendChild(tq);
    }
    balao.appendChild(bh);
    if (!m.apagada && m.reacoes && m.reacoes.length) {
      const r = el('div', 'waRea');
      m.reacoes.forEach(function (x, i) {
        r.appendChild(document.createTextNode((i ? ' ' : '') + x.emoji));
        if (x.n > 1) {
          r.appendChild(el('small', null, String(x.n)));
        }
      });
      balao.appendChild(r);
    }
    linha.appendChild(balao);
    embrulho.appendChild(linha);
    return embrulho;
  }

  function corpoMensagem(balao, m) {
    switch (m.tipo) {
      case 'imagem':
      case 'documento':
      case 'video':
        balao.appendChild(blocoAnexo(m));
        break;
      case 'audio':
        balao.appendChild(playerAudio(m));
        break;
      case 'figurinha':
        if (m.anexo && m.anexo.url) {
          const img = el('img', 'waFig');
          img.src = m.anexo.url;
          img.alt = 'Figurinha';
          balao.appendChild(img);
        } else {
          balao.appendChild(el('div', 'waFigOff', 'Figurinha indisponível'));
        }
        return;
      case 'localizacao':
        balao.appendChild(cartaoLocalizacao(m));
        return;
      case 'contato':
        balao.appendChild(cartaoContato(m));
        return;
      default:
        break;
    }
    if (m.texto && m.tipo !== 'audio') {
      balao.appendChild(el('div', 'waTxt', m.texto));
    }
  }

  // Selo do código do dia no balão do cliente (F64, CODR do desenho L1114); o resultado vem do servidor.
  const SELO_DO_CODIGO = {
    confere: ['#eef7f1', '#15603c', 'bi-patch-check-fill', 'Código confere com o de hoje'],
    vencido: ['#fdf6e6', '#7a5a07', 'bi-exclamation-triangle-fill', 'Código venceu à meia-noite, peça o de hoje'],
    nao_confere: ['#fdecee', '#7f1c23', 'bi-x-octagon-fill', 'Código não confere, trate como golpe']
  };
  function seloDoCodigo(balao, m) {
    const v = m.direcao === 'entrada' && m.codigo ? SELO_DO_CODIGO[m.codigo] : null;
    if (!v) {
      return;
    }
    const selo = el('div', 'waVer');
    selo.style.background = v[0];
    selo.style.color = v[1];
    selo.appendChild(icone(v[2]));
    selo.appendChild(document.createTextNode(v[3]));
    balao.appendChild(selo);
  }

  function pintarMensagens(forcarFim) {
    const lista = estado.msgs;
    const naFim = elMsgs.scrollHeight - elMsgs.scrollTop - elMsgs.clientHeight < 40;
    const topoAntes = elMsgs.scrollTop;
    const novos = new Map();
    const ordem = [];
    let diaAnterior = '';
    lista.forEach(function (m, i) {
      const dia = dt(m.momento).toDateString();
      const novoDia = dia !== diaAnterior;
      diaAnterior = dia;
      const ant = lista[i - 1];
      const mesmo = !!ant && !novoDia && ant.direcao === m.direcao && ((ant.autor && ant.autor.nome) || '') === ((m.autor && m.autor.nome) || '');
      const assin = JSON.stringify([m, novoDia, mesmo]);
      const velho = nosMsgs.get(m.id);
      let no;
      if (velho && velho.assin === assin) {
        no = velho;
      } else {
        no = noMensagem(m, novoDia, mesmo);
        no.assin = assin;
      }
      novos.set(m.id, no);
      ordem.push(no);
    });
    ordem.forEach(function (no, i) {
      if (elMsgs.children[i] !== no) {
        elMsgs.insertBefore(no, elMsgs.children[i] || null);
      }
    });
    while (elMsgs.children.length > ordem.length) {
      elMsgs.lastElementChild.remove();
    }
    nosMsgs = novos;
    if (forcarFim || naFim) {
      elMsgs.scrollTop = elMsgs.scrollHeight;
    } else {
      elMsgs.scrollTop = topoAntes;
    }
  }

  // ---------- avisos e compositor ----------
  function textoTrava(resp) {
    return EU.primario
      ? resp + ' está conduzindo este atendimento. Como gestor master você pode responder assim mesmo, e a sua entrada fica registrada no histórico da conversa.'
      : resp + ' está conduzindo este atendimento. Fale com a pessoa antes de responder, para o cliente não receber duas respostas.';
  }
  function travas() {
    const c = estado.conv;
    if (!c || VENDO_COMO) {
      return { semNota: true, travado: true };
    }
    const bq = c.bloqueio || null;
    const semNota = bq === 'bloqueado' || bq === 'descadastrado' || bq === 'outro' || (!c.podeEnviar && bq !== 'janela');
    const travado = semNota || (bq === 'janela' && !estado.nota);
    return { semNota: semNota, travado: travado };
  }
  function aviso(classe, iconeNome, texto) {
    const a = el('div', classe);
    a.appendChild(icone(iconeNome));
    a.appendChild(el('span', null, texto));
    return a;
  }
  function pintarAvisos() {
    const c = estado.conv;
    if (!c) {
      return;
    }
    const chave = JSON.stringify([c.bloqueio, c.trava, c.horasDesdeCliente, c.foraDoHorario, estado.nota, estado.erro, EU.primario]);
    if (chave === assinaturaAvisos) {
      return;
    }
    assinaturaAvisos = chave;
    const itens = [];
    if (c.trava && c.trava.responsavel) {
      itens.push(aviso('waTrava', 'bi-person-check', textoTrava(c.trava.responsavel)));
    }
    if (c.bloqueio === 'janela') {
      const txt = (c.horasDesdeCliente === null || c.horasDesdeCliente === undefined)
        ? 'O cliente ainda não escreveu. Fora da janela de 24 horas da Meta, só é possível iniciar com um modelo aprovado.'
        : 'A última mensagem do cliente foi há ' + c.horasDesdeCliente + ' horas. Fora da janela de 24 horas da Meta, só é possível iniciar com um modelo aprovado.';
      const avJan = aviso('waAviso', 'bi-clock-history', txt);
      if (window.BJWhatsappModelos && !VENDO_COMO) {
        const bm = el('button', 'waB2');
        bm.type = 'button';
        bm.appendChild(icone('bi-file-earmark-text'));
        bm.appendChild(document.createTextNode('Usar modelo aprovado'));
        bm.addEventListener('click', usarModelo);
        avJan.appendChild(bm);
      }
      itens.push(avJan);
    }
    if (c.foraDoHorario) {
      // V5: só informa, não bloqueia o envio.
      const aus = aviso('waTrava', 'bi-moon-stars', 'Fora do horário de atendimento. Quem escrever agora recebe automaticamente o aviso de ausência, e a conversa fica na fila para o próximo dia útil.');
      aus.setAttribute('style', 'background:#f8fbfd; border-color:#d3dde4;');
      itens.push(aus);
    }
    if (c.bloqueio === 'bloqueado') {
      itens.push(aviso('waAviso waAvisoRed', 'bi-slash-circle', 'Contato bloqueado: este número não consegue enviar mensagens ao escritório, e o escritório não envia para ele. Pelo menu da conversa é possível desbloquear.'));
    } else if (c.bloqueio === 'descadastrado') {
      itens.push(aviso('waAviso waAvisoRed', 'bi-slash-circle', 'Este contato pediu para não receber mensagens. O envio está bloqueado, conforme a política da Meta e a LGPD.'));
    }
    if (estado.nota) {
      const f = el('div', 'waNotaMod');
      f.appendChild(icone('bi-sticky-fill'));
      f.appendChild(el('span', null, 'Nota interna: fica registrada na conversa e não é enviada ao cliente.'));
      const x = el('button', 'waIc');
      x.type = 'button';
      x.setAttribute('aria-label', 'Sair da nota interna');
      dica(x, 'Sair da nota interna');
      x.appendChild(icone('bi-x-lg'));
      x.addEventListener('click', function () { alternarNota(false); });
      f.appendChild(x);
      itens.push(f);
    }
    if (estado.erro) {
      const e = aviso('waAviso waAvisoRed', 'bi-exclamation-circle', estado.erro);
      e.setAttribute('role', 'alert');
      itens.push(e);
    }
    elAvisos.replaceChildren.apply(elAvisos, itens);
  }
  function pintarCompositor() {
    const t = travas();
    if (t.semNota && estado.nota) {
      estado.nota = false;
    }
    elTexto.disabled = t.travado;
    elTexto.placeholder = estado.nota
      ? 'Nota interna: fica registrada e não é enviada ao cliente'
      : (t.travado ? 'Envio bloqueado' : 'Digite uma mensagem');
    elEnviar.disabled = t.travado || estado.enviando || elTexto.value.trim() === '';
    elEnviar.querySelector('i').className = 'bi ' + (estado.nota ? 'bi-sticky' : 'bi-send');
    elEnviar.querySelector('span').textContent = estado.nota ? 'Registrar' : 'Enviar';
    elMais.disabled = t.semNota;
    pintarAvisos();
  }
  function ajustarAltura() {
    elTexto.style.height = 'auto';
    elTexto.style.height = Math.max(42, elTexto.scrollHeight + 2) + 'px';
  }

  // menu "+": "Nota interna" (2.2) e, desde o 2.3, uma linha por resposta rápida (desenho mais L1495); anexar, contato e
  // vários arquivos chegam no 2.4
  let menuMais = null;
  function fecharMais() {
    if (menuMais) {
      menuMais.captura.remove();
      menuMais.menu.remove();
      menuMais = null;
    }
    elMais.setAttribute('aria-expanded', 'false');
  }
  function alternarNota(valor) {
    estado.nota = valor;
    fecharMais();
    pintarCompositor();
    elTexto.focus();
  }
  function abrirMais() {
    if (menuMais) {
      fecharMais();
      return;
    }
    const captura = el('div', 'waCapt');
    captura.addEventListener('click', fecharMais);
    const menu = el('div', 'waMenu waMenuMais');
    menu.setAttribute('role', 'menu');
    const item = el('button', 'waMenuIt');
    item.type = 'button';
    item.setAttribute('role', 'menuitem');
    const txt = 'A nota fica registrada na conversa e não é enviada ao cliente';
    item.title = txt;
    item.appendChild(icone(estado.nota ? 'bi-reply' : 'bi-sticky'));
    item.appendChild(document.createTextNode(estado.nota ? 'Voltar à resposta ao cliente' : 'Nota interna'));
    item.addEventListener('click', function () { alternarNota(!estado.nota); });
    menu.appendChild(item);
    estado.respostas.forEach(function (r, i) {
      const it = el('button', 'waMenuIt' + (i === 0 ? ' waMenuSep' : ''));
      it.type = 'button';
      it.setAttribute('role', 'menuitem');
      it.title = r.texto;
      it.appendChild(icone('bi-lightning-charge'));
      it.appendChild(document.createTextNode(r.atalho + ' · ' + r.titulo));
      it.addEventListener('click', function () {
        fecharMais();
        inserirNoTexto((elTexto.value ? elTexto.value + ' ' : '') + preencher(r.texto));
      });
      menu.appendChild(it);
    });
    elMais.parentNode.appendChild(captura);
    elMais.parentNode.appendChild(menu);
    menuMais = { captura: captura, menu: menu };
    elMais.setAttribute('aria-expanded', 'true');
  }

  // ---------- abrir conversa ----------
  function mostrarPainel(aberta) {
    elTopo.hidden = !aberta;
    elMsgs.hidden = !aberta;
    elEnv.hidden = !aberta;
    elVazio.hidden = aberta;
  }
  function pintarTopo() {
    const c = estado.conv;
    if (!c) {
      return;
    }
    const av = $('[data-chat-av]');
    const novoAv = avatarDe(c);
    novoAv.setAttribute('style', 'width:34px; height:34px; font-size:12.5px;' + (c.foto ? '' : ' background:' + (c.cor || '#0a6fa0') + ';'));
    novoAv.setAttribute('data-chat-av', '');
    if (av.tagName !== novoAv.tagName || av.getAttribute('src') !== novoAv.getAttribute('src') || av.textContent !== novoAv.textContent || av.style.background !== novoAv.style.background) {
      av.replaceWith(novoAv);
    }
    $('[data-chat-nome]').textContent = nomeDe(c);
    const partes = [c.telefone || '', (c.situacao && c.situacao.texto) || ''];
    if (c.responsavel && c.responsavel.nome) {
      partes.push(c.responsavel.nome);
    }
    $('[data-chat-sub]').textContent = partes.filter(function (p) { return p !== ''; }).join(' · ');
    // Gancho do painel "Dados do contato" (js/whatsapp/painel-contato.js, PR 2.4b): a conversa aberta mudou ou recarregou.
    raiz.dispatchEvent(new CustomEvent('whatsapp:conversa', { detail: c }));
    $('[data-topo-transferir]').hidden = deOutra(c);
    $('[data-topo-finalizar]').hidden = deOutra(c);
  }
  function postarLida(id) {
    if (VENDO_COMO) {
      return Promise.resolve(); // só leitura: a conversa não fica lida para ninguém
    }
    return postar(urlDe(URL_LIDA, id)).catch(function () { /* o próximo ciclo tenta de novo */ });
  }
  function carregarConversa(id, aoAbrir) {
    const eu = ++seqConversa;
    return pedir(urlDe(URL_CONVERSA, id)).then(function (r) {
      // 404: a conversa saiu do que a pessoa vê (transferida para outra pessoa, PR 2.3); o painel volta ao vazio.
      if (r.status === 404 && eu === seqConversa && estado.selId === id) {
        fecharConversa();
      }
      return r.ok ? r.json() : null;
    }).then(function (d) {
      if (!d || eu !== seqConversa || estado.selId !== id || !d.conversa) {
        return;
      }
      estado.conv = d.conversa;
      estado.msgs = Array.isArray(d.mensagens) ? d.mensagens : [];
      pintarTopo();
      pintarMensagens(aoAbrir);
      pintarCompositor();
      if (aoAbrir) {
        ajustarAltura();
      }
      // "Marcar como não lida" (PR 2.3) vale até a pessoa clicar de novo na conversa: o ciclo ao vivo não a lê sozinho.
      if (d.conversa.naoLidas > 0 && !document.hidden && estado.naoLidaManual !== id) {
        postarLida(id).then(carregarLista);
      }
    }).catch(function () { /* mantém a conversa como está */ });
  }
  function fecharConversa() {
    pararAudios();
    fecharMenus();
    fecharModal();
    estado.selId = null;
    estado.conv = null;
    estado.msgs = [];
    estado.erro = '';
    assinaturaAvisos = '';
    nosMsgs = new Map();
    elMsgs.replaceChildren();
    mostrarPainel(false);
    assinaturaLista = '';
    pintarLista();
  }
  function abrir(id) {
    if (estado.selId === id) {
      return;
    }
    pararAudios();
    fecharMenus();
    estado.naoLidaManual = null;
    estado.selId = id;
    estado.conv = null;
    estado.msgs = [];
    estado.nota = false;
    estado.erro = '';
    assinaturaAvisos = '';
    nosMsgs = new Map();
    elMsgs.replaceChildren();
    const rasc = ler(K.rasc, {});
    elTexto.value = rasc[id] ? String(rasc[id]) : '';
    mostrarPainel(true);
    const c = estado.conversas.find(function (x) { return x.id === id; });
    if (c) {
      estado.conv = Object.assign({ bloqueio: null, trava: null, podeEnviar: false }, c);
      pintarTopo();
      pintarCompositor();
    }
    ajustarAltura();
    assinaturaLista = '';
    pintarLista();
    carregarConversa(id, true);
    postarLida(id).then(carregarLista);
    const sel = elConvs.querySelector('.waConvOn');
    if (sel && sel.scrollIntoView) {
      sel.scrollIntoView({ block: 'nearest' });
    }
  }

  // ---------- enviar ----------
  function enviar() {
    if (estado.enviando) {
      return;
    }
    const t = travas();
    const texto = elTexto.value;
    if (t.travado || texto.trim() === '' || estado.selId === null) {
      return;
    }
    const id = estado.selId;
    const nota = estado.nota;
    estado.enviando = true;
    estado.erro = '';
    pintarCompositor();
    postar(urlDe(nota ? URL_NOTA : URL_RESPONDER, id), { texto: texto }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (d) { return { ok: r.ok, d: d }; });
    }).then(function (res) {
      estado.enviando = false;
      if (res.ok && res.d && res.d.ok) {
        const rasc = ler(K.rasc, {});
        delete rasc[id];
        gravar(K.rasc, rasc);
        if (estado.selId === id) {
          if (res.d.mensagem && !estado.msgs.some(function (m) { return m.id === res.d.mensagem.id; })) {
            estado.msgs.push(res.d.mensagem);
          }
          elTexto.value = '';
          elTexto.style.height = '42px'; // o desenho volta à altura inicial depois de enviar
          estado.erro = '';
          pintarMensagens(true);
          pintarCompositor();
          elTexto.focus();
        }
        carregarLista();
      } else if (estado.selId === id) {
        estado.erro = (res.d && res.d.erro) ? res.d.erro : 'Não foi possível enviar. Tente de novo.';
        pintarCompositor();
      }
    }).catch(function () {
      estado.enviando = false;
      if (estado.selId === id) {
        estado.erro = 'Não foi possível enviar. Verifique a conexão e tente de novo.';
        pintarCompositor();
      }
    });
  }

  // ---------- código do dia (F120): os dois envios do modal vão para a conversa aberta ----------
  // O modal (js/whatsapp/codigo-do-dia.js) pergunta se há conversa aberta ao abrir e pede o envio por evento.
  document.addEventListener('whatsapp:seguranca-conversa', function (e) {
    e.detail.temConversa = estado.selId !== null;
  });
  document.addEventListener('whatsapp:seguranca', function (e) {
    const pedido = e.detail;
    const id = estado.selId;
    if (id === null) {
      pedido.concluir(false, 'Abra uma conversa para enviar.');
      return;
    }
    postar(urlDe(URL_SEGURANCA, id), { tipo: pedido.tipo, resultado: pedido.resultado || '' }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (d) { return { ok: r.ok, d: d }; });
    }).then(function (res) {
      if (!res.ok || !res.d || !res.d.ok) {
        pedido.concluir(false, (res.d && res.d.erro) ? res.d.erro : 'Não foi possível enviar. Tente de novo.');
        return;
      }
      if (estado.selId === id && res.d.mensagem && !estado.msgs.some(function (m) { return m.id === res.d.mensagem.id; })) {
        estado.msgs.push(res.d.mensagem);
        pintarMensagens(true);
      }
      carregarLista();
      pedido.concluir(true, '');
    }).catch(function () {
      pedido.concluir(false, 'Não foi possível enviar. Verifique a conexão e tente de novo.');
    });
  });
  // ---------- atendimento (PR 2.3) ----------
  // Som de mensagem nova (engrenagem): o aviso curto do desenho (tocar() L938), quando o ciclo ao vivo traz conversa
  // cuja última mensagem é do cliente e chegou depois da consulta anterior.
  let audioCtx = null;
  let agoraAnterior = null;
  function tocar() {
    if (!estado.som) {
      return;
    }
    try {
      const A = window.AudioContext || window.webkitAudioContext;
      if (!A) {
        return;
      }
      audioCtx = audioCtx || new A();
      const t = audioCtx.currentTime;
      [[880, 0], [1245, 0.09]].forEach(function (n) {
        const o = audioCtx.createOscillator();
        const g = audioCtx.createGain();
        o.type = 'sine';
        o.frequency.value = n[0];
        g.gain.setValueAtTime(0.0001, t + n[1]);
        g.gain.exponentialRampToValueAtTime(0.07, t + n[1] + 0.012);
        g.gain.exponentialRampToValueAtTime(0.0001, t + n[1] + 0.16);
        o.connect(g);
        g.connect(audioCtx.destination);
        o.start(t + n[1]);
        o.stop(t + n[1] + 0.2);
      });
    } catch (e) { /* sem áudio no navegador: segue em silêncio */ }
  }
  function avisarMensagemNova(conversas, agora) {
    if (agoraAnterior !== null) {
      const desde = ts(agoraAnterior);
      if (conversas.some(function (c) { return c.ultimaDe === 'cli' && ts(c.ultimaEm) > desde; })) {
        tocar();
      }
    }
    if (agora) {
      agoraAnterior = agora;
    }
  }

  // Marcadores das respostas rápidas (desenho preencher() L860): trocados na hora de inserir, com o que a tela sabe.
  function preencher(texto) {
    const c = estado.conv || {};
    const nome = (c.semNome ? '' : c.nome) || 'Cliente';
    const agora = new Date();
    const M = {
      nome: nome,
      primeiro_nome: String(nome).replace(/·.*/, '').trim().split(/\s+/)[0],
      telefone: c.telefone || '',
      escritorio: ESCRITORIO,
      advogado: EU.nome || '',
      responsavel: (c.responsavel && c.responsavel.nome) || EU.nome || '',
      data: agora.toLocaleDateString('pt-BR'),
      hora: agora.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })
    };
    return String(texto || '').replace(/\{\s*([a-zA-Z_]+)\s*\}/g, function (t, k) {
      const v = M[k.toLowerCase()];
      return v !== undefined && v !== null ? v : t;
    });
  }
  function inserirNoTexto(valor) {
    if (estado.selId === null) {
      return;
    }
    elTexto.value = valor;
    guardarRascunho();
    ajustarAltura();
    estado.erro = '';
    pintarCompositor();
    elTexto.focus();
    elTexto.setSelectionRange(valor.length, valor.length);
  }

  // Dados do atendimento: etiquetas e respostas do escritório, equipe para transferir.
  function carregarDados(url, chave) {
    return pedir(url).then(function (r) {
      return r.ok ? r.json() : null;
    }).then(function (d) {
      if (d && Array.isArray(d[chave])) {
        return d[chave];
      }
      return null;
    }).catch(function () { return null; });
  }
  function carregarEtiquetas() {
    return carregarDados(URL_ETIQUETAS, 'etiquetas').then(function (l) {
      if (l) {
        estado.etiquetas = l;
        pintarFiltros();
      }
    });
  }
  function carregarRespostas() {
    return carregarDados(URL_RESPOSTAS, 'respostas').then(function (l) {
      if (l) {
        estado.respostas = l;
      }
    });
  }
  function carregarEquipe() {
    return carregarDados(URL_EQUIPE, 'equipe').then(function (l) {
      if (l) {
        estado.equipe = l;
      }
    });
  }

  // Depois de cada ação, a lista e o cabeçalho refletem o estado novo (a central recarrega como no ciclo ao vivo).
  function depoisDaAcao() {
    const p = [carregarLista()];
    if (estado.selId !== null) {
      p.push(carregarConversa(estado.selId, false));
    }
    return Promise.all(p).then(function () {
      if (modal) {
        pintarModal();
      }
    });
  }
  // Erro do servidor: no aviso da janela aberta ou, sem janela, no aviso da conversa (o mesmo componente da central).
  function mostrarErro(texto) {
    if (modal) {
      avisoNoModal(texto);
      return;
    }
    estado.erro = texto;
    pintarCompositor();
  }
  function executarAcao(id, acao) {
    if (!id) {
      return Promise.resolve();
    }
    return enviarAtendimento(URL_ACAO.replace('__ID__', encodeURIComponent(String(id))).replace('__ACAO__', acao)).then(function (res) {
      if (!res.ok) {
        mostrarErro(erroDe(res));
        return;
      }
      if (acao === 'nao-lida') {
        estado.naoLidaManual = id;
      } else if (acao === 'lida' && estado.naoLidaManual === id) {
        estado.naoLidaManual = null;
      }
      estado.erro = '';
      assinaturaAvisos = '';
      return depoisDaAcao();
    });
  }
  function conversaPorId(id) {
    if (estado.conv && estado.conv.id === id) {
      return estado.conv;
    }
    return estado.conversas.find(function (x) { return x.id === id; }) || null;
  }

  // ---------- menus: engrenagem, três pontinhos, botão direito da conversa ----------
  const elCfgMenu = $('[data-cfg-menu]');
  const elCfgCapt = $('[data-cfg-capt]');
  const elCfgAbrir = $('[data-cfg-abrir]');
  const elKebMenu = $('[data-keb-menu]');
  const elKebCapt = $('[data-keb-capt]');
  const elKebAbrir = $('[data-keb-abrir]');
  const elCvMenu = $('[data-cv-menu]');
  let cvId = null;

  function mostrarMenu(menu, capt, botao, aberto) {
    menu.hidden = !aberto;
    capt.hidden = !aberto;
    if (botao) {
      botao.setAttribute('aria-expanded', aberto ? 'true' : 'false');
    }
  }
  function fecharCvMenu() {
    elCvMenu.hidden = true;
    cvId = null;
  }
  function fecharMenus() {
    fecharMais();
    fecharBarra();
    fecharCvMenu();
    mostrarMenu(elCfgMenu, elCfgCapt, elCfgAbrir, false);
    mostrarMenu(elKebMenu, elKebCapt, elKebAbrir, false);
  }
  // Aviso V4 nas ações: na conversa aberta de outra pessoa, só o primário assume, deixa sem responsável, transfere,
  // finaliza ou arquiva. O servidor também recusa; aqui os botões somem.
  function deOutra(c) {
    return !EU.primario && !!c && !!c.responsavel && !c.ehMinha && !c.finalizada;
  }
  function rotular(botao, texto, iconeNome) {
    botao.querySelector('.waMenuItT').textContent = texto;
    if (iconeNome) {
      botao.querySelector('i').className = 'bi ' + iconeNome;
    }
  }

  // Engrenagem (desenho cfgItens L1269): as opções ligadas ganham "✓ " no começo.
  const LIGADAS = {
    som: function () { return estado.som; },
    ord: function () { return estado.ord; },
    verfim: function () { return estado.verfim; },
    prev: function () { return estado.prev; },
    arq: function () { return estado.verArq; },
    vercolab: function () { return !!window.BJWhatsappVerComo && window.BJWhatsappVerComo.ativo(); }
  };
  function abrirCfg() {
    const abrir = elCfgMenu.hidden;
    fecharMenus();
    if (!abrir) {
      return;
    }
    $$('[data-cfg]').forEach(function (b) {
      const ligada = LIGADAS[b.dataset.cfg];
      if (ligada) {
        rotular(b, (ligada() ? '✓ ' : '') + b.dataset.rotulo, b.dataset.cfg === 'som' ? (estado.som ? 'bi-volume-up' : 'bi-volume-mute') : null);
      }
    });
    // sem a aba Envios na página (o servidor a recusou), não há onde importar
    const importar = $('[data-cfg="importar"]');
    if (importar) {
      importar.hidden = !document.querySelector('[data-wa-envios]');
    }
    mostrarMenu(elCfgMenu, elCfgCapt, elCfgAbrir, true);
  }
  function alternarPreferencia(campo, chave) {
    estado[campo] = !estado[campo];
    gravar(chave, estado[campo]);
    assinaturaLista = '';
    pintarLista();
  }
  const ACOES_CFG = {
    som: function () {
      estado.som = !estado.som;
      gravar(K.som, estado.som);
      if (estado.som) {
        setTimeout(tocar, 60);
      }
    },
    lidas: function () {
      enviarAtendimento(URL_TODAS_LIDAS).then(function (res) {
        if (!res.ok) {
          mostrarErro(erroDe(res));
          return;
        }
        depoisDaAcao();
      });
    },
    ord: function () { alternarPreferencia('ord', K.ord); },
    verfim: function () { alternarPreferencia('verfim', K.verfim); },
    prev: function () { alternarPreferencia('prev', K.prev); },
    arq: function () {
      estado.verArq = !estado.verArq;
      carregarLista();
    },
    semnome: function () { mudarFiltro(estado.filtro === 'semnome' ? 'todas' : 'semnome'); },
    etq: function () { abrirModal('etq'); },
    rap: function () { abrirModal('rap'); },
    horario: function () { irParaConexao(); },
    conexao: function () { irParaConexao(); },
    importar: importarContatos,
    exportar: function (b) { window.location.href = b.dataset.url; },
    // "Ver como colaborador" (F41, desenho L1308): a escolha do colaborador e a saída ficam em js/whatsapp/ver-como.js.
    vercolab: function () {
      if (window.BJWhatsappVerComo) {
        window.BJWhatsappVerComo.alternar();
      }
    }
  };
  // Importar contatos (F34, desenho L1297): o confirm() com a declaração, depois a planilha; ela vai para a aba Envios,
  // que importa e mostra o resultado na nota. A última frase do confirm() do desenho (quem vem sem consentimento sai
  // dos envios) não entra: consentimento não tira ninguém do envio (B14).
  const DECLARACAO_DA_IMPORTACAO = 'Importar lista de contatos.\n\nDeclaro que os contatos desta planilha autorizaram ' +
    'receber mensagens do escritório, e que a origem dessa autorização está indicada na coluna própria.';
  function importarContatos() {
    const envios = document.querySelector('[data-wa-envios]');
    if (!envios || !window.confirm(DECLARACAO_DA_IMPORTACAO)) {
      return;
    }
    const inp = document.createElement('input');
    inp.type = 'file';
    inp.accept = '.csv,.txt';
    inp.style.display = 'none';
    inp.addEventListener('change', function () {
      const arquivo = inp.files && inp.files[0];
      if (arquivo) {
        const aba = $('[data-aba="env"]');
        if (aba) {
          aba.click();
        }
        envios.dispatchEvent(new CustomEvent('wa-ev:importar', { detail: { arquivo: arquivo } }));
      }
      inp.remove();
    });
    inp.addEventListener('cancel', function () { inp.remove(); });
    document.body.appendChild(inp);
    inp.click();
  }
  function irParaConexao() {
    const aba = $('[data-aba="con"]');
    if (aba) {
      aba.click();
    }
  }

  // Três pontinhos do cabeçalho (desenho keb L1476): itens do 2.3.
  function abrirKeb() {
    const abrir = elKebMenu.hidden;
    fecharMenus();
    if (!abrir || !estado.conv) {
      return;
    }
    const fim = !!estado.conv.finalizada;
    rotular($('[data-keb="finalizar"]'), fim ? 'Reabrir atendimento' : 'Finalizar atendimento');
    $('[data-keb="finalizar"]').hidden = deOutra(estado.conv);
    $('[data-keb="exportar"]').hidden = !temRegistro();
    mostrarMenu(elKebMenu, elKebCapt, elKebAbrir, true);
  }

  // Botão direito da conversa (desenho cvMenuItens L1415): o texto de cada item muda com a conversa.
  function abrirCvMenu(id, x, y) {
    fecharMenus();
    const c = conversaPorId(id);
    if (!c) {
      return;
    }
    cvId = id;
    const naoLida = c.naoLidas > 0 || c.lida === false;
    rotular(elCvMenu.querySelector('[data-cv="fixar"]'), c.fixada ? 'Desafixar' : 'Fixar no topo', c.fixada ? 'bi-pin-angle' : 'bi-pin-angle-fill');
    rotular(elCvMenu.querySelector('[data-cv="lida"]'), naoLida ? 'Marcar como lida' : 'Marcar como não lida');
    rotular(elCvMenu.querySelector('[data-cv="assumir"]'), c.ehMinha ? 'Deixar sem responsável' : 'Assumir o atendimento');
    rotular(elCvMenu.querySelector('[data-cv="finalizar"]'), c.finalizada ? 'Reabrir atendimento' : 'Finalizar atendimento');
    rotular(elCvMenu.querySelector('[data-cv="arquivar"]'), c.arquivada ? 'Desarquivar' : 'Arquivar conversa');
    const travada = deOutra(c);
    ['assumir', 'transferir', 'finalizar'].forEach(function (k) { elCvMenu.querySelector('[data-cv="' + k + '"]').hidden = travada; });
    elCvMenu.querySelector('[data-cv="arquivar"]').hidden = travada && !c.arquivada;
    elCvMenu.querySelector('[data-cv="exportar"]').hidden = !temRegistro();
    const menu = elCvMenu.querySelector('.waMenuCv');
    menu.style.left = Math.min(x, Math.max(10, window.innerWidth - 282)) + 'px';
    menu.style.top = Math.min(y, Math.max(10, window.innerHeight - 330)) + 'px';
    elCvMenu.hidden = false;
  }
  // Exportar conversa (desenho keb L1480 e cvMenuItens L1437): abre a janela do registro (PR 2.6, registro.js).
  // O servidor grava a nota na conversa; ao concluir, a conversa e a lista recarregam para mostrá-la.
  function temRegistro() {
    return !!(window.BJWhatsappRegistro && typeof window.BJWhatsappRegistro.exportar === 'function');
  }
  function exportarConversa(id) {
    if (!temRegistro()) {
      return;
    }
    window.BJWhatsappRegistro.exportar(id).then(function (r) {
      if (!r) {
        return;
      }
      if (estado.selId === id) {
        carregarConversa(id);
      }
      carregarLista();
    }).catch(function () { /* a janela já mostrou o erro */ });
  }
  function acaoDoCvMenu(item) {
    const id = cvId;
    const c = conversaPorId(id);
    fecharCvMenu();
    if (!c) {
      return;
    }
    switch (item) {
      case 'fixar': executarAcao(id, c.fixada ? 'desafixar' : 'fixar'); break;
      case 'lida': executarAcao(id, (c.naoLidas > 0 || c.lida === false) ? 'lida' : 'nao-lida'); break;
      case 'assumir': executarAcao(id, c.ehMinha ? 'liberar' : 'assumir'); break;
      case 'finalizar': executarAcao(id, c.finalizada ? 'reabrir' : 'finalizar'); break;
      case 'arquivar': executarAcao(id, c.arquivada ? 'desarquivar' : 'arquivar'); break;
      case 'transferir':
      case 'etiquetas':
        abrir(id);
        abrirModal(item === 'transferir' ? 'trans' : 'etq');
        break;
      case 'exportar':
        abrir(id);
        exportarConversa(id);
        break;
      default: break;
    }
  }

  // ---------- janelas do desenho (mdTem L686): Respostas rápidas, Etiquetas da conversa, Transferir atendimento ----------
  let modal = null;
  let rapEditando = null;
  function caixaDoModal() {
    return modal ? $('[data-md="' + modal.tipo + '"]') : null;
  }
  function avisoNoModal(texto) {
    const caixa = caixaDoModal();
    if (!caixa) {
      return;
    }
    const alvo = caixa.querySelector('[data-md-aviso]');
    if (!texto) {
      alvo.replaceChildren();
      return;
    }
    const a = aviso('waAviso waAvisoRed', 'bi-exclamation-circle', texto);
    a.setAttribute('role', 'alert');
    alvo.replaceChildren(a);
  }
  function abrirModal(tipo) {
    fecharMenus();
    fecharModal();
    modal = { tipo: tipo, convId: estado.selId };
    const caixa = caixaDoModal();
    caixa.hidden = false;
    avisoNoModal('');
    pintarModal();
    const carga = tipo === 'rap' ? carregarRespostas() : (tipo === 'etq' ? carregarEtiquetas() : carregarEquipe());
    carga.then(function () {
      if (modal && modal.tipo === tipo) {
        pintarModal();
      }
    });
  }
  function fecharModal() {
    const caixa = caixaDoModal();
    if (caixa) {
      caixa.hidden = true;
    }
    modal = null;
    mostrarFormResposta(null);
  }
  function opcao(titulo, descricao, aoClicar) {
    const b = el('button', 'waB2 waMdOpc');
    b.type = 'button';
    b.appendChild(el('b', null, titulo));
    b.appendChild(el('div', null, descricao));
    b.addEventListener('click', aoClicar);
    return b;
  }
  function pintarModal() {
    const caixa = caixaDoModal();
    if (!caixa) {
      return;
    }
    let itens = [];
    if (modal.tipo === 'rap') {
      itens = opcoesDeResposta();
    } else if (modal.tipo === 'etq') {
      itens = opcoesDeEtiqueta();
    } else if (modal.tipo === 'trans') {
      itens = estado.equipe.map(function (m) {
        return opcao(m.nome, 'Transferir para ' + m.nome, function () { transferir(m); });
      });
    }
    caixa.querySelector('[data-md-opc]').replaceChildren.apply(caixa.querySelector('[data-md-opc]'), itens);
  }

  // Respostas rápidas: escolher insere o texto; o primário também cria, edita e exclui (B9; o servidor recusa os outros).
  const elRapForm = $('[data-rap-form]');
  const elRapNova = $('[data-rap-nova]');
  const PODE_EDITAR_RESPOSTA = !!elRapForm && !!EU.primario;
  function opcoesDeResposta() {
    return estado.respostas.map(function (r) {
      const b = opcao(r.atalho + ' · ' + r.titulo, r.texto, function () {
        const c = estado.conv;
        fecharModal();
        if (c) {
          inserirNoTexto((elTexto.value ? elTexto.value + ' ' : '') + preencher(r.texto));
        }
      });
      if (!PODE_EDITAR_RESPOSTA) {
        return b;
      }
      const linha = el('div', 'waRapLin');
      linha.appendChild(b);
      const ed = el('button', 'waIc');
      ed.type = 'button';
      ed.setAttribute('aria-label', 'Editar resposta rápida');
      dica(ed, 'Editar resposta rápida');
      ed.appendChild(icone('bi-pencil'));
      ed.addEventListener('click', function () { mostrarFormResposta(r); });
      const ex = el('button', 'waIc');
      ex.type = 'button';
      ex.setAttribute('aria-label', 'Excluir resposta rápida');
      dica(ex, 'Excluir resposta rápida');
      ex.appendChild(icone('bi-trash3'));
      ex.addEventListener('click', function () { excluirResposta(r); });
      linha.appendChild(ed);
      linha.appendChild(ex);
      return linha;
    });
  }
  function mostrarFormResposta(r) {
    if (!elRapForm) {
      return;
    }
    rapEditando = r;
    elRapForm.hidden = r === null;
    elRapNova.hidden = r !== null;
    if (r !== null) {
      elRapForm.querySelector('[data-rap-atalho]').value = r.atalho || '/';
      elRapForm.querySelector('[data-rap-titulo]').value = r.titulo || '';
      elRapForm.querySelector('[data-rap-texto]').value = r.texto || '';
      elRapForm.querySelector('[data-rap-atalho]').focus();
    }
  }
  function salvarResposta() {
    const r = rapEditando;
    const corpo = {
      atalho: elRapForm.querySelector('[data-rap-atalho]').value,
      titulo: elRapForm.querySelector('[data-rap-titulo]').value,
      texto: elRapForm.querySelector('[data-rap-texto]').value
    };
    enviarAtendimento(r && r.id ? urlDe(URL_RESPOSTA, r.id) : URL_RESPOSTAS, corpo).then(function (res) {
      if (!res.ok) {
        avisoNoModal(erroDe(res));
        return;
      }
      avisoNoModal('');
      mostrarFormResposta(null);
      carregarRespostas().then(pintarModal);
    });
  }
  function excluirResposta(r) {
    if (!window.confirm('Excluir a resposta rápida ' + r.atalho + '? A equipe deixa de ver este atalho.')) {
      return;
    }
    enviarAtendimento(urlDe(URL_RESPOSTA_EXCLUIR, r.id)).then(function (res) {
      if (!res.ok) {
        avisoNoModal(erroDe(res));
        return;
      }
      avisoNoModal('');
      if (rapEditando && rapEditando.id === r.id) {
        mostrarFormResposta(null);
      }
      carregarRespostas().then(pintarModal);
    });
  }

  // Etiquetas da conversa: clicar marca ou desmarca; "+ Criar etiqueta" pergunta o nome e já marca a conversa.
  function opcoesDeEtiqueta() {
    const c = modal ? conversaPorId(modal.convId) : null;
    if (!c) {
      return [];
    }
    const minhas = (c.etiquetas || []).map(function (e) { return e.id; });
    const itens = estado.etiquetas.map(function (e) {
      const marcada = minhas.indexOf(e.id) >= 0;
      const n = (estado.contadores && estado.contadores['etq:' + e.id]) || 0;
      return opcao((marcada ? '✓ ' : '') + e.nome, n + ' conversa(s) com esta etiqueta', function () { etiquetar(c.id, e.id, !marcada); });
    });
    itens.push(opcao('+ Criar etiqueta', 'A nova etiqueta passa a valer como filtro para toda a equipe', function () { criarEtiqueta(c.id); }));
    return itens;
  }
  function etiquetar(convId, etiquetaId, marcar) {
    return enviarAtendimento(urlDe(URL_ETIQUETAR, convId), { etiquetaId: etiquetaId, marcar: marcar }).then(function (res) {
      if (!res.ok) {
        avisoNoModal(erroDe(res));
        return;
      }
      avisoNoModal('');
      const c = conversaPorId(convId);
      if (c && res.d.conversa) {
        c.etiquetas = res.d.conversa.etiquetas || [];
      }
      pintarModal();
      return depoisDaAcao();
    });
  }
  function criarEtiqueta(convId) {
    const t = String(window.prompt('Nome da etiqueta:', '') || '').trim();
    if (!t) {
      return;
    }
    enviarAtendimento(URL_ETIQUETAS, { nome: t }).then(function (res) {
      if (!res.ok) {
        avisoNoModal(erroDe(res));
        return;
      }
      const nova = res.d.etiqueta;
      const c = conversaPorId(convId);
      const ja = c && (c.etiquetas || []).some(function (e) { return e.id === nova.id; });
      carregarEtiquetas().then(function () {
        if (ja) {
          pintarModal();
          return null;
        }
        return etiquetar(convId, nova.id, true);
      });
    });
  }

  // Transferir atendimento: a lista da equipe vem do servidor; a troca fecha a janela.
  function transferir(m) {
    const id = modal ? modal.convId : null;
    if (!id) {
      return;
    }
    enviarAtendimento(urlDe(URL_TRANSFERIR, id), { usuarioId: m.id }).then(function (res) {
      if (!res.ok) {
        avisoNoModal(erroDe(res));
        return;
      }
      fecharModal();
      depoisDaAcao();
    });
  }

  // ---------- atalho / na caixa de texto (B9): a lista das respostas rápidas filtra ao digitar ----------
  let barra = null;
  function fecharBarra() {
    if (barra) {
      barra.menu.remove();
      barra = null;
    }
  }
  function filtrarBarra() {
    const antes = elTexto.value.slice(0, elTexto.selectionStart);
    const m = /^\/(\S*)$/.exec(antes);
    if (!m || elTexto.disabled) {
      fecharBarra();
      return;
    }
    const q = m[1].toLowerCase();
    const lista = estado.respostas.filter(function (r) {
      return r.atalho.toLowerCase().indexOf(q) >= 0 || r.titulo.toLowerCase().indexOf(q) >= 0;
    });
    if (!lista.length) {
      fecharBarra();
      return;
    }
    if (!barra) {
      const menu = el('div', 'waMenu waMenuBarra');
      menu.setAttribute('role', 'listbox');
      menu.setAttribute('aria-label', 'Respostas rápidas');
      elTexto.parentNode.appendChild(menu);
      barra = { menu: menu, lista: [], ativo: 0 };
    }
    barra.lista = lista;
    barra.ativo = Math.min(barra.ativo, lista.length - 1);
    pintarBarra();
  }
  function pintarBarra() {
    const itens = barra.lista.map(function (r, i) {
      const it = el('button', 'waMenuIt' + (i === barra.ativo ? ' waMenuItOn' : ''));
      it.type = 'button';
      it.setAttribute('role', 'option');
      it.setAttribute('aria-selected', i === barra.ativo ? 'true' : 'false');
      it.title = r.texto;
      it.appendChild(icone('bi-lightning-charge'));
      it.appendChild(document.createTextNode(r.atalho + ' · ' + r.titulo));
      it.addEventListener('mousedown', function (e) { e.preventDefault(); });
      it.addEventListener('click', function () { escolherNaBarra(r); });
      return it;
    });
    barra.menu.replaceChildren.apply(barra.menu, itens);
    const on = barra.menu.children[barra.ativo];
    if (on && on.scrollIntoView) {
      on.scrollIntoView({ block: 'nearest' });
    }
  }
  function escolherNaBarra(r) {
    const depois = elTexto.value.slice(elTexto.selectionStart);
    fecharBarra();
    const texto = preencher(r.texto);
    inserirNoTexto(texto + depois);
    elTexto.setSelectionRange(texto.length, texto.length);
  }
  function teclaNaBarra(e) {
    if (!barra) {
      return false;
    }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      const n = barra.lista.length;
      barra.ativo = (barra.ativo + (e.key === 'ArrowDown' ? 1 : n - 1)) % n;
      pintarBarra();
      return true;
    }
    if ((e.key === 'Enter' && !e.shiftKey) || e.key === 'Tab') {
      e.preventDefault();
      escolherNaBarra(barra.lista[barra.ativo]);
      return true;
    }
    if (e.key === 'Escape') {
      e.preventDefault();
      e.stopPropagation();
      fecharBarra();
      return true;
    }
    return false;
  }

  // Modelo aprovado (PR 2.5b): o escolher (js/whatsapp/modelos.js) devolve os valores e a central envia e põe a mensagem.
  function usarModelo() {
    const id = estado.selId;
    if (id === null || !window.BJWhatsappModelos || estado.enviandoModelo) {
      return;
    }
    window.BJWhatsappModelos.escolher({ conversaId: id, contato: null }).then(function (r) {
      if (!r || estado.enviandoModelo) {
        return null;
      }
      // Um envio de modelo por vez: um segundo clique durante o POST não manda de novo.
      estado.enviandoModelo = true;

      return window.BJWhatsappModelos.enviar(id, r).finally(function () { estado.enviandoModelo = false; });
    }).then(function (res) {
      if (!res) {
        return;
      }
      if (res.ok) {
        if (estado.selId === id && res.mensagem && !estado.msgs.some(function (m) { return m.id === res.mensagem.id; })) {
          estado.msgs.push(res.mensagem);
          pintarMensagens(true);
        }
        carregarLista();
      } else if (estado.selId === id) {
        estado.erro = res.erro || 'Não foi possível enviar o modelo. Tente de novo.';
        pintarCompositor();
      }
    });
  }

  // ---------- eventos ----------
  elConvs.addEventListener('click', function (e) {
    const b = e.target.closest('.waConv, .waRes');
    if (!b || !elConvs.contains(b)) {
      return;
    }
    const id = Number(b.classList.contains('waConv') ? b.dataset.id : b.dataset.conversa);
    if (id) {
      abrirOuRecarregar(id);
    }
  });
  function abrirOuRecarregar(id) {
    if (estado.selId === id) {
      estado.naoLidaManual = null;
      postarLida(id).then(carregarLista);
      return;
    }
    abrir(id);
  }

  $$('[data-kpi]').forEach(function (b) {
    b.addEventListener('click', function () {
      const k = b.dataset.kpi;
      mudarFiltro(estado.filtro === k ? 'todas' : k);
    });
  });
  // Delegado: os chips de etiqueta entram e saem com a lista de etiquetas.
  elChips.addEventListener('click', function (e) {
    const b = e.target.closest('[data-chip]');
    if (b && elChips.contains(b)) {
      mudarFiltro(b.dataset.chip);
    }
  });
  $('[data-filtro-limpar]').addEventListener('click', function () { mudarFiltro('todas'); });
  $$('[data-seta]').forEach(function (b) {
    b.addEventListener('click', function () {
      elChips.scrollBy({ left: Number(b.dataset.seta) * 150, behavior: 'smooth' });
    });
  });

  elBusca.addEventListener('input', function () {
    estado.termo = elBusca.value;
    if (timerBusca) {
      clearTimeout(timerBusca);
    }
    if (estado.termo.trim() === '') {
      estado.busca = null;
      pintarLista();
      carregarLista();
      return;
    }
    pintarLista();
    timerBusca = setTimeout(carregarLista, ESPERA_BUSCA_MS);
  });

  function guardarRascunho() {
    const rasc = ler(K.rasc, {});
    if (estado.selId !== null) {
      if (elTexto.value.trim() !== '') {
        rasc[estado.selId] = elTexto.value;
      } else {
        delete rasc[estado.selId];
      }
      gravar(K.rasc, rasc);
    }
  }
  elTexto.addEventListener('input', function () {
    guardarRascunho();
    ajustarAltura();
    if (estado.erro) {
      estado.erro = '';
    }
    pintarCompositor();
    filtrarBarra();
  });
  elTexto.addEventListener('keydown', function (e) {
    if (teclaNaBarra(e)) {
      return;
    }
    if (e.key === 'Enter' && !e.shiftKey && !e.ctrlKey && !e.altKey && !e.isComposing) {
      e.preventDefault();
      enviar();
    }
  });
  elEnviar.addEventListener('click', enviar);
  elMais.addEventListener('click', abrirMais);

  // atendimento (PR 2.3): engrenagem, três pontinhos, botão direito, cabeçalho e janelas
  elCfgAbrir.addEventListener('click', abrirCfg);
  elCfgCapt.addEventListener('click', fecharMenus);
  $$('[data-cfg]').forEach(function (b) {
    b.addEventListener('click', function () {
      fecharMenus();
      const acao = ACOES_CFG[b.dataset.cfg];
      if (acao) {
        acao(b);
      }
    });
  });
  elKebAbrir.addEventListener('click', abrirKeb);
  elKebCapt.addEventListener('click', fecharMenus);
  $$('[data-keb]').forEach(function (b) {
    b.addEventListener('click', function () {
      const c = estado.conv;
      fecharMenus();
      if (!c) {
        return;
      }
      // "Dados do contato" (desenho keb L1476): o painel é do js/whatsapp/painel-contato.js (PR 2.4b).
      if (b.dataset.keb === 'dados') {
        if (window.BJWhatsappPainel) {
          window.BJWhatsappPainel.abrir();
        }

        return;
      }
      if (b.dataset.keb === 'exportar') {
        exportarConversa(c.id);
        return;
      }
      executarAcao(c.id, b.dataset.keb === 'finalizar' ? (c.finalizada ? 'reabrir' : 'finalizar') : 'nao-lida');
    });
  });
  $('[data-topo-transferir]').addEventListener('click', function () { abrirModal('trans'); });
  $('[data-topo-finalizar]').addEventListener('click', function () { executarAcao(estado.selId, 'finalizar'); });
  elConvs.addEventListener('contextmenu', function (e) {
    const b = e.target.closest('.waConv');
    if (!b || !elConvs.contains(b)) {
      return;
    }
    e.preventDefault();
    abrirCvMenu(Number(b.dataset.id), e.clientX, e.clientY);
  });
  function fecharCvMenuPeloFundo(e) {
    e.preventDefault();
    fecharCvMenu();
  }
  $('[data-cv-capt]').addEventListener('click', fecharCvMenuPeloFundo);
  $('[data-cv-capt]').addEventListener('contextmenu', fecharCvMenuPeloFundo);
  $$('[data-cv]').forEach(function (b) {
    b.addEventListener('click', function () { acaoDoCvMenu(b.dataset.cv); });
  });
  $$('[data-md]').forEach(function (fundo) {
    fundo.addEventListener('click', function (e) {
      if (e.target === fundo) {
        fecharModal();
      }
    });
    fundo.querySelector('[data-md-fechar]').addEventListener('click', fecharModal);
  });
  if (elRapForm) {
    elRapNova.addEventListener('click', function () { mostrarFormResposta({ id: null, atalho: '/', titulo: '', texto: '' }); });
    elRapForm.querySelector('[data-rap-cancelar]').addEventListener('click', function () { mostrarFormResposta(null); });
    elRapForm.addEventListener('submit', function (e) {
      e.preventDefault();
      salvarResposta();
    });
  }
  elTexto.addEventListener('blur', function () { setTimeout(fecharBarra, 120); });

  // divisor da largura da lista
  function aplicarLargura(w) {
    estado.larg = Math.max(240, Math.min(560, w));
    elLista.style.width = estado.larg + 'px';
  }
  (function () {
    const g = Number(ler(K.larg, LARG_PADRAO));
    aplicarLargura(isFinite(g) && g > 0 ? g : LARG_PADRAO);
  })();
  elDivisor.addEventListener('mousedown', function (e) {
    e.preventDefault();
    const x0 = e.clientX;
    const w0 = estado.larg;
    elDivisor.classList.add('waDivAt');
    document.body.style.userSelect = 'none';
    function mover(ev) {
      aplicarLargura(w0 + (ev.clientX - x0));
    }
    function soltar() {
      document.removeEventListener('mousemove', mover);
      document.removeEventListener('mouseup', soltar);
      document.body.style.userSelect = '';
      elDivisor.classList.remove('waDivAt');
      gravar(K.larg, estado.larg);
    }
    document.addEventListener('mousemove', mover);
    document.addEventListener('mouseup', soltar);
  });
  elDivisor.addEventListener('dblclick', function () {
    aplicarLargura(LARG_PADRAO);
    gravar(K.larg, LARG_PADRAO);
  });

  // abas (Atendimento e Conexão)
  $$('[data-aba]').forEach(function (b) {
    b.addEventListener('click', function () {
      estado.aba = b.dataset.aba;
      $$('[data-aba]').forEach(function (x) { x.classList.toggle('waAbaOn', x === b); });
      $$('[data-aba-painel]').forEach(function (p) { p.hidden = p.dataset.abaPainel !== estado.aba; });
      if (estado.aba === 'at') {
        carregarLista();
      }
    });
  });

  // atalhos: Ctrl/Cmd+K, Esc, setas
  document.addEventListener('keydown', function (e) {
    if (estado.aba !== 'at') {
      return;
    }
    if ((e.ctrlKey || e.metaKey) && !e.altKey && String(e.key).toLowerCase() === 'k') {
      e.preventDefault();
      elBusca.focus();
      elBusca.select();
      return;
    }
    if (e.key === 'Escape') {
      // Ordem do desenho (L1036): menu da conversa, menus abertos, janela, busca, filtro.
      if (!$('[data-cv-menu]').hidden) {
        fecharCvMenu();
      } else if (menuMais || !$('[data-cfg-menu]').hidden || !$('[data-keb-menu]').hidden) {
        fecharMenus();
      } else if (modal) {
        fecharModal();
      } else if (estado.termo !== '') {
        elBusca.value = '';
        estado.termo = '';
        estado.busca = null;
        pintarLista();
        carregarLista();
      } else if (estado.filtro !== 'todas') {
        mudarFiltro('todas');
      }
      return;
    }
    if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && !modal) {
      const alvo = e.target;
      const tag = alvo && alvo.tagName ? alvo.tagName : '';
      if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.ctrlKey || e.metaKey || e.altKey) {
        return;
      }
      if (!estado.visiveis.length || estado.termo.trim() !== '') {
        return;
      }
      e.preventDefault();
      const i = estado.visiveis.findIndex(function (c) { return c.id === estado.selId; });
      let n;
      if (i < 0) {
        n = 0;
      } else {
        n = e.key === 'ArrowDown' ? Math.min(estado.visiveis.length - 1, i + 1) : Math.max(0, i - 1);
      }
      abrirOuRecarregar(estado.visiveis[n].id);
    }
  });

  // ao vivo: a cada 5 s, pausado com a aba do navegador oculta
  function atualizarAoVivo() {
    if (document.hidden || estado.aba !== 'at') {
      return;
    }
    carregarLista();
    if (estado.selId !== null && !estado.enviando) {
      carregarConversa(estado.selId, false);
    }
  }
  setInterval(atualizarAoVivo, INTERVALO_MS);
  // O painel "Dados do contato" (PR 2.4b) mudou o contato ou a pasta: lista e conversa recarregam já.
  raiz.addEventListener('whatsapp:recarregar', atualizarAoVivo);
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) {
      atualizarAoVivo();
    }
  });

  // splash: some pela animação; depois sai do DOM. Caixa carregada na entrada do sistema há menos de 1 h (C33, L1203):
  // o rápido, que some em 0,9 s, com o texto do desenho. A hora é lida antes de a primeira lista remarcá-la.
  const splash = $('.waLoad');
  const caixaEm = horaDaCaixa();
  if (splash && caixaEm && Date.now() - caixaEm >= 0 && Date.now() - caixaEm < 3600000) {
    splash.classList.remove('waLoadLento');
    splash.classList.add('waLoadRap');
    const txt = splash.querySelector('[data-load-txt]');
    if (txt && splash.dataset.textoRapido) {
      txt.textContent = splash.dataset.textoRapido;
    }
  }
  pintarCache();
  if (splash) {
    splash.addEventListener('animationend', function (e) {
      if (e.target === splash) {
        splash.remove();
      }
    });
  }

  mostrarPainel(false);
  pintarLista();
  carregarLista();
  carregarEtiquetas();
  carregarRespostas();
})();
