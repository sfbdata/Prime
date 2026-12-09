/* BlueJus · Acesso guiado, nível 2 "Simulação de atendimento" (desenho bj-guia-v3.js de 09/12/26, CENAS).
   Acompanha um caso fictício (a cliente Maria Alves de Souza) do primeiro contato ao recebimento: 16 cenas numeradas
   e o "Fim do treinamento" sem número. Os textos moram no catálogo menu.usuario.guia.cena.cN.
   Liga-se ao motor (public/js/acesso-guiado.js) pelos pontos de extensão de window.BJGuia:
     - cenas: a lista que a janela de escolha conta e o balão percorre;
     - extras: pergunta de tratamento (cena 1), dica (lâmpada) e aviso "Este comando não está nesta tela";
     - acoesAntes: botão "Abrir esta tela";
     - acoesDoBalao: clique nas pílulas de tratamento e no "Abrir esta tela".
   Mapa de telas: cada cena aponta uma chave do data-guia-links (#bjcf-ov). O "Abrir esta tela" só aparece quando o
   item dessa tela está no menu (o menu só mostra o que a pessoa pode abrir) e a pessoa ainda não está nela. Cena sem
   tela no sistema (Peticionar abre de dentro da pasta; FinBlue é outro sistema) continua, só sem o botão. Tudo aqui vale
   só para o nível av; o nível 3 cuida dos seus em acesso-guiado-fases.js. */
(function () {
  'use strict';
  const G = 'menu.usuario.guia.';
  const t = (chave, params) => (window.BJ_T ? window.BJ_T.t(chave, params) : chave);

  function iniciar() {
    const B = window.BJGuia;
    if (!B || B.cenasProntas) return;
    B.cenasProntas = true;

    const vis = e => { if (!e) return null; const r = e.getBoundingClientRect(); return r.width > 4 && r.height > 4 && getComputedStyle(e).visibility !== 'hidden' ? e : null; };
    const q = s => { for (const e of document.querySelectorAll(s)) if (vis(e)) return e; return null; };
    function links() { try { return JSON.parse((document.getElementById('bjcf-ov') || { dataset: {} }).dataset.guiaLinks || '{}'); } catch (e) { return {}; } }
    /* Itens do menu que levam à tela (lateral ou barra do topo). */
    const doMenu = href => [...document.querySelectorAll('.navtop-subnav a, .pje-menu-link')].filter(a => a.getAttribute('href') === href);
    const modulo = chave => () => { const href = links()[chave]; return href ? doMenu(href).find(a => vis(a)) || null : null; };
    /* Endereço da tela, só se o menu a oferece (permissão, plano, módulo ligado) e a pessoa não está nela. */
    function enderecoDaTela(chave) {
      const href = chave ? links()[chave] : '';
      if (!href || !doMenu(href).length) return '';
      try { if (new URL(href, location.href).pathname === location.pathname) return ''; } catch (e) { return ''; }
      return href;
    }

    const P = () => B.pessoa();
    const cena = (n, tela, alvo, extra) => Object.assign({
      cena: () => t(G + 'cena.c' + n + '.nome'),
      tela: tela, alvo: alvo,
      tit: () => t(G + 'cena.c' + n + '.titulo', { chamada: P().chamada, nome: P().nome }),
      txt: () => t(G + 'cena.c' + n + '.texto', { chamada: P().chamada, nome: P().nome }),
      dica: () => t(G + 'cena.c' + n + '.dica')
    }, extra || {});

    B.cenas.push(
      cena(1, null, null, { pergunta: 1, dica: null }),
      cena(2, 'expediente', () => q('.exp-nova-pasta[data-bs-target="#modalNovaPasta"]')),
      cena(3, 'expediente', modulo('expediente')),
      cena(4, 'assinatura', modulo('assinatura')),
      cena(5, 'push', modulo('push')),
      cena(6, 'agenda', modulo('agenda')),
      cena(7, 'demandas', modulo('demandas')),
      cena(8, 'metas', modulo('metas')),
      cena(9, null, () => q('a[href$="/peticionar"]')),
      cena(10, 'calculo', modulo('calculo')),
      cena(11, 'trabalho', modulo('trabalho')),
      cena(12, null, () => q('[data-bj-finblue],[aria-label*="FinBlue" i]')),
      cena(13, 'ponto', modulo('ponto')),
      cena(14, 'painel', modulo('painel')),
      cena(15, 'servicedesk', modulo('servicedesk')),
      cena(16, null, null),
      cena(17, null, null, { semNumero: 1, dica: null })
    );

    const no = (tag, classe, texto) => { const e = document.createElement(tag); if (classe) e.className = classe; if (texto != null) e.textContent = texto; return e; };
    const comoTexto = v => typeof v === 'function' ? v() : v;
    /* Tela da cena. Só no nível av: o nível 3 tem o próprio "Abrir esta tela" e aviso (acesso-guiado-fases.js). */
    const telaDoPasso = p => B.atual().tr === 'av' && p.tela ? p.tela : '';

    /* Pergunta de tratamento (cena 1): pílulas Dr., Dra., Só pelo nome e a frase "Vou te chamar de ...". */
    B.extras.push((p, el, f) => {
      if (!p.pergunta) return null;
      const caixa = no('div', 'bjg-perg-caixa'), pilulas = no('div', 'bjg-perg'), atual = B.ler().trat;
      [['Dr.', 'dr'], ['Dra.', 'dra'], ['nome', 'nome']].forEach(o => {
        const b = no('button', 'bjg-pilula' + (atual === o[0] ? ' sel' : ''), t(G + 'pergunta.' + o[1]));
        b.type = 'button'; b.dataset.g = 'trat'; b.dataset.v = o[0]; b.style.fontSize = (f - 1) + 'px';
        b.setAttribute('aria-pressed', atual === o[0] ? 'true' : 'false');
        pilulas.appendChild(b);
      });
      const marca = '\u0001', partes = t(G + 'pergunta.chamar', { chamada: marca }).split(marca);
      const frase = no('div', 'bjg-chamar', partes[0]); frase.style.fontSize = (f - 1.5) + 'px';
      frase.appendChild(no('b', null, P().chamada));
      if (partes.length > 1) frase.appendChild(document.createTextNode(partes.slice(1).join('')));
      caixa.appendChild(pilulas); caixa.appendChild(frase);
      return caixa;
    });
    /* Dica com lâmpada (verde). */
    B.extras.push((p, el, f) => {
      const texto = B.atual().tr === 'av' && p.dica ? comoTexto(p.dica) : '';
      if (!texto) return null;
      const d = no('div', 'bjg-dica'), ic = no('i', 'bi bi-lightbulb'), s = no('span', null, texto);
      ic.style.fontSize = (f - 1) + 'px'; s.style.fontSize = (f - 1.5) + 'px';
      d.appendChild(ic); d.appendChild(s);
      return d;
    });
    /* Aviso âmbar: o comando desta cena não está nesta tela, e o "Abrir esta tela" leva até ele. */
    B.extras.push((p, el, f) => {
      if (!p.alvo || el || !enderecoDaTela(telaDoPasso(p))) return null;
      const d = no('div', 'bjg-aviso'), s = no('span', null, t(G + 'aviso_tela'));
      d.style.fontSize = (f - 2) + 'px';
      d.appendChild(no('i', 'bi bi-info-circle')); d.appendChild(s);
      return d;
    });
    /* "Abrir esta tela": guarda onde o guia está e vai à tela; a retomada da sessão reabre na mesma cena. */
    B.acoesAntes.push((p, el, f) => {
      if (!enderecoDaTela(telaDoPasso(p))) return null;
      const b = no('button', 'bjg-tela'); b.type = 'button'; b.dataset.g = 'tela'; b.style.fontSize = (f - 0.5) + 'px';
      b.appendChild(no('i', 'bi bi-box-arrow-up-right')); b.appendChild(document.createTextNode(t(G + 'abrir_tela')));
      return b;
    });

    B.acoesDoBalao.trat = botao => { B.gravar({ trat: botao.dataset.v }); B.redesenhar(); };
    B.acoesDoBalao.tela = () => {
      const a = B.atual(), href = a.passoAtual ? enderecoDaTela(telaDoPasso(a.passoAtual)) : '';
      if (!href) return;
      B.gravar({ sessao: { tr: a.tr, passo: a.passo, fase: a.fase } });
      location.href = href;
    };
  }

  if (window.BJGuia) iniciar(); else document.addEventListener('DOMContentLoaded', iniciar);
})();
