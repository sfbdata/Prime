/* Sedes do escritório (templates/tenant/sedes.html.twig): achar o lugar PELO NOME (loja, escritório, fórum), além do
   CEP e do endereço, como nos aplicativos de mapa (pedido M3 do Farlei, 01/12; busca gratuita, sem chave, decisão do
   Samuel). Usa o Nominatim do OpenStreetMap, dentro da política de uso dele
   (https://operations.osmfoundation.org/policies/nominatim/):
   - no máximo 1 pedido por segundo: todo pedido passa por `pedirAoNominatim`, que espera a vez (fila única);
   - sem busca enquanto se digita (a política proíbe autocompletar): só no Buscar ou no Enter;
   - o mesmo texto não é pedido de novo (resposta guardada na memória da página);
   - identificação pelo Referer que o navegador já manda (o navegador não deixa trocar o User-Agent).
   A lista de resultados segue a lista da busca do mapa do desenho (project/mapa-busca.js, `#bsc ul`/`li`): até 8 linhas,
   setas para cima e para baixo, Enter escolhe, Esc fecha. O nome do lugar vem de terceiros: entra só como texto.
   Textos no catálogo (escritorio.sedes.js.*, entregue pelo catalogo_js do template), lidos na hora de usar. */
(function () {
  'use strict';

  const URL_NOMINATIM = 'https://nominatim.openstreetmap.org/search';
  const INTERVALO_MINIMO_MS = 1100;
  const MAXIMO_DE_RESULTADOS = 8;
  const t = (chave, params) => window.BJ_T.t('escritorio.sedes.js.' + chave, params);

  let ultimoPedido = 0;
  let fila = Promise.resolve();
  const guardadas = new Map();

  /** CEP com ou sem hífen: segue o caminho do ViaCEP, como antes. */
  function ehCep(texto) {
    return /^\d{5}-?\d{3}$/.test(String(texto || '').trim());
  }

  /** Só dígitos (e o hífen do CEP): a máscara do CEP vale; com letra, a pessoa está digitando um nome ou endereço. */
  function pareceCep(texto) {
    return /^[\d-]*$/.test(String(texto || ''));
  }

  /**
   * Endereço do pedido. `vista` (oeste, norte, leste, sul) só dá preferência ao que está perto do mapa aberto
   * (bounded=0): o lugar de outra cidade continua aparecendo.
   */
  function montarUrl(texto, limite, vista) {
    const partes = [
      'q=' + encodeURIComponent(texto),
      'format=jsonv2',
      'addressdetails=1',
      'limit=' + limite,
      'countrycodes=br',
      'accept-language=pt-BR',
    ];
    if (vista && vista.every(n => Number.isFinite(n))) {
      partes.push('viewbox=' + vista.map(n => n.toFixed(5)).join(','), 'bounded=0');
    }

    return URL_NOMINATIM + '?' + partes.join('&');
  }

  /** Um pedido por vez e com pelo menos 1,1 s entre eles; a mesma URL devolve a resposta já guardada. */
  function pedirAoNominatim(url) {
    if (guardadas.has(url)) return Promise.resolve(guardadas.get(url));
    const vez = fila.then(async () => {
      const espera = ultimoPedido + INTERVALO_MINIMO_MS - Date.now();
      if (espera > 0) await new Promise(ok => setTimeout(ok, espera));
      ultimoPedido = Date.now();
      const resposta = await fetch(url, { headers: { Accept: 'application/json' }, referrerPolicy: 'strict-origin-when-cross-origin' });
      if (!resposta.ok) throw new Error('http_' + resposta.status);
      const dados = await resposta.json();
      guardadas.set(url, dados);

      return dados;
    });
    fila = vez.catch(() => undefined);

    return vez;
  }

  /** Nome e endereço de cada resultado, para a lista: o nome do lugar e, abaixo, o resto do endereço. */
  function resumir(resultado) {
    const completo = String(resultado.display_name || '');
    const nome = String(resultado.name || '').trim() || completo.split(',')[0].trim();
    const resto = completo.startsWith(nome) ? completo.slice(nome.length).replace(/^[\s,]+/, '') : completo;

    return {
      nome,
      endereco: resto.replace(/,\s*Brasil$/, ''),
      completo,
      lat: parseFloat(resultado.lat),
      lon: parseFloat(resultado.lon),
    };
  }

  /** Busca livre (nome, endereço ou os dois): devolve até 8 lugares já resumidos. */
  async function buscarLugares(texto, vista) {
    const dados = await pedirAoNominatim(montarUrl(texto, MAXIMO_DE_RESULTADOS, vista));

    return (Array.isArray(dados) ? dados : [])
      .map(resumir)
      .filter(l => Number.isFinite(l.lat) && Number.isFinite(l.lon));
  }

  /** O primeiro resultado de uma busca (o caminho do CEP), pela mesma fila. */
  function buscarPrimeiro(texto) {
    return pedirAoNominatim(montarUrl(texto, 1, null));
  }

  /**
   * A lista de escolha, montada por createElement + textContent. `aoEscolher(lugar)` roda no clique ou no Enter.
   * `campo` é o campo de busca: recebe o aria-activedescendant da linha marcada. Devolve o controle do teclado do campo
   * (`teclar(evento)` diz se tratou a tecla) e `fecharDepois()` para a saída do campo: o fechamento espera um instante
   * (o clique numa linha chega antes) e é cancelado se uma lista nova abrir nesse meio tempo (o clique no Buscar tira o
   * foco do campo e a resposta guardada chega logo).
   */
  function criarLista(lista, campo, aoEscolher) {
    let lugares = [];
    let ativo = 0;
    let adiado = null;

    function marcar(indice, rolar) {
      ativo = indice;
      Array.from(lista.children).forEach((li, i) => {
        li.classList.toggle('on', i === ativo);
        li.setAttribute('aria-selected', i === ativo ? 'true' : 'false');
      });
      const atual = lista.children[ativo];
      if (atual) {
        campo.setAttribute('aria-activedescendant', atual.id);
        if (rolar) atual.scrollIntoView({ block: 'nearest' });
      }
    }

    function fechar() {
      clearTimeout(adiado);
      lugares = [];
      lista.replaceChildren();
      lista.hidden = true;
      campo.removeAttribute('aria-activedescendant');
    }

    function fecharDepois() {
      clearTimeout(adiado);
      adiado = setTimeout(fechar, 150);
    }

    function escolher(indice) {
      const lugar = lugares[indice];
      if (!lugar) return;
      fechar();
      aoEscolher(lugar);
    }

    function mostrar(novos) {
      clearTimeout(adiado);
      lugares = novos;
      lista.replaceChildren(...novos.map((lugar, i) => {
        const li = document.createElement('li');
        li.setAttribute('role', 'option');
        li.id = lista.id + '-' + i;
        li.title = lugar.completo;
        const icone = document.createElement('i');
        icone.className = 'bi bi-geo-alt';
        icone.setAttribute('aria-hidden', 'true');
        const textos = document.createElement('span');
        textos.className = 'sbl-textos';
        const nome = document.createElement('b');
        nome.textContent = lugar.nome;
        const endereco = document.createElement('span');
        endereco.className = 'sbl-end';
        endereco.textContent = lugar.endereco;
        textos.append(nome, endereco);
        li.append(icone, textos);
        li.addEventListener('mousedown', e => e.preventDefault());
        li.addEventListener('click', () => escolher(i));
        li.addEventListener('mouseenter', () => marcar(i, false));

        return li;
      }));
      lista.setAttribute('aria-label', t('lista', { n: String(novos.length) }));
      lista.hidden = false;
      marcar(0, true);
    }

    function teclar(e) {
      if (lista.hidden || !lugares.length) return false;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        marcar((ativo + (e.key === 'ArrowDown' ? 1 : lugares.length - 1)) % lugares.length, true);

        return true;
      }
      if (e.key === 'Enter') {
        e.preventDefault();
        escolher(ativo);

        return true;
      }
      if (e.key === 'Escape') {
        e.preventDefault();
        fechar();

        return true;
      }

      return false;
    }

    return { mostrar, fechar, fecharDepois, teclar, aberta: () => !lista.hidden };
  }

  window.SedesBuscaLugar = Object.freeze({ ehCep, pareceCep, montarUrl, resumir, buscarLugares, buscarPrimeiro, criarLista, t });
})();
