/* BlueJus · Aviso e preferências de cookies (M6.2; visual e momento do desenho 10 Login, versão 137, bj-cookies.js).
   Aviso discreto no canto inferior esquerdo (Aceitar, Recusar, Personalizar e o "×" de decidir depois) e a janela
   "Cookies e privacidade" com as 4 categorias da política e o que cada uma guarda.
   Quando o aviso aparece (atributo data-modo do <script>, desenho):
     senha   = login e cadastro: depois que a pessoa começa a digitar a senha;
     publico = páginas públicas (vagas): logo depois que a página abre;
     sistema = telas do sistema: depois do primeiro clique.
   O "×" adia até o fim da sessão do navegador (sessionStorage). Com escolha gravada, nada aparece sozinho.
   Escolha no cookie `bj_cookies`, valor `1.d0.f0.p1.AAAAMMDD` (versão, desempenho, funcionalidade, publicidade, data).
   Versão nova pede a escolha de novo. Textos do catálogo `cookies.js` (BJ_T).
   Ao gravar a escolha, o registro vai ao servidor (POST em `data-url-consentimento` do <script>; tabela
   consentimento_cookies, sem IP nem navegador): aceitou = Aceitar, recusou = Recusar ou "Só os essenciais",
   personalizou = "Salvar escolha" da janela. Falha de rede não atrapalha: a escolha já está no cookie.
   window.BJCookies = {abrir, preferencias, fechar, ler, permite, categorias}. */
(function () {
  'use strict';
  if (window.BJCookies) return;

  const NOME = 'bj_cookies';
  const VERSAO = '1';
  const VALIDADE = 60 * 60 * 24 * 365;
  const ADIADO = 'bj-cookies-depois';
  /* Categorias da política (cap. 10) e o que cada uma guarda de verdade hoje (textos no catálogo). */
  const CATEGORIAS = [
    ['necessarios', ['sessao', 'manter', 'escolha']],
    ['funcionalidade', ['preferencias']],
    ['desempenho', []],
    ['publicidade', ['google_ads']],
  ];
  const t = (chave, p) => (window.BJ_T ? window.BJ_T.t('cookies.js.' + chave, p) : chave);
  const script = document.currentScript;
  const modo = (script && script.getAttribute('data-modo')) || 'sistema';
  const urlConsentimento = (script && script.getAttribute('data-url-consentimento')) || '';

  let aviso = null;
  let janela = null;
  let anterior = null;

  /* Devolve {desempenho, funcionalidade, publicidade, data} ou null (sem escolha, ou de outra versão). */
  function ler() {
    const m = new RegExp('(?:^|; )' + NOME + '=' + VERSAO + '\\.d([01])\\.f([01])\\.p([01])\\.(\\d{8})(?:;|$)').exec(document.cookie);
    if (!m) return null;
    return { desempenho: m[1] === '1', funcionalidade: m[2] === '1', publicidade: m[3] === '1', data: m[4] };
  }

  function permite(cat) {
    if (cat === 'necessarios') return true;
    const c = ler();
    return !!(c && c[cat]);
  }

  function hoje() {
    const d = new Date();
    const dois = (n) => String(n).padStart(2, '0');
    return String(d.getFullYear()) + dois(d.getMonth() + 1) + dois(d.getDate());
  }

  /* Manda o registro da escolha ao servidor (usuário da sessão, se houver). Nunca atrapalha a tela. */
  function registrar(tipo, escolha) {
    if (!urlConsentimento || typeof window.fetch !== 'function') return;
    try {
      window.fetch(urlConsentimento, {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: true,
        /* O Blob já leva o tipo JSON: dispensa o cabeçalho escrito à mão. */
        body: new Blob([JSON.stringify({
          escolha: tipo,
          versao: Number(VERSAO),
          funcionalidade: !!escolha.funcionalidade,
          desempenho: !!escolha.desempenho,
          publicidade: !!escolha.publicidade,
        })], { type: 'application/json' }),
      }).catch(() => { /* sem rede: a escolha já vale pelo cookie */ });
    } catch (e) { /* navegador sem fetch */ }
  }

  function gravar(escolha, tipo) {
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
    registrar(tipo, escolha);
    fechar();
    fecharJanela();
    try { window.dispatchEvent(new CustomEvent('bj-cookies', { detail: ler() })); } catch (e) { /* navegador antigo */ }
  }

  const TODOS = { desempenho: true, funcionalidade: true, publicidade: true };
  const NENHUM = { desempenho: false, funcionalidade: false, publicidade: false };

  function el(tag, classe, texto) {
    const e = document.createElement(tag);
    if (classe) e.className = classe;
    if (texto !== undefined) e.textContent = texto;
    return e;
  }

  function botao(classe, texto, aoClicar) {
    const b = el('button', classe, texto);
    b.type = 'button';
    b.addEventListener('click', aoClicar);
    return b;
  }

  /* ---- Aviso discreto ---- */

  function fechar() {
    if (!aviso) return;
    const a = aviso;
    aviso = null;
    a.classList.remove('bjck--visivel');
    window.setTimeout(() => a.remove(), 220);
  }

  /* forcar: abre mesmo com escolha gravada (pedido da própria pessoa). Nunca tira o foco de onde a pessoa digita. */
  function abrir(forcar) {
    if (aviso || janela || (!forcar && ler())) return;
    aviso = el('div', 'bjck');
    aviso.setAttribute('role', 'region');
    aviso.setAttribute('aria-label', t('aviso'));

    const linha = el('div', 'bjck-linha');
    const texto = el('span', 'bjck-texto');
    texto.appendChild(el('b', null, t('titulo_aviso')));
    texto.appendChild(document.createTextNode(' ' + t('texto')));
    linha.appendChild(texto);
    const x = botao('bjck-x', '\u00d7', () => {
      try { window.sessionStorage.setItem(ADIADO, '1'); } catch (e) { /* sem sessionStorage */ }
      fechar();
    });
    x.setAttribute('aria-label', t('fechar_aviso'));
    x.title = t('decidir_depois');
    linha.appendChild(x);
    aviso.appendChild(linha);

    const acoes = el('div', 'bjck-acoes');
    acoes.append(
      botao('bjck-btn', t('aceitar'), () => gravar(TODOS, 'aceitou')),
      botao('bjck-btn', t('recusar'), () => gravar(NENHUM, 'recusou')),
      botao('bjck-link', t('personalizar'), () => { fechar(); preferencias(); }),
    );
    aviso.appendChild(acoes);

    document.body.appendChild(aviso);
    const a = aviso;
    window.requestAnimationFrame(() => window.requestAnimationFrame(() => a.classList.add('bjck--visivel')));
  }

  /* ---- Janela "Cookies e privacidade" ---- */

  function fecharJanela() {
    if (!janela) return;
    janela.remove();
    janela = null;
    document.removeEventListener('keydown', aoTeclar);
    if (anterior && typeof anterior.focus === 'function' && document.contains(anterior)) { anterior.focus(); }
    anterior = null;
  }

  /* Esc fecha; Tab circula dentro da janela (aria-modal). */
  function aoTeclar(e) {
    if (!janela) return;
    if (e.key === 'Escape') { fecharJanela(); return; }
    if (e.key !== 'Tab') return;
    const focaveis = Array.from(janela.querySelectorAll('button:not([disabled]), summary'));
    if (focaveis.length === 0) return;
    const primeiro = focaveis[0];
    const ultimo = focaveis[focaveis.length - 1];
    if (e.shiftKey && (document.activeElement === primeiro || !janela.contains(document.activeElement))) {
      e.preventDefault();
      ultimo.focus();
    } else if (!e.shiftKey && (document.activeElement === ultimo || !janela.contains(document.activeElement))) {
      e.preventDefault();
      primeiro.focus();
    }
  }

  function dataDaEscolha(aaaammdd) {
    return aaaammdd.slice(6, 8) + '/' + aaaammdd.slice(4, 6) + '/' + aaaammdd.slice(0, 4);
  }

  function chave(id, ligada, fixa) {
    const c = el('button', 'bjck-chave');
    c.type = 'button';
    c.setAttribute('role', 'switch');
    c.setAttribute('aria-checked', ligada ? 'true' : 'false');
    c.setAttribute('aria-label', t('categoria.' + id + '.nome'));
    if (fixa) c.disabled = true;
    c.appendChild(el('span'));
    if (!fixa) {
      c.addEventListener('click', () => c.setAttribute('aria-checked', c.getAttribute('aria-checked') === 'true' ? 'false' : 'true'));
    }
    return c;
  }

  function categoria(id, itens, ligada) {
    const fixa = id === 'necessarios';
    const bloco = el('div', 'bjck-cat');
    const topo = el('div', 'bjck-cat-topo');
    const textos = el('span', 'bjck-cat-textos');
    textos.appendChild(el('b', 'bjck-cat-nome', t('categoria.' + id + '.nome')));
    if (fixa) {
      textos.appendChild(document.createTextNode(' '));
      textos.appendChild(el('span', 'bjck-cat-fixo', t('sempre_ativos')));
    }
    textos.appendChild(el('span', 'bjck-cat-funcao', t('categoria.' + id + '.funcao')));
    topo.appendChild(textos);
    const sw = chave(id, fixa || ligada, fixa);
    topo.appendChild(sw);
    bloco.appendChild(topo);

    const det = el('details', 'bjck-det');
    det.appendChild(el('summary', null, t('ver_guardado', { n: itens.length })));
    if (itens.length === 0) {
      det.appendChild(el('div', 'bjck-item', t('nada_guardado')));
    }
    itens.forEach((item) => {
      const base = 'catalogo.' + item + '.';
      const linha = el('div', 'bjck-item');
      linha.appendChild(el('b', 'bjck-item-nome', t(base + 'nome')));
      linha.appendChild(document.createTextNode(' · ' + t(base + 'funcao')));
      linha.appendChild(el('br'));
      linha.appendChild(el('span', 'bjck-item-onde', t(base + 'tipo') + ' · ' + t(base + 'prazo')));
      det.appendChild(linha);
    });
    bloco.appendChild(det);

    return { bloco: bloco, valor: () => sw.getAttribute('aria-checked') === 'true' };
  }

  function preferencias() {
    fechar();
    fecharJanela();
    anterior = document.activeElement;
    const atual = ler();
    const marcado = atual || NENHUM;

    janela = el('div', 'bjck-ov');
    janela.addEventListener('click', (e) => { if (e.target === janela) fecharJanela(); });
    const caixa = el('div', 'bjck-janela');
    caixa.setAttribute('role', 'dialog');
    caixa.setAttribute('aria-modal', 'true');
    caixa.setAttribute('aria-label', t('preferencias'));

    const cab = el('div', 'bjck-cab');
    cab.appendChild(el('b', 'bjck-cab-titulo', t('titulo')));
    const x = botao('bjck-cab-x', '\u00d7', fecharJanela);
    x.setAttribute('aria-label', t('fechar'));
    cab.appendChild(x);
    caixa.appendChild(cab);

    caixa.appendChild(el('div', 'bjck-intro', t('intro') + (atual ? ' ' + t('ultima_escolha', { data: dataDaEscolha(atual.data) }) : '')));

    const valores = {};
    CATEGORIAS.forEach(([id, itens]) => {
      const c = categoria(id, itens, !!marcado[id]);
      valores[id] = c.valor;
      caixa.appendChild(c.bloco);
    });

    const rodape = el('div', 'bjck-rodape');
    rodape.append(
      botao('bjck-btn bjck-btn--alto', t('so_essenciais'), () => gravar(NENHUM, 'recusou')),
      botao('bjck-btn bjck-btn--alto', t('aceitar_todos'), () => gravar(TODOS, 'aceitou')),
      botao('bjck-salvar', t('salvar'), () => gravar({
        desempenho: valores.desempenho(),
        funcionalidade: valores.funcionalidade(),
        publicidade: valores.publicidade(),
      }, 'personalizou')),
    );
    caixa.appendChild(rodape);
    janela.appendChild(caixa);
    document.body.appendChild(janela);
    document.addEventListener('keydown', aoTeclar);
    x.focus();
  }

  /* O link "Cookies" (rodapé do login, vagas, política; item do menu do perfil) abre a janela completa. */
  document.addEventListener('click', (e) => {
    const alvo = e.target instanceof Element ? e.target.closest('[data-bj-cookies]') : null;
    if (!alvo) return;
    e.preventDefault();
    preferencias();
  });

  /* ---- Quando o aviso aparece sozinho (desenho) ---- */

  function adiado() {
    try { return !!window.sessionStorage.getItem(ADIADO); } catch (e) { return false; }
  }
  const talvez = () => { if (!adiado()) abrir(false); };

  if (!ler()) {
    if (modo === 'senha') {
      const aoDigitar = (e) => {
        const c = e.target;
        if (!(c instanceof HTMLInputElement) || !c.value) return;
        if (c.type !== 'password' && c.getAttribute('autocomplete') !== 'current-password') return;
        document.removeEventListener('input', aoDigitar, true);
        window.setTimeout(talvez, 350);
      };
      document.addEventListener('input', aoDigitar, true);
    } else if (modo === 'publico') {
      window.setTimeout(talvez, 1500);
    } else {
      const aoClicar = () => {
        window.removeEventListener('pointerdown', aoClicar, true);
        window.setTimeout(talvez, 1200);
      };
      window.addEventListener('pointerdown', aoClicar, true);
    }
  }

  window.BJCookies = { abrir: () => abrir(true), preferencias: preferencias, fechar: fechar, ler: ler, permite: permite, categorias: CATEGORIAS };
})();
