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
  const itens = () => Array.from(lista().querySelectorAll('.bjcf-item'));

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

  function abrir() {
    const o = ov(); if (!o) return;
    document.querySelectorAll('[data-mu-toggle]').forEach(t => { const d = window.bootstrap && window.bootstrap.Dropdown.getInstance(t); if (d) d.hide(); });
    o.hidden = false;
    /* "Abrir sozinho" segue o estado atual do guia (pode ter mudado por "Não quero ver mais" nesta página). */
    const auto = $('[data-bjcf-guia-auto]', o); if (auto && window.BJGuia) auto.checked = !window.BJGuia.ler().nao;
    setas();
    const x = $('[data-bjcf-x]', o); if (x) x.focus({ preventScroll: true });
  }

  function fechar() {
    const o = ov(); if (!o) return;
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
    if (t.closest('[data-bjcf-conta]')) { fechar(); return; } // a aba abre pelo menu-usuario.js (data-mu-conta)
    if (t.closest('[data-bjcf-guia]')) { if (window.BJGuia) window.BJGuia.abrir(); return; }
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
        const antes = Array.from(o.querySelectorAll('.bjcf-mod')).map(b => [b, b.getAttribute('aria-checked') === 'true']);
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
