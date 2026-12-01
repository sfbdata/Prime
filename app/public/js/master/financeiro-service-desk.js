/* BlueJus · Painel do Master, Financeiro, sub-aba "Service Desk" (desenho 05 - Perfis 1.2 - VS 03.11.26, `finSd` e a
   lógica de `aba === 'sd'`).
   - A tela já vem desenhada pelo servidor (master/_financeiro_service_desk.html.twig, com o estado em data-estado).
   - Cada gravação vai por POST JSON às rotas de ServiceDeskDoMasterController (token CSRF no header X-CSRF-Token) e o
     servidor devolve o estado inteiro (chaves, serviços, ofertados); a tela se redesenha com ele. As gravações andam em
     fila, uma de cada vez, para a resposta mais antiga não passar por cima da mais nova.
   - Falha ou valor que não serve: mostra o aviso e redesenha com o último estado bom (o valor anterior volta ao campo).
   - O valor é digitado em reais (vírgula aceita, como o desenho) e viaja em centavos inteiros.
   - "Atendimentos cobrados": a lista (os 50 mais recentes) e os três primeiros cartões vêm do servidor, dado real do
     razão do saldo; o filtro de situação roda aqui, no navegador, e sobrevive ao redesenho. Toda resposta das
     gravações traz o estado inteiro, inclusive esses números, e a tela os redesenha.
   - Textos no catálogo (master.financeiro.sd.*), lidos na hora de usar. */
(() => {
  'use strict';
  const raiz = document.querySelector('[data-fsd]');
  if (!raiz) return;

  const $ = sel => raiz.querySelector(sel);
  const $$ = sel => Array.from(raiz.querySelectorAll(sel));
  // Aspas pelo código (\x22 e \x27): um literal de aspas aqui desalinha o detector de texto fixo (SemTextoFixoNosExtraidos).
  const ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '\x22': '&quot;', '\x27': '&#39;' };
  const esc = t => String(t == null ? '' : t).replace(/[&<>\x22\x27]/g, m => ESC[m]);
  const T = (chave, params) => window.BJ_T.t(chave, params);
  const PREFIXO = 'master.financeiro.sd.';
  const UNIDADES = ['chamado', 'hora', 'servico', 'mes'];

  let estado = JSON.parse(raiz.dataset.estado);
  let fila = Promise.resolve();
  let filtro = '';
  const F = () => window.BJFormato;

  const reais = centavos => (centavos / 100).toFixed(2);

  /* ---------- desenho ---------- */
  const moeda = centavos => T(PREFIXO + 'kpi.moeda', { valor: F().numero(centavos / 100, 2) });
  const SITUACOES = ['aguardando', 'pago', 'estornado'];

  function desenharKpi() {
    $('[data-fsd-kpi="faturado"]').textContent = moeda(estado.faturadoCentavos);
    $('[data-fsd-kpi-desc="faturado"]').textContent = T(PREFIXO + 'kpi.faturado_desc', { n: estado.pagosNoMes });
    const receber = $('[data-fsd-kpi="a_receber"]');
    receber.textContent = moeda(estado.aReceberCentavos);
    receber.classList.toggle('fsd-tom-ambar', estado.aguardando > 0);
    $('[data-fsd-kpi-desc="a_receber"]').textContent = T(PREFIXO + 'kpi.a_receber_desc', { n: estado.aguardando });
    $('[data-fsd-kpi="valor_medio"]').textContent = moeda(estado.valorMedioCentavos);
    $('[data-fsd-kpi-valor]').textContent = T(PREFIXO + 'kpi.valor', { n: estado.ofertados, total: estado.total });
    $('[data-fsd-kpi-detalhe]').textContent = T(PREFIXO + (estado.chaves.cobrar ? 'kpi.cobranca_ligada' : 'kpi.cobranca_desligada'));
  }

  function desenharChaves() {
    $$('[data-fsd-chave]').forEach(b => {
      const on = !!estado.chaves[b.dataset.fsdChave];
      b.setAttribute('aria-checked', on ? 'true' : 'false');
      b.querySelector('[data-fsd-estado]').textContent = T(PREFIXO + (on ? 'cobranca.ativado' : 'cobranca.desativado'));
    });
  }

  function linha(s) {
    const opcoes = UNIDADES.map(u => '<option value="' + u + '"' + (s.cobradoPor === u ? ' selected' : '') + '>' + esc(T(PREFIXO + 'cobrado.' + u)) + '</option>').join('');
    return '<div class="fsd-linha" data-fsd-servico="' + s.id + '">'
      + '<input class="fsd-campo fsd-nome" type="text" maxlength="120" value="' + esc(s.nome) + '" data-fsd-nome aria-label="' + esc(T(PREFIXO + 'servicos.aria_nome')) + '">'
      + '<input class="fsd-campo" type="number" min="0" step="0.01" value="' + reais(s.valorCentavos) + '" data-fsd-valor aria-label="' + esc(T(PREFIXO + 'servicos.aria_valor')) + '">'
      + '<select class="fsd-campo fsd-un" data-fsd-un aria-label="' + esc(T(PREFIXO + 'servicos.aria_cobrado_por')) + '">' + opcoes + '</select>'
      + '<button type="button" class="fsd-oferta" role="switch" aria-checked="' + (s.ofertado ? 'true' : 'false') + '" data-fsd-oferta aria-label="' + esc(T(PREFIXO + 'servicos.aria_oferta')) + '">'
      + '<span class="fin-trilho"><span class="fin-bola"></span></span><span class="fsd-oferta-txt">' + esc(T(PREFIXO + 'servicos.' + (s.ofertado ? 'oferecido' : 'fora'))) + '</span></button>'
      + '<button type="button" class="fsd-excluir" data-fsd-excluir title="' + esc(T(PREFIXO + 'servicos.excluir')) + '" aria-label="' + esc(T(PREFIXO + 'servicos.excluir')) + '"><i class="bi bi-trash3" aria-hidden="true"></i></button>'
      + '</div>';
  }

  // Mesmos serviços, na mesma ordem: só põe os valores nos campos (menos no que está com o foco, para não atrapalhar quem digita).
  // Depois de uma recusa (`forcar`), o campo com foco também volta ao último valor gravado.
  function atualizarLinhas(forcar) {
    $$('[data-fsd-servico]').forEach((el, i) => {
      const s = estado.servicos[i];
      const poe = (campo, valor) => { if (forcar || campo !== document.activeElement) campo.value = valor; };
      poe(el.querySelector('[data-fsd-nome]'), s.nome);
      poe(el.querySelector('[data-fsd-valor]'), reais(s.valorCentavos));
      poe(el.querySelector('[data-fsd-un]'), s.cobradoPor);
      const of = el.querySelector('[data-fsd-oferta]');
      of.setAttribute('aria-checked', s.ofertado ? 'true' : 'false');
      of.querySelector('.fsd-oferta-txt').textContent = T(PREFIXO + 'servicos.' + (s.ofertado ? 'oferecido' : 'fora'));
    });
  }

  function desenharLista(forcar) {
    const ids = $$('[data-fsd-servico]').map(el => Number(el.dataset.fsdServico));
    if (ids.length === estado.servicos.length && ids.every((id, i) => id === estado.servicos[i].id)) return atualizarLinhas(forcar);
    $('[data-fsd-lista]').innerHTML = estado.servicos.map(linha).join('');
  }

  // A data chega como AAAA-MM-DD (dia em São Paulo); montada como data local para não escorregar um dia.
  const dia = iso => { const [a, m, d] = iso.split('-').map(Number); return F().data(new Date(a, m - 1, d)); };

  function linhaAtendimento(a) {
    return '<div class="fsd-atend" data-fsd-atend="' + esc(a.situacao) + '">'
      + '<span>' + esc(dia(a.data)) + '</span>'
      + '<b class="fsd-corta">' + esc(a.conta) + '</b>'
      + '<span class="fsd-corta">' + esc(a.servico == null ? T(PREFIXO + 'atendimentos.recarga') : a.servico) + '</span>'
      + '<span>' + esc(T(PREFIXO + 'atendimentos.forma.' + a.forma)) + '</span>'
      + '<b class="fin-dir">' + esc(moeda(a.valorCentavos)) + '</b>'
      + '<span><span class="fsd-selo fsd-selo-' + esc(a.situacao) + '">' + esc(T(PREFIXO + 'atendimentos.selo.' + a.situacao)) + '</span></span>'
      + '</div>';
  }

  function desenharAtendimentos() {
    const vistos = estado.atendimentos.filter(a => !filtro || a.situacao === filtro);
    $('[data-fsd-atend-lista]').innerHTML = vistos.map(linhaAtendimento).join('');
    $('[data-fsd-atend-vazio]').hidden = vistos.length > 0;
  }

  function desenhar(forcar) {
    desenharKpi();
    desenharChaves();
    desenharLista(forcar);
    desenharAtendimentos();
  }

  function avisar(texto) {
    const el = $('[data-fsd-aviso]');
    el.textContent = texto || '';
    el.hidden = !texto;
  }

  /* ---------- gravação ---------- */
  function enviar(url, corpo) {
    fila = fila.then(() => fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': raiz.dataset.token },
      body: JSON.stringify(corpo || {}),
      credentials: 'same-origin',
    }).then(r => r.json().then(d => ({ ok: r.ok, d })).catch(() => ({ ok: false, d: {} })))
      .then(({ ok, d }) => {
        if (!ok) { avisar(d.erro || T(PREFIXO + 'erro.gravar')); desenhar(true); return; }
        avisar('');
        estado = d;
        desenhar();
      }, () => { avisar(T(PREFIXO + 'erro.gravar')); desenhar(true); }));
    return fila;
  }

  const urlDoServico = id => raiz.dataset.urlServicos + '/' + id;
  const servicoDe = el => estado.servicos.find(s => s.id === Number(el.closest('[data-fsd-servico]').dataset.fsdServico));

  raiz.addEventListener('click', e => {
    const chave = e.target.closest('[data-fsd-chave]');
    if (chave) {
      const ligado = chave.getAttribute('aria-checked') !== 'true';
      return enviar(raiz.dataset.urlCobranca.replace('CHAVE', encodeURIComponent(chave.dataset.fsdChave)), { ligado });
    }
    if (e.target.closest('[data-fsd-novo]')) return enviar(raiz.dataset.urlServicos, {});
    const oferta = e.target.closest('[data-fsd-oferta]');
    if (oferta) {
      const s = servicoDe(oferta);
      if (s) enviar(urlDoServico(s.id), { ofertado: !s.ofertado });
      return;
    }
    const excluir = e.target.closest('[data-fsd-excluir]');
    if (excluir) {
      const s = servicoDe(excluir);
      if (s) enviar(urlDoServico(s.id) + '/excluir', {});
    }
  });

  raiz.addEventListener('change', e => {
    const campo = e.target;
    if (campo.matches('[data-fsd-filtro]')) {
      filtro = SITUACOES.includes(campo.value) ? campo.value : '';
      return desenharAtendimentos();
    }
    if (!campo.closest('[data-fsd-servico]')) return;
    const s = servicoDe(campo);
    if (!s) return;
    if (campo.matches('[data-fsd-nome]')) {
      // Nome em branco mantém o anterior (como o desenho).
      if (!campo.value.trim()) { campo.value = s.nome; return; }
      return enviar(urlDoServico(s.id), { nome: campo.value.trim() });
    }
    if (campo.matches('[data-fsd-valor]')) {
      const v = parseFloat(String(campo.value).replace(',', '.'));
      if (!isFinite(v) || v < 0) { avisar(T(PREFIXO + 'erro.valor_invalido')); campo.value = reais(s.valorCentavos); return; }
      return enviar(urlDoServico(s.id), { valorCentavos: Math.round(v * 100) });
    }
    if (campo.matches('[data-fsd-un]')) enviar(urlDoServico(s.id), { cobradoPor: campo.value });
  });
})();
