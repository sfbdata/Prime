/* BlueJus · Modal "Configurações" (M12.1, M8.1 e M8.2, desenho bj-config.js). Marcação em templates/menu_usuario/_configuracoes.html.twig.
   Abre por [data-bj-cfg] (item do menu do perfil) ou por BJConfig.abrir(); fecha por Esc, X, Concluir e clique no fundo.
   Cada mudança nos atalhos do menu superior grava no servidor (POST JSON, CSRF no cabeçalho); sem escritório (409) não
   grava e não mostra erro. Cada mudança vale na hora na barra do topo (.navtop-subnav), como no desenho: a barra traz
   todos os atalhos que a pessoa abre, os desligados com [hidden]. */
(function () {
  'use strict';
  if (window.BJConfig) return;

  const $ = (sel, raiz) => (raiz || document).querySelector(sel);

  const ov = () => document.getElementById('bjcf-ov');
  const aberto = () => { const o = ov(); return !!o && !o.hidden; };
  const lista = () => $('[data-bjcf-lista]', ov());
  /* Sem o Expediente a seção MENU SUPERIOR não existe: lista vazia, e o resto da janela (foco, Restaurar) segue. */
  const itens = () => { const l = lista(); return l ? Array.from(l.querySelectorAll('.bjcf-item')) : []; };

  function post(url, corpo) {
    const token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    return fetch(url, { method: 'POST', keepalive: true, headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token }, body: JSON.stringify(corpo) })
      .then(r => (r.ok ? r.json().catch(() => null) : null))
      .catch(() => null);
  }

  /* Setas das pontas ficam desligadas (primeira sem subir, última sem descer), como no desenho. */
  function setas() {
    const todos = itens();
    todos.forEach((li, i) => {
      li.querySelector('[data-up]').disabled = i === 0;
      li.querySelector('[data-dn]').disabled = i === todos.length - 1;
    });
  }

  function gravar() {
    const atalhos = itens().map(li => ({ k: li.dataset.k, on: li.querySelector('[data-on]').checked }));
    barra(atalhos);
    return post(ov().dataset.urlAtalhos, { atalhos: atalhos });
  }

  /* Reflete ordem e marcas na barra do topo, sem recarregar. */
  function barra(atalhos) {
    const b = document.querySelector('.navtop-subnav'); if (!b) return;
    atalhos.forEach(a => {
      const link = b.querySelector(':scope > a[data-atalho="' + a.k + '"]');
      if (!link) return;
      link.hidden = !a.on;
      b.appendChild(link);
    });
  }

  /* Reaplica ordem e marcas devolvidas pelo servidor (Restaurar padrão); só mexe nas linhas que a pessoa vê. */
  function aplicar(atalhos) {
    const l = lista();
    (atalhos || []).forEach(a => {
      const li = itens().find(x => x.dataset.k === a.k);
      if (!li) return;
      li.querySelector('[data-on]').checked = !!a.on;
      l.appendChild(li);
    });
    setas();
    barra(atalhos || []);
  }

  /* Cores e contraste: marca o botão escolhido e põe/tira data-bj-cor e data-bj-dalt no <html>, que é o que o
     css/cores-e-contraste.css lê. "padrao" e "nao" tiram o atributo (sem filtro). Vale na hora, como no desenho. */
  function cores(estado) {
    const raiz = document.documentElement, o = ov();
    [['cor', 'padrao'], ['dalt', 'nao']].forEach(([campo, neutro]) => {
      const v = estado[campo]; if (!v) return;
      if (v === neutro) raiz.removeAttribute('data-bj-' + campo); else raiz.setAttribute('data-bj-' + campo, v);
      if (o) o.querySelectorAll('[data-' + campo + ']').forEach(b => b.setAttribute('aria-pressed', String(b.dataset[campo] === v)));
    });
  }

  /* Nomes das colunas do Expediente: troca o título da coluna na tabela aberta atrás do modal (se houver), na hora;
     campo em branco volta ao nome padrão (data-nome-padrao do título). O menu "Colunas da tabela" lê o data-nome. */
  function nomesNaTabela() {
    const o = ov(); if (!o) return;
    o.querySelectorAll('input[data-col]').forEach(c => {
      const th = document.querySelector('#tabelaPastas th[data-col="' + c.dataset.col + '"]'); if (!th) return;
      const v = c.value.trim(), rot = th.querySelector('.exp-th-rot');
      if (v) th.dataset.nome = v; else delete th.dataset.nome;
      if (rot) rot.textContent = v || th.dataset.nomePadrao || '';
    });
  }

  /* Grava o mapa inteiro (todos os campos), meio segundo depois da última tecla: dois campos seguidos não se apagam. */
  let esperaNomes = null;
  function enviarNomes() {
    clearTimeout(esperaNomes); esperaNomes = null;
    const o = ov(), nomes = {}; if (!o) return;
    o.querySelectorAll('input[data-col]').forEach(c => { nomes[c.dataset.col] = Array.from(c.value.trim()).slice(0, 24).join(''); /* 24 caracteres, como o servidor conta */ });
    post(o.dataset.urlColunas, { colunas: nomes });
  }
  function gravarNomes() {
    nomesNaTabela();
    clearTimeout(esperaNomes);
    esperaNomes = setTimeout(enviarNomes, 500);
  }

  /* Módulos do escritório (só o primário e o Master; os outros veem os interruptores desligados). Desligar some na hora
     com o item do menu lateral ([data-modulo]) e com o atalho da barra do topo (o atalho tem o nome do módulo); ligar
     volta a mostrar na próxima página, quando o servidor junta o módulo com as permissões e os atalhos da pessoa. */
  function modulo(botao, ligado) {
    botao.setAttribute('aria-checked', String(ligado));
    const estado = botao.querySelector('.bjcf-mod-estado');
    if (estado) estado.textContent = ligado ? estado.dataset.on : estado.dataset.off;
    if (ligado) return;
    const k = botao.dataset.mod;
    document.querySelectorAll('[data-modulo="' + k + '"]').forEach(el => { el.hidden = true; });
    const link = document.querySelector('.navtop-subnav > a[data-atalho="' + k + '"]'); if (link) link.hidden = true;
  }

  /* INTEGRAÇÕES (spec configuracoes-m8-secoes-e-finblue 4, desenho bj-config.js fbUi): só o primário tem a seção. O
     estado vem do servidor ao abrir o modal; o código de vínculo só vem na resposta do "Vincular ao FinBlue" e fica no
     sessionStorage até vencer, para reaparecer se o modal for reaberto na mesma aba. Os textos saem dos data-msg-* e
     da marcação do Twig. */
  const fbCard = () => $('[data-bjcf-fb]', ov());
  let fbRelogio = null;
  const fbChave = c => 'bj-finblue-codigo-' + c.dataset.conta;

  function fbGuardado(c) {
    try { return JSON.parse(sessionStorage.getItem(fbChave(c)) || 'null'); } catch (e) { return null; }
  }

  function fbGuardar(c, cod, ate) {
    try { if (cod) sessionStorage.setItem(fbChave(c), JSON.stringify({ cod: cod, ate: ate })); else sessionStorage.removeItem(fbChave(c)); } catch (e) { /* sem armazenamento: o código só não reaparece */ }
  }

  function fbMensagem(c, texto) {
    const m = $('[data-fb-msg]', c);
    m.textContent = texto || '';
    m.hidden = !texto;
  }

  function fbPedir(url, metodo, corpo) {
    const token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    return fetch(url, { method: metodo, headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token }, body: metodo === 'POST' ? JSON.stringify(corpo || {}) : undefined })
      .then(r => r.json().catch(() => null).then(j => ({ ok: r.ok, j: j })))
      .catch(() => ({ ok: false, j: null }));
  }

  function fbRestam(ate) {
    const s = Math.max(0, Math.round((ate - Date.now()) / 1000));
    return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
  }

  function fbContar(c, ate) {
    clearInterval(fbRelogio);
    const b = $('[data-fbt]', c);
    b.textContent = fbRestam(ate);
    fbRelogio = setInterval(() => {
      if (!document.body.contains(c)) { clearInterval(fbRelogio); return; }
      if (Date.now() < ate) { b.textContent = fbRestam(ate); return; }
      clearInterval(fbRelogio);
      fbGuardar(c, null);
      fbCarregar(c.dataset.msgExpirou);
    }, 1000);
  }

  function fbHistorico(c, linhas) {
    const d = $('[data-fb-hist]', c.parentNode), alvo = $('[data-fb-linhas]', d);
    alvo.replaceChildren();
    (linhas || []).forEach(l => {
      const div = document.createElement('div'), em = document.createElement('span');
      em.className = 'bjcf-fb-hist-em'; em.textContent = l.em;
      div.append(em, ' · ' + l.texto);
      alvo.append(div);
    });
    $('[data-fb-n]', d).textContent = String((linhas || []).length);
    d.hidden = !(linhas || []).length;
  }

  /* Documentos da pasta enviados ao FinBlue: as duas chaves e, só com alguma ligada, os dois cartões de modo. */
  function fbDocumentos(c, d) {
    d = d || {};
    ['contrato', 'identificacao'].forEach(k => {
      const b = $('[data-fb="doc-' + k + '"]', c); if (!b) return;
      b.setAttribute('aria-checked', String(!!d[k]));
      const estado = $('.bjcf-mod-estado', b); estado.textContent = d[k] ? estado.dataset.on : estado.dataset.off;
    });
    const modos = $('[data-fb-modos]', c);
    if (!modos) return;
    modos.hidden = !(d.contrato || d.identificacao);
    modos.querySelectorAll('[data-fb^="modo-"]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.fb === 'modo-' + (d.modo || 'referencia'))));
  }

  /* Lê as escolhas que estão na tela, troca só a que foi clicada e manda as três (o servidor grava só o que mudou). */
  function fbDocsEscolha(c, acao) {
    const ligado = k => $('[data-fb="doc-' + k + '"]', c).getAttribute('aria-checked') === 'true';
    const marcado = $('[data-fb-modos] [aria-pressed="true"]', c);
    const e = { contrato: ligado('contrato'), identificacao: ligado('identificacao'), modo: marcado ? marcado.dataset.fb.slice(5) : 'referencia' };
    if (acao === 'doc-contrato') e.contrato = !e.contrato;
    else if (acao === 'doc-identificacao') e.identificacao = !e.identificacao;
    else e.modo = acao.slice(5);
    return e;
  }

  /* Desenha o estado que o servidor mandou. `codigo` só vem no POST do código; senão vale o guardado nesta aba, se for
     o mesmo (vence no mesmo instante, com folga de 5 s). */
  function fbDesenhar(c, f) {
    clearInterval(fbRelogio);
    c.dataset.estado = f.estado;
    c.querySelectorAll('[data-fb-mostra]').forEach(el => { el.hidden = el.dataset.fbMostra !== f.estado; });
    $('[data-fb-confirma]', c).hidden = true;
    $('[data-fb-acoes]', c).hidden = false;
    $('[data-fb-org]', c).textContent = f.organizacao || '';
    $('[data-fb-em]', c).textContent = f.vinculadoEm || '';
    $('[data-fb-por]', c).textContent = f.por || '';
    $('[data-fb-ult]', c).textContent = f.ultimaConsulta || '';
    let cod = null, ate = 0;
    if (f.estado === 'aguardando') {
      ate = Date.now() + (f.restam || 0) * 1000;
      const g = fbGuardado(c);
      if (f.codigo) { cod = f.codigo; fbGuardar(c, cod, ate); } else if (g && Math.abs(g.ate - ate) < 5000) { cod = g.cod; }
    } else {
      fbGuardar(c, null);
    }
    $('[data-fbcod]', c).textContent = cod || '';
    c.querySelectorAll('[data-fb-com-codigo]').forEach(el => { el.hidden = !cod; });
    $('[data-fb-sem-codigo]', c).hidden = !!cod || f.estado !== 'aguardando';
    if (f.estado === 'aguardando') fbContar(c, ate);
    fbHistorico(c, f.historico);
    fbDocumentos(c, f.documentos);
  }

  function fbCarregar(mensagem) {
    const c = fbCard(); if (!c) return;
    fbPedir(c.dataset.url, 'GET').then(r => {
      if (r.ok && r.j && r.j.finblue) fbDesenhar(c, r.j.finblue);
      fbMensagem(c, r.ok ? (mensagem || '') : ((r.j && r.j.erro) || c.dataset.msgFalha));
    });
  }

  function fbAcao(c, url, mensagem, corpo) {
    const origem = document.activeElement;
    c.querySelectorAll('[data-fb]').forEach(b => { b.disabled = true; });
    fbPedir(url, 'POST', corpo).then(r => {
      c.querySelectorAll('[data-fb]').forEach(b => { b.disabled = false; });
      if (origem && origem.dataset && origem.dataset.fb && document.body.contains(origem)) origem.focus({ preventScroll: true });
      if (r.ok && r.j && r.j.finblue) { fbDesenhar(c, r.j.finblue); fbMensagem(c, mensagem || ''); return; }
      fbMensagem(c, (r.j && r.j.erro) || c.dataset.msgFalha);
    });
  }

  function fbClique(botao) {
    const c = fbCard(), a = botao.dataset.fb;
    fbMensagem(c, '');
    if (a === 'vincular') fbAcao(c, c.dataset.urlCodigo);
    else if (a === 'cancelar') fbAcao(c, c.dataset.urlCancelar);
    else if (a === 'sincronizar') fbAcao(c, c.dataset.urlSincronizar, c.dataset.msgSincronizar);
    else if (a === 'doc-contrato' || a === 'doc-identificacao' || a.indexOf('modo-') === 0) fbAcao(c, c.dataset.urlDocumentos, '', fbDocsEscolha(c, a));
    else if (a === 'confirmar') fbAcao(c, c.dataset.urlDesvincular, c.dataset.msgDesvinculado);
    else if (a === 'desvincular' || a === 'manter') {
      $('[data-fb-confirma]', c).hidden = a === 'manter';
      $('[data-fb-acoes]', c).hidden = a === 'desvincular';
    } else if (a === 'copiar') {
      const cod = $('[data-fbcod]', c).textContent;
      const falhou = () => fbMensagem(c, c.dataset.msgNaoCopiou);
      try { navigator.clipboard.writeText(cod).then(() => fbMensagem(c, c.dataset.msgCopiado), falhou); } catch (e) { falhou(); }
    }
  }

  /* Menu lateral: mostra a página da aba e volta a rolagem ao começo. A aba escolhida fica como está ao fechar, e a
     próxima abertura na mesma página volta nela, como no desenho. */
  function aba(k) {
    const o = ov();
    o.querySelectorAll('[data-bjcf-aba]').forEach(b => b.setAttribute('aria-current', String(b.dataset.bjcfAba === k)));
    o.querySelectorAll('[data-bjcf-pagina]').forEach(p => { p.hidden = p.dataset.bjcfPagina !== k; });
    $('[data-bjcf-painel]', o).scrollTop = 0;
  }

  function abrir() {
    const o = ov(); if (!o) return;
    fbCarregar();
    document.querySelectorAll('[data-mu-toggle]').forEach(t => { const d = window.bootstrap && window.bootstrap.Dropdown.getInstance(t); if (d) d.hide(); });
    o.hidden = false;
    /* "Abrir sozinho" segue o estado atual do guia (pode ter mudado por "Não quero ver mais" nesta página). */
    const auto = $('[data-bjcf-guia-auto]', o); if (auto && window.BJGuia) auto.checked = !window.BJGuia.ler().nao;
    setas();
    const x = $('[data-bjcf-x]', o); if (x) x.focus({ preventScroll: true });
  }

  function fechar() {
    const o = ov(); if (!o) return;
    clearInterval(fbRelogio);
    if (esperaNomes) enviarNomes(); // fechou antes do meio segundo: grava já
    o.hidden = true;
  }

  document.addEventListener('click', e => {
    const t = e.target;
    if (!t || !t.closest) return;
    if (t.closest('[data-bj-cfg]')) { e.preventDefault(); e.stopPropagation(); abrir(); return; }
    const o = ov();
    if (!o || o.hidden) return;
    if (t === o || t.closest('[data-bjcf-x]')) { fechar(); return; }
    const menu = t.closest('[data-bjcf-aba]');
    if (menu) { aba(menu.dataset.bjcfAba); return; }
    if (t.closest('[data-bjcf-cookies]')) { fechar(); return; } // a janela abre pelo cookies.js (data-bj-cookies)
    if (t.closest('[data-bjcf-conta]')) { fechar(); return; } // a aba abre pelo menu-usuario.js (data-mu-conta)
    if (t.closest('[data-bjcf-guia]')) { if (window.BJGuia) (window.BJGuia.escolher ? window.BJGuia.escolher() : window.BJGuia.abrir()); return; }
    const fb = t.closest('[data-bjcf-fb] [data-fb]');
    if (fb) { if (!fb.disabled) fbClique(fb); return; }
    const sobe = t.closest('[data-up]'), desce = t.closest('[data-dn]');
    if (sobe || desce) {
      const li = (sobe || desce).closest('.bjcf-item'), l = lista();
      if (sobe && li.previousElementSibling) l.insertBefore(li, li.previousElementSibling);
      else if (desce && li.nextElementSibling) l.insertBefore(li.nextElementSibling, li);
      setas();
      (sobe || desce).focus();
      gravar();
      return;
    }
    const op = t.closest('.bjcf-op');
    if (op) {
      const patch = op.dataset.cor ? { cor: op.dataset.cor } : { dalt: op.dataset.dalt };
      cores(patch);
      // Manda o estado inteiro (cor e daltonismo), não só o que mudou: dois cliques seguidos não se apagam no servidor.
      const marcado = campo => (o.querySelector('[data-' + campo + '][aria-pressed="true"]') || {}).dataset;
      post(o.dataset.urlCores, { cores: { cor: (marcado('cor') || {}).cor || 'padrao', dalt: (marcado('dalt') || {}).dalt || 'nao' } });
      return;
    }
    const mod = t.closest('.bjcf-mod');
    if (mod) {
      if (mod.disabled || !o.hasAttribute('data-pode-modulos')) return;
      const ligado = mod.getAttribute('aria-checked') !== 'true';
      modulo(mod, ligado);
      // Se o servidor recusar, volta o interruptor como estava (o item escondido volta na próxima página).
      post(o.dataset.urlModulos, { modulo: mod.dataset.mod, ligado: ligado }).then(r => { if (!r || !r.ok) modulo(mod, !ligado); });
      return;
    }
    if (t.closest('[data-bjcf-pad]')) {
      // Como no desenho, "Restaurar padrão" volta tudo o que é da pessoa: atalhos do topo, nomes das colunas e cores e contraste.
      post(o.dataset.urlAtalhos, { atalhos: null }).then(r => { if (r && r.atalhos) aplicar(r.atalhos); });
      if (o.dataset.urlColunas && o.querySelector('input[data-col]')) {
        clearTimeout(esperaNomes); esperaNomes = null;
        o.querySelectorAll('input[data-col]').forEach(c => { c.value = ''; });
        nomesNaTabela();
        post(o.dataset.urlColunas, { colunas: null });
      }
      cores({ cor: 'padrao', dalt: 'nao' });
      post(o.dataset.urlCores, { cores: null });
      // Do primário (e do Master), "Restaurar padrão" também religa todos os módulos do escritório, como no desenho.
      if (o.hasAttribute('data-pode-modulos') && o.dataset.urlModulos) {
        const antes = Array.from(o.querySelectorAll('[data-bjcf-mods] .bjcf-mod')).map(b => [b, b.getAttribute('aria-checked') === 'true']);
        antes.forEach(([b]) => modulo(b, true));
        // Se o servidor recusar, cada interruptor volta como estava.
        post(o.dataset.urlModulos, { modulos: null }).then(r => { if (!r || !r.ok) antes.forEach(([b, ligado]) => modulo(b, ligado)); });
      }
    }
  }, true);

  document.addEventListener('change', e => {
    const t = e.target;
    if (!t || !t.matches || !aberto()) return;
    if (t.matches('[data-on]')) {
      // Sempre fica ao menos um atalho ligado: o último não desliga, sem aviso (como no desenho).
      if (!t.checked && !itens().some(li => li.querySelector('[data-on]').checked)) { t.checked = true; return; }
      gravar();
    } else if (t.matches('[data-bjcf-guia-auto]') && window.BJGuia) {
      window.BJGuia.automatico(t.checked);
    }
  });

  // Saiu da página antes do meio segundo: grava já (o post usa keepalive e sobrevive à troca de página).
  window.addEventListener('pagehide', () => { if (esperaNomes) enviarNomes(); });

  document.addEventListener('input', e => {
    const t = e.target;
    if (t && t.matches && aberto() && t.matches('#bjcf-ov input[data-col]')) gravarNomes();
  });

  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && aberto() && !document.getElementById('bjguia')) { e.preventDefault(); fechar(); }
  });

  window.BJConfig = { abrir: abrir, fechar: fechar };
})();
