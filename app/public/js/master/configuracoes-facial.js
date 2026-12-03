/* BlueJus · Painel do Master > Configurações globais > taxa de falha da facial do Ponto (M19.1, PR 5; spec
   docs/specs/facial-sem-fornecedor-m19-1.md, seção 7).
   - Carrega na primeira vez que a seção abre (evento `mp:secao` do painel) ou já aberta pelo hash, como os campos.
   - Uma linha por escritório (a soma) e, embaixo, uma por pessoa. Só nomes e contadores.
   - "Zerar e medir de novo": confirmação interna do painel (BJMasterConf), POST com X-CSRF-Token, e a resposta redesenha.
   - Textos no catálogo (master.js.config.facial.*), lidos por BJ_T.t na hora de usar. */
(() => {
  'use strict';
  const raiz = document.querySelector('[data-mcg-facial]');
  if (!raiz) return;

  const elLinhas = raiz.querySelector('[data-mcg-facial-linhas]');
  const elEstado = raiz.querySelector('[data-mcg-facial-estado]');
  const btnZerar = raiz.querySelector('[data-mcg-facial-zerar]');
  // O catálogo, o BJ_T e o BJFormato entram depois deste arquivo: ler só na hora de usar.
  const T = (chave, params) => window.BJ_T.t('master.js.config.facial.' + chave, params);
  let carregado = false;
  let vazio = true;

  function avisar(texto, erro) {
    elEstado.textContent = texto;
    elEstado.className = 'mcg-link-estado' + (erro ? ' is-erro' : texto ? ' is-ok' : '');
  }

  function linha(dados, classe) {
    const lin = document.createElement('div');
    lin.className = 'mcg-facial-lin ' + classe;
    lin.setAttribute('role', 'row');
    [
      dados.nome,
      window.BJFormato.numero(dados.tentativas, 0),
      window.BJFormato.numero(dados.falhas, 0),
      T('taxa', { valor: window.BJFormato.numero(dados.taxa, 1) }),
    ].forEach(texto => {
      const celula = document.createElement('span');
      celula.setAttribute('role', 'cell');
      celula.textContent = texto;
      lin.append(celula);
    });

    return lin;
  }

  function desenhar(d) {
    vazio = d.escritorios.length === 0;
    elLinhas.replaceChildren();
    d.escritorios.forEach(e => {
      elLinhas.append(linha(e, 'mcg-facial-escritorio'));
      e.pessoas.forEach(p => elLinhas.append(linha(p, 'mcg-facial-pessoa')));
    });
    if (vazio) {
      const nada = document.createElement('div');
      nada.className = 'mcg-ajuda';
      nada.textContent = T('vazio');
      elLinhas.append(nada);
    }
    btnZerar.disabled = vazio;
  }

  function carregar() {
    carregado = true;
    fetch(raiz.dataset.urlDados, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(r => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then(d => { desenhar(d); avisar('', false); })
      .catch(() => { carregado = false; elLinhas.replaceChildren(); avisar(T('erro_carregar'), true); });
  }

  function zerar() {
    btnZerar.disabled = true;
    avisar('', false);
    fetch(raiz.dataset.urlZerar, {
      method: 'POST', credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-CSRF-Token': raiz.dataset.token || '' },
    })
      .then(r => r.json().catch(() => ({})).then(j => (r.ok && Array.isArray(j.escritorios) ? j : Promise.reject(new Error(j.erro || T('erro_zerar'))))))
      .then(d => { desenhar(d); avisar(T('zerado'), false); })
      .catch(e => { btnZerar.disabled = vazio; avisar(e.message || T('erro_zerar'), true); });
  }

  btnZerar.addEventListener('click', () => {
    window.BJMasterConf.perguntar({
      titulo: T('confirmar_titulo'), icone: 'bi-arrow-counterclockwise', cor: '#a3232b', texto: T('confirmar_texto'), botao: T('confirmar_botao'),
    }).then(ok => { if (ok) zerar(); });
  });

  const painel = document.getElementById('master-painel');
  if (painel) {
    painel.addEventListener('mp:secao', e => { if (e.detail && e.detail.sec === 'config' && !carregado) carregar(); });
  }
  if (/[#&]sec=config\b/.test(location.hash)) {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => { if (!carregado) carregar(); });
    else carregar();
  }
})();
