/* WhatsApp, modal "Verificação de segurança do cliente" (desenho 22, F120). Abre por qualquer [data-wa-seg-abrir]
   (o botão "Código do dia" da central, F09), pede o código de hoje ao servidor a cada abertura (nada fica guardado no
   navegador) e confere o código informado no servidor, que tem o limite por usuário e grava na trilha. Fecha pelo
   fundo, pelo "Fechar" e pelo Esc.
   Na central: o botão do topo mostra o código de hoje; "Enviar nesta conversa" e "Enviar aviso ao cliente" pedem o
   envio à central (js/whatsapp/central.js) pelo evento whatsapp:seguranca e só ligam com uma conversa aberta
   (segSemConv do desenho). */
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
  const btEnviar = raiz.querySelector('[data-wa-seg-enviar]');
  const btAviso = raiz.querySelector('[data-wa-seg-aviso]');
  const codTopo = document.querySelector('[data-wa-cod-dia]');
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
  let temConversa = false;
  let ultimoResultado = '';
  let enviando = false;

  function pedirCodigo() {
    return fetch(raiz.dataset.urlCodigo, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : Promise.reject(r); })
      .then(function (d) {
        if (codTopo) {
          codTopo.textContent = d.codigo;
        }
        return d;
      });
  }

  // A central responde, no mesmo instante, se há conversa aberta.
  function perguntarConversa() {
    const pergunta = { temConversa: false };
    document.dispatchEvent(new CustomEvent('whatsapp:seguranca-conversa', { detail: pergunta }));
    return pergunta.temConversa === true;
  }

  function pintarEnvios() {
    if (btEnviar) {
      btEnviar.disabled = !temConversa || enviando || ultimoResultado === '';
    }
    if (btAviso) {
      btAviso.disabled = !temConversa || enviando;
    }
  }

  function pedirEnvio(tipo) {
    if (!temConversa || enviando) {
      return;
    }
    const esta = abertura;
    enviando = true;
    mostrarErro('');
    pintarEnvios();
    document.dispatchEvent(new CustomEvent('whatsapp:seguranca', { detail: {
      tipo: tipo,
      resultado: tipo === 'orientacao' ? ultimoResultado : '',
      concluir: function (ok, texto) {
        enviando = false;
        pintarEnvios();
        if (esta !== abertura || raiz.hidden) {
          return;
        }
        if (ok) {
          fechar();
        } else {
          mostrarErro(texto || raiz.dataset.falha);
        }
      }
    } }));
  }

  function abrir() {
    const esta = ++abertura;
    campo.value = '';
    resultado.hidden = true;
    codigo.textContent = '';
    ultimoResultado = '';
    temConversa = perguntarConversa();
    pintarEnvios();
    mostrarErro('');
    raiz.hidden = false;
    pedirCodigo()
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
    ultimoResultado = d.resultado;
    pintarEnvios();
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
          ultimoResultado = '';
          pintarEnvios();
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

  if (btEnviar) {
    btEnviar.addEventListener('click', function () { pedirEnvio('orientacao'); });
  }
  if (btAviso) {
    btAviso.addEventListener('click', function () { pedirEnvio('aviso'); });
  }
  // O código do botão do topo (F09) vem do servidor ao carregar a tela; o modal pede de novo a cada abertura.
  if (codTopo) {
    pedirCodigo().catch(function () { /* o botão fica só com o rótulo; o modal mostra a falha ao abrir */ });
  }
})();
