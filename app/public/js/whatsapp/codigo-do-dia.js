/* WhatsApp, modal "Verificação de segurança do cliente" (desenho 22, F120). Abre por qualquer [data-wa-seg-abrir]
   (o botão "Código do dia" da central, F09), pede o código de hoje ao servidor a cada abertura (nada fica guardado no
   navegador) e confere o código informado no servidor, que tem o limite por usuário e grava na trilha. Fecha pelo
   fundo, pelo "Fechar" e pelo Esc. */
(function () {
  'use strict';

  const raiz = document.querySelector('[data-wa-seg]');
  if (!raiz) {
    return;
  }
  const codigo = raiz.querySelector('[data-wa-seg-codigo]');
  const form = raiz.querySelector('[data-wa-seg-form]');
  const campo = form.querySelector('input[name="codigo"]');
  const erro = raiz.querySelector('[data-wa-seg-erro]');
  const resultado = raiz.querySelector('[data-wa-seg-resultado]');
  const caixaRes = raiz.querySelector('[data-wa-seg-res]');
  const icone = raiz.querySelector('[data-wa-seg-icone]');
  const titulo = raiz.querySelector('[data-wa-seg-res-titulo]');
  const descricao = raiz.querySelector('[data-wa-seg-res-descricao]');
  const pronto = raiz.querySelector('[data-wa-seg-pronto]');
  // Ícone de cada resultado (SEGM do desenho); as cores ficam no CSS, pela classe wa-seg-res--<resultado>.
  const ICONES = {
    confere: 'bi-check-circle-fill',
    vencido: 'bi-exclamation-triangle-fill',
    nao_confere: 'bi-x-octagon-fill',
    formato_invalido: 'bi-info-circle-fill'
  };

  function mostrarErro(texto) {
    erro.textContent = texto;
    erro.hidden = texto === '';
  }

  // Cada abertura tem um número: a resposta de uma abertura anterior, se chegar atrasada, é ignorada.
  let abertura = 0;

  function abrir() {
    const esta = ++abertura;
    campo.value = '';
    resultado.hidden = true;
    codigo.textContent = '';
    mostrarErro('');
    raiz.hidden = false;
    fetch(raiz.dataset.urlCodigo, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : Promise.reject(r); })
      .then(function (d) { if (esta === abertura) { codigo.textContent = d.codigo; } })
      .catch(function () { if (esta === abertura) { mostrarErro(raiz.dataset.falha); } });
    campo.focus();
  }

  function fechar() {
    raiz.hidden = true;
  }

  function mostrarResultado(d) {
    caixaRes.className = 'wa-seg-res wa-seg-res--' + d.resultado;
    icone.className = 'bi ' + (ICONES[d.resultado] || ICONES.formato_invalido);
    titulo.textContent = d.titulo;
    descricao.textContent = d.descricao;
    pronto.textContent = d.textoPronto;
    resultado.hidden = false;
  }

  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-wa-seg-abrir]')) {
      e.preventDefault();
      abrir();
    }
  });
  // Clique no fundo fecha; clique dentro da caixa, não (audNada do desenho).
  raiz.addEventListener('click', function (e) {
    const alvo = e.target.closest('[data-wa-seg-fechar]');
    if (alvo && (alvo.tagName === 'BUTTON' || e.target === alvo)) {
      fechar();
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !raiz.hidden) {
      fechar();
    }
  });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    mostrarErro('');
    const esta = abertura;
    const dados = new FormData();
    dados.append('_token', raiz.dataset.token);
    dados.append('codigo', campo.value);
    fetch(raiz.dataset.urlConferir, {
      method: 'POST',
      body: dados,
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, d: d }; });
      })
      .then(function (x) {
        if (esta !== abertura || raiz.hidden) {
          return;
        }
        if (x.ok && x.d.ok) {
          mostrarResultado(x.d);
        } else {
          resultado.hidden = true;
          mostrarErro(x.d.erro || raiz.dataset.falha);
        }
      })
      .catch(function () { mostrarErro(raiz.dataset.falha); });
  });

  raiz.querySelector('[data-wa-seg-copiar]').addEventListener('click', function () {
    // Sem área de transferência (página sem HTTPS) ou com a permissão negada: o texto continua na tela para copiar
    // à mão.
    if (navigator.clipboard) {
      navigator.clipboard.writeText(pronto.textContent).catch(function () {});
    }
  });
})();
