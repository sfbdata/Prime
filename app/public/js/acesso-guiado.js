/* BlueJus · Acesso guiado (M11.1; 3 níveis no desenho bj-guia-v3.js de 09/12/26): balões que apresentam o sistema.
   Três níveis ("trilhas"): `base` (Conhecer o sistema, os 17 passos do catálogo menu.usuario.guia), `av` (Simulação de
   atendimento, cena por cena) e `pro` (Domínio por módulo, uma fase por aba do sistema). A janela de escolha
   (BJGuia.escolher) mostra os três com o ponto em que a pessoa parou; abre pelo capelo da barra do topo, pelo item
   "Acesso guiado" do menu do perfil ([data-bj-guia]) e por Configurações.
   O estado (EstadoDoGuia: nao, fonte, trat, base/av/pro com {fim, passo, vezes}, sessao) vem do servidor no
   data-guia-estado de #bjcf-ov (templates/menu_usuario/_configuracoes.html.twig), e cada mudança grava por POST JSON
   (patch parcial). "Ver depois" grava o passo do nível e marca a sessão do navegador (sessionStorage), para não abrir
   sozinho de novo. Abre sozinho só na tela do Expediente ([data-guia-auto]), uma vez, e só o nível base. Com o guia
   aberto, a `sessao` guarda onde ele está, para retomar na mesma cena depois de trocar de tela. */
(function () {
  'use strict';
  if (window.BJGuia) return;

  const FS = [14.5, 16.5, 19];
  const raiz = () => document.getElementById('bjcf-ov');
  const t = (chave, params) => (window.BJ_T ? window.BJ_T.t(chave, params) : chave);
  const G = 'menu.usuario.guia.';

  /* Estado: lido do data-guia-estado uma vez; as gravações atualizam a cópia local e vão ao servidor. */
  const vazia = () => ({ fim: false, passo: 0, vezes: 0 });
  function normal(p) {
    p = p && typeof p === 'object' ? p : {};
    const base = Object.assign(vazia(), p.base || (p.fim ? { fim: true } : {}));
    return {
      nao: !!p.nao, fonte: [0, 1, 2].includes(p.fonte) ? p.fonte : 0, trat: ['Dr.', 'Dra.', 'nome'].includes(p.trat) ? p.trat : '',
      base: base, av: Object.assign(vazia(), p.av || {}), pro: Object.assign({}, p.pro || {}), sessao: p.sessao || null, fim: base.fim
    };
  }
  let estado = null;
  function ler() {
    if (estado) return estado;
    const d = (raiz() || { dataset: {} }).dataset;
    let p = null;
    try { p = JSON.parse(d.guiaEstado || 'null'); } catch (e) { p = null; }
    if (!p) { const f = parseInt(d.guiaFonte, 10); p = { nao: d.guiaNao === '1', fim: d.guiaFim === '1', fonte: f }; }
    estado = normal(p);
    return estado;
  }
  /* A mesma mesclagem do servidor (EstadoDoGuia::mesclar): nível e fase campo a campo, sessão inteira. */
  function mesclar(e, patch) {
    const n = Object.assign({}, e, patch);
    ['base', 'av'].forEach(k => { if (patch[k]) n[k] = Object.assign({}, e[k], patch[k]); });
    if (patch.pro) { n.pro = Object.assign({}, e.pro); Object.keys(patch.pro).forEach(f => { n.pro[f] = Object.assign(vazia(), e.pro[f], patch.pro[f]); }); }
    if ('fim' in patch) n.base = Object.assign({}, n.base, { fim: patch.fim });
    n.fim = n.base.fim;
    return n;
  }
  function gravar(patch) {
    estado = mesclar(ler(), patch);
    const o = raiz(); if (!o || !o.dataset.urlGuia) return;
    const token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    try {
      fetch(o.dataset.urlGuia, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token }, body: JSON.stringify(patch), keepalive: true }).catch(() => {});
    } catch (e) { /* sem rede: o estado local vale nesta página */ }
  }

  /* Quem está usando: primeiro nome e o tratamento escolhido (padrão do desenho: Dra. se o primeiro nome termina em "a",
     senão Dr.; "nome" = só pelo nome). */
  function pessoa() {
    const nome = String((raiz() || { dataset: {} }).dataset.guiaNome || '').trim();
    // Título guardado dentro do nome ("Dra. Ana") não vira o primeiro nome.
    const partes = nome.split(/\s+/).filter(x => !/^dra?\.?$/i.test(x));
    const primeiro = (partes[0] || '').replace(/^./, c => c.toUpperCase());
    const tr = ler().trat || (/a$/i.test(primeiro) ? 'Dra.' : 'Dr.');
    const trat = tr === 'nome' ? '' : tr;
    return {
      nome: primeiro, trat: trat, chamada: ((trat ? trat + ' ' : '') + primeiro).trim(),
      vindo: t(G + 'tratamento.vindo_' + (tr === 'Dra.' ? 'dra' : tr === 'Dr.' ? 'dr' : 'nome'))
    };
  }
  const params = () => { const p = pessoa(); return { chamada: p.chamada, nome: p.nome, vindo: p.vindo }; };

  const vis = e => { if (!e) return null; const r = e.getBoundingClientRect(); return r.width > 4 && r.height > 4 && getComputedStyle(e).visibility !== 'hidden' ? e : null; };
  const q = s => { for (const e of document.querySelectorAll(s)) if (vis(e)) return e; return null; };

  /* Atalho de módulo: o link da barra do topo e, na falta dele, o do menu lateral (se estiver à vista). */
  function links() { try { return JSON.parse((raiz() || { dataset: {} }).dataset.guiaLinks || '{}'); } catch (e) { return {}; } }
  const modulo = chave => () => {
    const href = links()[chave]; if (!href) return null;
    for (const a of document.querySelectorAll('.navtop-subnav a, .pje-menu-link')) if (a.getAttribute('href') === href && vis(a)) return a;
    return null;
  };

  /* Nível base: [alvo, número do passo no catálogo]; alvo nulo = passo centralizado, sem foco. */
  const PASSOS = [
    [null, 1],
    [() => q('#sidebarToggleBtn'), 2],
    [modulo('expediente'), 3],
    [() => q('.exp-nova-pasta[data-bs-target="#modalNovaPasta"]'), 4],
    [() => q('input.js-pasta-busca'), 5],
    [() => q('#expLixeiraAbrir'), 6],
    [modulo('demandas'), 7],
    [modulo('metas'), 8],
    [modulo('push'), 9],
    [modulo('assinatura'), 10],
    [modulo('agenda'), 11],
    [modulo('trabalho'), 12],
    [() => q('.mu-escritorio'), 13],
    [() => q('[data-bj-share]'), 14],
    [() => q('#notificacaoDropdownToggle'), 15],
    [() => q('.menu-usuario [data-mu-toggle]'), 16],
    [null, 17]
  ];

  /* Nível av (Simulação de atendimento): cada cena é {cena, alvo?, tit, txt, dica?, semNumero?}, com os textos no
     catálogo. Nível pro (Domínio por módulo): FASES = [{id, ic, passos: [...]}]. Os dois são preenchidos pelas
     entregas das cenas e das fases; a janela de escolha e o estado já contam com eles. */
  const CENAS = [];
  const FASES = [];

  const TRI = { base: 'base', av: 'av', pro: 'pro' };
  const item = p => Array.isArray(p)
    ? { alvo: p[0], tit: () => t(G + 'p' + p[1] + '.titulo', params()), txt: () => t(G + 'p' + p[1] + '.texto', params()) }
    : p;
  const comoTexto = v => typeof v === 'function' ? v() : v;
  const fase = id => FASES.find(f => f.id === id) || FASES[0];

  let i = 0, L = [], ov = null, tr = 'base', faseAtual = 'exp';

  /* No nível base cada passo aponta um elemento, então passo sem alvo visível sai fora. Na simulação cada cena é um
     capítulo da história e nunca sai (o alvo só destaca quando existe nesta tela). No aprofundado, todos os passos da fase. */
  function elegiveis(trilha, idFase) {
    if (trilha === 'pro') { const f = fase(idFase || faseAtual); return f ? f.passos.map(item) : []; }
    const l = (trilha === 'av' ? CENAS : PASSOS).map(item);
    return trilha === 'av' ? l : l.filter(p => !p.alvo || p.alvo());
  }
  const cenasDe = () => CENAS.filter(c => c.cena && !c.semNumero).length;
  const estFase = id => Object.assign(vazia(), ler().pro[id] || {});
  const fasesFeitas = () => FASES.filter(f => estFase(f.id).fim).length;
  const progresso = () => tr === 'pro' ? estFase(faseAtual) : ler()[tr];
  function guardar(patch, extra) {
    const p = Object.assign({}, extra || {});
    if (tr === 'pro') { p.pro = {}; p.pro[faseAtual] = patch; } else p[tr] = patch;
    gravar(p);
  }
  const sessao = () => ({ tr: tr, passo: i, fase: faseAtual });

  function fechar() {
    if (!ov) return;
    ov.remove(); ov = null;
    document.documentElement.classList.remove('bjguia-aberto');
    window.removeEventListener('resize', pos); window.removeEventListener('scroll', pos, true); window.removeEventListener('keydown', tecla, true);
  }
  function tecla(e) {
    if (!ov) return;
    if (e.key === 'Escape') depois();
    /* Enter num botão do balão (Anterior, Ver depois, A-/A+...) aciona o botão; fora deles, avança. */
    else if (e.key === 'ArrowRight' || (e.key === 'Enter' && !(e.target instanceof Element && e.target.closest('button')))) { e.preventDefault(); ir(1); }
    else if (e.key === 'ArrowLeft') ir(-1);
  }
  /* Ver depois: guarda o passo do nível (não zera) e fecha; nesta sessão do navegador não abre sozinho de novo. */
  function depois() {
    try { sessionStorage.setItem('bj-guia-depois', '1'); } catch (e) { /* sem sessionStorage: abre de novo na próxima tela */ }
    guardar({ passo: i }, { sessao: null });
    fechar();
  }
  function ir(d) {
    const n = i + d; if (n < 0) return;
    if (n >= L.length) {
      const feito = tr;
      guardar({ fim: true, passo: 0, vezes: (progresso().vezes || 0) + 1 }, { sessao: null });
      fechar();
      if (feito === 'base' && !ler().av.fim) setTimeout(() => escolher(t(G + 'escolha.depois_da_base')), 420);
      else if (feito === 'pro' && BJGuia.escolherFase) setTimeout(() => BJGuia.escolherFase(), 420);
      return;
    }
    i = n; guardar({ passo: i }, { sessao: sessao() }); desenhar();
  }

  function pos() {
    if (!ov) return;
    const p = L[i], el = p.alvo ? p.alvo() : null, foco = ov.querySelector('.bjg-foco'), b = ov.querySelector('.bjg-balao'), W = window.innerWidth, H = window.innerHeight;
    let r = null; if (el) { r = el.getBoundingClientRect(); if (r.bottom < 0 || r.top > H || r.right < 0 || r.left > W) r = null; }
    if (r) Object.assign(foco.style, { left: (r.left - 6) + 'px', top: (r.top - 6) + 'px', width: (r.width + 12) + 'px', height: (r.height + 12) + 'px', borderWidth: '3px', opacity: '1' });
    else Object.assign(foco.style, { left: '50%', top: '50%', width: '0', height: '0', borderWidth: '0', opacity: '0' });
    const bico = ov.querySelector('.bjg-bico'); delete bico.dataset.lado;
    if (W < 620) {
      const alto = !!r && r.top > H / 2;
      Object.assign(b.style, { left: '10px', right: '10px', width: 'auto', top: alto ? '10px' : 'auto', bottom: alto ? 'auto' : '10px' });
      return;
    }
    const bw = b.offsetWidth, bh = b.offsetHeight; let x, y, lado = '';
    if (!r) { x = (W - bw) / 2; y = (H - bh) / 2; }
    else if (r.bottom + bh + 20 < H) { lado = 'cima'; x = r.left + r.width / 2 - bw / 2; y = r.bottom + 18; }
    else if (r.right + bw + 20 < W) { lado = 'esq'; x = r.right + 18; y = Math.max(10, r.top - 10); }
    else if (r.left - bw - 20 > 0) { lado = 'dir'; x = r.left - bw - 18; y = Math.max(10, r.top - 10); }
    else { lado = 'baixo'; x = r.left; y = r.top - bh - 18; }
    x = Math.max(10, Math.min(W - bw - 10, x)); y = Math.max(10, Math.min(H - bh - 10, y));
    Object.assign(b.style, { left: x + 'px', top: y + 'px', right: 'auto', bottom: 'auto' });
    if (lado) posBico(bico, lado, r, x, y, bw, bh);
  }
  /* Bico (desenho bj-guia-v3.js): na borda do balão voltada para o comando, preso a 18px das quinas. */
  function posBico(bico, lado, r, x, y, bw, bh) {
    const cx = Math.max(x + 18, Math.min(r.left + r.width / 2, x + bw - 18)), cy = Math.max(y + 18, Math.min(r.top + r.height / 2, y + bh - 18));
    const p = { cima: [cx - 11, y - 11], baixo: [cx - 11, y + bh], esq: [x - 11, cy - 11], dir: [x + bw, cy - 11] }[lado];
    bico.dataset.lado = lado; bico.style.left = p[0] + 'px'; bico.style.top = p[1] + 'px';
  }

  function no(tag, classe, texto) {
    const e = document.createElement(tag);
    if (classe) e.className = classe;
    if (texto != null) e.textContent = texto;
    return e;
  }
  function botao(classe, acao, texto, tamanho) {
    const b = no('button', classe, texto); b.type = 'button'; b.dataset.g = acao;
    if (tamanho) b.style.fontSize = tamanho + 'px';
    return b;
  }

  /* Rótulo do balão por nível (desenho): base "ACESSO GUIADO, PASSO n DE m"; simulação "TREINAMENTO · CENA n DE 16"
     (a cena sem número mostra o nome dela); aprofundado "APROFUNDADO · MÓDULO, n DE m". */
  function rotulo(p) {
    if (tr === 'pro') return t(G + 'rotulo_fase', { modulo: comoTexto(fase(faseAtual).nome).toUpperCase(), n: i + 1, m: L.length });
    if (tr === 'av') {
      const ns = L.filter(x => x.cena && !x.semNumero), k = ns.indexOf(p);
      return k >= 0 ? t(G + 'rotulo_cena', { n: k + 1, m: ns.length }) : t(G + 'rotulo_cena_nome', { cena: comoTexto(p.cena).toUpperCase() });
    }
    return t(G + 'passo', { n: i + 1, m: L.length });
  }

  function desenhar() {
    const p = L[i], cf = ler(), f = FS[cf.fonte], el = p.alvo ? p.alvo() : null;
    if (el && el.scrollIntoView) { try { el.scrollIntoView({ block: el.closest('.navtop, #pjeSidebar') ? 'nearest' : 'center', inline: 'center' }); } catch (e) { /* sem rolagem */ } }

    const foco = no('div', 'bjg-foco');
    const balao = no('div', 'bjg-balao'); balao.setAttribute('role', 'dialog'); balao.setAttribute('aria-label', t(G + 'rotulo'));

    const cab = no('div', 'bjg-cab');
    cab.appendChild(no('span', 'bjg-passo', rotulo(p)));
    [['menor', 'A-', cf.fonte > 0, G + 'menor'], ['maior', 'A+', cf.fonte < 2, G + 'maior']].forEach(a => {
      const b = botao('bjg-fonte', a[0], a[1]); b.title = t(a[3]); b.setAttribute('aria-label', t(a[3])); if (!a[2]) b.disabled = true;
      cab.appendChild(b);
    });
    const x = botao('bjg-fechar', 'depois'); x.title = t(G + 'fechar'); x.setAttribute('aria-label', t(G + 'fechar'));
    const ic = no('i', 'bi bi-x-lg'); x.appendChild(ic); cab.appendChild(x);
    balao.appendChild(cab);

    const titulo = no('div', 'bjg-titulo', comoTexto(p.tit)); titulo.style.fontSize = (f + 5.5) + 'px';
    const texto = no('div', 'bjg-texto', comoTexto(p.txt)); texto.style.fontSize = f + 'px';
    balao.appendChild(titulo); balao.appendChild(texto);
    /* Ponto de extensão do balão: pergunta de tratamento, dica, "Detalhar mais", aviso e "Abrir esta tela" dos níveis
       av e pro entram aqui (cada um decide se aparece para o passo). */
    extras.forEach(fn => { const e = fn(p, el, f); if (e) balao.appendChild(e); });

    const trilho = no('div', 'bjg-trilho'), barra = document.createElement('div');
    barra.style.width = Math.round((i + 1) / L.length * 100) + '%'; trilho.appendChild(barra); balao.appendChild(trilho);

    const fim = i === L.length - 1;
    const acoes = no('div', 'bjg-acoes');
    acoesAntes.forEach(fn => { const e = fn(p, el, f); if (e) acoes.appendChild(e); });
    if (fim && L.length > 1) acoes.appendChild(botao('bjg-ant', 'zero', t(G + 'repetir'), f - 0.5));
    if (i) acoes.appendChild(botao('bjg-ant', 'ant', t(G + 'anterior'), f - 0.5));
    acoes.appendChild(botao('bjg-prox', 'prox', t(fim ? G + 'concluir' : G + 'proximo'), f - 0.5));
    balao.appendChild(acoes);

    const rodape = no('div', 'bjg-rodape');
    rodape.appendChild(botao('bjg-link', 'depois', t(G + 'depois'), f - 1.5));
    rodape.appendChild(botao('bjg-link', 'nao', t(G + 'nao'), f - 1.5));
    const setas = no('span', 'bjg-setas', t('menu.usuario.guia.setas')); setas.style.fontSize = (f - 3) + 'px'; rodape.appendChild(setas);
    balao.appendChild(rodape);

    ov.replaceChildren(foco, no('div', 'bjg-bico'), balao);
    pos(); setTimeout(pos, 220);
    const prox = ov.querySelector('[data-g="prox"]'); if (prox) prox.focus({ preventScroll: true });
  }
  const extras = [], acoesAntes = [], acoesDoBalao = {};

  function abrir(trilha, passo, idFase) {
    fechar(); fecharJanela();
    if (window.BJConfig && window.BJConfig.fechar) window.BJConfig.fechar();
    tr = TRI[trilha] || 'base';
    if (tr === 'pro') { const f = FASES.find(x => x.id === idFase) || fase(faseAtual); if (!f) return; faseAtual = f.id; }
    L = elegiveis(tr); if (!L.length) return;
    i = Math.max(0, Math.min(passo == null ? 0 : passo, L.length - 1));
    gravar({ sessao: sessao() });
    document.documentElement.classList.add('bjguia-aberto'); /* esconde a faixa #bjp-bar enquanto o guia está aberto (desenho) */
    ov = document.createElement('div'); ov.id = 'bjguia';
    ov.addEventListener('click', e => {
      const alvo = e.target.closest('[data-g]'); if (!alvo || alvo.disabled) return;
      const a = alvo.dataset.g;
      if (a === 'prox') ir(1);
      else if (a === 'ant') ir(-1);
      else if (a === 'zero') { i = 0; guardar({ passo: 0 }, { sessao: sessao() }); desenhar(); }
      else if (a === 'depois') depois();
      else if (a === 'nao') { gravar({ nao: true, sessao: null }); fechar(); }
      else if (a === 'maior' || a === 'menor') { gravar({ fonte: Math.max(0, Math.min(2, ler().fonte + (a === 'maior' ? 1 : -1))) }); desenhar(); }
      else if (acoesDoBalao[a]) acoesDoBalao[a](alvo);
    });
    document.body.appendChild(ov);
    window.addEventListener('resize', pos); window.addEventListener('scroll', pos, true); window.addEventListener('keydown', tecla, true);
    desenhar();
  }

  /* ---- Janela de escolha (desenho: "ACESSO GUIADO", 470px, três cartões com selo e botões) ---- */
  let janela = null;
  function fecharJanela() {
    if (!janela) return;
    janela.remove(); janela = null;
    document.removeEventListener('keydown', teclaDaJanela, true);
  }
  function teclaDaJanela(e) { if (janela && e.key === 'Escape') { e.preventDefault(); fecharJanela(); } }
  function abrirJanela(classe, rotuloDaJanela, conteudo) {
    fechar(); fecharJanela();
    if (window.BJConfig && window.BJConfig.fechar) window.BJConfig.fechar();
    document.querySelectorAll('[data-mu-toggle]').forEach(x => { const d = window.bootstrap && window.bootstrap.Dropdown.getInstance(x); if (d) d.hide(); });
    janela = no('div'); janela.id = 'bjguia-esc';
    const caixa = no('div', 'bjge-caixa' + (classe ? ' ' + classe : '')); caixa.setAttribute('role', 'dialog'); caixa.setAttribute('aria-modal', 'true'); caixa.setAttribute('aria-label', rotuloDaJanela);
    conteudo(caixa);
    janela.appendChild(caixa);
    janela.addEventListener('click', e => { if (e.target === janela) fecharJanela(); });
    document.body.appendChild(janela);
    document.addEventListener('keydown', teclaDaJanela, true);
    const primeiro = caixa.querySelector('.bjge-cartao button, .bjge-fase'); if (primeiro) primeiro.focus({ preventScroll: true });
    return caixa;
  }
  function cabecalho(caixa, rot) {
    const c = no('div', 'bjge-cab');
    c.appendChild(no('span', 'bjge-rot', rot));
    const x = no('button', 'bjge-x'); x.type = 'button'; x.title = t(G + 'fechar'); x.setAttribute('aria-label', t(G + 'fechar'));
    x.appendChild(no('i', 'bi bi-x-lg')); x.addEventListener('click', fecharJanela);
    c.appendChild(x); caixa.appendChild(c);
  }
  /* Selo do cartão: CONCLUÍDO (2X se repetiu), PAROU NO nº ou NÃO VISTO (desenho). */
  function selo(texto, tipo) { return no('span', 'bjge-selo bjge-selo-' + tipo, texto); }
  function seloDoNivel(st) {
    if (st.fim) return selo(t(G + 'escolha.selo_concluido') + (st.vezes > 1 ? ' ' + t(G + 'escolha.selo_vezes', { n: st.vezes }) : ''), 'fim');
    if (st.passo) return selo(t(G + 'escolha.selo_parou', { n: st.passo + 1 }), 'parou');
    return selo(t(G + 'escolha.selo_nao_visto'), 'nada');
  }
  function botaoDaJanela(texto, primario, acao) {
    const b = no('button', 'bjge-bt' + (primario ? ' bjge-bt-pri' : ''), texto); b.type = 'button';
    b.addEventListener('click', () => { fecharJanela(); acao(); });
    return b;
  }
  function cartao(caixa, ic, tituloDoCartao, marca, descricao, botoes) {
    const c = no('div', 'bjge-cartao'), topo = no('div', 'bjge-cartao-topo');
    topo.appendChild(no('i', 'bi ' + ic)); topo.appendChild(no('b', null, tituloDoCartao)); topo.appendChild(marca);
    c.appendChild(topo);
    c.appendChild(no('p', null, descricao));
    const bs = no('div', 'bjge-botoes'); botoes.forEach(b => bs.appendChild(b)); c.appendChild(bs);
    caixa.appendChild(c);
  }
  function cartaoDoNivel(caixa, nivel, ic, n) {
    const st = ler()[nivel], parou = st.passo && !st.fim, bts = [];
    if (parou) bts.push(botaoDaJanela(t(G + 'escolha.continuar', { n: st.passo + 1 }), true, () => abrir(nivel, st.passo)));
    bts.push(botaoDaJanela(t(G + (st.fim ? 'escolha.ver_de_novo' : 'escolha.comecar')), !parou, () => abrir(nivel, 0)));
    cartao(caixa, ic, t(G + 'escolha.' + nivel + '_titulo'), seloDoNivel(st), t(G + 'escolha.' + nivel + '_texto', { n: n }), bts);
  }

  /* A janela das três trilhas, sempre disponível. `chamada`: título no lugar de "{chamada}, por onde começamos?". */
  function escolher(chamada) {
    abrirJanela('', t(G + 'rotulo'), caixa => {
      cabecalho(caixa, t(G + 'escolha.rotulo'));
      caixa.appendChild(no('div', 'bjge-titulo', typeof chamada === 'string' && chamada ? chamada : t(G + 'escolha.titulo', params())));
      caixa.appendChild(no('p', 'bjge-texto', t(G + 'escolha.texto')));
      cartaoDoNivel(caixa, 'base', 'bi-signpost-2', elegiveis('base').length);
      cartaoDoNivel(caixa, 'av', 'bi-mortarboard', cenasDe());
      const feitas = fasesFeitas(), total = FASES.length;
      const marca = total && feitas === total ? selo(t(G + 'escolha.selo_concluido'), 'fim')
        : feitas ? selo(t(G + 'escolha.selo_fases', { k: feitas, m: total }), 'parou') : selo(t(G + 'escolha.selo_nao_visto'), 'nada');
      cartao(caixa, 'bi-diagram-3', t(G + 'escolha.pro_titulo'), marca, t(G + 'escolha.pro_texto', { n: total }),
        [botaoDaJanela(t(G + (feitas ? 'escolha.escolher_modulo' : 'escolha.comecar')), true, () => { if (BJGuia.escolherFase) BJGuia.escolherFase(); })]);
      const rod = no('div', 'bjge-rodape');
      const ver = no('button', 'bjge-link', t(G + 'depois')); ver.type = 'button'; ver.addEventListener('click', fecharJanela);
      rod.appendChild(ver); rod.appendChild(no('span', 'bjge-espaco')); rod.appendChild(no('span', 'bjge-nota', t(G + 'escolha.nota')));
      caixa.appendChild(rod);
    });
  }

  /* "Abrir sozinho para quem ainda não concluiu" (Configurações): grava nao = !marcado; marcar de novo também zera o
     fim do nível base (desenho). */
  function automatico(v) { gravar(v ? { nao: false, base: { fim: false } } : { nao: true }); }

  /* Resumo de um nível para quem mostra o progresso fora do guia: {fim, passo, vezes, total}. */
  function resumo(nivel) {
    const st = ler()[nivel === 'av' ? 'av' : 'base'];
    return { fim: st.fim, passo: st.passo, vezes: st.vezes, total: nivel === 'av' ? cenasDe() : elegiveis('base').length };
  }

  window.BJGuia = {
    abrir: abrir, fechar: fechar, ler: ler, automatico: automatico, escolher: escolher, fecharJanela: fecharJanela, resumo: resumo,
    elegiveis: elegiveis, cenas: CENAS, fases: FASES, pessoa: pessoa, gravar: gravar, estFase: estFase, fasesFeitas: fasesFeitas,
    /* Para as entregas dos níveis av e pro: blocos extras do balão, botões antes do Anterior e ações por data-g. */
    extras: extras, acoesAntes: acoesAntes, acoesDoBalao: acoesDoBalao,
    atual: () => ({ tr: tr, passo: i, fase: faseAtual, passoAtual: L[i] || null }), redesenhar: () => { if (ov) desenhar(); }
  };

  /* Entradas: o capelo da barra do topo e o item "Acesso guiado" do menu do perfil. */
  document.addEventListener('click', e => {
    const b = e.target && e.target.closest ? e.target.closest('[data-bj-guia]') : null;
    if (!b) return;
    e.preventDefault(); e.stopPropagation();
    escolher();
  }, true);

  /* Retoma na mesma cena depois de trocar de tela; abre sozinho só na primeira visita ao Expediente (nível base). */
  setTimeout(() => {
    const p = ler(), o = raiz(); let d = false;
    try { d = !!sessionStorage.getItem('bj-guia-depois'); } catch (e) { /* sem sessionStorage */ }
    if (!o || !o.hidden || document.getElementById('bjguia') || janela) return;
    // Como no desenho: a sessão gravada retoma mesmo com "Não quero ver mais" (o guia foi aberto à mão);
    // o abrir sozinho começa do 1º passo (o "Continuar do nº" fica na janela de escolha).
    if (p.sessao && TRI[p.sessao.tr]) { abrir(p.sessao.tr, p.sessao.passo, p.sessao.fase); return; }
    if (document.querySelector('[data-guia-auto]') && !p.nao && !p.base.fim && !d) abrir('base', 0);
  }, 2500);
})();
