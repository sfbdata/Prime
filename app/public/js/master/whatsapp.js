/* BlueJus · Painel do Master, aba "WhatsApp" (spec docs/specs/whatsapp-api-oficial-1812.md, A17).
   - Carrega na primeira vez que a aba abre (clique na aba ou #aba=whatsapp no endereço), como a aba do Voto
   - Liberação por escritório: uma linha por escritório ativo, com a chave (.mp-rec-item, role="switch"). Clicar grava
     na hora, sem botão Salvar.
   - POST JSON com X-CSRF-Token; a resposta traz a grade nova e a aba se redesenha. Recusa: a mensagem do servidor, e a
     grade volta ao último estado gravado.
   - Textos no catálogo (master.js.whatsapp.*, entregue pelo painel com catalogo_js), lidos por BJ_T.t na hora de usar.
   Nenhuma regra mora só aqui: o servidor confere o Master, o token e o escritório. */
(() => {
  'use strict';
  const raiz = document.querySelector('[data-mp-whatsapp]');
  if (!raiz) return;

  const TOKEN = raiz.dataset.token || '';
  const elMsg = raiz.querySelector('[data-mp-whatsapp-msg]');
  const elLinhas = raiz.querySelector('[data-mp-whatsapp-linhas]');
  const elContagem = raiz.querySelector('[data-mp-whatsapp-contagem]');
  // O catálogo e o BJ_T entram depois deste arquivo (fim da página): ler só na hora de usar.
  const T = (chave, params) => window.BJ_T.t(chave, params);
  const botoesTodos = raiz.querySelectorAll('[data-mp-whatsapp-todos]');
  let estado = null;
  let carregado = false;
  let ocupado = false;

  function avisar(texto, erro) {
    elMsg.textContent = texto || '';
    elMsg.classList.toggle('is-erro', !!erro);
    elMsg.hidden = !texto;
  }

  function travar(sim) {
    ocupado = sim;
    raiz.querySelectorAll('[data-mp-whatsapp-liberado]').forEach(b => { b.disabled = sim; });
    botoesTodos.forEach(b => { b.disabled = sim || !estado || !estado.escritorios.length; });
  }

  function el(tag, classe, texto) {
    const e = document.createElement(tag);
    if (classe) e.className = classe;
    if (texto !== undefined) e.textContent = texto;
    return e;
  }

  function chave(e) {
    const b = el('button', 'mp-rec-item mp-whatsapp-chave' + (e.liberado ? '' : ' is-off'));
    b.type = 'button';
    b.setAttribute('role', 'switch');
    b.setAttribute('aria-checked', e.liberado ? 'true' : 'false');
    b.setAttribute('aria-label', T('master.js.whatsapp.chave_rotulo', { nome: e.nome }));
    b.dataset.mpWhatsappLiberado = '';
    b.appendChild(el('span', 'mp-rec-item-st', e.liberado ? T('master.js.whatsapp.liberado') : T('master.js.whatsapp.bloqueado')));
    b.appendChild(el('span', 'mp-rec-chave')).appendChild(el('span'));
    b.addEventListener('click', () => alternar(e));
    return b;
  }

  function linha(e) {
    const lin = el('div', 'mp-whatsapp-lin mp-lin');
    lin.dataset.mpWhatsappLinha = String(e.tenantId);
    lin.appendChild(el('div', 'mp-whatsapp-nome mp-hv', e.nome));
    lin.appendChild(el('div', 'mp-whatsapp-celula')).appendChild(chave(e));
    return lin;
  }

  function desenhar(d) {
    estado = d;
    elContagem.textContent = T('master.js.whatsapp.contagem', { n: d.escritorios.length });
    elLinhas.textContent = '';
    if (!d.escritorios.length) elLinhas.appendChild(el('div', 'mp-carregando', T('master.js.whatsapp.vazio')));
    d.escritorios.forEach(e => elLinhas.appendChild(linha(e)));
    botoesTodos.forEach(b => { b.disabled = ocupado || !d.escritorios.length; });
  }

  // A grade é redesenhada depois de cada gravação: devolve o foco à chave do mesmo escritório, para o teclado e o
  // leitor de tela não caírem no começo da página.
  function focar(tenantId) {
    const b = elLinhas.querySelector('[data-mp-whatsapp-linha="' + tenantId + '"] [data-mp-whatsapp-liberado]');
    if (b) b.focus();
  }

  function carregar() {
    carregado = true;
    fetch(raiz.dataset.urlDados, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(r => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then(d => { desenhar(d); })
      .catch(() => { carregado = false; avisar(T('master.js.whatsapp.erro_carregar'), true); });
  }

  function alternar(e) {
    if (ocupado) return;
    const liberado = !e.liberado;
    travar(true);
    avisar('');
    fetch(raiz.dataset.urlEscritorio.replace(/\/0$/, '/' + e.tenantId), {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': TOKEN },
      body: JSON.stringify({ liberado }),
    })
      .then(r => r.json().catch(() => ({})).then(j => (r.ok ? j : Promise.reject(new Error(j.erro || T('master.js.whatsapp.erro_salvar'))))))
      .then(d => {
        desenhar(d);
        focar(e.tenantId);
        avisar(liberado ? T('master.js.whatsapp.liberou', { nome: e.nome }) : T('master.js.whatsapp.bloqueou', { nome: e.nome }));
      })
      .catch(erro => { if (estado) { desenhar(estado); focar(e.tenantId); } avisar(erro.message || T('master.js.whatsapp.erro_salvar'), true); })
      .finally(() => travar(false));
  }

  // "Liberar todos" / "Bloquear todos": confirma na confirmação interna do painel (nunca confirm() do navegador),
  // com a quantidade de escritórios que vão mudar, e aplica o estado a todos os ativos de uma vez. Se o lote falhar no
// meio, quem já foi gravado fica gravado (cada escritório grava a própria auditoria): a grade é relida do servidor.
  function aplicarATodos(liberado) {
    if (ocupado) return;
    travar(true);
    avisar('');
    fetch(raiz.dataset.urlTodos, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': TOKEN },
      body: JSON.stringify({ liberado }),
    })
      .then(r => r.json().catch(() => ({})).then(j => (r.ok ? j : Promise.reject(new Error(j.erro || T('master.js.whatsapp.erro_salvar'))))))
      .then(d => {
        desenhar(d);
        const n = d.alterados || 0;
        avisar(n === 0 ? T('master.js.whatsapp.todos_nenhum') : (liberado ? T('master.js.whatsapp.todos_liberou', { n }) : T('master.js.whatsapp.todos_bloqueou', { n })));
      })
      .catch(erro => { carregar(); avisar(erro.message || T('master.js.whatsapp.erro_salvar'), true); })
      .finally(() => travar(false));
  }

  botoesTodos.forEach(b => b.addEventListener('click', () => {
    if (!estado || ocupado) return;
    const liberado = b.dataset.mpWhatsappTodos === '1';
    const n = estado.escritorios.filter(e => e.liberado !== liberado).length;
    if (n === 0) { avisar(T('master.js.whatsapp.todos_nenhum')); return; }
    const textos = liberado ? {
      titulo: T('master.js.whatsapp.todos_liberar_titulo'), botao: T('master.js.whatsapp.todos_liberar_botao'),
      texto: T('master.js.whatsapp.todos_liberar_texto', { n }),
    } : {
      titulo: T('master.js.whatsapp.todos_bloquear_titulo'), botao: T('master.js.whatsapp.todos_bloquear_botao'),
      texto: T('master.js.whatsapp.todos_bloquear_texto', { n }),
    };
    window.BJMasterConf.abrir({
      titulo: textos.titulo, icone: liberado ? 'bi-unlock' : 'bi-lock', cor: '#7a3e8f', botao: textos.botao, texto: textos.texto,
      aoConfirmar: () => { window.BJMasterConf.fechar(); aplicarATodos(liberado); },
    });
  }));

  function carregarTudo() { carregar(); }

  const aba = document.querySelector('.mp-aba[data-aba="whatsapp"]');
  if (aba) aba.addEventListener('click', () => { if (!carregado) carregarTudo(); });
  // Já aberta pelo endereço: espera o fim da página, onde entram o catálogo e o BJ_T.
  if (/[#&]aba=whatsapp\b/.test(location.hash)) {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => { if (!carregado) carregarTudo(); });
    else carregarTudo();
  }
  window.addEventListener('hashchange', () => { if (/[#&]aba=whatsapp\b/.test(location.hash) && !carregado) carregarTudo(); });
})();
