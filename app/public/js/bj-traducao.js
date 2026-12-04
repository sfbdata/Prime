/* BlueJus · Catálogo do idioma no JS (spec docs/specs/idioma-do-sistema.md, entrega 3).
   O Twig escreve as chaves pedidas em <script type="application/json" data-bj-t> ({{ catalogo_js('prefixo') }}),
   já no idioma da página; aqui só se lê e troca {x}. t() NÃO escapa os parâmetros: para innerHTML com dado de pessoa use th() (ou esc() em volta do resultado, com parâmetro que não seja HTML). Chave ausente devolve a própria chave e avisa no console. */
(function () {
  'use strict';
  if (window.BJ_T) return;

  let textos = null;
  let lidos = 0;

  function blocos() { return document.querySelectorAll('script[type="application/json"][data-bj-t]'); }

  function carregar() {
    textos = {};
    const todos = blocos();
    lidos = todos.length;
    todos.forEach(function (el) {
      try { Object.assign(textos, JSON.parse(el.textContent || '{}')); } catch (e) { console.warn('BJ_T: catálogo inválido', e); }
    });
  }

  function t(chave, params) {
    if (textos === null) carregar();
    // Um catálogo que entrou na página depois da primeira leitura (o da tela vem depois do base).
    if (!Object.prototype.hasOwnProperty.call(textos, chave) && blocos().length !== lidos) carregar();
    if (!Object.prototype.hasOwnProperty.call(textos, chave)) {
      console.warn('BJ_T: chave sem texto: ' + chave);
      return chave;
    }
    const p = params || {};
    return textos[chave].replace(/\{(\w+)\}/g, function (todo, nome) {
      return Object.prototype.hasOwnProperty.call(p, nome) ? String(p[nome]) : todo;
    });
  }

  // Escapa para HTML (& < > " ') o valor de cada parâmetro, para quem monta innerHTML com texto de pessoa.
  // O texto do catálogo em si não é escapado: ele é nosso.
  function escaparHtml(valor) {
    return String(valor).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // Igual a t(), com os parâmetros escapados: use th() quando o resultado vai para innerHTML e o parâmetro é dado.
  function th(chave, params) {
    const seguros = {};
    Object.keys(params || {}).forEach(function (nome) { seguros[nome] = escaparHtml(params[nome]); });
    return t(chave, seguros);
  }

  // Depois de uma troca de parte da página que traga outro catálogo.
  function recarregar() { textos = null; }

  window.BJ_T = { t: t, th: th, recarregar: recarregar };
})();
