/* BlueJus · Métricas agregadas: acessos, telas abertas, erros de tela, conversões e origem das visitas
   (desenho 10 Login, versão 137, bj-metricas.js; spec docs/specs/metricas-e-consentimento-login-v137.md).
   Cada contagem vai ao servidor (POST em `data-url` deste <script>, rota /metricas, tabela metrica_dia: dia, tipo, chave,
   total). Só contagem por dia: nada de nome, e-mail, endereço de rede nem identificador de pessoa. O caminho da tela vai
   para o servidor, que guarda só o NOME do módulo.
   Consentimento (cookie `bj_cookies`, categorias da política):
     acessos, telas e conversões: só com BJCookies.permite('desempenho');
     origem da visita (utm_source ou origem no link): só com permite('publicidade');
     erros de tela: sempre (necessários para manter o sistema funcionando), com teto por página.
   Quem escolhe o cookie depois da página aberta é contado na hora da escolha (evento `bj-cookies`).
   Conversões: BJMetricas.conv('Pedido de espaço' | 'Assinatura de espaço' | 'Conta criada') ou o atributo
   `data-conv="Nome"` em qualquer botão ou link (conta no clique). O servidor só aceita os nomes dessa lista.
   window.BJMetricas = {conv, tela}. */
(function () {
  'use strict';
  if (window.BJMetricas) return;

  const script = document.currentScript;
  const URL_METRICAS = (script && script.getAttribute('data-url')) || '';
  const ATRASO_DA_VISITA = 800;
  const MAXIMO_DE_ERROS = 5;
  const ORIGEM_MAXIMA = 24;
  const permite = (categoria) => !!(window.BJCookies && window.BJCookies.permite(categoria));
  let erros = 0;
  let visitaContada = false;

  /* O Blob em texto puro evita a checagem prévia do navegador; o servidor lê o corpo como JSON. */
  function enviar(tipo, chave) {
    if (!URL_METRICAS) return;
    const corpo = JSON.stringify(chave === undefined ? { tipo: tipo } : { tipo: tipo, chave: chave });
    const blob = new Blob([corpo], { type: 'text/plain;charset=UTF-8' });
    try {
      if (typeof navigator.sendBeacon === 'function' && navigator.sendBeacon(URL_METRICAS, blob)) return;
    } catch (e) { /* tenta o fetch */ }
    try {
      if (typeof window.fetch === 'function') {
        window.fetch(URL_METRICAS, { method: 'POST', credentials: 'same-origin', keepalive: true, body: blob }).catch(() => { /* sem rede: perde só a contagem */ });
      }
    } catch (e) { /* navegador antigo */ }
  }

  const tela = () => window.location.pathname;

  function origem() {
    try {
      const q = new URLSearchParams(window.location.search);
      const o = q.get('utm_source') || q.get('origem');
      if (!o) return '';

      return String(o).toLowerCase().replace(/[^a-z0-9_-]/g, '').slice(0, ORIGEM_MAXIMA);
    } catch (e) {
      return '';
    }
  }

  /* Uma visita por página aberta: acesso, tela e (com marketing) a origem. */
  function visita() {
    enviar('acesso');
    enviar('tela', tela());
    if (permite('publicidade')) {
      const o = origem();
      if (o) enviar('origem', o);
    }
  }

  function contarVisita() {
    if (visitaContada || !permite('desempenho')) return;
    visitaContada = true;
    visita();
  }

  function conv(nome) {
    if (!permite('desempenho')) return;
    enviar('conversao', String(nome).slice(0, 40));
  }

  function aoErrar(e) {
    /* Ruído do navegador, não é falha da tela. */
    if (e && typeof e.message === 'string' && e.message.indexOf('ResizeObserver') === 0) return;
    if (erros >= MAXIMO_DE_ERROS) return;
    erros += 1;
    enviar('erro');
  }
  window.addEventListener('error', aoErrar);
  window.addEventListener('unhandledrejection', aoErrar);

  document.addEventListener('click', (e) => {
    const alvo = e.target instanceof Element ? e.target.closest('[data-conv]') : null;
    if (alvo) conv(alvo.getAttribute('data-conv'));
  }, true);

  window.addEventListener('bj-cookies', contarVisita);
  window.setTimeout(contarVisita, ATRASO_DA_VISITA);

  window.BJMetricas = { conv: conv, tela: tela };
})();
