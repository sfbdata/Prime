/* BlueJus · Painel do Master, seção "Financeiro" (#sec=custos), pedido do Farlei de 01/12/2026 (M1 e M10).
   Desenho: artefato "05 - Perfis 1.2 - VS 03.11.26" (versão de 01/12), marcação L288-304 e lógica `finVals` L783-800.
   - Sub-abas (`finAbas`): troca o painel visível e grava a sub-aba no endereço (&fin=<aba>), sem entrada nova no
     histórico; um link com &fin= (o "Analisar pedidos" do aviso de espaço, o atalho da Contribua) abre direto nela.
   - Visão e projeção: os números de hoje (receita recorrente, custo do mês, contas ativas) vêm do JSON da seção de
     custos (master_dados_custos, mês corrente, em centavos). A projeção de 12 meses é a conta do desenho, feita aqui:
     assinantes = receita / valor médio; a cada mês entram as contas novas, os assinantes caem pelo cancelamento e
     crescem pelas contas novas que assinam; receita = assinantes x valor médio; custo = fixo + custo por conta x contas.
     As premissas não são gravadas (como no desenho): "Restaurar premissas" volta aos valores iniciais.
   - Tela Contribuição: cada linha é um interruptor de uma chave do catálogo de recursos (ctb-* e indique).
   - Pagamentos e atalhos: os botões levam à seção (o mesmo irPara do painel, pelo clique no botão da seção) ou rolam até
     a integração bancária, logo abaixo.
   - Textos no catálogo (master.financeiro.js.*, entregue pelo parcial com catalogo_js), lidos na hora de usar;
     números por window.BJFormato. */
(() => {
  'use strict';
  const raiz = document.querySelector('[data-fin]');
  if (!raiz) return;

  const $ = sel => raiz.querySelector(sel);
  const $$ = sel => Array.from(raiz.querySelectorAll(sel));
  // Aspas pelo código (\x22 e \x27): um literal de aspas aqui desalinha o detector de texto fixo (SemTextoFixoNosExtraidos).
  const ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '\x22': '&quot;', '\x27': '&#39;' };
  const esc = t => String(t == null ? '' : t).replace(/[&<>\x22\x27]/g, m => ESC[m]);
  // O catálogo e o BJ_T entram depois deste arquivo (fim do base): ler só na hora de usar.
  const T = (chave, params) => window.BJ_T.t(chave, params);
  const F = () => window.BJFormato;
  const ABAS = $$('[data-fin-aba]').map(b => b.dataset.finAba);
  const MESES = 12;
  let base = null; // { rec, tot, nC } em reais, do mês corrente
  let premissas = {};
  let carregado = false;
  let atual = ABAS[0]; // a sub-aba na tela: volta a ela quando o hash perde o &fin= (troca de aba do /master e volta)

  /* ---------- sub-abas ---------- */
  function mostrar(aba, gravar) {
    if (!ABAS.includes(aba)) aba = ABAS[0];
    atual = aba;
    $$('[data-fin-aba]').forEach(b => { const on = b.dataset.finAba === aba; b.classList.toggle('on', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
    $$('[data-fin-painel]').forEach(p => { p.hidden = p.dataset.finPainel !== aba; });
    if (gravar) {
      const sem = location.hash.replace(/&fin=\w+/, '');
      history.replaceState(null, '', (/[#&]sec=custos\b/.test(sem) ? sem : '#aba=painel&sec=custos') + '&fin=' + aba);
    }
  }
  const doHash = () => (location.hash.match(/[#&]fin=(\w+)/) || [])[1];
  raiz.addEventListener('click', e => {
    const aba = e.target.closest('[data-fin-aba]');
    if (aba) return mostrar(aba.dataset.finAba, true);
    const ir = e.target.closest('[data-fin-ir]');
    if (ir) {
      const sec = document.querySelector('#mp-secs [data-sec="' + ir.dataset.finIr + '"]');
      if (sec) sec.click();
      return;
    }
    if (e.target.closest('[data-fin-rolar]')) {
      const alvo = raiz.querySelector('[data-mp-contribua] .cc-integ') || raiz.querySelector('[data-mp-contribua]');
      if (alvo) alvo.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  });
  window.addEventListener('hashchange', () => { if (/[#&]sec=custos\b/.test(location.hash)) mostrar(doHash() || atual, false); });

  /* ---------- Tela Contribuição (M1): liga e desliga um bloco da página Contribua ---------- */
  // A mesma rota da aba Telas e recursos (master_recurso_alternar, token master_recursos no header). Desligar grava o
  // motivo do catálogo; a auditoria sai do servidor (RecursoEstado é Auditavel).
  const ctb = $('[data-fin-ctb]');
  const avisoCtb = $('[data-fin-ctb-aviso]');
  function resumoCtb() {
    const chaves = $$('[data-fin-ctb-chave]');
    const ligados = chaves.filter(b => b.getAttribute('aria-checked') === 'true').length;
    $('[data-fin-ctb-resumo]').textContent = T('master.financeiro.js.ctb.resumo', { n: ligados, total: chaves.length });
  }
  function falhaCtb(b, texto) {
    b.disabled = false;
    avisoCtb.textContent = texto || T('master.financeiro.js.ctb.erro');
    avisoCtb.hidden = false;
  }
  if (ctb) ctb.addEventListener('click', e => {
    const b = e.target.closest('[data-fin-ctb-chave]');
    if (!b || b.disabled) return;
    const ligar = b.getAttribute('aria-checked') !== 'true';
    b.disabled = true;
    avisoCtb.hidden = true;
    fetch(ctb.dataset.url.replace('CHAVE', encodeURIComponent(b.dataset.finCtbChave)), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': ctb.dataset.token },
      body: JSON.stringify(ligar ? { ativo: true } : { ativo: false, motivo: T('master.financeiro.js.ctb.motivo') }),
      credentials: 'same-origin',
    }).then(r => r.json().then(d => ({ ok: r.ok, d })).catch(() => ({ ok: false, d: {} })))
      .then(({ ok, d }) => {
        if (!ok) return falhaCtb(b, d.erro);
        b.disabled = false;
        const ativo = d.ativo === true;
        b.setAttribute('aria-checked', ativo ? 'true' : 'false');
        b.querySelector('[data-fin-ctb-estado]').textContent = T(ativo ? 'master.financeiro.js.ctb.ativado' : 'master.financeiro.js.ctb.desativado');
        resumoCtb();
      }, () => falhaCtb(b));
  });

  /* ---------- Compra de espaço (versão 136): liberação automática, Pix recorrente e tempo de exibição ---------- */
  // Manda sempre os três valores (a rota recusa sem a liberação automática). Na falha, a tela volta ao que estava gravado.
  const compra = $('[data-fin-compra]');
  if (compra) {
    const chave = compra.querySelector('[data-fin-compra-auto]');
    const chavePix = compra.querySelector('[data-fin-compra-pix]');
    const horas = compra.querySelector('[data-fin-compra-horas]');
    const avisoCompra = compra.querySelector('[data-fin-compra-aviso]');
    let gravado = { auto: chave.getAttribute('aria-checked') === 'true', pix: chavePix.getAttribute('aria-checked') === 'true', horas: horas.value };
    const mostrarChave = (botao, ligada) => {
      botao.setAttribute('aria-checked', ligada ? 'true' : 'false');
      botao.querySelector('[data-fin-compra-estado]').textContent = T(ligada ? 'master.financeiro.js.ctb.ativado' : 'master.financeiro.js.ctb.desativado');
    };
    const mostrarCompra = (auto, pix) => {
      mostrarChave(chave, auto);
      mostrarChave(chavePix, pix);
    };
    const travar = travado => {
      chave.disabled = travado;
      chavePix.disabled = travado;
      horas.disabled = travado;
    };
    const salvarCompra = (auto, pix, valorHoras) => {
      travar(true);
      avisoCompra.hidden = true;
      const dados = new FormData();
      dados.set('_token', compra.dataset.token);
      dados.set('liberacaoAutomatica', auto ? '1' : '0');
      dados.set('pixRecorrente', pix ? '1' : '0');
      dados.set('horas', String(valorHoras).trim());
      fetch(compra.dataset.url, { method: 'POST', body: dados, headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then(r => r.json().then(d => ({ ok: r.ok, d })).catch(() => ({ ok: false, d: {} })))
        .then(({ ok, d }) => {
          travar(false);
          if (!ok) {
            avisoCompra.textContent = d.erro || T('master.financeiro.js.compra.erro');
            avisoCompra.hidden = false;
            mostrarCompra(gravado.auto, gravado.pix);
            horas.value = gravado.horas;
            return;
          }
          gravado = { auto, pix, horas: String(valorHoras).trim() };
          mostrarCompra(auto, pix);
        }, () => {
          travar(false);
          avisoCompra.textContent = T('master.financeiro.js.compra.erro');
          avisoCompra.hidden = false;
          mostrarCompra(gravado.auto, gravado.pix);
          horas.value = gravado.horas;
        });
    };
    chave.addEventListener('click', () => { if (!chave.disabled) salvarCompra(!gravado.auto, gravado.pix, gravado.horas); });
    chavePix.addEventListener('click', () => { if (!chavePix.disabled) salvarCompra(gravado.auto, !gravado.pix, gravado.horas); });
    horas.addEventListener('change', () => { if (horas.value.trim() !== gravado.horas) salvarCompra(gravado.auto, gravado.pix, horas.value); });
  }

  /* ---------- Visão e projeção ---------- */
  const reais = v => (v < 0 ? '− ' : '') + T('master.financeiro.js.moeda', { valor: F().numero(Math.abs(v), 2) });
  const COR_OK = 'fin-tom-ok';
  const COR_RUIM = 'fin-tom-critico';

  function iniciais() {
    return {
      novas: 6, conv: 15, ticket: 39.9, churn: 2,
      fixo: Math.round(base.tot * 0.6) || 300,
      porConta: base.nC ? +(base.tot * 0.4 / base.nC).toFixed(2) : 5,
    };
  }

  function cartao(rotulo, valor, detalhe, tom) {
    return '<div class="fin-kpi"><div class="fin-kpi-rotulo">' + esc(rotulo) + '</div>'
      + '<div class="fin-kpi-valor ' + (tom || '') + '">' + esc(valor) + '</div>'
      + '<div class="fin-kpi-detalhe">' + esc(detalhe) + '</div></div>';
  }

  function desenharKpis() {
    const { rec, tot, nC } = base, marg = rec - tot;
    const el = $('[data-fin-kpis]');
    el.innerHTML = cartao(T('master.financeiro.js.kpi.receita'), reais(rec), T('master.financeiro.js.kpi.receita_desc'))
      + cartao(T('master.financeiro.js.kpi.custo'), reais(tot), T('master.financeiro.js.kpi.custo_desc'))
      + cartao(T('master.financeiro.js.kpi.resultado'), reais(marg),
        rec ? T('master.financeiro.js.kpi.da_receita', { n: F().numero(Math.round(marg / rec * 100)) }) : T('master.financeiro.js.kpi.sem_receita'),
        marg < 0 ? COR_RUIM : COR_OK)
      + cartao(T('master.financeiro.js.kpi.contas'), F().numero(nC), T('master.financeiro.js.kpi.custo_por_conta', { valor: reais(nC ? tot / nC : 0) }));
    el.removeAttribute('aria-busy');
  }

  function preencherPremissas() {
    $$('[data-fin-prem]').forEach(i => { i.value = premissas[i.dataset.finPrem]; });
  }

  function projetar() {
    const p = premissas, M = [];
    let assinantes = p.ticket ? base.rec / p.ticket : 0, contas = base.nC, acR = 0, acC = 0, eq = 0;
    for (let m = 1; m <= MESES; m++) {
      contas += p.novas;
      assinantes = assinantes * (1 - p.churn / 100) + p.novas * p.conv / 100;
      const r = assinantes * p.ticket, c = p.fixo + p.porConta * contas;
      acR += r; acC += c;
      if (!eq && r >= c) eq = m;
      M.push({ m, contas, r, c });
    }
    const mx = Math.max(1, ...M.map(x => Math.max(x.r, x.c)));
    const res = [[T('master.financeiro.js.res.receita'), reais(acR), ''], [T('master.financeiro.js.res.custo'), reais(acC), ''],
      [T('master.financeiro.js.res.resultado'), reais(acR - acC), acR - acC < 0 ? COR_RUIM : COR_OK],
      [T('master.financeiro.js.res.equilibrio'), eq ? T('master.financeiro.js.res.mes', { n: eq }) : T('master.financeiro.js.res.nao_alcancado'), eq ? COR_OK : COR_RUIM]];
    $('[data-fin-resultados]').innerHTML = res.map(([r, v, tom]) => '<div class="fin-res"><div class="fin-res-rotulo">' + esc(r) + '</div><div class="fin-res-valor ' + tom + '">' + esc(v) + '</div></div>').join('');
    const hoje = new Date(), largura = v => Math.max(1, Math.round(v / mx * 100)) + '%';
    $('[data-fin-meses]').innerHTML = M.map(x => {
      const d = new Date(hoje.getFullYear(), hoje.getMonth() + x.m, 1);
      const rot = d.toLocaleDateString(F().idioma(), { month: 'short' }).replace('.', '') + '/' + String(d.getFullYear()).slice(2);
      return '<div class="fin-linha"><b>' + esc(rot) + '</b><span>' + esc(F().numero(Math.round(x.contas))) + '</span>'
        + '<span class="fin-barras"><span class="fin-barra fin-barra-receita" style="width:' + largura(x.r) + '"></span><span class="fin-barra fin-barra-custo" style="width:' + largura(x.c) + '"></span></span>'
        + '<span class="fin-dir">' + esc(reais(x.r)) + '</span><span class="fin-dir">' + esc(reais(x.c)) + '</span>'
        + '<b class="fin-dir ' + (x.r - x.c < 0 ? COR_RUIM : COR_OK) + '">' + esc(reais(x.r - x.c)) + '</b></div>';
    }).join('');
  }

  $$('[data-fin-prem]').forEach(i => i.addEventListener('input', () => {
    if (!base) return;
    const v = parseFloat(String(i.value).replace(',', '.'));
    premissas[i.dataset.finPrem] = isFinite(v) && v >= 0 ? v : 0;
    projetar();
  }));
  $('[data-fin-restaurar]').addEventListener('click', () => {
    if (!base) return;
    premissas = iniciais();
    preencherPremissas();
    projetar();
  });

  async function carregar() {
    carregado = true;
    const aviso = $('[data-fin-aviso]');
    try {
      const r = await fetch(raiz.dataset.urlDados, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      if (!r.ok) throw new Error(String(r.status));
      const k = (await r.json()).kpis;
      base = { rec: k.receitaCentavos / 100, tot: k.custoCentavos / 100, nC: k.contas };
      aviso.hidden = true;
      premissas = iniciais();
      desenharKpis();
      preencherPremissas();
      projetar();
    } catch (err) {
      carregado = false;
      aviso.textContent = T('master.financeiro.js.erro_carregar');
      aviso.hidden = false;
    }
  }

  function abrir() {
    // Sem &fin= no hash, reabre a sub-aba que estava na tela e devolve o &fin= ao endereço (F5 abre a mesma).
    const doEndereco = doHash();
    mostrar(doEndereco || atual, !doEndereco && atual !== ABAS[0]);
    if (!carregado) carregar();
  }
  const painel = document.getElementById('master-painel');
  if (painel) painel.addEventListener('mp:secao', e => { if (e.detail && e.detail.sec === 'custos') abrir(); });
  // Já aberta pelo hash: espera o fim da página, onde entram o catálogo, o BJ_T e o BJFormato.
  if (/[#&]sec=custos\b/.test(location.hash)) {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', abrir);
    else abrir();
  }
})();
