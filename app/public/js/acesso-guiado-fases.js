/* BlueJus · Acesso guiado, nível 3 "Domínio por módulo" (desenho bj-guia-v3.js de 09/12/26, FASES e escolherFase).
   Sete fases, uma por aba do sistema, cada passo com texto curto e "Detalhar mais". Preenche BJGuia.fases (o motor
   está em acesso-guiado.js) e define BJGuia.escolherFase, a janela "APROFUNDADO POR MÓDULO".
   Os textos moram no catálogo menu.usuario.guia.fases.*. Onde o texto do desenho prometia função que o sistema não
   tem, o texto foi ajustado ao que a tela faz (lista no PR, "Textos ajustados"); os títulos são os do desenho.
   Alvo que não existe na tela: o passo fica, sem destaque. "Abrir esta tela" leva à aba da fase quando a pessoa está
   em outra; o aviso "Este comando não está nesta tela" só aparece junto com esse botão. */
(function () {
  'use strict';
  const G = window.BJGuia;
  if (!G || !G.fases || G.escolherFase) return;

  const t = (chave, params) => (window.BJ_T ? window.BJ_T.t(chave, params) : chave);
  const F = 'menu.usuario.guia.fases.';
  const raiz = () => document.getElementById('bjcf-ov');
  const vis = e => { if (!e) return null; const r = e.getBoundingClientRect(); return r.width > 4 && r.height > 4 && getComputedStyle(e).visibility !== 'hidden' ? e : null; };
  const q = s => { for (const e of document.querySelectorAll(s)) if (vis(e)) return e; return null; };
  const algum = (...fns) => () => { for (const f of fns) { const e = f(); if (e) return e; } return null; };
  function links() { try { return JSON.parse((raiz() || { dataset: {} }).dataset.guiaLinks || '{}'); } catch (e) { return {}; } }
  /* Atalho do módulo: o link da barra do topo e, na falta dele, o do menu lateral (mesma regra do nível base). */
  const modulo = chave => () => {
    const href = links()[chave]; if (!href) return null;
    for (const a of document.querySelectorAll('.navtop-subnav a, .pje-menu-link')) if (a.getAttribute('href') === href && vis(a)) return a;
    return null;
  };
  const sel = s => () => q(s);

  /* [id da fase, ícone, chave do link da aba (data-guia-links), alvos dos passos em ordem]. Alvo nulo: passo sem destaque. */
  const DEF = [
    ['exp', 'bi-folder2-open', 'expediente', [
      modulo('expediente'), sel('input.js-pasta-busca'), sel('.exp-filtro--resp'), sel('.exp-filtro--prio'),
      sel('input[type="date"]'), sel('.js-visualizar'), sel('.exp-nova-pasta[data-bs-target="#modalNovaPasta"]'),
      algum(sel('#lista-marcadores'), sel('[data-marcador-id]')), algum(sel('tbody tr'), sel('.exp-simples-linha'), sel('.exp-cartao'))
    ]],
    ['dem', 'bi-list-check', 'demandas', [modulo('demandas'), sel('.exp-nova-demanda'), sel('.js-colunas'), sel('.exp-situacao')]],
    ['met', 'bi-bullseye', 'metas', [modulo('metas'), sel('.mp-cartao-concluir'), algum(sel('.filtro-barra select'), sel('.filtro-barra'))]],
    ['push', 'bi-rss', 'push', [modulo('push'), algum(sel('[data-push-cadastrar-processo]'), sel('a[data-pp-oabs]'), sel('[data-pp-aba="oabs"]')), sel('[data-pp-vincular]'), sel('[data-pp-acao-lote="leitura"]')]],
    ['ass', 'bi-pen', 'assinatura', [modulo('assinatura'), sel('#bjaNovo'), sel('tbody tr')]],
    ['age', 'bi-calendar-event', 'agenda', [modulo('agenda'), sel('#agNovo'), sel('#agVistas')]],
    ['ext', 'bi-briefcase', 'trabalho', [modulo('trabalho'), sel('.te-btn-nova'), null]]
  ];
  DEF.forEach(d => {
    const id = d[0];
    G.fases.push({
      id: id, ic: d[1], link: d[2],
      nome: () => t(F + id + '.nome'), sub: () => t(F + id + '.sub'),
      passos: d[3].map((alvo, k) => {
        const c = F + id + '.p' + (k + 1) + '.';
        return { alvo: alvo, tit: () => t(c + 'titulo'), txt: () => t(c + 'texto'), mais: () => t(c + 'mais') };
      })
    });
  });
  const fasePorId = id => G.fases.find(f => f.id === id) || null;
  const comoTexto = v => typeof v === 'function' ? v() : v;

  function no(tag, classe, texto) {
    const e = document.createElement(tag);
    if (classe) e.className = classe;
    if (texto != null) e.textContent = texto;
    return e;
  }

  /* A aba da fase aberta, e se a pessoa já está nela. */
  function telaDaFase() {
    const a = G.atual(); if (a.tr !== 'pro') return null;
    const f = fasePorId(a.fase), href = f ? links()[f.link] : null;
    if (!href) return null;
    let caminho = href; try { caminho = new URL(href, location.href).pathname; } catch (e) { /* href relativo simples */ }
    return { href: href, aqui: location.pathname === caminho || location.pathname.indexOf(caminho.replace(/\/$/, '') + '/') === 0 };
  }

  /* "Detalhar mais" aberto vale só para o passo em que foi aberto: o desenho fecha ao trocar de passo, e o balão
     desenhado em outro passo esquece o detalhe (voltar ao passo não o reabre). */
  let detalheEm = null;
  const chaveDoPasso = () => { const a = G.atual(); return a.fase + ':' + a.passo; };

  G.extras.push((p, el, f) => {
    if (G.atual().tr !== 'pro' || !p.mais) return null;
    if (detalheEm !== chaveDoPasso()) detalheEm = null;
    const aberto = detalheEm !== null;
    if (!aberto) {
      const caixa = no('div', 'bjg-mais-abrir');
      const b = no('button', 'bjg-mais-bt'); b.type = 'button'; b.dataset.g = 'fase_mais'; b.style.fontSize = (f - 2) + 'px';
      b.appendChild(no('i', 'bi bi-plus-circle')); b.appendChild(document.createTextNode(t(F + 'detalhar')));
      caixa.appendChild(b);
      return caixa;
    }
    const caixa = no('div', 'bjg-mais', comoTexto(p.mais)); caixa.style.fontSize = (f - 1) + 'px';
    const linha = no('div', 'bjg-mais-menos');
    const b = no('button', null, t(F + 'menos')); b.type = 'button'; b.dataset.g = 'fase_menos'; b.style.fontSize = (f - 2) + 'px';
    linha.appendChild(b); caixa.appendChild(linha);
    return caixa;
  });
  G.extras.push((p, el, f) => {
    if (G.atual().tr !== 'pro' || !p.alvo || el) return null;
    const tela = telaDaFase(); if (!tela || tela.aqui) return null;
    const aviso = no('div', 'bjg-aviso'); aviso.style.fontSize = (f - 2) + 'px';
    aviso.appendChild(no('i', 'bi bi-info-circle')); aviso.appendChild(no('span', null, t(F + 'aviso')));
    return aviso;
  });
  G.acoesAntes.push((p, el, f) => {
    if (G.atual().tr !== 'pro') return null;
    const tela = telaDaFase(); if (!tela || tela.aqui) return null;
    const b = no('button', 'bjg-tela'); b.type = 'button'; b.dataset.g = 'fase_tela'; b.style.fontSize = (f - 0.5) + 'px';
    b.appendChild(no('i', 'bi bi-box-arrow-up-right')); b.appendChild(document.createTextNode(t(F + 'abrir_tela')));
    const resto = no('span', 'bjg-espaco');
    const frag = document.createDocumentFragment(); frag.appendChild(b); frag.appendChild(resto);
    return frag;
  });
  G.acoesDoBalao.fase_mais = () => { detalheEm = chaveDoPasso(); G.redesenhar(); };
  G.acoesDoBalao.fase_menos = () => { detalheEm = null; G.redesenhar(); };
  /* A sessão (nível, fase e passo) já está gravada: a tela nova retoma o guia no mesmo passo. */
  G.acoesDoBalao.fase_tela = () => { const tela = telaDaFase(); if (tela) location.href = tela.href; };

  /* ---- Janela das fases (desenho: "APROFUNDADO POR MÓDULO", 500px, barra verde k/7, uma linha por fase) ---- */
  let janela = null;
  function fecharJanela() {
    if (!janela) return;
    janela.remove(); janela = null;
    document.removeEventListener('keydown', teclaDaJanela, true);
  }
  function teclaDaJanela(e) { if (janela && e.key === 'Escape') { e.preventDefault(); fecharJanela(); } }

  function seloDaFase(st, n) {
    if (st.fim) return no('span', 'bjge-selo bjge-selo-fim', t(F + 'janela.selo_concluida'));
    if (st.passo) return no('span', 'bjge-selo bjge-selo-parou', t(F + 'janela.selo_parou', { n: st.passo + 1, m: n }));
    return no('span', 'bjge-selo bjge-selo-nada', t(F + 'janela.selo_passos', { m: n }));
  }
  function linhaDaFase(f) {
    const st = G.estFase(f.id), n = f.passos.length, segue = st.passo && !st.fim;
    const b = no('button', 'bjge-fase' + (st.fim ? ' bjge-fase-fim' : '')); b.type = 'button'; b.dataset.fase = f.id;
    const topo = no('span', 'bjge-fase-topo');
    topo.appendChild(no('i', 'bi ' + f.ic)); topo.appendChild(no('b', null, comoTexto(f.nome))); topo.appendChild(seloDaFase(st, n));
    b.appendChild(topo);
    b.appendChild(no('span', 'bjge-fase-sub', comoTexto(f.sub)));
    b.addEventListener('click', () => { fecharJanela(); G.abrir('pro', segue ? st.passo : 0, f.id); });
    return b;
  }

  function escolherFase() {
    G.fechar(); G.fecharJanela(); fecharJanela(); detalheEm = null;
    if (window.BJConfig && window.BJConfig.fechar) window.BJConfig.fechar();
    const total = G.fases.length, feitas = G.fasesFeitas();
    janela = no('div'); janela.id = 'bjguia-esc';
    const caixa = no('div', 'bjge-caixa bjge-fases'); caixa.setAttribute('role', 'dialog'); caixa.setAttribute('aria-modal', 'true');
    caixa.setAttribute('aria-label', t(F + 'janela.aria'));

    const cab = no('div', 'bjge-cab');
    cab.appendChild(no('span', 'bjge-rot', t(F + 'janela.rotulo')));
    const x = no('button', 'bjge-x'); x.type = 'button'; x.title = t('menu.usuario.guia.fechar'); x.setAttribute('aria-label', t('menu.usuario.guia.fechar'));
    x.appendChild(no('i', 'bi bi-x-lg')); x.addEventListener('click', fecharJanela);
    cab.appendChild(x); caixa.appendChild(cab);

    caixa.appendChild(no('div', 'bjge-titulo', feitas
      ? t(F + 'janela.titulo_feitas', { k: feitas, m: total })
      : t(F + 'janela.titulo_inicio', { chamada: G.pessoa().chamada })));
    caixa.appendChild(no('p', 'bjge-texto bjge-fases-texto', t(F + 'janela.texto')));
    const trilho = no('div', 'bjge-fases-trilho'), barra = no('div');
    barra.style.width = Math.round(feitas / total * 100) + '%'; trilho.appendChild(barra); caixa.appendChild(trilho);
    G.fases.forEach(f => caixa.appendChild(linhaDaFase(f)));

    const rod = no('div', 'bjge-rodape');
    const voltar = no('button', 'bjge-link bjge-voltar', t(F + 'janela.voltar')); voltar.type = 'button';
    voltar.addEventListener('click', () => { fecharJanela(); G.escolher(); });
    const fechar = no('button', 'bjge-link', t(F + 'janela.fechar')); fechar.type = 'button'; fechar.addEventListener('click', fecharJanela);
    rod.appendChild(voltar); rod.appendChild(no('span', 'bjge-espaco')); rod.appendChild(fechar);
    caixa.appendChild(rod);

    janela.appendChild(caixa);
    janela.addEventListener('click', e => { if (e.target === janela) fecharJanela(); });
    document.body.appendChild(janela);
    document.addEventListener('keydown', teclaDaJanela, true);
    const primeiro = caixa.querySelector('.bjge-fase'); if (primeiro) primeiro.focus({ preventScroll: true });
  }
  G.escolherFase = escolherFase;
  /* As entradas do guia (capelo e menu do perfil) abrem a janela de escolha do motor: a das fases não fica por baixo. */
  document.addEventListener('click', e => { if (janela && e.target && e.target.closest && e.target.closest('[data-bj-guia]')) fecharJanela(); }, true);
})();
