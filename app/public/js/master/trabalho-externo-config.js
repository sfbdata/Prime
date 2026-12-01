/* BlueJus · Painel do Master, seção "Trabalho Externo" (#sec=te), pedido do dono de 01/12/2026 (M1.2).
   As configurações globais da Central do Trabalho Externo, que ficavam no menu ⋮ da tela do módulo, moram aqui.
   - Leitura: as mesmas rotas JSON da tela do módulo (painel e vagas, perfil Master), indicadas no parcial em data-url-*.
   - Gravação: o mesmo endpoint de antes (POST data-url-gravar, UseCase que exige o Master). Cada mudança grava na hora
     ("o desenho não tem Salvar"); se o servidor recusar, a marca volta e o aviso mostra o motivo. O token CSRF é posto
     no header pelo interceptador do base.html.twig.
   - A caixa de vagas só aparece quando a aba de vagas existe para o Master (veAba, master e configuração presentes).
   - Textos no catálogo (master.te.js.*, entregue pelo parcial com catalogo_js), lidos na hora de usar. */
(() => {
  'use strict';
  const raiz = document.querySelector('[data-mte]');
  if (!raiz) return;

  const $ = sel => raiz.querySelector(sel);
  // Aspas pelo código (\x22 e \x27): um literal de aspas aqui desalinha o detector de texto fixo (SemTextoFixoNosExtraidos).
  const ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '\x22': '&quot;', '\x27': '&#39;' };
  const esc = t => String(t == null ? '' : t).replace(/[&<>\x22\x27]/g, m => ESC[m]);
  // O catálogo e o BJ_T entram depois deste arquivo (fim do base): ler só na hora de usar.
  const T = (chave, params) => window.BJ_T.t(chave, params);
  const CAB = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

  const VISIBILIDADES = [['todos', 'bi-eye'], ['interno', 'bi-person-lock'], ['oculta', 'bi-eye-slash']];
  const DISPONIBILIDADES = [['on', 'bi-circle-fill'], ['rest', 'bi-circle-half'], ['off', 'bi-pause-circle']];
  const EQUIPE = ['ver', 'chat', 'proposta', 'convidar', 'situacao', 'talentos'];
  const PRIVACIDADE = ['nomeResp', 'contatoConv'];
  const DURACOES = [5, 10, 15, 30, 60, 120, 1440];
  const LIMITES = [2, 3, 4, 7, 15, 30];
  const ENVIOS = [1, 2, 3, 4, 5, 10];
  const TOGGLES_VAGAS = [['sino', 'bi-bell'], ['motiv', 'bi-emoji-smile']];

  let cfg = {};        // configuracao do painel (visibilidade, disponibilidade, motivo, equipe, privacidade...)
  let vagas = null;    // configuracao das vagas (sino, motiv, dur, maxDias, minEnvio) ou null sem a aba de vagas
  let vagasFalhou = false; // a leitura das vagas falhou (rede/servidor): a caixa mostra o erro em vez de sumir
  let carregado = false;
  let temporizador = null;
  let avisoTemporizador = null;

  const corpo = nome => $('[data-mte-corpo="' + nome + '"]');

  /* ---------- aviso ---------- */
  function avisar(texto, erro) {
    const el = $('[data-mte-aviso]');
    el.textContent = texto;
    el.classList.toggle('is-erro', !!erro);
    el.hidden = false;
    clearTimeout(avisoTemporizador);
    if (!erro) avisoTemporizador = setTimeout(() => { el.hidden = true; }, 3500);
  }

  /* ---------- rotulos ---------- */
  const minutos = n => (n >= 120 && n % 60 === 0 ? T('master.te.js.horas', { n: n / 60 }) : T('master.te.js.min', { n }));

  /* ---------- montagem das caixas ---------- */
  const opcao = (grupo, valor, icone, rotulo, ativo) =>
    '<button type="button" class="mte-opcao" data-mte-opcao="' + esc(grupo) + '" data-valor="' + esc(valor) + '" aria-pressed="' + (ativo ? 'true' : 'false') + '">'
    + (icone ? '<i class="bi ' + icone + '" aria-hidden="true"></i>' : '') + esc(rotulo) + '</button>';

  const marca = (grupo, chave, rotulo, dica, ligado) =>
    '<label class="mte-marca"><input type="checkbox" data-mte-marca="' + esc(grupo) + '" data-chave="' + esc(chave) + '"' + (ligado ? ' checked' : '') + '>'
    + '<span class="mte-marca-texto"><span>' + esc(rotulo) + '</span>' + (dica ? '<span class="mte-marca-dica">' + esc(dica) + '</span>' : '') + '</span></label>';

  function montarVisibilidade() {
    const motivo = cfg.visibilidade === 'oculta'
      ? '<div class="mte-bloco-perigo"><div class="mte-rotulo">' + esc(T('master.te.js.motivo_rotulo')) + '</div>'
        + '<input type="text" class="mte-motivo" data-mte-motivo value="' + esc(cfg.motivo || '') + '" placeholder="' + esc(T('master.te.js.motivo_dica')) + '"></div>'
      : '';
    corpo('visibilidade').innerHTML = '<div class="mte-opcoes">'
      + VISIBILIDADES.map(v => opcao('visibilidade', v[0], v[1], T('master.te.js.vis.' + v[0]), cfg.visibilidade === v[0])).join('') + '</div>' + motivo;
  }

  function montarCentral() {
    corpo('central').innerHTML = '<div class="mte-opcoes">'
      + DISPONIBILIDADES.map(v => opcao('disponibilidade', v[0], v[1], T('master.te.js.disp.' + v[0]), cfg.disponibilidade === v[0])).join('') + '</div>'
      + marca('raiz', 'bloquearSuspenso', T('master.te.js.bloquear'), null, cfg.bloquearSuspenso);
  }

  function montarEquipe() {
    const e = cfg.equipe || {};
    corpo('equipe').innerHTML = '<div class="mte-dica">' + esc(T('master.te.js.equipe.dica')) + '</div>'
      + EQUIPE.map(k => marca('equipe', k, T('master.te.js.equipe.' + k), null, e[k])).join('');
  }

  function montarPrivacidade() {
    const p = cfg.privacidade || {};
    corpo('privacidade').innerHTML = PRIVACIDADE.map(k => marca('privacidade', k, T('master.te.js.priv.' + k + '.rotulo'), T('master.te.js.priv.' + k + '.dica'), p[k])).join('')
      + '<div class="mte-nota"><i class="bi bi-lock" aria-hidden="true"></i><span>' + esc(T('master.te.js.priv.sempre')) + '</span></div>';
  }

  function montarVagas() {
    const caixa = $('[data-mte-caixa="vagas"]');
    caixa.hidden = !vagas && !vagasFalhou;
    if (!vagas) {
      if (vagasFalhou) {
        corpo('vagas').innerHTML = '<div class="mte-nota is-erro"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i><span>' + esc(T('master.te.js.erro_vagas')) + '</span></div>';
      }
      return;
    }
    const grupo = (k, titulo, dica, opcoes) =>
      '<div class="mte-grupo"><b>' + esc(titulo) + '</b><span class="mte-dica">' + esc(dica) + '</span><div class="mte-opcoes">'
      + opcoes.map(o => opcao('vagas.' + k, o[0], '', o[1], +vagas[k] === o[0])).join('') + '</div></div>';
    corpo('vagas').innerHTML = '<div class="mte-nota"><i class="bi bi-lock" aria-hidden="true"></i><span>' + esc(T('master.te.js.vagas.aviso')) + '</span></div>'
      + grupo('dur', T('master.te.js.vagas.dur.titulo'), T('master.te.js.vagas.dur.dica'),
        [[0, T('master.te.js.vagas.dur.sem')]].concat(DURACOES.map(n => [n, minutos(n)])))
      + grupo('maxDias', T('master.te.js.vagas.max.titulo'), T('master.te.js.vagas.max.dica'),
        [[0, T('master.te.js.vagas.max.sem')]].concat(LIMITES.map(n => [n, T('master.te.js.vagas.max.dias', { n })])))
      + grupo('minEnvio', T('master.te.js.vagas.envio.titulo'), T('master.te.js.vagas.envio.dica'),
        ENVIOS.map(n => [n, T(n === 1 ? 'master.te.js.vagas.envio.um' : 'master.te.js.vagas.envio.varios', { n })]))
      + TOGGLES_VAGAS.map(t => marca('vagas', t[0], T('master.te.js.vagas.' + t[0] + '.rotulo'), T('master.te.js.vagas.' + t[0] + '.dica'), vagas[t[0]])).join('')
      // "Ver exemplo de mensagem" (antes no rodapé do modal de vagas): abre a tela do Trabalho Externo com o exemplo.
      + (vagas.motiv ? '<a class="mte-exemplo" href="' + esc(raiz.dataset.urlExemplo) + '"><i class="bi bi-emoji-smile" aria-hidden="true"></i>' + esc(T('master.te.js.vagas.exemplo')) + '</a>' : '');
  }

  const MONTAR = { visibilidade: montarVisibilidade, central: montarCentral, equipe: montarEquipe, privacidade: montarPrivacidade, vagas: montarVagas };
  function montarTudo() {
    Object.keys(MONTAR).forEach(k => { MONTAR[k](); corpo(k).setAttribute('aria-busy', 'false'); });
  }

  /* ---------- leitura ---------- */
  async function ler(url) {
    const r = await fetch(url, { credentials: 'same-origin', headers: CAB });
    const j = await r.json();
    if (!r.ok || !j || j.ok !== true) throw new Error((j && j.mensagem) || 'falha');
    return j;
  }

  async function carregar() {
    carregado = true;
    vagasFalhou = false;
    try {
      const [painel, listaVagas] = await Promise.all([
        ler(raiz.dataset.urlPainel),
        // Sem a aba de vagas a resposta chega com veAba falso (caixa oculta); falha de rede mostra o erro na caixa.
        ler(raiz.dataset.urlVagas).catch(() => { vagasFalhou = true; return null; })
      ]);
      cfg = (painel.painel && painel.painel.configuracao) || {};
      const v = listaVagas && listaVagas.vagas;
      vagas = v && v.veAba && v.master && v.configuracao ? v.configuracao : null;
      montarTudo();
    } catch (err) {
      carregado = false;
      avisar(T('master.te.js.erro_carregar'), true);
    }
  }

  /* ---------- gravação ---------- */
  async function gravar(parte, reverter, avisoDeSucesso) {
    try {
      const r = await fetch(raiz.dataset.urlGravar, { method: 'POST', credentials: 'same-origin', headers: Object.assign({ 'Content-Type': 'application/json' }, CAB), body: JSON.stringify(parte) });
      const j = await r.json().catch(() => null);
      if (!r.ok || !j || j.ok !== true) throw new Error((j && j.mensagem) || T('master.te.js.erro_gravar'));
      avisar(avisoDeSucesso || T('master.te.js.salvo'), false);
      return true;
    } catch (err) {
      if (reverter) reverter();
      avisar(err && err.message ? err.message : T('master.te.js.erro_gravar'), true);
      return false;
    }
  }

  // Escolha única: grava o novo valor e remonta só a caixa do grupo; recusado, volta o valor anterior.
  async function escolher(grupo, valor) {
    if (grupo === 'visibilidade' || grupo === 'disponibilidade') {
      const antes = cfg[grupo];
      cfg[grupo] = valor;
      const caixa = grupo === 'visibilidade' ? 'visibilidade' : 'central';
      MONTAR[caixa]();
      await gravar({ [grupo]: valor }, () => { cfg[grupo] = antes; MONTAR[caixa](); });
      return;
    }
    const k = grupo.replace('vagas.', '');
    if (!vagas) return;
    const antes = vagas[k];
    vagas[k] = valor;
    montarVagas();
    await gravar({ vagas: { [k]: valor } }, () => { vagas[k] = antes; montarVagas(); });
  }

  async function marcar(grupo, chave, ligado, entrada) {
    const alvo = grupo === 'vagas' ? vagas : grupo === 'raiz' ? cfg : (cfg[grupo] = cfg[grupo] || {});
    if (!alvo) return;
    const antes = alvo[chave];
    alvo[chave] = ligado;
    const corpoReq = grupo === 'raiz' ? { [chave]: ligado } : { [grupo]: { [chave]: ligado } };
    // Alertas de vagas: o mesmo aviso que a tela dava ao ligar ou desligar o sininho.
    const aviso = grupo === 'vagas' && chave === 'sino' ? T(ligado ? 'master.te.js.vagas.sino_ligado' : 'master.te.js.vagas.sino_desligado') : '';
    await gravar(corpoReq, () => { alvo[chave] = antes; entrada.checked = !ligado; }, aviso);
  }

  /* ---------- eventos ---------- */
  raiz.addEventListener('click', e => {
    const o = e.target.closest('[data-mte-opcao]');
    if (o) escolher(o.dataset.mteOpcao, /^\d+$/.test(o.dataset.valor) ? +o.dataset.valor : o.dataset.valor);
  });
  raiz.addEventListener('change', e => {
    const m = e.target.closest('[data-mte-marca]');
    if (m) marcar(m.dataset.mteMarca, m.dataset.chave, m.checked, m);
  });
  // O motivo grava meio segundo depois da última tecla (a caixa não é remontada, para não perder o foco).
  raiz.addEventListener('input', e => {
    const campo = e.target.closest('[data-mte-motivo]');
    if (!campo) return;
    const valor = campo.value;
    cfg.motivo = valor; // já no estado: se a caixa remontar antes da gravação, o texto digitado continua
    clearTimeout(temporizador);
    temporizador = setTimeout(() => { gravar({ motivo: valor }); }, 500);
  });

  function abrir() { if (!carregado) carregar(); }
  const painel = document.getElementById('master-painel');
  if (painel) painel.addEventListener('mp:secao', e => { if (e.detail && e.detail.sec === 'te') abrir(); });
  // Já aberta pelo hash: espera o fim da página, onde entram o catálogo e o BJ_T.
  if (/[#&]sec=te\b/.test(location.hash)) {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', abrir);
    else abrir();
  }
})();
