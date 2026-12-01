/* BlueJus · Painel de cookies (M6.2, spec docs/specs/cookies-google-ads-m6-2.md).
   Faixa fixa no rodapé, sem bloquear a tela. Escolha no cookie `bj_cookies`, valor `1.d0.f0.p1.AAAAMMDD`
   (versão, desempenho, funcionalidade, publicidade, data). Versão nova pede a escolha de novo.
   Textos vêm do catálogo `cookies.js` (BJ_T). window.BJCookies = {abrir, ler}. */
(function () {
  'use strict';
  if (window.BJCookies) return;

  const NOME = 'bj_cookies';
  const VERSAO = '1';
  const VALIDADE = 60 * 60 * 24 * 365;
  const CATEGORIAS = ['necessarios', 'desempenho', 'funcionalidade', 'publicidade'];
  const t = (chave) => (window.BJ_T ? window.BJ_T.t('cookies.js.' + chave) : chave);

  let faixa = null;
  let anterior = null;

  /* Devolve {desempenho, funcionalidade, publicidade, data} ou null (sem escolha, ou de outra versão). */
  function ler() {
    const m = new RegExp('(?:^|; )' + NOME + '=' + VERSAO + '\\.d([01])\\.f([01])\\.p([01])\\.(\\d{8})(?:;|$)').exec(document.cookie);
    if (!m) return null;
    return { desempenho: m[1] === '1', funcionalidade: m[2] === '1', publicidade: m[3] === '1', data: m[4] };
  }

  function hoje() {
    const d = new Date();
    const dois = (n) => String(n).padStart(2, '0');
    return String(d.getFullYear()) + dois(d.getMonth() + 1) + dois(d.getDate());
  }

  function gravar(escolha) {
    const valor = VERSAO + '.d' + (escolha.desempenho ? 1 : 0) + '.f' + (escolha.funcionalidade ? 1 : 0) + '.p' + (escolha.publicidade ? 1 : 0) + '.' + hoje();
    document.cookie = NOME + '=' + valor + '; path=/; max-age=' + VALIDADE + '; SameSite=Lax' + (window.location.protocol === 'https:' ? '; Secure' : '');
    if (typeof window.gtag === 'function') {
      const p = escolha.publicidade ? 'granted' : 'denied';
      window.gtag('consent', 'update', {
        ad_storage: p,
        ad_user_data: p,
        ad_personalization: p,
        analytics_storage: escolha.desempenho ? 'granted' : 'denied',
      });
    }
    fechar();
  }

  function fechar() {
    if (faixa) { faixa.remove(); faixa = null; }
    document.removeEventListener('keydown', aoTeclar);
    if (anterior && typeof anterior.focus === 'function' && document.contains(anterior)) { anterior.focus(); }
    anterior = null;
  }

  function el(tag, classe, texto) {
    const e = document.createElement(tag);
    if (classe) e.className = classe;
    if (texto !== undefined) e.textContent = texto;
    return e;
  }

  function botao(classe, texto, aoClicar) {
    const b = el('button', 'bjck-btn ' + classe, texto);
    b.type = 'button';
    b.addEventListener('click', aoClicar);
    return b;
  }

  /* Esc volta do "personalizar" para a faixa simples; na faixa simples não fecha (a escolha ainda não foi feita). */
  function aoTeclar(e) {
    if (e.key !== 'Escape' || !faixa) return;
    if (faixa.classList.contains('bjck--aberta')) {
      faixa.classList.remove('bjck--aberta');
      const p = faixa.querySelector('[data-bjck-personalizar]');
      if (p) p.focus();
    } else if (ler()) {
      fechar();
    }
  }

  function montarCategoria(id, atual) {
    const linha = el('div', 'bjck-cat');
    const textos = el('div', 'bjck-cat-textos');
    textos.appendChild(el('div', 'bjck-cat-nome', t('categoria.' + id + '.nome')));
    textos.appendChild(el('div', 'bjck-cat-funcao', t('categoria.' + id + '.funcao')));
    textos.appendChild(el('div', 'bjck-cat-regime', t('categoria.' + id + '.regime')));
    linha.appendChild(textos);

    if (id === 'necessarios') {
      linha.appendChild(el('span', 'bjck-fixo', t('sempre_ativo')));

      return { linha: linha, valor: () => true };
    }
    const chave = el('button', 'bjck-chave');
    chave.type = 'button';
    chave.setAttribute('role', 'switch');
    chave.setAttribute('aria-checked', atual ? 'true' : 'false');
    chave.setAttribute('aria-label', t('categoria.' + id + '.nome'));
    chave.appendChild(el('span'));
    chave.addEventListener('click', () => {
      chave.setAttribute('aria-checked', chave.getAttribute('aria-checked') === 'true' ? 'false' : 'true');
    });
    linha.appendChild(chave);

    return { linha: linha, valor: () => chave.getAttribute('aria-checked') === 'true' };
  }

  function abrir() {
    if (faixa) { faixa.querySelector('button').focus(); return; }
    anterior = document.activeElement;
    const atual = ler() || { desempenho: false, funcionalidade: false, publicidade: false };

    faixa = el('div', 'bjck');
    faixa.setAttribute('role', 'dialog');
    faixa.setAttribute('aria-label', t('aviso'));

    const corpo = el('div', 'bjck-corpo');
    corpo.appendChild(el('div', 'bjck-titulo', t('titulo')));
    corpo.appendChild(el('p', 'bjck-texto', t('texto')));

    const lista = el('div', 'bjck-lista');
    const itens = {};
    CATEGORIAS.forEach((id) => {
      itens[id] = montarCategoria(id, !!atual[id]);
      lista.appendChild(itens[id].linha);
    });
    corpo.appendChild(lista);
    faixa.appendChild(corpo);

    const acoes = el('div', 'bjck-acoes');
    const aceitar = botao('bjck-btn--primario', t('aceitar'), () => gravar({ desempenho: true, funcionalidade: true, publicidade: true }));
    const recusar = botao('bjck-btn--primario', t('recusar'), () => gravar({ desempenho: false, funcionalidade: false, publicidade: false }));
    const personalizar = botao('bjck-btn--secundario bjck-so-fechada', t('personalizar'), () => {
      faixa.classList.add('bjck--aberta');
      faixa.querySelector('.bjck-chave').focus();
    });
    personalizar.setAttribute('data-bjck-personalizar', '1');
    const salvar = botao('bjck-btn--primario bjck-so-aberta', t('salvar'), () => gravar({
      desempenho: itens.desempenho.valor(),
      funcionalidade: itens.funcionalidade.valor(),
      publicidade: itens.publicidade.valor(),
    }));
    acoes.append(aceitar, recusar, personalizar, salvar);
    faixa.appendChild(acoes);

    document.body.appendChild(faixa);
    document.addEventListener('keydown', aoTeclar);
    return faixa;
  }

  /* Abrir pelo link (de propósito do visitante): o foco vai ao primeiro botão. */
  function abrirPeloLink() {
    const f = abrir();
    const b = f.querySelector('.bjck-acoes button');
    if (b) b.focus();
  }

  document.addEventListener('click', (e) => {
    const alvo = e.target instanceof Element ? e.target.closest('[data-bj-cookies]') : null;
    if (!alvo) return;
    e.preventDefault();
    abrirPeloLink();
  });

  function iniciar() { if (!ler()) abrir(); }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', iniciar); } else { iniciar(); }

  window.BJCookies = { abrir: abrirPeloLink, ler: ler };
})();
