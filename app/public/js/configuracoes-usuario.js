/* BlueJus · Modal "Configurações" (M12.1, desenho bj-config.js). Marcação em templates/menu_usuario/_configuracoes.html.twig.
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
    return fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token }, body: JSON.stringify(corpo) })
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

  function abrir() {
    const o = ov(); if (!o) return;
    document.querySelectorAll('[data-mu-toggle]').forEach(t => { const d = window.bootstrap && window.bootstrap.Dropdown.getInstance(t); if (d) d.hide(); });
    o.hidden = false;
    /* "Abrir sozinho" segue o estado atual do guia (pode ter mudado por "Não quero ver mais" nesta página). */
    const auto = $('[data-bjcf-guia-auto]', o); if (auto && window.BJGuia) auto.checked = !window.BJGuia.ler().nao;
    setas();
    const x = $('[data-bjcf-x]', o); if (x) x.focus({ preventScroll: true });
  }

  function fechar() { const o = ov(); if (o) o.hidden = true; }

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
    if (t.closest('[data-bjcf-pad]')) {
      post(o.dataset.urlAtalhos, { atalhos: null }).then(r => { if (r && r.atalhos) aplicar(r.atalhos); });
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

  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && aberto() && !document.getElementById('bjguia')) { e.preventDefault(); fechar(); }
  });

  window.BJConfig = { abrir: abrir, fechar: fechar };
})();
