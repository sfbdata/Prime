/* WhatsApp, "Nova conversa" (PR 2.5c). Fluxo do desenho 22 (VS 17.12.26): pede nome e telefone, procura a conversa
   com esse telefone e abre a existente; se não há, escolhe um modelo aprovado (a conversa nova nasce fora da janela
   de 24 horas) e o servidor cria a conversa, com quem iniciou como responsável, e envia o modelo. A escolha do modelo
   é do modal dos modelos (PR 2.5b): aqui só um adaptador. Expõe window.BJWhatsappNovaConversa.abrir(dados) e escuta
   o evento whatsapp:conversar (detail: nome e telefone), para outras telas começarem uma conversa sem os prompts. */
(function () {
  'use strict';

  const raiz = document.querySelector('[data-whatsapp-central]');
  if (!raiz) {
    return;
  }

  const BASE = String(raiz.dataset.urlConversas || '/whatsapp/central/conversas').replace(/\/conversas$/, '') + '/nova-conversa';
  const CSRF = raiz.dataset.csrf;
  const SEM_MODELOS = 'Os modelos aprovados ainda não estão disponíveis nesta tela.';
  const SEM_REDE = 'Não foi possível falar com o servidor. Tente de novo em instantes.';
  let ocupado = false;

  function abrirConversa(id) {
    raiz.dispatchEvent(new CustomEvent('whatsapp:abrir', { detail: { id: id } }));
  }

  function lerJson(resposta) {
    return resposta.json().catch(function () { return {}; }).then(function (corpo) {
      return { status: resposta.status, corpo: corpo || {} };
    });
  }

  function procurar(telefone) {
    return fetch(BASE + '/procurar?telefone=' + encodeURIComponent(telefone), {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    }).then(lerJson);
  }

  function criar(nome, telefone, escolha) {
    return fetch(BASE, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': CSRF },
      credentials: 'same-origin',
      body: JSON.stringify({
        _token: CSRF,
        nome: nome,
        telefone: telefone,
        modeloId: escolha.modeloId,
        valores: escolha.variaveis || []
      })
    }).then(lerJson);
  }

  /* Devolve uma promessa com {modeloId, variaveis} ou null (cancelou); lança se não há quem escolha o modelo. */
  function escolherModelo(nome, telefone) {
    const modal = window.BJWhatsappModelos;
    if (modal && typeof modal.escolher === 'function') {
      return Promise.resolve(modal.escolher({ conversaId: null, contato: { nome: nome, telefone: telefone } }));
    }
    const antigo = window.BlueJusWhatsapp && window.BlueJusWhatsapp.modelos;
    if (antigo && typeof antigo.abrir === 'function') {
      return Promise.resolve(antigo.abrir({ telefone: telefone, nome: nome }));
    }
    return Promise.reject(new Error(SEM_MODELOS));
  }

  function aposCriar(r) {
    const corpo = r.corpo;
    if (r.status === 200 && corpo.ok) {
      raiz.dispatchEvent(new CustomEvent('whatsapp:recarregar'));
      abrirConversa(corpo.conversaId);
      return;
    }
    window.alert(corpo.erro || SEM_REDE);
    if (corpo.conversaId) {
      raiz.dispatchEvent(new CustomEvent('whatsapp:recarregar'));
      abrirConversa(corpo.conversaId);
    }
  }

  function aposProcurar(r, nome, telefone) {
    const corpo = r.corpo;
    if (r.status !== 200 || !corpo.ok) {
      window.alert(corpo.erro || SEM_REDE);
      return null;
    }
    if (corpo.existe && corpo.visivel) {
      abrirConversa(corpo.conversaId);
      return null;
    }
    if (corpo.existe) {
      window.alert('Já existe uma conversa com este telefone, e ela está com outra pessoa da equipe.');
      return null;
    }
    return escolherModelo(nome, telefone).then(function (escolha) {
      if (!escolha || !escolha.modeloId) {
        return null;
      }
      return criar(nome, telefone, escolha).then(aposCriar);
    });
  }

  function abrir(dados) {
    if (ocupado) {
      return Promise.resolve();
    }
    let nome = dados && dados.nome ? String(dados.nome) : '';
    let telefone = dados && dados.telefone ? String(dados.telefone) : '';
    if (!nome || !telefone) {
      nome = window.prompt('Nome do contato:', '');
      if (nome === null) {
        return Promise.resolve();
      }
      telefone = window.prompt('Telefone com DDD:', '+55 61 ');
      if (telefone === null) {
        return Promise.resolve();
      }
    }
    ocupado = true;
    return procurar(telefone).then(function (r) {
      return aposProcurar(r, nome.trim(), telefone.trim());
    }).catch(function (e) {
      window.alert(e && e.message === SEM_MODELOS ? SEM_MODELOS : SEM_REDE);
    }).then(function () {
      ocupado = false;
    });
  }

  window.BJWhatsappNovaConversa = { abrir: abrir };

  raiz.addEventListener('whatsapp:conversar', function (e) {
    abrir(e.detail || {});
  });
})();
