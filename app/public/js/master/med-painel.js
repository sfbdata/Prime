/*
   Central do Med BlueJus, /master/med (spec docs/specs/master-med-perfil-e-casca.md, PR 2; desenho
   docs/design/master-med-07-12-26/21 - Master MED - VS 07.12.26.html, ir/ligar/hashchange nas L583-593 e L732).

   Troca de aba sem recarregar: a faixa (.mmed-secs), a lista suspensa da tela estreita (.mmed-secs-pq) e os
   indicadores da Visão geral ([data-mmed-ir]) abrem a aba; a aba atual vai no endereço (#sec=chave) e é lida dele ao
   abrir a página, no Voltar e no Avançar. Chave desconhecida ou ausente abre a Visão geral.
   Só mostra e esconde o que o servidor já montou: não grava nada, não usa localStorage e não tem texto próprio.
*/
(function () {
  'use strict';

  const raiz = document.querySelector('[data-mmed-painel]');
  if (!raiz) return;

  const botoes = Array.from(raiz.querySelectorAll('.mmed-secs > [data-mmed-sec]'));
  const secoes = Array.from(raiz.querySelectorAll('[data-mmed-secao]'));
  const lista = raiz.querySelector('[data-mmed-secs-pq]');
  const chaves = botoes.map(b => b.dataset.mmedSec);
  const PADRAO = chaves[0];
  let atual = null;

  const doEndereco = () => {
    const achada = (location.hash.match(/sec=(\w+)/) || [])[1];
    return chaves.indexOf(achada) > -1 ? achada : PADRAO;
  };

  function mostrar(chave) {
    atual = chave;
    botoes.forEach(b => {
      const on = b.dataset.mmedSec === chave;
      b.setAttribute('aria-selected', on ? 'true' : 'false');
      b.tabIndex = on ? 0 : -1;
    });
    secoes.forEach(s => { s.hidden = s.dataset.mmedSecao !== chave; });
    if (lista && lista.value !== chave) lista.value = chave;
  }

  /* Abre a aba e grava no endereço com entrada no histórico (o Voltar do navegador volta à aba anterior). */
  function ir(chave) {
    if (chaves.indexOf(chave) < 0 || chave === atual) return;
    mostrar(chave);
    history.pushState(null, '', '#sec=' + chave);
  }

  botoes.forEach(b => b.addEventListener('click', () => ir(b.dataset.mmedSec)));
  if (lista) lista.addEventListener('change', () => ir(lista.value));

  raiz.querySelectorAll('[data-mmed-ir]').forEach(el => {
    el.addEventListener('click', () => ir(el.dataset.mmedIr));
    el.addEventListener('keydown', e => {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      e.preventDefault();
      ir(el.dataset.mmedIr);
      /* A Visão geral some com a troca: o foco vai para a aba aberta, em vez de se perder. */
      const aba = botoes.find(b => b.dataset.mmedSec === atual);
      if (aba) aba.focus();
    });
  });

  /* Setas na faixa de abas, como nas abas do navegador. */
  raiz.querySelector('.mmed-secs').addEventListener('keydown', e => {
    if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
    const i = chaves.indexOf(atual) + (e.key === 'ArrowRight' ? 1 : -1);
    const alvo = chaves[(i + chaves.length) % chaves.length];
    ir(alvo);
    botoes[chaves.indexOf(alvo)].focus();
  });

  const sincronizar = () => { const chave = doEndereco(); if (chave !== atual) mostrar(chave); };
  window.addEventListener('hashchange', sincronizar);
  window.addEventListener('popstate', sincronizar);

  mostrar(doEndereco());
  /* Como o desenho (L583), o endereço sempre diz a aba aberta; aqui sem entrada nova no histórico. */
  if (location.hash !== '#sec=' + atual) history.replaceState(null, '', '#sec=' + atual);
})();
