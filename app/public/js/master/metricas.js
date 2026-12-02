/* BlueJus · Painel do Master, seção "Métricas e cookies"
   (desenho 05 Perfis 1.2 VS 03.11.26, seção `metr`, função metrVals; spec docs/specs/metricas-e-consentimento-login-v137.md).
   - Carrega na primeira vez que a seção "metr" abre (evento `mp:secao` do painel) ou já aberta pelo hash, e de novo a
     cada troca de período. Os dados vêm de GET /master/dados/metricas?dias=N (série por dia, somas de telas, conversões e
     origens, totais do consentimento). Contagem agregada: nada identifica pessoa.
   - "Ver com dados de demonstração": dados gerados só aqui, no navegador, como no desenho. Não vão ao servidor.
   - O catálogo de cookies e armazenamento é montado do catálogo do próprio sistema (BJCookies.categorias + catálogo
     `cookies.js`), então muda junto com o aviso. "Ver como o usuário escolhe" abre BJCookies.preferencias().
   - Textos no catálogo (master.js.metricas.*, entregue pelo painel com catalogo_js), lidos por BJ_T.t na hora de usar; datas
     e números por window.BJFormato. Nome de módulo e de conversão guardados em português passam pelo catálogo, para a tela
     seguir o idioma. */
(() => {
  'use strict';
  const raiz = document.querySelector('[data-mt]');
  if (!raiz) return;

  const URL_DADOS = raiz.dataset.url;
  const DIAS_DO_DESENHO = 90;
  const MAXIMO_DE_MODULOS = 12;
  /* O catálogo e o BJ_T entram depois deste arquivo (fim do painel): ler só na hora de usar. */
  const T = (chave, params) => window.BJ_T.t(chave, params);
  const num = (n, casas) => window.BJFormato.numero(n, casas);
  const $ = sel => raiz.querySelector(sel);
  const $$ = sel => Array.from(raiz.querySelectorAll(sel));
  const S = { dias: 14, demo: false, dados: null, carregado: false, pedido: 0 };

  function el(tag, classe, texto) {
    const n = document.createElement(tag);
    if (classe) n.className = classe;
    if (texto != null) n.textContent = String(texto);
    return n;
  }

  /* "Ponto Eletrônico" vira ponto_eletronico: a mesma regra que gerou as chaves do catálogo. */
  const slug = texto => String(texto).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '');
  /* Nome na tela: o catálogo traduz o que conhece; o resto aparece como o servidor guardou. */
  function nomeDe(grupo, chave) {
    const k = 'master.js.metricas.' + grupo + '.' + slug(chave);
    const t = T(k);

    return t === k ? chave : t;
  }
  /* Os dias vêm como AAAA-MM-DD, no dia do Brasil: monta a data local sem passar por UTC. */
  const diaComoData = iso => { const p = String(iso).split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); };
  const fimDeSemana = d => d.getDay() === 0 || d.getDay() === 6;
  const isoDe = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');

  /* ---------- dados de demonstração (o gerador do desenho, só no navegador) ---------- */
  function dadosDeDemonstracao(dias) {
    const hj = new Date();
    const MODULOS = [['expediente', 34], ['pasta', 26], ['tarefas', 11], ['agenda', 9], ['push_processual', 8], ['ponto_eletronico', 6], ['assinatura', 4], ['demandas', 2]];
    const serie = [];
    const telas = {};
    const conv = { pedido_de_espaco: 0, assinatura_de_espaco: 0, conta_criada: 0 };
    const orig = { google: 0, instagram: 0, indicacao: 0 };
    for (let i = dias - 1; i >= 0; i--) {
      const d = new Date(hj.getFullYear(), hj.getMonth(), hj.getDate() - i);
      const a = Math.round((fimDeSemana(d) ? 40 : 190) + 60 * Math.sin(i * 1.7) + (DIAS_DO_DESENHO - i) * 1.1);
      serie.push({ dia: isoDe(d), acessos: a, erros: Math.max(0, Math.round(3 + 2 * Math.sin(i * 2.3))) });
      MODULOS.forEach(([m, p]) => { telas[m] = (telas[m] || 0) + Math.round(a * p / 100 * 2.4); });
      conv.pedido_de_espaco += i % 3 === 0 ? 2 : 1;
      conv.assinatura_de_espaco += i % 5 === 0 ? 1 : 0;
      conv.conta_criada += i % 2;
      orig.google += Math.round(a * 0.06);
      orig.instagram += Math.round(a * 0.03);
      orig.indicacao += Math.round(a * 0.02);
    }
    const lista = o => Object.entries(o).filter(x => x[1] > 0).map(([chave, total]) => ({ chave, total })).sort((x, y) => y.total - x.total);

    return {
      serie,
      telas: lista(telas),
      conversoes: lista(conv),
      origens: lista(orig),
      consentimento: { aceitou: 412, recusou: 96, personalizou: 58, funcionalidade: 455, desempenho: 438, publicidade: 371 },
    };
  }

  /* ---------- desenho da tela ---------- */
  const soma = (lista, campo) => lista.reduce((a, x) => a + (x[campo] || 0), 0);
  const taxa = (parte, todo) => num(parte / todo * 100, 1);

  function kpi(nome, valor, detalhe, cor) {
    const caixa = $('[data-mt-kpi="' + nome + '"]');
    const v = caixa.querySelector('[data-mt-kpi-v]');
    v.textContent = valor;
    v.classList.toggle('is-erro', cor === 'erro');
    v.classList.toggle('is-ok', cor === 'ok');
    caixa.querySelector('[data-mt-kpi-d]').textContent = detalhe;
  }

  function lista(alvo, itens, rotulo) {
    const caixa = $(alvo);
    caixa.replaceChildren();
    itens.forEach(x => {
      const l = el('div', 'mt-lin');
      l.appendChild(el('span', 'mt-lin-r', rotulo(x.chave)));
      l.appendChild(el('b', null, num(x.total)));
      caixa.appendChild(l);
    });
  }

  function desenharKpis(d) {
    const ac = soma(d.serie, 'acessos');
    const er = soma(d.serie, 'erros');
    const tv = soma(d.telas, 'total');
    const cv = soma(d.conversoes, 'total');
    const c = d.consentimento;
    const decididos = (c.aceitou || 0) + (c.recusou || 0) + (c.personalizou || 0);
    kpi('acessos', num(ac), T('master.js.metricas.kpi_acessos_d'));
    kpi('telas', num(tv), T('master.js.metricas.kpi_telas_d', { n: d.telas.length }));
    kpi('erros', num(er), ac ? T('master.js.metricas.kpi_erros_d', { taxa: taxa(er, ac) }) : T('master.js.metricas.sem_acessos'), er ? 'erro' : 'ok');
    kpi('conversoes', num(cv), ac ? T('master.js.metricas.kpi_conv_d', { taxa: taxa(cv, ac) }) : T('master.js.metricas.sem_acessos'));
    kpi('aceite', decididos ? Math.round((c.aceitou || 0) / decididos * 100) + '%' : T('master.js.metricas.sem_dados'), decididos ? T('master.js.metricas.kpi_aceite_d', { n: num(decididos) }) : T('master.js.metricas.kpi_aceite_ninguem'));
    return ac;
  }

  function desenharGrafico(d, ac) {
    const maior = Math.max(1, ...d.serie.map(q => q.acessos || 0));
    const barras = $('[data-mt-barras]');
    barras.replaceChildren();
    d.serie.forEach(q => {
      const dia = diaComoData(q.dia);
      const coluna = el('div', 'mt-col');
      coluna.title = T('master.js.metricas.barra_dica', { data: window.BJFormato.data(dia), acessos: num(q.acessos || 0), erros: q.erros || 0 });
      const barra = el('div', 'mt-col-v' + (fimDeSemana(dia) ? ' is-fds' : ''));
      barra.style.height = Math.max(q.acessos ? 2 : 0, Math.round((q.acessos || 0) / maior * 100)) + '%';
      coluna.appendChild(barra);
      barras.appendChild(coluna);
    });
    $('[data-mt-ini]').textContent = window.BJFormato.data(diaComoData(d.serie[0].dia));
    $('[data-mt-fim]').textContent = window.BJFormato.data(diaComoData(d.serie[d.serie.length - 1].dia));
    $('[data-mt-periodo]').textContent = T('master.js.metricas.maior_dia', { n: num(maior === 1 && !ac ? 0 : maior) });
  }

  function desenharListas(d) {
    const telas = d.telas.slice(0, MAXIMO_DE_MODULOS);
    const maior = Math.max(1, ...telas.map(x => x.total));
    const caixa = $('[data-mt-telas]');
    caixa.replaceChildren();
    telas.forEach(x => {
      const l = el('div', 'mt-lin');
      l.appendChild(el('span', 'mt-lin-mod', nomeDe('modulo', x.chave)));
      const trilho = el('span', 'mt-lin-trilho');
      const preen = el('span', 'mt-lin-preen');
      preen.style.width = Math.round(x.total / maior * 100) + '%';
      trilho.appendChild(preen);
      l.appendChild(trilho);
      l.appendChild(el('b', 'mt-lin-n', num(x.total)));
      caixa.appendChild(l);
    });
    $('[data-mt-sem-telas]').hidden = d.telas.length > 0;
    lista('[data-mt-conv]', d.conversoes, c => nomeDe('conversao', c));
    $('[data-mt-sem-conv]').hidden = d.conversoes.length > 0;
    lista('[data-mt-orig]', d.origens, c => c);
    $('[data-mt-sem-orig]').hidden = d.origens.length > 0;
    $$('[data-mt-cons]').forEach(b => { b.textContent = num(d.consentimento[b.dataset.mtCons] || 0); });
  }

  /* Catálogo do sistema: categorias e itens do cookies.js, com a situação de todo item "Em uso". */
  let catalogoDesenhado = false;
  function desenharCatalogo() {
    const ck = window.BJCookies;
    if (catalogoDesenhado) return;
    if (!ck || !Array.isArray(ck.categorias)) {
      /* O cookies.js (defer) ainda não rodou: monta quando a página terminar de carregar. */
      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', desenharCatalogo, { once: true });

      return;
    }
    catalogoDesenhado = true;
    const caixa = $('[data-mt-catalogo]');
    ck.categorias.forEach(([id, itens]) => {
      itens.forEach(item => {
        const base = 'cookies.js.catalogo.' + item + '.';
        const l = el('div', 'mt-tab-lin');
        l.appendChild(el('b', 'mt-tab-nome', T(base + 'nome')));
        const celula = el('span');
        celula.appendChild(el('span', 'mt-pilula mt-cat-' + id, T('cookies.js.categoria.' + id + '.nome')));
        l.appendChild(celula);
        l.appendChild(el('span', null, T(base + 'funcao')));
        l.appendChild(el('span', 'mt-tab-sec', T(base + 'prazo')));
        l.appendChild(el('span', 'mt-tab-sec', T(base + 'tipo')));
        l.appendChild(el('span', 'mt-tab-sit', T('master.js.metricas.em_uso')));
        caixa.appendChild(l);
      });
    });
  }

  function desenhar() {
    const d = S.dados;
    if (!d) return;
    const ac = desenharKpis(d);
    desenharGrafico(d, ac);
    desenharListas(d);
    desenharCatalogo();
    const botao = $('[data-mt-demo]');
    botao.textContent = S.demo ? botao.dataset.rotuloVoltar : botao.dataset.rotuloVer;
    botao.setAttribute('aria-pressed', S.demo ? 'true' : 'false');
    $('[data-mt-demo-aviso]').hidden = !S.demo;
  }

  function avisarErro(texto) {
    const caixa = $('[data-mt-erro]');
    caixa.textContent = texto;
    caixa.hidden = !texto;
  }

  /* ---------- carga ---------- */
  function carregar() {
    avisarErro('');
    if (S.demo) {
      S.dados = dadosDeDemonstracao(S.dias);
      desenhar();

      return Promise.resolve();
    }
    const pedido = ++S.pedido;

    return fetch(URL_DADOS + '?dias=' + S.dias, { credentials: 'same-origin' })
      .then(r => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then(d => {
        if (pedido !== S.pedido || S.demo) return;
        S.carregado = true;
        S.dados = d;
        desenhar();
      })
      .catch(() => { if (pedido === S.pedido) avisarErro(T('master.js.metricas.erro_carregar')); });
  }

  $('[data-mt-dias]').addEventListener('change', e => { S.dias = +e.target.value || 14; carregar(); });
  $('[data-mt-demo]').addEventListener('click', () => { S.demo = !S.demo; carregar(); });
  $('[data-mt-prefs]').addEventListener('click', () => { if (window.BJCookies) window.BJCookies.preferencias(); });

  const painel = document.getElementById('master-painel');
  if (painel) {
    painel.addEventListener('mp:secao', e => { if (e.detail && e.detail.sec === 'metr' && !S.carregado && !S.demo) carregar(); });
  }
  /* Já aberta pelo hash: espera o fim da página, onde entram o catálogo, o BJ_T, o BJFormato e o cookies.js. */
  if (/[#&]sec=metr\b/.test(location.hash)) {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => { if (!S.carregado) carregar(); });
    else carregar();
  }
})();
