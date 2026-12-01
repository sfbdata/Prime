/* Tela "Convidar Amigos" (desenho 19 VS 30.11.26, pedido M7.2; templates/indicacao/convidar_amigos.html.twig).
   Convidar e Copiar link vão às rotas JSON da janela "Indicar o BlueJus" (IndicacaoController); Reenviar, Cancelar e
   Limpar, às do ConvidarAmigosController. Todas com o token no header X-CSRF-Token. Depois de uma ação que grava, a
   página recarrega para a lista e os contadores virem do servidor; a mensagem de sucesso atravessa o recarregamento
   pelo sessionStorage. O filtro por situação, a seleção e a confirmação de "Limpar" (.cf do desenho) são só na tela. */
(function () {
  const raiz = document.querySelector('[data-cam]');
  if (!raiz) return;
  const CHAVE_OK = 'bj-convidar-amigos-ok';
  const $ = s => raiz.querySelector(s);
  const t = (nome, troca) => {
    let txt = raiz.dataset[nome] || '';
    Object.keys(troca || {}).forEach(k => { txt = txt.split('{' + k + '}').join(troca[k]); });
    return txt;
  };
  const linhas = () => [...raiz.querySelectorAll('[data-cam-linhas] > .tr')];
  const sel = new Set();
  let conf = null;
  let tempo = null;

  function msg(ok, er) {
    $('#camOk').textContent = ok || '';
    $('#camEr').textContent = er || '';
    clearTimeout(tempo);
    if (ok) tempo = setTimeout(() => { if ($('#camOk').textContent === ok) $('#camOk').textContent = ''; }, 5000);
  }

  function postar(url, corpo) {
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': raiz.dataset.token, 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify(corpo || {}),
    }).then(r => r.json().catch(() => ({})).then(d => ({ status: r.status, dados: d })));
  }

  function recarregarCom(texto) {
    try { sessionStorage.setItem(CHAVE_OK, texto || ''); } catch (e) { /* sem sessionStorage: recarrega sem a mensagem */ }
    window.location.reload();
  }

  /* Ação que grava: recusa ou falha mostram o texto em vermelho e devolvem os botões. */
  function gravar(url, corpo, botoes, sucesso) {
    botoes.forEach(b => { b.disabled = true; });
    return postar(url, corpo).then(r => {
      if (r.status === 200 && r.dados.ok) return recarregarCom(sucesso ? sucesso() : r.dados.mensagem);
      botoes.forEach(b => { b.disabled = false; });
      msg('', r.dados.mensagem || t('txtFalhou'));
    }).catch(() => { botoes.forEach(b => { b.disabled = false; }); msg('', t('txtFalhou')); });
  }

  const botoesDoEnvio = () => [...raiz.querySelectorAll('[data-cam-convidar],[data-cam-copiar]')];

  function convidar() {
    const email = $('#camEmail').value.trim().toLowerCase();
    gravar(raiz.dataset.urlEmail, { email, nome: $('#camNome').value.trim() }, botoesDoEnvio(), () => t('txtEnviado', { email }))
      .then(() => { if ($('#camEr').textContent) $('#camEmail').focus(); });
  }

  function copiar() {
    const botoes = botoesDoEnvio();
    botoes.forEach(b => { b.disabled = true; });
    postar(raiz.dataset.urlLink).then(r => {
      botoes.forEach(b => { b.disabled = false; });
      if (r.status === 200 && r.dados.ok) {
        if (navigator.clipboard) navigator.clipboard.writeText(raiz.dataset.link).catch(() => {});
        return msg(t('txtLinkCopiado'));
      }
      msg('', r.dados.mensagem || t('txtFalhou'));
    }).catch(() => { botoes.forEach(b => { b.disabled = false; }); msg('', t('txtFalhou')); });
  }

  const urlDe = (modelo, id) => modelo.replace('/0/', '/' + encodeURIComponent(id) + '/');

  function desenhar() {
    const st = $('#camFiltro').value;
    let n = 0;
    linhas().forEach(l => {
      const mostra = !st || l.dataset.st === st;
      l.hidden = !mostra;
      if (!mostra) sel.delete(l.dataset.id);
      if (mostra) { n++; l.classList.toggle('par', n % 2 === 0); }
      l.querySelector('[data-cam-sel]').checked = sel.has(l.dataset.id);
    });
    if (linhas().length) $('[data-cam-vazio]').hidden = n > 0;
    const lsel = $('[data-cam-limpar-selecionados]');
    lsel.disabled = !sel.size;
    lsel.lastChild.textContent = t('txtLimparSelecionados') + (sel.size ? ' (' + sel.size + ')' : '');
    $('[data-cam-todos]').checked = n > 0 && linhas().filter(l => !l.hidden).every(l => sel.has(l.dataset.id));
    desenharConfirmacao();
  }

  function desenharConfirmacao() {
    const caixa = $('[data-cam-confirmacao]');
    caixa.textContent = '';
    if (!conf) return;
    const cf = document.createElement('div');
    cf.className = 'cf';
    cf.setAttribute('role', 'alertdialog');
    const icone = document.createElement('i');
    icone.className = 'bi bi-exclamation-triangle';
    const texto = document.createElement('span');
    texto.style.cssText = 'flex:1;min-width:200px';
    texto.textContent = conf.txt;
    const nao = document.createElement('button');
    nao.type = 'button'; nao.className = 'b pq'; nao.dataset.camConfNao = '1'; nao.textContent = t('txtConfNao');
    const sim = document.createElement('button');
    sim.type = 'button'; sim.className = 'b pq pg'; sim.dataset.camConfSim = '1'; sim.textContent = t('txtConfSim');
    cf.append(icone, texto, nao, sim);
    caixa.append(cf);
  }

  function pedir(ids, txt) {
    if (!ids.length) return;
    conf = { ids, txt };
    desenhar();
  }

  $('[data-cam-convidar]').addEventListener('click', convidar);
  $('[data-cam-copiar]').addEventListener('click', copiar);
  $('#camEmail').addEventListener('keydown', e => { if (e.key === 'Enter' && !$('[data-cam-convidar]').disabled) { e.preventDefault(); convidar(); } });
  $('#camFiltro').addEventListener('change', desenhar);
  $('[data-cam-todos]').addEventListener('change', e => {
    linhas().filter(l => !l.hidden).forEach(l => { if (e.target.checked) sel.add(l.dataset.id); else sel.delete(l.dataset.id); });
    desenhar();
  });
  $('[data-cam-limpar-selecionados]').addEventListener('click', () => pedir([...sel], t('txtConfSelecionados', { n: String(sel.size) })));
  $('[data-cam-limpar-concluidos]').addEventListener('click', () => {
    const ids = linhas().filter(l => l.dataset.st !== 'Enviado').map(l => l.dataset.id);
    pedir(ids, t('txtConfConcluidos', { n: String(ids.length) }));
  });

  raiz.addEventListener('change', e => {
    const caixa = e.target.closest('[data-cam-sel]');
    if (!caixa) return;
    if (caixa.checked) sel.add(caixa.dataset.camSel); else sel.delete(caixa.dataset.camSel);
    desenhar();
  });

  raiz.addEventListener('click', e => {
    const b = e.target.closest('[data-cam-reenviar],[data-cam-cancelar],[data-cam-limpar],[data-cam-conf-nao],[data-cam-conf-sim]');
    if (!b || b.disabled) return;
    const d = b.dataset;
    if (d.camReenviar) gravar(urlDe(raiz.dataset.urlReenviar, d.camReenviar), {}, [b]);
    else if (d.camCancelar) gravar(urlDe(raiz.dataset.urlCancelar, d.camCancelar), {}, [b]);
    else if (d.camLimpar) {
      const l = b.closest('.tr');
      pedir([d.camLimpar], t('txtConfUm', { email: l.dataset.email }) + (l.dataset.st === 'Enviado' ? ' ' + t('txtConfUmAberto') : ''));
    } else if (d.camConfNao) { conf = null; desenhar(); }
    else if (d.camConfSim && conf) gravar(raiz.dataset.urlLimpar, { ids: conf.ids.map(Number) }, [b]);
  });

  let ok = null;
  try { ok = sessionStorage.getItem(CHAVE_OK); sessionStorage.removeItem(CHAVE_OK); } catch (e) { /* idem */ }
  if (ok) msg(ok);
  desenhar();
})();
