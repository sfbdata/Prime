/*
   "Ver como colaborador" da engrenagem (F41, desenho L1308: `bj-wa-vercolab`, "Mostra a central como ela aparece para
   quem não é o usuário primário"). O primário escolhe o colaborador numa janela (a moldura do desenho, L686-696: fundo
   escuro, caixa waC, título waH, opções waB2); a escolha fica na sessão e a tela recarrega como o colaborador a vê,
   na aba Atendimento. Sair: o botão da faixa ou o mesmo item da engrenagem.

   A engrenagem (PR 2.3) liga o item assim: `window.BJWhatsappVerComo.alternar()`, com "✓ " no rótulo quando
   `window.BJWhatsappVerComo.ativo()`. Dado do servidor entra por textContent (nunca innerHTML).
*/
(function () {
  'use strict';

  const raiz = document.querySelector('[data-whatsapp-central]');
  if (!raiz) {
    return;
  }

  const ATIVO = raiz.dataset.verComo === '1';
  const URL_ENTRAR = raiz.dataset.urlVerComo;
  const URL_COLABORADORES = raiz.dataset.urlVerComoColaboradores;
  const URL_SAIR = raiz.dataset.urlVerComoSair;
  const CSRF = raiz.dataset.csrf;

  function el(tag, classe, texto) {
    const e = document.createElement(tag);
    if (classe) {
      e.className = classe;
    }
    if (texto !== undefined && texto !== null) {
      e.textContent = texto;
    }
    return e;
  }
  function icone(nome) {
    const i = el('i', 'bi ' + nome);
    i.setAttribute('aria-hidden', 'true');
    return i;
  }
  function postar(url, corpo) {
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify(Object.assign({ _token: CSRF }, corpo || {}))
    }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (d) {
        return { ok: r.ok && !!d && d.ok === true, d: d };
      });
    });
  }

  let janela = null;
  function fecharJanela() {
    if (janela) {
      janela.remove();
      janela = null;
    }
  }
  function abrirJanela(sub, opcoes, erro) {
    fecharJanela();
    const fundo = el('div');
    fundo.style.cssText = 'position:fixed; inset:0; background:rgba(8,24,34,.55); z-index:200; display:flex; align-items:center; justify-content:center; padding:18px;';
    fundo.addEventListener('click', fecharJanela);
    const caixa = el('div', 'waC waVerComo');
    caixa.style.cssText = 'width:min(520px, 100%); max-height:86vh; overflow:auto;';
    caixa.setAttribute('role', 'dialog');
    caixa.setAttribute('aria-modal', 'true');
    caixa.setAttribute('aria-label', 'Ver como colaborador');
    caixa.addEventListener('click', function (e) { e.stopPropagation(); });
    const h = el('div', 'waH');
    h.appendChild(icone('bi-eyeglasses'));
    h.appendChild(document.createTextNode('Ver como colaborador'));
    caixa.appendChild(h);
    const corpo = el('div');
    corpo.style.cssText = 'padding:14px 16px;';
    const s = el('div', null, sub);
    s.style.cssText = 'font-size:13px; color:#5b7383; margin-bottom:10px;';
    corpo.appendChild(s);
    if (erro) {
      const e = el('div', 'waAviso waAvisoRed', erro);
      e.setAttribute('role', 'alert');
      corpo.appendChild(e);
    }
    opcoes.forEach(function (o) {
      const b = el('button', 'waB2');
      b.type = 'button';
      b.style.cssText = 'width:100%; height:auto; padding:9px 11px; text-align:left; margin-bottom:7px; display:block;';
      b.appendChild(el('b', null, o.r));
      b.addEventListener('click', o.ao);
      corpo.appendChild(b);
    });
    const rodape = el('div');
    rodape.style.cssText = 'display:flex; justify-content:flex-end; margin-top:6px;';
    const fechar = el('button', 'waB2', 'Fechar');
    fechar.type = 'button';
    fechar.addEventListener('click', fecharJanela);
    rodape.appendChild(fechar);
    corpo.appendChild(rodape);
    caixa.appendChild(corpo);
    fundo.appendChild(caixa);
    raiz.appendChild(fundo);
    janela = fundo;
  }

  const SUB = 'Escolha quem: a central mostra as conversas e a tela como essa pessoa vê, só para leitura.';
  function entrar(colaborador) {
    postar(URL_ENTRAR, { usuario: colaborador.id }).then(function (res) {
      if (!res.ok) {
        abrirJanela(SUB, [], (res.d && res.d.erro) || 'Não foi possível abrir a visão do colaborador. Tente de novo.');
        return;
      }
      window.location.reload();
    }).catch(function () {
      abrirJanela(SUB, [], 'Não foi possível abrir a visão do colaborador. Verifique a conexão e tente de novo.');
    });
  }
  function escolher() {
    fetch(URL_COLABORADORES, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (d) { return { ok: r.ok && !!d && d.ok === true, d: d }; });
    }).then(function (res) {
      if (!res.ok) {
        abrirJanela(SUB, [], (res.d && res.d.erro) || 'Não foi possível carregar a equipe. Tente de novo.');
        return;
      }
      const lista = res.d.colaboradores || [];
      abrirJanela(lista.length ? SUB : 'Nenhum colaborador do escritório usa o WhatsApp além dos usuários primários.', lista.map(function (c) {
        return { r: c.nome, ao: function () { fecharJanela(); entrar(c); } };
      }));
    }).catch(function () {
      abrirJanela(SUB, [], 'Não foi possível carregar a equipe. Verifique a conexão e tente de novo.');
    });
  }
  function sair() {
    postar(URL_SAIR, {}).then(function () { window.location.reload(); }).catch(function () { window.location.reload(); });
  }

  window.BJWhatsappVerComo = {
    ativo: function () { return ATIVO; },
    alternar: function () {
      if (ATIVO) {
        sair();
      } else {
        escolher();
      }
    }
  };
})();
