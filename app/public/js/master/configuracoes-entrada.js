/* BlueJus · Painel do Master > Configurações globais > Tela de entrada (pedido do dono de 01/12, M1.2c).
   Os links do rodapé da tela de login e quem recebe as mensagens de suporte, que o Master editava na própria tela de
   login (botão direito no link e o ⋮ do chat). Cada botão grava na hora, nas rotas de sempre
   (POST /login/links/{chave} e POST /login/suporte/destinatario; só Master, CSRF `entrada_ajuste` no `_token`).
   A marcação e os textos vêm prontos do parcial master/_configuracoes.html.twig (data-t-*). */
(function () {
  'use strict';

  const raiz = document.querySelector('[data-mcg-entrada]');
  if (!raiz) return;
  const D = raiz.dataset;
  const ENDERECO = /^https?:\/\/[^\s.]+\.[^\s]+$/i; // a mesma regra do AlterarLinkDaEntradaUseCase

  async function postar(url, corpo) {
    try {
      const r = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(Object.assign(corpo, { _token: D.token }))
      });
      const dados = await r.json().catch(() => null);
      return { ok: r.status === 200 && !!dados && !dados.erro, dados: dados || {} };
    } catch (e) {
      return { ok: false, dados: {} };
    }
  }
  const erroDe = r => (typeof r.dados.erro === 'string' && r.dados.erro !== '' ? r.dados.erro : D.tErro);

  /* ---------- links do rodapé ---------- */
  function pintarLink(form, link) {
    form.dataset.oculto = link.oculto ? '1' : '0';
    form.querySelector('input[name="url"]').value = link.url || '';
    form.querySelector('[data-lk="ocultar"]').textContent = link.oculto ? D.tMostrar : D.tOcultar;
    const estado = form.querySelector('[data-lk-estado]');
    estado.classList.remove('is-ok');
    estado.textContent = link.oculto ? D.tOculto : (link.url ? '' : D.tVazio);
  }

  function erroNoLink(form, texto) {
    const el = form.querySelector('[data-lk-erro]');
    el.textContent = texto;
    el.hidden = texto === '';
  }

  async function gravarLink(form, corpo) {
    erroNoLink(form, '');
    const r = await postar(form.dataset.url, corpo);
    if (!r.ok || !Array.isArray(r.dados.links)) {
      erroNoLink(form, erroDe(r));
      return;
    }
    // A resposta traz todos os links: repinta cada formulário (restaurar devolve o endereço padrão).
    r.dados.links.forEach(l => {
      const f = raiz.querySelector('[data-mcg-link="' + CSS.escape(l.chave) + '"]');
      if (f) pintarLink(f, l);
    });
    const estado = form.querySelector('[data-lk-estado]');
    if (estado.textContent === '') {
      estado.textContent = D.tSalvo;
      estado.classList.add('is-ok');
    }
  }

  raiz.querySelectorAll('[data-mcg-link]').forEach(form => {
    const entrada = form.querySelector('input[name="url"]');
    entrada.addEventListener('input', () => erroNoLink(form, ''));
    form.addEventListener('submit', e => {
      e.preventDefault();
      const v = entrada.value.trim();
      if (!ENDERECO.test(v)) {
        erroNoLink(form, D.tInvalido);
        return;
      }
      gravarLink(form, { acao: 'salvar', url: v });
    });
    form.querySelector('[data-lk="abrir"]').addEventListener('click', () => {
      const v = entrada.value.trim();
      if (/^https?:\/\//i.test(v)) window.open(v, '_blank', 'noopener');
    });
    form.querySelector('[data-lk="restaurar"]').addEventListener('click', () => gravarLink(form, { acao: 'restaurar' }));
    form.querySelector('[data-lk="ocultar"]').addEventListener('click', () =>
      gravarLink(form, { acao: form.dataset.oculto === '1' ? 'mostrar' : 'ocultar' }));
  });

  /* ---------- quem recebe as mensagens de suporte ---------- */
  const texto = raiz.querySelector('[data-mcg-dest-texto]');
  const opcoes = raiz.querySelectorAll('[data-mcg-destinatario] [data-user-id]');
  opcoes.forEach(op => op.addEventListener('click', async () => {
    const r = await postar(D.urlDestinatario, { userId: Number(op.dataset.userId) });
    if (!r.ok) {
      texto.textContent = erroDe(r);
      return;
    }
    opcoes.forEach(o => {
      const on = o === op;
      o.classList.toggle('is-on', on);
      o.setAttribute('aria-pressed', String(on));
      o.querySelector('i').className = 'bi ' + (on ? 'bi-check-circle-fill' : 'bi-circle');
    });
    if (typeof r.dados.texto === 'string') texto.textContent = r.dados.texto;
  }));
})();
