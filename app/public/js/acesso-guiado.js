/* BlueJus · Acesso guiado (M11.1, desenho bj-guia.js de 01/12/26): balões que apresentam o sistema passo a passo.
   Os 17 passos e os textos são os do desenho (catálogo menu.usuario.guia); o alvo de cada passo é o elemento equivalente
   do sistema. Passo sem alvo visível na tela é pulado. O estado ({nao, fim, fonte}) vem do servidor, nos data-guia-* de
   #bjcf-ov (templates/menu_usuario/_configuracoes.html.twig), e cada mudança grava por POST JSON. "Ver depois" fica só
   na sessão do navegador (sessionStorage). Abre sozinho só na tela do Expediente ([data-guia-auto]), uma vez. */
(function () {
  'use strict';
  if (window.BJGuia) return;

  const FS = [14.5, 16.5, 19];
  const raiz = () => document.getElementById('bjcf-ov');
  const t = (chave, params) => (window.BJ_T ? window.BJ_T.t(chave, params) : chave);

  /* Estado: lido dos data-* uma vez; as gravações atualizam a cópia local e vão ao servidor. */
  let estado = null;
  function ler() {
    if (estado) return estado;
    const d = (raiz() || { dataset: {} }).dataset;
    const f = parseInt(d.guiaFonte, 10);
    estado = { nao: d.guiaNao === '1', fim: d.guiaFim === '1', fonte: [0, 1, 2].includes(f) ? f : 0 };
    return estado;
  }
  function gravar(patch) {
    Object.assign(ler(), patch);
    const o = raiz(); if (!o || !o.dataset.urlGuia) return;
    const token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    try {
      fetch(o.dataset.urlGuia, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token }, body: JSON.stringify(patch) }).catch(() => {});
    } catch (e) { /* sem rede: o estado local vale nesta página */ }
  }

  const vis = e => { if (!e) return null; const r = e.getBoundingClientRect(); return r.width > 4 && r.height > 4 && getComputedStyle(e).visibility !== 'hidden' ? e : null; };
  const q = s => { for (const e of document.querySelectorAll(s)) if (vis(e)) return e; return null; };

  /* Atalho de módulo: o link da barra do topo e, na falta dele, o do menu lateral (se estiver à vista). */
  function links() { try { return JSON.parse((raiz() || { dataset: {} }).dataset.guiaLinks || '{}'); } catch (e) { return {}; } }
  const modulo = chave => () => {
    const href = links()[chave]; if (!href) return null;
    for (const a of document.querySelectorAll('.navtop-subnav a, .pje-menu-link')) if (a.getAttribute('href') === href && vis(a)) return a;
    return null;
  };

  /* [alvo, número do passo no catálogo]; alvo nulo = passo centralizado, sem foco. */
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

  let i = 0, L = [], ov = null;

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
  function depois() { try { sessionStorage.setItem('bj-guia-depois', '1'); } catch (e) { /* sem sessionStorage: abre de novo na próxima tela */ } fechar(); }
  function ir(d) {
    const n = i + d; if (n < 0) return;
    if (n >= L.length) { gravar({ fim: true }); return fechar(); }
    i = n; desenhar();
  }

  function pos() {
    if (!ov) return;
    const p = L[i], el = p[0] ? p[0]() : null, foco = ov.querySelector('.bjg-foco'), b = ov.querySelector('.bjg-balao'), W = window.innerWidth, H = window.innerHeight;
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

  function desenhar() {
    const p = L[i], cf = ler(), f = FS[cf.fonte], el = p[0] ? p[0]() : null, n = 'menu.usuario.guia.p' + p[1];
    if (el && el.scrollIntoView) { try { el.scrollIntoView({ block: el.closest('.navtop, #pjeSidebar') ? 'nearest' : 'center', inline: 'center' }); } catch (e) { /* sem rolagem */ } }

    const foco = no('div', 'bjg-foco');
    const balao = no('div', 'bjg-balao'); balao.setAttribute('role', 'dialog'); balao.setAttribute('aria-label', t('menu.usuario.guia.rotulo'));

    const cab = no('div', 'bjg-cab');
    cab.appendChild(no('span', 'bjg-passo', t('menu.usuario.guia.passo', { n: i + 1, m: L.length })));
    [['menor', 'A-', cf.fonte > 0, 'menu.usuario.guia.menor'], ['maior', 'A+', cf.fonte < 2, 'menu.usuario.guia.maior']].forEach(a => {
      const b = botao('bjg-fonte', a[0], a[1]); b.title = t(a[3]); b.setAttribute('aria-label', t(a[3])); if (!a[2]) b.disabled = true;
      cab.appendChild(b);
    });
    const x = botao('bjg-fechar', 'depois'); x.title = t('menu.usuario.guia.fechar'); x.setAttribute('aria-label', t('menu.usuario.guia.fechar'));
    const ic = no('i', 'bi bi-x-lg'); x.appendChild(ic); cab.appendChild(x);
    balao.appendChild(cab);

    const titulo = no('div', 'bjg-titulo', t(n + '.titulo')); titulo.style.fontSize = (f + 5.5) + 'px';
    const texto = no('div', 'bjg-texto', t(n + '.texto')); texto.style.fontSize = f + 'px';
    balao.appendChild(titulo); balao.appendChild(texto);

    const trilho = no('div', 'bjg-trilho'), barra = document.createElement('div');
    barra.style.width = Math.round((i + 1) / L.length * 100) + '%'; trilho.appendChild(barra); balao.appendChild(trilho);

    const acoes = no('div', 'bjg-acoes');
    if (i) acoes.appendChild(botao('bjg-ant', 'ant', t('menu.usuario.guia.anterior'), f - 0.5));
    acoes.appendChild(botao('bjg-prox', 'prox', t(i === L.length - 1 ? 'menu.usuario.guia.concluir' : 'menu.usuario.guia.proximo'), f - 0.5));
    balao.appendChild(acoes);

    const rodape = no('div', 'bjg-rodape');
    rodape.appendChild(botao('bjg-link', 'depois', t('menu.usuario.guia.depois'), f - 1.5));
    rodape.appendChild(botao('bjg-link', 'nao', t('menu.usuario.guia.nao'), f - 1.5));
    const setas = no('span', 'bjg-setas', t('menu.usuario.guia.setas')); setas.style.fontSize = (f - 3) + 'px'; rodape.appendChild(setas);
    balao.appendChild(rodape);

    ov.replaceChildren(foco, no('div', 'bjg-bico'), balao);
    pos(); setTimeout(pos, 220);
    const prox = ov.querySelector('[data-g="prox"]'); if (prox) prox.focus({ preventScroll: true });
  }

  function abrir() {
    fechar();
    if (window.BJConfig && window.BJConfig.fechar) window.BJConfig.fechar();
    L = PASSOS.filter(p => !p[0] || p[0]()); i = 0;
    document.documentElement.classList.add('bjguia-aberto'); /* esconde a faixa #bjp-bar enquanto o guia está aberto (desenho) */
    ov = document.createElement('div'); ov.id = 'bjguia';
    ov.addEventListener('click', e => {
      const alvo = e.target.closest('[data-g]'); if (!alvo || alvo.disabled) return;
      const a = alvo.dataset.g;
      if (a === 'prox') ir(1);
      else if (a === 'ant') ir(-1);
      else if (a === 'depois') depois();
      else if (a === 'nao') { gravar({ nao: true }); fechar(); }
      else if (a === 'maior' || a === 'menor') { gravar({ fonte: Math.max(0, Math.min(2, ler().fonte + (a === 'maior' ? 1 : -1))) }); desenhar(); }
    });
    document.body.appendChild(ov);
    window.addEventListener('resize', pos); window.addEventListener('scroll', pos, true); window.addEventListener('keydown', tecla, true);
    desenhar();
  }

  /* "Abrir sozinho para quem ainda não concluiu" (Configurações): grava nao = !marcado; marcar de novo também zera o fim. */
  function automatico(v) { gravar(v ? { nao: false, fim: false } : { nao: true }); }

  window.BJGuia = { abrir: abrir, fechar: fechar, ler: ler, automatico: automatico };

  /* Primeira visita: abre sozinho no Expediente, uma vez, se a pessoa não dispensou. */
  if (document.querySelector('[data-guia-auto]')) {
    setTimeout(() => {
      const p = ler(), o = raiz(); let d = false;
      try { d = !!sessionStorage.getItem('bj-guia-depois'); } catch (e) { /* sem sessionStorage */ }
      if (!p.nao && !p.fim && !d && o && o.hidden && !document.getElementById('bjguia')) abrir();
    }, 2500);
  }
})();
