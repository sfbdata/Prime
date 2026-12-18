/* BlueJus · Painel do Master, aba "WhatsApp": plano B (PR 1.2; spec docs/specs/whatsapp-api-oficial-1812.md, §2.2 e B5).
   Marcação em templates/master/_whatsapp_plano_b.html.twig.
   - Escritório: a lista vem do JSON da aba do PR 1.1 (master_whatsapp_dados, no `data-url-dados` de [data-mp-whatsapp]),
     lida quando a aba abre; sem a lista, vale o campo do id.
   - "Ver estado": GET master_whatsapp_conexao_ver. "Conectar": POST master_whatsapp_conexao_manual com token, waba_id e
     phone_number_id. "Desconectar": confirmação interna do painel (BJMasterConf, nunca confirm()) e POST.
   - B5: mostra só estado, origem, número, ids e datas. O token sai do campo depois de cada envio e nunca volta.
   POST com o token `master_whatsapp` no X-CSRF-Token. Textos em whatsapp.plano_b.js.* (BJ_T), na tela por textContent.
   O servidor confere o Master, o token e o escritório. */
(() => {
  'use strict';

  const raiz = document.querySelector('[data-mp-whatsapp-pb]');
  if (!raiz) return;

  const T = (chave, campos) => window.BJ_T.t('whatsapp.plano_b.js.' + chave, campos);
  const $ = seletor => raiz.querySelector(seletor);
  const TOKEN = raiz.dataset.token || '';
  const elMsg = $('[data-pb-msg]');
  const lista = $('[data-pb-escritorio-lista]');
  const campoId = $('[data-pb-escritorio-id]');
  const campoToken = $('[data-pb-token]');
  const campoWaba = $('[data-pb-waba]');
  const campoNumero = $('[data-pb-numero]');
  const botoes = raiz.querySelectorAll('[data-pb-ver], [data-pb-conectar], [data-pb-desconectar]');
  const CAMPOS = [
    ['situacao', 'situacao'], ['origem', 'origem'], ['numero', 'numero'], ['phoneNumberId', 'phone_number_id'],
    ['wabaId', 'waba_id'], ['conectadaEm', 'conectada_em'], ['desconectadaEm', 'desconectada_em'], ['atualizadaEm', 'atualizada_em'],
  ];
  let ocupado = false;
  let listaLida = false;

  function avisar(texto, erro) {
    elMsg.textContent = texto || '';
    elMsg.classList.toggle('is-erro', !!erro);
    elMsg.hidden = !texto;
  }

  function travar(sim) {
    ocupado = sim;
    botoes.forEach(b => { b.disabled = sim; });
  }

  function usandoLista() {
    return !$('[data-pb-lista]').hidden;
  }

  function escritorio() {
    const valor = usandoLista() ? lista.value : campoId.value;
    const id = parseInt(valor, 10);

    return id > 0 && String(id) === String(valor).trim() ? id : 0;
  }

  function nomeDoEscritorio(id) {
    if (!usandoLista()) return '#' + id;
    const opcao = lista.options[lista.selectedIndex];

    return opcao ? opcao.textContent : '#' + id;
  }

  function url(modelo, id) {
    return modelo.replace('/escritorios/0/', '/escritorios/' + id + '/');
  }

  function quando(valor) {
    if (!valor) return '';
    if (window.BJFormato && window.BJFormato.dataHora) return window.BJFormato.dataHora(valor);

    return new Date(valor).toLocaleString((document.documentElement && document.documentElement.lang) || 'pt-BR');
  }

  function texto(chave, valor) {
    if (valor === null || valor === undefined || valor === '') return T('nao_informado');
    if (chave === 'situacao') return T('situacao_' + valor);
    if (chave === 'origem') return T('origem_' + valor);
    if (/Em$/.test(chave)) return quando(valor);

    return String(valor);
  }

  function mostrarEstado(conexao) {
    const caixa = $('[data-pb-estado]');
    const dl = $('[data-pb-dl]');
    dl.textContent = '';
    caixa.hidden = false;
    if (!conexao) {
      const dd = document.createElement('dd');
      dd.textContent = T('sem_conexao');
      dl.appendChild(dd);

      return;
    }
    // Só os campos de B5, um a um: o que mais vier na resposta não aparece.
    CAMPOS.forEach(([chave, rotulo]) => {
      const dt = document.createElement('dt');
      dt.textContent = T(rotulo);
      const dd = document.createElement('dd');
      dd.textContent = texto(chave, conexao[chave]);
      dl.appendChild(dt);
      dl.appendChild(dd);
    });
  }

  async function pedir(metodo, endereco, corpo) {
    const opcoes = { method: metodo, credentials: 'same-origin', headers: { Accept: 'application/json' } };
    if (metodo === 'POST') {
      opcoes.headers['Content-Type'] = 'application/json';
      opcoes.headers['X-CSRF-Token'] = TOKEN;
      opcoes.body = JSON.stringify(corpo || {});
    }
    try {
      const r = await fetch(endereco, opcoes);
      let dados = {};
      try { dados = (await r.json()) || {}; } catch (e) { dados = {}; }

      return { ok: r.ok, dados, erro: dados.erro || T('falha') };
    } catch (e) {
      return { ok: false, dados: {}, erro: T('falha') };
    }
  }

  async function agir(fazer) {
    if (ocupado) return;
    const id = escritorio();
    if (!id) { avisar(T('escolha'), true); return; }
    travar(true);
    avisar('');
    try {
      await fazer(id);
    } finally {
      travar(false);
    }
  }

  $('[data-pb-ver]').addEventListener('click', () => agir(async id => {
    const r = await pedir('GET', url(raiz.dataset.urlVer, id));
    if (!r.ok) { avisar(r.erro, true); return; }
    mostrarEstado(r.dados.conexao || null);
  }));

  $('[data-pb-conectar]').addEventListener('click', () => agir(async id => {
    const corpo = { token: campoToken.value.trim(), waba_id: campoWaba.value.trim(), phone_number_id: campoNumero.value.trim() };
    // O token sai da página assim que o pedido parte, deu certo ou não.
    campoToken.value = '';
    const r = await pedir('POST', url(raiz.dataset.urlManual, id), corpo);
    corpo.token = '';
    if (!r.ok) { avisar(r.erro, true); return; }
    mostrarEstado(r.dados.conexao || null);
    avisar(r.dados.mensagem || '');
  }));

  $('[data-pb-desconectar]').addEventListener('click', () => {
    const id = escritorio();
    if (!id) { avisar(T('escolha'), true); return; }
    const desconectar = () => agir(async alvo => {
      const r = await pedir('POST', url(raiz.dataset.urlDesconectar, alvo), {});
      if (!r.ok) { avisar(r.erro, true); return; }
      mostrarEstado(r.dados.conexao || null);
      avisar(r.dados.mensagem || '');
    });
    if (!window.BJMasterConf) return;
    window.BJMasterConf.abrir({
      titulo: T('desconectar_titulo'), icone: 'bi-x-circle', cor: '#a3232b', botao: T('desconectar_botao'),
      texto: T('desconectar_texto', { nome: nomeDoEscritorio(id) }),
      aoConfirmar: () => { window.BJMasterConf.fechar(); desconectar(); },
    });
  });

  // A lista do PR 1.1: {escritorios: [{tenantId, nome, liberado}]}. Sem ela (ou com erro), fica o campo do id.
  async function lerLista() {
    const aba = document.querySelector('[data-mp-whatsapp]');
    const endereco = aba && aba.dataset ? aba.dataset.urlDados : '';
    if (listaLida || !endereco) return;
    listaLida = true;
    const r = await pedir('GET', endereco);
    const escritorios = r.ok && r.dados && Array.isArray(r.dados.escritorios) ? r.dados.escritorios : null;
    if (!escritorios || !escritorios.length) { listaLida = false; return; }
    escritorios.forEach(e => {
      const opcao = document.createElement('option');
      opcao.value = String(e.tenantId);
      opcao.textContent = e.nome + ' (#' + e.tenantId + ')';
      lista.appendChild(opcao);
    });
    $('[data-pb-lista]').hidden = false;
    $('[data-pb-id]').hidden = true;
  }

  const abaDoPainel = document.querySelector('.mp-aba[data-aba="whatsapp"]');
  if (abaDoPainel) abaDoPainel.addEventListener('click', lerLista);
  if (/[#&]aba=whatsapp\b/.test(location.hash)) lerLista();
  window.addEventListener('hashchange', () => { if (/[#&]aba=whatsapp\b/.test(location.hash)) lerLista(); });
})();
