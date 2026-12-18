/* WhatsApp, Central de atendimento (PR 2.2). O Twig (_central.html.twig) traz o esqueleto; aqui a tela busca o JSON
   do servidor e preenche lista, KPIs, chips, busca e conversa. Comportamento tirado do JS do desenho (22 - WhatsApp -
   VS 17.12.26.dc.html): filtros, ordenação, divisor, atalhos, rascunhos, compositor. Todo texto vindo do JSON entra
   por textContent (nunca innerHTML com dado). PR 2.4a: anexo, cartão de contato, encaminhar, seleção, destaque,
   estrela, menu do botão direito, emoji, menu "+" e as janelas de envio. Fora deste PR: engrenagem, menus de conversa,
   painel Dados do contato, etiquetas, "digitando". */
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
  const URL_ARQUIVOS = raiz.dataset.urlArquivos;
  const URL_CONTATO = raiz.dataset.urlContato;
  const URL_ENCAMINHAR = raiz.dataset.urlEncaminhar;
  const URL_IMPORTANTE = raiz.dataset.urlImportante;
  const URL_DESTAQUE = raiz.dataset.urlDestaque;
  const URL_APAGAR = raiz.dataset.urlApagar;
  const URL_SALVAR_CONTATO = raiz.dataset.urlSalvarContato;
  const URL_APAGAR_ARQUIVO = raiz.dataset.urlApagarArquivo;
  // O limite do documento vem do servidor (em bytes): o mesmo número que ele usa para recusar o arquivo.
  const LIMITE_ARQUIVO = Number(raiz.dataset.limiteArquivo) || 0;
  const CSRF = raiz.dataset.csrf;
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
    emo: 'bj-wa-emo'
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
  const elEmoji = $('[data-emoji]');
  const elBarraSel = $('[data-barra-sel]');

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
    selMsgs: null, // null fora do modo seleção; senão a lista de ids marcados
    info: null // aviso azul curto: { texto, url?, nome? }
  };
  let seqLista = 0;
  let seqConversa = 0;
  let assinaturaLista = '';
  let assinaturaAvisos = '';
  let nosMsgs = new Map();
  let timerBusca = null;

  // Lista de emojis do desenho (96 pares, copiados literais): [nome da aba, ícone, [[emoji, palavras de busca]]]
  const EMO = [
    ['Usados', 'bi-clock-history', []],
    ['Rostos', 'bi-emoji-smile', [['😀','sorriso feliz'],['🙂','leve sorriso'],['😊','contente'],['😉','piscada'],['😅','alívio riso'],['😂','rindo'],['🥲','emocionado'],['😌','tranquilo'],['🤔','pensando dúvida'],['😐','neutro'],['😕','confuso'],['😟','preocupado'],['😞','triste'],['😢','chorando'],['😮','surpreso'],['😳','espanto'],['😴','sono'],['🤐','silêncio'],['😎','tranquilo óculos'],['🤝','acordo aperto de mão'],['🙏','obrigado por favor'],['👋','olá tchau'],['👍','positivo ok joia'],['👎','negativo'],['👏','parabéns palmas'],['💪','força'],['✍️','assinar escrever'],['🫡','à disposição']]],
    ['Trabalho', 'bi-briefcase', [['📄','documento papel'],['📑','documentos anexos'],['📋','lista prancheta'],['📁','pasta'],['📂','pasta aberta'],['🗂️','pastas arquivo'],['📎','anexo clipe'],['🖇️','anexos'],['✅','feito concluído ok'],['☑️','marcado'],['❌','errado cancelado'],['⚠️','atenção aviso'],['❗','importante'],['❓','dúvida'],['📅','agenda data'],['🗓️','calendário'],['⏰','prazo alarme'],['⏳','aguardando prazo'],['🕐','horário'],['⚖️','justiça direito'],['🏛️','tribunal fórum'],['👨‍⚖️','juiz'],['📌','fixar importante'],['🔔','lembrete aviso'],['🔒','sigilo seguro'],['🔑','acesso chave'],['💼','trabalho escritório'],['🖊️','caneta assinatura'],['🧾','recibo nota'],['💰','dinheiro pagamento'],['💳','cartão pagamento'],['🏦','banco'],['📊','relatório gráfico'],['📈','aumento'],['📉','queda'],['🧮','cálculo'],['🏠','imóvel casa'],['🏢','prédio condomínio'],['🚗','veículo carro'],['📍','endereço local'],['📞','telefone ligação'],['📱','celular'],['💻','computador'],['📧','e-mail'],['🖨️','impressora imprimir'],['🔍','buscar consulta']]],
    ['Símbolos', 'bi-star', [['❤️','coração'],['🧡','coração laranja'],['💙','coração azul'],['⭐','estrela favorito'],['🌟','destaque'],['🔥','urgente quente'],['💡','ideia'],['🎯','meta objetivo'],['🚀','rápido lançamento'],['🎉','comemoração parabéns'],['🎊','festa'],['☕','café'],['🙌','comemorar'],['🤞','torcendo'],['👌','ok certo'],['➡️','seta direita'],['⬅️','seta esquerda'],['🔄','atualizar'],['♻️','reaproveitar'],['🆗','ok'],['🆘','socorro urgente'],['🔝','topo']]]
  ];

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
  // POST de ação: devolve { ok, d, status }; ok só quando o servidor respondeu {ok:true}.
  function chamar(url, corpo) {
    return postar(url, corpo).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (d) {
        return { ok: r.ok && !!d && d.ok === true, d: d, status: r.status };
      });
    });
  }
  function erroDe(res, padrao) {
    return (res && res.d && res.d.erro) ? res.d.erro : padrao;
  }
  function urlDe(modelo, id) {
    return modelo.replace('__ID__', encodeURIComponent(String(id)));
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
      default: return true;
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
  function itemConversa(c) {
    const b = el('button', 'waConv' + (c.id === estado.selId ? ' waConvOn' : ''));
    b.type = 'button';
    b.dataset.id = String(c.id);
    const av = el('span', 'waAv', c.iniciais || '');
    av.style.background = c.cor || '#0a6fa0';
    b.appendChild(av);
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
    const url = URL_CONVERSAS + (termo ? (URL_CONVERSAS.indexOf('?') >= 0 ? '&' : '?') + 'busca=' + encodeURIComponent(termo) : '');
    return pedir(url).then(function (r) {
      return r.ok ? r.json() : null;
    }).then(function (d) {
      if (!d || eu !== seqLista || termo !== estado.termo.trim()) {
        return;
      }
      estado.conversas = Array.isArray(d.conversas) ? d.conversas : [];
      estado.kpis = d.kpis || estado.kpis;
      estado.contadores = d.contadores || estado.contadores;
      estado.busca = termo ? (d.busca || null) : null;
      estado.carregouLista = true;
      pintarLista();
    }).catch(function () { /* falha de rede: mantém o que está na tela */ });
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

  function soDigitos(t) {
    return String(t || '').replace(/\D/g, '');
  }
  // "Conversar": abre a conversa que já tem esse telefone; sem ela, avisa a tela (a ligação com a pasta vem depois).
  function conversarCom(nome, telefone) {
    const dig = soDigitos(telefone);
    const achada = dig === '' ? null : estado.conversas.find(function (c) {
      const outro = soDigitos(c.telefone);
      if (outro === '') {
        return false;
      }
      if (outro === dig) {
        return true;
      }
      const curto = outro.length < dig.length ? outro : dig;
      const longo = outro.length < dig.length ? dig : outro;
      return curto.length >= 10 && longo.endsWith(curto);
    });
    if (achada) {
      abrirOuRecarregar(achada.id);
      return;
    }
    raiz.dispatchEvent(new CustomEvent('whatsapp:conversar', { detail: { nome: nome, telefone: telefone } }));
  }
  // Cartão já salvo nesta tela: o botão fica desligado (cada clique criaria outro cliente).
  const cartoesSalvos = new Set();
  function salvarContatoRecebido(m, indice, botao) {
    if (botao.disabled) {
      return;
    }
    botao.disabled = true;
    chamar(urlDe(URL_SALVAR_CONTATO, m.id), { cartao: indice }).then(function (res) {
      if (res.ok && res.d.cliente) {
        cartoesSalvos.add(m.id + ':' + indice);
        mostrarInfo({ texto: 'Contato salvo no sistema: ', url: res.d.cliente.url, nome: res.d.cliente.nome || '' });
        if (estado.selId !== null) {
          carregarConversa(estado.selId, false);
        }
        return;
      }
      botao.disabled = false;
      mostrarErro(erroDe(res, 'Não foi possível salvar o contato. Tente de novo.'));
    }).catch(function () {
      botao.disabled = false;
      mostrarErro('Não foi possível salvar o contato. Verifique a conexão e tente de novo.');
    });
  }
  function botaoDoCartao(icone_, rotulo, tip, ao) {
    const b = el('button');
    b.type = 'button';
    b.appendChild(icone(icone_));
    b.appendChild(document.createTextNode(rotulo));
    dica(b, tip);
    b.addEventListener('click', function (e) {
      e.stopPropagation();
      ao(b);
    });
    return b;
  }

  function cartaoContato(m) {
    const frag = document.createDocumentFragment();
    (m.contato || []).forEach(function (ct, indice) {
      const c = el('div', 'waCtt');
      const nome = String(ct.nome || '');
      const av = el('span', 'waAv', nome.trim().split(/\s+/).slice(0, 2).map(function (p) { return p.charAt(0); }).join('').toUpperCase());
      av.style.cssText = 'width:34px; height:34px; font-size:12.5px; background:#0a6fa0;';
      c.appendChild(av);
      const t = el('span');
      t.style.cssText = 'flex:1; min-width:0;';
      const b = el('b', null, nome);
      b.style.cssText = 'display:block; font-size:13.5px;';
      t.appendChild(b);
      const telefone = (ct.telefones || [])[0] || '';
      const tel = el('span', null, (ct.telefones || []).join(', '));
      tel.style.cssText = 'font-size:12px; color:#5b7383;';
      t.appendChild(tel);
      c.appendChild(t);
      frag.appendChild(c);
      const barra = el('div', 'waCttB');
      barra.appendChild(botaoDoCartao('bi-chat-dots', 'Conversar', 'Abrir ou iniciar a conversa com este contato', function () {
        conversarCom(nome, telefone);
      }));
      if (m.direcao === 'entrada' && !m.apagada) {
        const salvar = botaoDoCartao('bi-person-plus', 'Salvar no sistema', 'Registrar o contato na pasta', function (botao) {
          salvarContatoRecebido(m, indice, botao);
        });
        salvar.disabled = cartoesSalvos.has(m.id + ':' + indice);
        barra.appendChild(salvar);
      }
      frag.appendChild(barra);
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
      no.addEventListener('click', function (e) {
        if (estado.selMsgs !== null) {
          e.preventDefault(); // em modo seleção o clique só marca a mensagem
          return;
        }
        const painel = window.BJWhatsappPainel;
        if (painel && typeof painel.abrirArquivo === 'function') {
          e.preventDefault();
          painel.abrirArquivo({
            id: a.id,
            mensagemId: m.id,
            nome: a.nome,
            mime: a.mime,
            url: a.url,
            quando: m.momento,
            quem: m.direcao === 'entrada' ? nomeDe(estado.conv || {}) : ((m.autor && m.autor.nome) || 'Escritório')
          });
        }
      });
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

  function selecionavel(m) {
    return m.direcao !== 'nota' && !m.apagada && m.tipo !== 'sistema';
  }
  function marcadaNaSelecao(m) {
    return estado.selMsgs !== null && estado.selMsgs.indexOf(m.id) >= 0;
  }
  function botaoEncaminhar(m) {
    const b = el('button', 'waFw');
    b.type = 'button';
    b.setAttribute('aria-label', 'Encaminhar mensagem');
    dica(b, 'Encaminhar');
    b.appendChild(icone('bi-reply-fill', 'display:inline-block; transform:scaleX(-1);'));
    b.addEventListener('click', function (e) {
      e.stopPropagation();
      abrirEncaminhar([m.id]);
    });
    return b;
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
    const podeMarcar = estado.selMsgs !== null && selecionavel(m);
    if (podeMarcar) {
      const marcada = marcadaNaSelecao(m);
      const sb = el('button', 'waSel1' + (marcada ? ' waSel1On' : ''));
      sb.type = 'button';
      sb.setAttribute('aria-label', 'Selecionar mensagem');
      sb.appendChild(icone(marcada ? 'bi-check-circle-fill' : 'bi-circle'));
      sb.addEventListener('click', function (e) {
        e.stopPropagation();
        alternarSelecao(m.id);
      });
      linha.appendChild(sb);
    }
    const figurinha = m.tipo === 'figurinha' && !m.apagada;
    const balao = el('div', 'waB ' + (m.direcao === 'nota' ? 'waBi' : (saiu ? 'waBn' : 'waBc')));
    if (m.apagada) {
      balao.classList.add('waBdel');
    }
    if (m.destacada && !m.apagada) {
      balao.classList.add('waBdest');
    }
    if (podeMarcar && marcadaNaSelecao(m)) {
      balao.classList.add('waBsel');
    }
    if (figurinha) {
      balao.classList.add('waBfig');
    }
    if (m.reacoes && m.reacoes.length) {
      balao.classList.add('waBrea');
    }
    balao.addEventListener('contextmenu', function (e) {
      abrirMenuMensagem(e, m);
    });
    balao.addEventListener('click', function () {
      if (podeMarcar) {
        alternarSelecao(m.id);
      }
    });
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
    }
    const bh = el('div', 'waBh');
    if (!m.apagada && m.direcao !== 'nota' && m.tipo !== 'sistema') {
      bh.appendChild(botaoEncaminhar(m));
    }
    if (m.importante && !m.apagada) {
      bh.appendChild(dica(icone('bi-star-fill', 'color:#c18a16; font-size:11px;'), 'Marcada como importante'));
    }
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
      const assin = JSON.stringify([m, novoDia, mesmo, estado.selMsgs !== null, marcadaNaSelecao(m)]);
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
    if (!c) {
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
    const chave = JSON.stringify([c.bloqueio, c.trava, c.horasDesdeCliente, c.foraDoHorario, estado.nota, estado.erro, estado.info, EU.primario]);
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
      if (window.BJWhatsappModelos) {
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
    if (estado.info) {
      const i = el('div', 'waTrava');
      i.setAttribute('role', 'status');
      i.appendChild(icone('bi-check-circle'));
      const t = el('span', null, estado.info.texto);
      if (estado.info.url) {
        const l = el('a', null, estado.info.nome);
        l.href = estado.info.url;
        l.target = '_blank';
        l.rel = 'noopener noreferrer';
        t.appendChild(l);
        t.appendChild(document.createTextNode('.'));
      }
      i.appendChild(t);
      itens.push(i);
    }
    if (estado.erro) {
      const e = aviso('waAviso waAvisoRed', 'bi-exclamation-circle', estado.erro);
      e.setAttribute('role', 'alert');
      itens.push(e);
    }
    elAvisos.replaceChildren.apply(elAvisos, itens);
  }
  let timerInfo = null;
  function mostrarInfo(info) {
    estado.info = info;
    pintarAvisos();
    if (timerInfo) {
      clearTimeout(timerInfo);
    }
    timerInfo = setTimeout(function () {
      estado.info = null;
      pintarAvisos();
    }, info.url ? 10000 : 4000);
  }
  function limparInfo() {
    if (timerInfo) {
      clearTimeout(timerInfo);
    }
    timerInfo = null;
    estado.info = null;
  }
  function mostrarErro(texto) {
    estado.erro = texto;
    pintarAvisos();
  }
  // Troca (ou acrescenta) no estado as mensagens que o servidor devolveu e repinta.
  function atualizarMensagens(lista) {
    (lista || []).forEach(function (nova) {
      const i = estado.msgs.findIndex(function (x) { return x.id === nova.id; });
      if (i >= 0) {
        estado.msgs[i] = nova;
      } else {
        estado.msgs.push(nova);
      }
    });
    podarSelecao();
    pintarMensagens(false);
    carregarLista();
  }
  // Tira da seleção o que sumiu ou foi apagado (por outra pessoa ou pelo polling).
  function podarSelecao() {
    if (estado.selMsgs === null) {
      return;
    }
    estado.selMsgs = estado.selMsgs.filter(function (sid) {
      return estado.msgs.some(function (x) { return x.id === sid && selecionavel(x); });
    });
    pintarBarraSelecao();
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
    elEmoji.disabled = t.travado;
    if (t.travado) {
      fecharEmoji();
    }
    pintarAvisos();
  }
  function ajustarAltura() {
    elTexto.style.height = 'auto';
    elTexto.style.height = Math.max(42, elTexto.scrollHeight + 2) + 'px';
  }

  // menu "+": Nota interna e, fora do modo nota, os envios (anexo, contato, vários arquivos)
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
  function itemDeMenu(icone_, rotulo, tip, ao, classe) {
    const item = el('button', 'waMenuIt' + (classe ? ' ' + classe : ''));
    item.type = 'button';
    item.setAttribute('role', 'menuitem');
    item.title = tip;
    item.appendChild(icone(icone_));
    item.appendChild(document.createTextNode(rotulo));
    item.addEventListener('click', ao);
    return item;
  }
  function abrirMais() {
    if (menuMais) {
      fecharMais();
      return;
    }
    fecharEmoji();
    const captura = el('div', 'waCapt');
    captura.addEventListener('click', fecharMais);
    const menu = el('div', 'waMenu waMenuMais');
    menu.setAttribute('role', 'menu');
    menu.appendChild(itemDeMenu(
      estado.nota ? 'bi-reply' : 'bi-sticky',
      estado.nota ? 'Voltar à resposta ao cliente' : 'Nota interna',
      'A nota fica registrada na conversa e não é enviada ao cliente',
      function () { alternarNota(!estado.nota); }
    ));
    if (!estado.nota && !travas().travado) {
      menu.appendChild(itemDeMenu('bi-paperclip', 'Anexar documento ou foto', 'Enviar um arquivo pela conversa', function () { fecharMais(); abrirJanelaAnexo(); }));
      menu.appendChild(itemDeMenu('bi-person-vcard', 'Enviar um contato', 'Compartilha nome e telefone, como cartão', function () { fecharMais(); abrirJanelaContato(); }));
      menu.appendChild(itemDeMenu('bi-files', 'Enviar vários arquivos', 'Muitos arquivos de uma vez, por pacote com link ou em fila', function () { fecharMais(); abrirJanelaLote(); }));
    }
    elMais.parentNode.appendChild(captura);
    elMais.parentNode.appendChild(menu);
    menuMais = { captura: captura, menu: menu };
    elMais.setAttribute('aria-expanded', 'true');
  }

  // ---------- emoji (F72) ----------
  const emo = { painel: null, busca: '', cat: 1 };
  function emojisUsados() {
    const u = ler(K.emo, []);
    return Array.isArray(u) ? u : [];
  }
  function listaDeEmojis() {
    const q = emo.busca.trim().toLowerCase();
    if (q) {
      const L = [];
      EMO.forEach(function (g) {
        g[2].forEach(function (e) {
          if (e[1].indexOf(q) >= 0 && !L.some(function (x) { return x[0] === e[0]; })) {
            L.push(e);
          }
        });
      });
      return L;
    }
    if (emo.cat === 0) {
      return emojisUsados().map(function (u) {
        let achado = null;
        EMO.forEach(function (g) {
          g[2].forEach(function (e) {
            if (e[0] === u) {
              achado = e;
            }
          });
        });
        return achado || [u, 'emoji'];
      });
    }
    return EMO[emo.cat][2];
  }
  function inserirEmoji(e) {
    gravar(K.emo, [e].concat(emojisUsados().filter(function (x) { return x !== e; })).slice(0, 24));
    const v = elTexto.value;
    const a = elTexto.selectionStart;
    const b = elTexto.selectionEnd;
    let pos;
    if (typeof a === 'number') {
      elTexto.value = v.slice(0, a) + e + v.slice(b);
      pos = a + e.length;
    } else {
      elTexto.value = v + e;
      pos = elTexto.value.length;
    }
    elTexto.dispatchEvent(new Event('input')); // salva o rascunho, ajusta a altura e habilita o Enviar
    elTexto.focus();
    try {
      elTexto.setSelectionRange(pos, pos);
    } catch (x) { /* sem seleção: segue */ }
    renderEmoji(); // a aba Usados muda
  }
  function renderEmoji() {
    if (!emo.painel) {
      return;
    }
    const p = emo.painel;
    p.abas.forEach(function (b, i) { b.classList.toggle('waEmoCOn', emo.cat === i); });
    const buscando = emo.busca.trim() !== '';
    p.titulo.textContent = buscando ? 'Resultado da busca' : EMO[emo.cat][0];
    const L = listaDeEmojis();
    const botoes = L.map(function (e) {
      const b = el('button', 'waEmoB', e[0]);
      b.type = 'button';
      dica(b, e[1]);
      b.addEventListener('click', function () { inserirEmoji(e[0]); });
      return b;
    });
    p.grade.replaceChildren.apply(p.grade, botoes);
    p.vazio.hidden = L.length > 0;
  }
  function fecharEmoji() {
    if (emo.painel) {
      emo.painel.captura.remove();
      emo.painel.no.remove();
      emo.painel = null;
    }
    elEmoji.setAttribute('aria-expanded', 'false');
  }
  function abrirEmoji() {
    if (emo.painel) {
      fecharEmoji();
      return;
    }
    fecharMais();
    emo.busca = '';
    emo.cat = 1;
    const captura = el('div', 'waCapt');
    captura.addEventListener('click', fecharEmoji);
    const no = el('div', 'waEmo');
    no.setAttribute('role', 'dialog');
    no.setAttribute('aria-label', 'Emojis');
    const buscaCx = el('div', 'waEmoBusca');
    const campo = document.createElement('input');
    campo.type = 'text';
    campo.placeholder = 'Pesquisar emoji';
    campo.setAttribute('aria-label', 'Pesquisar emoji');
    campo.autocomplete = 'off';
    campo.addEventListener('input', function () {
      emo.busca = campo.value;
      renderEmoji();
    });
    buscaCx.appendChild(campo);
    no.appendChild(buscaCx);
    const cats = el('div', 'waEmoCat');
    const abas = EMO.map(function (g, i) {
      const b = el('button', 'waEmoC');
      b.type = 'button';
      dica(b, g[0]);
      b.setAttribute('aria-label', g[0]);
      b.appendChild(icone(g[1]));
      b.addEventListener('click', function () {
        emo.cat = i;
        emo.busca = '';
        campo.value = '';
        renderEmoji();
      });
      cats.appendChild(b);
      return b;
    });
    no.appendChild(cats);
    const titulo = el('div', 'waEmoT');
    no.appendChild(titulo);
    const grade = el('div', 'waEmoG');
    no.appendChild(grade);
    const vazio = el('div', null, 'Nenhum emoji para esta busca.');
    vazio.style.cssText = 'padding:14px; text-align:center; font-size:12.5px; color:#5b7383;';
    vazio.hidden = true;
    no.appendChild(vazio);
    elEmoji.parentNode.appendChild(captura);
    elEmoji.parentNode.appendChild(no);
    emo.painel = { captura: captura, no: no, abas: abas, titulo: titulo, grade: grade, vazio: vazio };
    elEmoji.setAttribute('aria-expanded', 'true');
    renderEmoji();
    campo.focus();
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
    av.textContent = c.iniciais || '';
    av.style.background = c.cor || '#0a6fa0';
    $('[data-chat-nome]').textContent = nomeDe(c);
    const partes = [c.telefone || '', (c.situacao && c.situacao.texto) || ''];
    if (c.responsavel && c.responsavel.nome) {
      partes.push(c.responsavel.nome);
    }
    $('[data-chat-sub]').textContent = partes.filter(function (p) { return p !== ''; }).join(' · ');
  }
  function postarLida(id) {
    return postar(urlDe(URL_LIDA, id)).catch(function () { /* o próximo ciclo tenta de novo */ });
  }
  function carregarConversa(id, aoAbrir) {
    const eu = ++seqConversa;
    return pedir(urlDe(URL_CONVERSA, id)).then(function (r) {
      return r.ok ? r.json() : null;
    }).then(function (d) {
      if (!d || eu !== seqConversa || estado.selId !== id || !d.conversa) {
        return;
      }
      estado.conv = d.conversa;
      estado.msgs = Array.isArray(d.mensagens) ? d.mensagens : [];
      podarSelecao();
      pintarTopo();
      pintarMensagens(aoAbrir);
      pintarCompositor();
      if (aoAbrir) {
        ajustarAltura();
      }
      if (d.conversa.naoLidas > 0 && !document.hidden) {
        postarLida(id).then(carregarLista);
      }
    }).catch(function () { /* mantém a conversa como está */ });
  }
  function abrir(id) {
    if (estado.selId === id) {
      return;
    }
    pararAudios();
    fecharMais();
    fecharEmoji();
    fecharMenuMensagem();
    fecharJanela();
    estado.selMsgs = null;
    pintarBarraSelecao();
    limparInfo();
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

  // ---------- janelas do desenho (F90 a F93): uma moldura só ----------
  let janela = null;
  function fecharJanela() {
    if (janela) {
      janela.remove();
      janela = null;
    }
  }
  // opcoes: [{ r, d, ao }]. A moldura é a do desenho (L686-696): fundo escuro, caixa waC, título waH, opções waB2.
  function abrirJanela(cfg) {
    fecharJanela();
    fecharMais();
    fecharEmoji();
    const fundo = el('div');
    fundo.style.cssText = 'position:fixed; inset:0; background:rgba(8,24,34,.55); z-index:200; display:flex; align-items:center; justify-content:center; padding:18px;';
    fundo.addEventListener('click', fecharJanela);
    const caixa = el('div', 'waC');
    caixa.style.cssText = 'width:min(520px, 100%); max-height:86vh; overflow:auto;';
    caixa.setAttribute('role', 'dialog');
    caixa.setAttribute('aria-modal', 'true');
    caixa.setAttribute('aria-label', cfg.titulo);
    caixa.addEventListener('click', function (e) { e.stopPropagation(); });
    const h = el('div', 'waH');
    h.appendChild(icone(cfg.icone));
    h.appendChild(document.createTextNode(cfg.titulo));
    caixa.appendChild(h);
    const corpo = el('div');
    corpo.style.cssText = 'padding:14px 16px;';
    const sub = el('div', null, cfg.sub);
    sub.style.cssText = 'font-size:13px; color:#5b7383; margin-bottom:10px;';
    corpo.appendChild(sub);
    if (!cfg.opcoes.length) {
      const vz = el('div', null, 'Nenhuma outra conversa para escolher.');
      vz.style.cssText = 'font-size:13px; color:#5b7383; margin-bottom:7px;';
      corpo.appendChild(vz);
    }
    cfg.opcoes.forEach(function (o) {
      const b = el('button', 'waB2');
      b.type = 'button';
      b.style.cssText = 'width:100%; height:auto; padding:9px 11px; text-align:left; margin-bottom:7px; display:block;';
      b.appendChild(el('b', null, o.r));
      const d = el('div', null, o.d);
      d.style.cssText = 'font-size:12px; color:#5b7383;';
      b.appendChild(d);
      b.addEventListener('click', o.ao);
      corpo.appendChild(b);
    });
    const rodape = el('div');
    rodape.style.cssText = 'display:flex; justify-content:flex-end; margin-top:6px;';
    const fechar = el('button', 'waB2', 'Fechar');
    fechar.type = 'button';
    fechar.addEventListener('click', fecharJanela);
    rodape.appendChild(fechar);
    corpo.appendChild(rodape);
    caixa.appendChild(corpo);
    fundo.appendChild(caixa);
    raiz.appendChild(fundo);
    janela = fundo;
  }

  function pastaDe(c) {
    const p = c && c.pasta;
    if (!p) {
      return '';
    }
    return typeof p === 'string' ? p : String(p.numero || p.nome || '');
  }
  // As outras conversas da lista, para "Enviar um contato" e "Encaminhar".
  function opcoesDeConversa(ao) {
    return ordenar(estado.conversas.filter(function (c) { return c.id !== estado.selId; })).map(function (c) {
      const pasta = pastaDe(c);
      return { r: nomeDe(c), d: (c.telefone || '') + (pasta ? ' · ' + pasta : ''), ao: function () { ao(c); } };
    });
  }

  // Um arquivo por requisição, em sequência: cada um só sai depois que o anterior respondeu.
  let enviandoArquivos = false;
  function enviarArquivos(arquivos) {
    const id = estado.selId;
    if (id === null || !arquivos.length || enviandoArquivos) {
      return;
    }
    enviandoArquivos = true;
    estado.erro = '';
    const erros = [];
    const limiteMb = Math.floor(LIMITE_ARQUIVO / 1048576);
    function fim() {
      enviandoArquivos = false;
      if (timerInfo) {
        clearTimeout(timerInfo);
        timerInfo = null;
      }
      estado.info = null;
      if (estado.selId === id) {
        estado.erro = erros.join(' ');
        pintarAvisos();
      }
      carregarLista();
    }
    // A fila para no primeiro erro: diz quantos ficaram para trás.
    function ficaramSemEnviar(i) {
      const faltam = arquivos.length - i - 1;
      if (faltam > 0) {
        erros.push(faltam === 1 ? '1 arquivo ficou sem enviar.' : faltam + ' arquivos ficaram sem enviar.');
      }
    }
    function passo(i) {
      if (i >= arquivos.length) {
        fim();
        return;
      }
      const f = arquivos[i];
      if (LIMITE_ARQUIVO > 0 && f.size > LIMITE_ARQUIVO) {
        erros.push('O arquivo ' + f.name + ' passa do limite de ' + limiteMb + ' MB.');
        passo(i + 1);
        return;
      }
      if (estado.selId === id) {
        if (timerInfo) {
          clearTimeout(timerInfo);
          timerInfo = null;
        }
        estado.info = { texto: 'Enviando arquivo ' + (i + 1) + ' de ' + arquivos.length + '.' };
        pintarAvisos();
      }
      const corpo = new FormData();
      corpo.append('arquivos[]', f);
      corpo.append('_token', CSRF);
      pedir(urlDe(URL_ARQUIVOS, id), { method: 'POST', body: corpo }).then(function (r) {
        return r.json().catch(function () { return null; }).then(function (d) { return { ok: r.ok && !!d && d.ok === true, d: d }; });
      }).then(function (res) {
        if (!res.ok) {
          erros.push(erroDe(res, 'Não foi possível enviar o arquivo ' + f.name + '. Tente de novo.'));
          ficaramSemEnviar(i);
          fim();
          return;
        }
        if (estado.selId === id) {
          (res.d.mensagens || []).forEach(function (m) {
            if (!estado.msgs.some(function (x) { return x.id === m.id; })) {
              estado.msgs.push(m);
            }
          });
          pintarMensagens(true);
        }
        passo(i + 1);
      }).catch(function () {
        erros.push('Não foi possível enviar o arquivo ' + f.name + '. Verifique a conexão e tente de novo.');
        ficaramSemEnviar(i);
        fim();
      });
    }
    passo(0);
  }
  // Seletor de arquivos escondido; um só, reaproveitado.
  let elArquivo = null;
  function escolherArquivos(accept, varios) {
    if (!elArquivo) {
      elArquivo = document.createElement('input');
      elArquivo.type = 'file';
      elArquivo.hidden = true;
      raiz.appendChild(elArquivo);
    }
    elArquivo.value = '';
    elArquivo.multiple = varios;
    if (accept) {
      elArquivo.setAttribute('accept', accept);
    } else {
      elArquivo.removeAttribute('accept');
    }
    elArquivo.onchange = function () {
      const lista = Array.from(elArquivo.files || []);
      elArquivo.value = '';
      enviarArquivos(lista);
    };
    elArquivo.click();
  }
  function abrirJanelaAnexo() {
    const mb = Math.floor(LIMITE_ARQUIVO / 1048576);
    abrirJanela({
      icone: 'bi-paperclip',
      titulo: 'Anexar arquivo',
      sub: 'No sistema, o arquivo é enviado pela API e fica guardado junto da conversa.',
      opcoes: [
        { r: 'Documento (PDF, DOCX)', d: 'Até ' + mb + ' MB por arquivo', ao: function () { fecharJanela(); escolherArquivos('.pdf,.doc,.docx', false); } },
        { r: 'Imagem', d: 'JPG ou PNG', ao: function () { fecharJanela(); escolherArquivos('image/jpeg,image/png', false); } }
      ]
    });
  }
  function abrirJanelaLote() {
    abrirJanela({
      icone: 'bi-files',
      titulo: 'Enviar vários arquivos',
      sub: 'A Meta entrega um arquivo por mensagem. Mandar dezenas de arquivos seguidos enche o telefone do cliente e derruba a qualidade do número. Por isso o caminho recomendado é o pacote com link.',
      opcoes: [
        { r: 'Enviar um a um, em fila', d: 'O sistema envia com intervalo entre as mensagens, para não disparar o controle de qualidade da Meta. Use para poucos arquivos, até cinco.', ao: function () { fecharJanela(); escolherArquivos('', true); } }
      ]
    });
  }
  function abrirJanelaContato() {
    abrirJanela({
      icone: 'bi-person-vcard',
      titulo: 'Enviar um contato',
      sub: 'O contato vai como cartão, com nome e telefone. Quem recebe pode salvar com um toque.',
      opcoes: opcoesDeConversa(function (c) {
        const id = estado.selId;
        fecharJanela();
        if (id === null) {
          return;
        }
        chamar(urlDe(URL_CONTATO, id), { conversaDoContato: c.id }).then(function (res) {
          if (!res.ok) {
            mostrarErro(erroDe(res, 'Não foi possível enviar o contato. Tente de novo.'));
            return;
          }
          if (estado.selId === id) {
            (res.d.mensagens || []).forEach(function (m) {
              if (!estado.msgs.some(function (x) { return x.id === m.id; })) {
                estado.msgs.push(m);
              }
            });
            pintarMensagens(true);
          }
          carregarLista();
        }).catch(function () {
          mostrarErro('Não foi possível enviar o contato. Verifique a conexão e tente de novo.');
        });
      })
    });
  }
  // F93: ids das mensagens desta conversa; o destino é escolhido na janela.
  function abrirEncaminhar(ids) {
    if (!ids.length) {
      return;
    }
    abrirJanela({
      icone: 'bi-arrow-right-short',
      titulo: 'Encaminhar mensagem',
      sub: 'O texto é enviado como mensagem sua, e o encaminhamento fica registrado nas duas conversas.',
      opcoes: opcoesDeConversa(function (c) {
        const origem = estado.selId;
        fecharJanela();
        chamar(urlDe(URL_ENCAMINHAR, c.id), { mensagens: ids }).then(function (res) {
          if (!res.ok) {
            mostrarErro(erroDe(res, 'Não foi possível encaminhar. Tente de novo.'));
            return;
          }
          if (estado.selMsgs !== null) {
            sairSelecao();
          }
          carregarLista();
          if (estado.selId === origem) {
            carregarConversa(origem, false);
          }
        }).catch(function () {
          mostrarErro('Não foi possível encaminhar. Verifique a conexão e tente de novo.');
        });
      })
    });
  }

  // ---------- seleção de mensagens (F70) ----------
  function textoDaSelecao(n) {
    if (n === 0) {
      return 'Toque nas mensagens que quer encaminhar';
    }
    return n === 1 ? '1 mensagem selecionada' : n + ' mensagens selecionadas';
  }
  function pintarBarraSelecao() {
    if (estado.selMsgs === null) {
      elBarraSel.replaceChildren();
      return;
    }
    const n = estado.selMsgs.length;
    const barra = el('div', 'waBarSel');
    barra.appendChild(icone('bi-check2-square'));
    const t = el('span', null, textoDaSelecao(n));
    t.style.flex = '1';
    barra.appendChild(t);
    const enc = el('button', 'waB2');
    enc.type = 'button';
    enc.disabled = n === 0;
    enc.appendChild(icone('bi-reply-fill', 'display:inline-block; transform:scaleX(-1);'));
    enc.appendChild(document.createTextNode('Encaminhar'));
    enc.addEventListener('click', function () { abrirEncaminhar(estado.selMsgs.slice()); });
    barra.appendChild(enc);
    const cop = el('button', 'waB2');
    cop.type = 'button';
    cop.disabled = n === 0;
    cop.appendChild(icone('bi-clipboard'));
    cop.appendChild(document.createTextNode('Copiar'));
    cop.addEventListener('click', copiarSelecao);
    barra.appendChild(cop);
    const can = el('button', 'waB2', 'Cancelar');
    can.type = 'button';
    can.addEventListener('click', sairSelecao);
    barra.appendChild(can);
    elBarraSel.replaceChildren(barra);
  }
  function entrarSelecao(idInicial) {
    estado.selMsgs = idInicial === undefined ? [] : [idInicial];
    pintarBarraSelecao();
    pintarMensagens(false);
  }
  function sairSelecao() {
    estado.selMsgs = null;
    pintarBarraSelecao();
    pintarMensagens(false);
  }
  function alternarSelecao(id) {
    if (estado.selMsgs === null) {
      return;
    }
    const i = estado.selMsgs.indexOf(id);
    if (i >= 0) {
      estado.selMsgs.splice(i, 1);
    } else {
      estado.selMsgs.push(id);
    }
    pintarBarraSelecao();
    pintarMensagens(false);
  }
  function copiarParaAreaDeTransferencia(texto) {
    try {
      const p = navigator.clipboard.writeText(texto);
      if (p && typeof p.catch === 'function') {
        p.catch(function () { /* sem permissão da área de transferência: segue */ });
      }
    } catch (e) { /* sem área de transferência: segue */ }
  }
  function copiarSelecao() {
    const marcadas = estado.msgs.filter(function (m) { return estado.selMsgs !== null && estado.selMsgs.indexOf(m.id) >= 0; });
    const texto = marcadas.map(function (m) {
      const quem = m.direcao === 'entrada' ? nomeDe(estado.conv || {}) : ((m.autor && m.autor.nome) || 'Escritório');
      return quem + ' · ' + dt(m.momento).toLocaleString('pt-BR') + '\n' + (m.texto || '');
    }).join('\n\n');
    copiarParaAreaDeTransferencia(texto);
    sairSelecao();
  }

  // ---------- menu do botão direito na mensagem (F69) ----------
  let menuMsg = null;
  const pastasDaConversa = new Map();
  // O painel do contato mudou o contato ou a pasta: a pasta guardada deixa de valer.
  raiz.addEventListener('whatsapp:recarregar', function () { pastasDaConversa.clear(); });
  function fecharMenuMensagem() {
    if (menuMsg) {
      menuMsg.captura.remove();
      menuMsg.menu.remove();
      menuMsg = null;
    }
  }
  function marcarMensagem(url, m, valor) {
    chamar(urlDe(url, m.id), { valor: valor }).then(function (res) {
      if (!res.ok) {
        mostrarErro(erroDe(res, 'Não foi possível atualizar a mensagem. Tente de novo.'));
        return;
      }
      atualizarMensagens(res.d.mensagens);
    }).catch(function () {
      mostrarErro('Não foi possível atualizar a mensagem. Verifique a conexão e tente de novo.');
    });
  }
  function apagarMensagem(m) {
    if (!window.confirm('Apagar esta mensagem no BlueJus?\n\nO texto deixa de aparecer na conversa e fica no lugar o registro de quem apagou e quando, para a auditoria.\n\nO que já chegou ao celular do contato não sai por aqui.')) {
      return;
    }
    chamar(urlDe(URL_APAGAR, m.id), {}).then(function (res) {
      if (!res.ok) {
        mostrarErro(erroDe(res, 'Não foi possível apagar a mensagem. Tente de novo.'));
        return;
      }
      atualizarMensagens(res.d.mensagens);
    }).catch(function () {
      mostrarErro('Não foi possível apagar a mensagem. Verifique a conexão e tente de novo.');
    });
  }
  function baixarAnexo(a) {
    const l = document.createElement('a');
    l.href = a.url;
    l.download = a.nome || '';
    l.rel = 'noopener noreferrer';
    document.body.appendChild(l);
    l.click();
    l.remove();
  }
  // O polling pode ter trocado a mensagem com o menu aberto: vale a versão de agora.
  function mensagemAtual(m) {
    return estado.msgs.find(function (x) { return x.id === m.id; }) || m;
  }
  function itensDoMenu(m) {
    if (m.apagada) {
      const em = m.apagada.em ? dt(m.apagada.em).toLocaleString('pt-BR') : '';
      return [{ r: 'Mensagem apagada por ' + (m.apagada.por || ''), ic: 'bi-trash3', tip: em, on: function () {} }];
    }
    const nota = m.direcao === 'nota';
    const texto = m.texto || '';
    const itens = [];
    if (texto !== '' && !nota && !elTexto.disabled) {
      const curto = texto.slice(0, 90) + (texto.length > 90 ? '…' : '');
      itens.push({ r: 'Responder', ic: 'bi-reply', tip: 'Cita este trecho na sua resposta', on: function () {
        elTexto.value = '"' + curto + '"\n' + elTexto.value;
        elTexto.dispatchEvent(new Event('input'));
        ajustarAltura();
        elTexto.focus();
      } });
    }
    if (m.anexo && m.anexo.url) {
      itens.push({ r: 'Baixar ' + (m.anexo.nome || 'arquivo'), ic: 'bi-download', tip: 'No sistema, o arquivo vem do servidor', on: function () { baixarAnexo(m.anexo); } });
    }
    // 2.4b: aqui entra "Incluir na agenda" (calendar-plus), entre "Baixar" e "Selecionar mensagens".
    if (selecionavel(m)) {
      itens.push({ r: 'Selecionar mensagens', ic: 'bi-check2-square', tip: 'Marcar várias para encaminhar de uma vez', on: function () { entrarSelecao(m.id); } });
    }
    if (texto !== '') {
      itens.push({ r: 'Copiar texto', ic: 'bi-clipboard', tip: 'Copia a mensagem para a área de transferência', on: function () { copiarParaAreaDeTransferencia(texto); } });
    }
    itens.push({ r: m.destacada ? 'Tirar o destaque' : 'Destacar em amarelo', ic: 'bi-highlighter', tip: 'Realça a mensagem na conversa, para a equipe toda', on: function () { const a = mensagemAtual(m); marcarMensagem(URL_DESTAQUE, a, !a.destacada); } });
    itens.push({ r: m.importante ? 'Tirar de importantes' : 'Marcar como importante', ic: m.importante ? 'bi-star-fill' : 'bi-star', tip: 'Fica com estrela, para achar depois', on: function () { const a = mensagemAtual(m); marcarMensagem(URL_IMPORTANTE, a, !a.importante); } });
    if (m.tipo !== 'sistema') {
      itens.push({ r: 'Apagar aqui, para a equipe', ic: 'bi-trash3', tip: 'Some da conversa no BlueJus, com registro de quem apagou', on: function () { apagarMensagem(m); } });
    }
    if (!nota && selecionavel(m)) {
      itens.push({ r: 'Encaminhar para outra conversa', ic: 'bi-arrow-right-short', tip: 'Envia este texto para outro contato', on: function () { abrirEncaminhar([m.id]); } });
    }
    // Pasta da conversa aberta: vem do painel do contato (pastaDaConversa, PR 2.4b) e fica guardada por conversa.
    // Pasta que a pessoa não acessa (numero nulo): nem Registrar nem Vincular.
    const painel = window.BJWhatsappPainel;
    if (painel && m.tipo !== 'sistema' && pastasDaConversa.has(estado.selId)) {
      const pasta = pastasDaConversa.get(estado.selId);
      if (pasta && pasta.numero && typeof painel.registrarNaPasta === 'function') {
        itens.push({ r: 'Registrar na pasta ' + pasta.numero, ic: 'bi-folder-plus', tip: 'Deixa registrado na pasta que esta mensagem foi juntada', on: function () {
          Promise.resolve(painel.registrarNaPasta(m.id)).then(function () {
            if (estado.selId !== null) {
              carregarConversa(estado.selId, false);
            }
          });
        } });
      } else if (!pasta && typeof painel.vincularPasta === 'function') {
        itens.push({ r: 'Vincular a uma pasta', ic: 'bi-folder-plus', tip: 'Deixa registrado na pasta que esta mensagem foi juntada', on: function () { painel.vincularPasta(); } });
      }
    }
    return itens;
  }
  function abrirMenuMensagem(e, m) {
    e.preventDefault();
    fecharMais();
    fecharEmoji();
    fecharMenuMensagem();
    const captura = el('div');
    captura.style.cssText = 'position:fixed; inset:0; z-index:120;';
    captura.addEventListener('click', fecharMenuMensagem);
    captura.addEventListener('contextmenu', function (ev) {
      ev.preventDefault();
      fecharMenuMensagem();
    });
    const x = Math.min(e.clientX, Math.max(10, window.innerWidth - 282));
    const y = Math.min(e.clientY, Math.max(10, window.innerHeight - 250));
    const menu = el('div', 'waMenu');
    menu.setAttribute('role', 'menu');
    menu.style.cssText = 'position:fixed; z-index:121; top:' + y + 'px; left:' + x + 'px; right:auto; bottom:auto;';
    preencherMenu(menu, m);
    raiz.appendChild(captura);
    raiz.appendChild(menu);
    menuMsg = { captura: captura, menu: menu };
    buscarPastaDoMenu(menu, m);
  }
  function preencherMenu(menu, m) {
    menu.textContent = '';
    itensDoMenu(m).forEach(function (o) {
      menu.appendChild(itemDeMenu(o.ic, o.r, o.tip, function () {
        fecharMenuMensagem();
        o.on();
      }));
    });
  }
  // Primeira vez nesta conversa: pergunta a pasta ao painel e, se o menu ainda estiver aberto, refaz os itens.
  function buscarPastaDoMenu(menu, m) {
    const painel = window.BJWhatsappPainel;
    const convId = estado.selId;
    if (!painel || typeof painel.pastaDaConversa !== 'function' || m.apagada || m.tipo === 'sistema' || pastasDaConversa.has(convId)) {
      return;
    }
    Promise.resolve(painel.pastaDaConversa()).then(function (pasta) {
      if (estado.selId !== convId) {
        return;
      }
      pastasDaConversa.set(convId, pasta || null);
      if (menuMsg && menuMsg.menu === menu) {
        preencherMenu(menu, m);
      }
    }).catch(function () { /* sem a pasta, o menu fica sem o item */ });
  }

  // Para a janela do arquivo (F86, da frente do painel do contato): botão "Apagar" do arquivo da conversa.
  window.BJWhatsappMensagens = {
    botaoApagarArquivo: function (f, fecharJanelaDoArquivo) {
      const c = estado.conv;
      if (!c || !f || !f.mensagemId || (c.trava && !EU.primario)) {
        return null; // conversa de outro responsável: só o primário apaga
      }
      const b = el('button', 'waB2');
      b.type = 'button';
      b.style.cssText = 'border-color:#f1c4c9; color:#7f1c23;';
      b.appendChild(icone('bi-trash3'));
      b.appendChild(document.createTextNode('Apagar'));
      b.addEventListener('click', function () {
        if (b.disabled) {
          return;
        }
        if (!window.confirm('Apagar o arquivo ' + (f.nome || '') + ' da conversa?\n\nO arquivo deixa de existir no BlueJus e fica uma nota na conversa. O que já chegou ao celular do contato não sai por aqui.')) {
          return;
        }
        b.disabled = true;
        chamar(urlDe(URL_APAGAR_ARQUIVO, f.mensagemId), {}).then(function (res) {
          b.disabled = false;
          if (!res.ok) {
            mostrarErro(erroDe(res, 'Não foi possível apagar o arquivo. Tente de novo.'));
            return;
          }
          atualizarMensagens(res.d.mensagens);
          if (estado.selId !== null) {
            carregarConversa(estado.selId, false); // traz a nota que o servidor deixa na conversa
          }
          if (typeof fecharJanelaDoArquivo === 'function') {
            fecharJanelaDoArquivo();
          }
        }).catch(function () {
          b.disabled = false;
          mostrarErro('Não foi possível apagar o arquivo. Verifique a conexão e tente de novo.');
        });
      });
      return b;
    }
  };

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
  $$('[data-chip]').forEach(function (b) {
    b.addEventListener('click', function () { mudarFiltro(b.dataset.chip); });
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

  elTexto.addEventListener('input', function () {
    const rasc = ler(K.rasc, {});
    if (estado.selId !== null) {
      if (elTexto.value.trim() !== '') {
        rasc[estado.selId] = elTexto.value;
      } else {
        delete rasc[estado.selId];
      }
      gravar(K.rasc, rasc);
    }
    ajustarAltura();
    if (estado.erro) {
      estado.erro = '';
    }
    pintarCompositor();
  });
  elTexto.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey && !e.ctrlKey && !e.altKey && !e.isComposing) {
      e.preventDefault();
      enviar();
    }
  });
  elEnviar.addEventListener('click', enviar);
  elMais.addEventListener('click', abrirMais);
  elEmoji.addEventListener('click', abrirEmoji);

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
      if (menuMsg) {
        fecharMenuMensagem();
      } else if (menuMais || emo.painel) {
        fecharMais();
        fecharEmoji();
      } else if (janela) {
        fecharJanela();
      } else if (estado.selMsgs !== null) {
        sairSelecao();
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
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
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
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) {
      atualizarAoVivo();
    }
  });

  // splash: some pela animação; depois sai do DOM
  const splash = $('.waLoad');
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
})();
