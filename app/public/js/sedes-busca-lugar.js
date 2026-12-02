/* Sedes do escritório (templates/tenant/sedes.html.twig): achar o lugar PELO NOME (loja, escritório, fórum), além do
   CEP e do endereço, como nos aplicativos de mapa (pedido M3 do Farlei, 01/12; busca gratuita, sem chave, decisão do
   Samuel). Usa o Nominatim do OpenStreetMap, dentro da política de uso dele
   (https://operations.osmfoundation.org/policies/nominatim/):
   - no máximo 1 pedido por segundo: todo pedido passa por `pedirAoNominatim`, que espera a vez (fila única);
   - o Nominatim nunca é chamado enquanto se digita (a política proíbe autocompletar): só no Buscar ou no Enter;
   - o mesmo texto não é pedido de novo (resposta guardada na memória da página);
   - identificação pelo Referer que o navegador já manda (o navegador não deixa trocar o User-Agent).
   Sugestões enquanto se digita (pedido M10 do Farlei, 02/12; serviço escolhido pelo Samuel): vêm do Photon da komoot
   (https://photon.komoot.io), gratuito, sem chave, com os mesmos dados do OpenStreetMap e feito para buscar enquanto se
   digita. Uso justo: espera de 300 ms depois da última tecla, só a partir de 3 letras, o pedido anterior é cancelado e
   a resposta fica guardada. O Photon é fraco no número da casa e no CEP: por isso o Buscar e o Enter (sem sugestão
   marcada) seguem no Nominatim.
   A lista de resultados segue a lista da busca do mapa do desenho (project/mapa-busca.js, `#bsc ul`/`li`): até 8 linhas,
   setas para cima e para baixo, Enter escolhe, Esc fecha. O nome do lugar vem de terceiros: entra só como texto.
   Textos no catálogo (escritorio.sedes.js.*, entregue pelo catalogo_js do template), lidos na hora de usar. */
(function () {
  'use strict';

  const URL_NOMINATIM = 'https://nominatim.openstreetmap.org/search';
  const INTERVALO_MINIMO_MS = 1100;
  const MAXIMO_DE_RESULTADOS = 8;
  const URL_PHOTON = 'https://photon.komoot.io/api/';
  const ESPERA_AO_DIGITAR_MS = 300;
  const MINIMO_PARA_SUGERIR = 3;
  const MAXIMO_GUARDADAS = 40;
  // Caixa que cobre o Brasil inteiro, ilhas oceânicas incluídas (oeste, sul, leste, norte): o Photon não tem filtro
  // por país, e o que escapa da caixa (Paraguai, Uruguai) sai pelo countrycode da resposta.
  const CAIXA_BRASIL = '-74.1,-33.9,-28.6,5.4';
  // Nome do estado como o Photon devolve, sem acento e em minúsculas (dado de comparação, não texto de tela).
  const UF_DO_ESTADO = Object.freeze({
    'acre': 'AC', 'alagoas': 'AL', 'amapa': 'AP', 'amazonas': 'AM', 'bahia': 'BA', 'ceara': 'CE',
    'distrito federal': 'DF', 'espirito santo': 'ES', 'goias': 'GO', 'maranhao': 'MA', 'mato grosso': 'MT',
    'mato grosso do sul': 'MS', 'minas gerais': 'MG', 'para': 'PA', 'paraiba': 'PB', 'parana': 'PR',
    'pernambuco': 'PE', 'piaui': 'PI', 'rio de janeiro': 'RJ', 'rio grande do norte': 'RN',
    'rio grande do sul': 'RS', 'rondonia': 'RO', 'roraima': 'RR', 'santa catarina': 'SC', 'sao paulo': 'SP',
    'sergipe': 'SE', 'tocantins': 'TO',
  });
  const t = (chave, params) => window.BJ_T.t('escritorio.sedes.js.' + chave, params);

  let ultimoPedido = 0;
  let fila = Promise.resolve();
  const guardadas = new Map();
  const sugestoesGuardadas = new Map();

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
   * Endereço do pedido de sugestões. `centro` ({lat, lon}, o meio do mapa aberto: a sede em edição, a posição do
   * aparelho ou São Paulo) só dá preferência ao que está perto; vai arredondado a 2 casas (cerca de 1 km) para o
   * mesmo texto reaproveitar a resposta guardada depois de um arrasto pequeno do mapa.
   */
  function montarUrlSugestao(texto, centro) {
    const partes = [
      'q=' + encodeURIComponent(texto),
      'limit=' + MAXIMO_DE_RESULTADOS,
      'bbox=' + CAIXA_BRASIL,
    ];
    if (centro && Number.isFinite(centro.lat) && Number.isFinite(centro.lon)) {
      partes.push('lat=' + centro.lat.toFixed(2), 'lon=' + centro.lon.toFixed(2));
    }

    return URL_PHOTON + '?' + partes.join('&');
  }

  /**
   * Uma sugestão do Photon (GeoJSON) no mesmo formato da lista: o nome do lugar (ou a rua, para um endereço) e, abaixo,
   * rua, bairro e cidade/UF. O CEP fica de fora: o Photon erra o CEP com frequência.
   */
  function resumirSugestao(feicao) {
    const p = (feicao && feicao.properties) || {};
    const coordenadas = (feicao && feicao.geometry && feicao.geometry.coordinates) || [];
    const rua = [p.street, p.housenumber].filter(Boolean).join(', ');
    const nome = String(p.name || rua || p.city || p.state || '').trim();
    const chaveDoEstado = String(p.state || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
    const uf = UF_DO_ESTADO[chaveDoEstado] || p.state || '';
    const cidade = p.city || p.county || '';
    const cidadeUf = cidade && uf ? cidade + '/' + uf : (cidade || uf);
    const bairro = p.district || p.locality || '';
    const endereco = [rua, bairro === cidade ? '' : bairro, cidadeUf]
      .filter(parte => parte && parte !== nome)
      .filter((parte, i, todas) => todas.indexOf(parte) === i)
      .join(', ');

    return {
      nome,
      endereco,
      completo: [nome, endereco].filter(Boolean).join(', '),
      lat: parseFloat(coordenadas[1]),
      lon: parseFloat(coordenadas[0]),
    };
  }

  /** Só o que fica no Brasil, com coordenada e sem repetir a mesma linha (o OpenStreetMap tem o prédio e o lote). */
  function lugaresDasSugestoes(dados) {
    const vistos = new Set();

    return ((dados && Array.isArray(dados.features)) ? dados.features : [])
      .filter(f => String((f.properties || {}).countrycode || '').toUpperCase() === 'BR')
      .map(resumirSugestao)
      .filter(l => l.nome && Number.isFinite(l.lat) && Number.isFinite(l.lon))
      .filter(l => {
        if (vistos.has(l.completo)) return false;
        vistos.add(l.completo);

        return true;
      })
      .slice(0, MAXIMO_DE_RESULTADOS);
  }

  /** Um pedido ao Photon, cancelável pelo `sinal`; a resposta fica guardada (as 40 mais recentes). */
  async function pedirAoPhoton(url, sinal) {
    const resposta = await fetch(url, { headers: { Accept: 'application/json' }, referrerPolicy: 'strict-origin-when-cross-origin', signal: sinal });
    if (!resposta.ok) throw new Error('http_' + resposta.status);
    const lugares = lugaresDasSugestoes(await resposta.json());
    sugestoesGuardadas.set(url, lugares);
    if (sugestoesGuardadas.size > MAXIMO_GUARDADAS) sugestoesGuardadas.delete(sugestoesGuardadas.keys().next().value);

    return lugares;
  }

  /**
   * Sugestões enquanto se digita. `digitar(texto, centro)` a cada tecla: espera 300 ms sem tecla nova, cancela o pedido
   * anterior e só entrega a resposta do texto mais recente (a `vez` de cada pedido; resposta de vez antiga é jogada
   * fora, então resultado velho nunca cobre o novo). Texto curto ou só número (CEP) não sugere: chama `aoLimpar`.
   * `cancelar()` para tudo (Buscar, Enter, Esc, saída do campo). Os avisos são do template: `aoMostrar(lugares)`,
   * `aoVazio()`, `aoErro()`, `aoLimpar()` e `aoCarregar(sim)` (o indicador discreto de carregando).
   */
  function criarSugestoes(avisos) {
    let espera = null;
    let controle = null;
    let vez = 0;

    function cancelar() {
      clearTimeout(espera);
      espera = null;
      vez++;
      if (controle) controle.abort();
      controle = null;
      avisos.aoCarregar(false);
    }

    function entregar(lugares) {
      if (lugares.length) avisos.aoMostrar(lugares);
      else avisos.aoVazio();
    }

    function digitar(texto, centro) {
      cancelar();
      const limpo = String(texto || '').trim();
      if (limpo.length < MINIMO_PARA_SUGERIR || pareceCep(limpo)) {
        avisos.aoLimpar();

        return;
      }
      const url = montarUrlSugestao(limpo, centro);
      if (sugestoesGuardadas.has(url)) {
        entregar(sugestoesGuardadas.get(url));

        return;
      }
      const minha = vez;
      espera = setTimeout(async () => {
        espera = null;
        const meuControle = new AbortController();
        controle = meuControle;
        avisos.aoCarregar(true);
        try {
          const lugares = await pedirAoPhoton(url, meuControle.signal);
          if (minha === vez) entregar(lugares);
        } catch (e) {
          if (minha === vez) avisos.aoErro();
        } finally {
          if (minha === vez) {
            controle = null;
            avisos.aoCarregar(false);
          }
        }
      }, ESPERA_AO_DIGITAR_MS);
    }

    return { digitar, cancelar };
  }

  /**
   * A lista de escolha, montada por createElement + textContent. `aoEscolher(lugar)` roda no clique ou no Enter.
   * `campo` é o campo de busca: recebe o aria-activedescendant da linha marcada. Devolve o controle do teclado do campo
   * (`teclar(evento)` diz se tratou a tecla) e `fecharDepois()` para a saída do campo: o fechamento espera um instante
   * (o clique numa linha chega antes) e é cancelado se uma lista nova abrir nesse meio tempo (o clique no Buscar tira o
   * foco do campo e a resposta guardada chega logo).
   * Lista de sugestões (`mostrar(lugares, false)`): nenhuma linha vem marcada, então o Enter sem seta vai para o Buscar
   * (Nominatim, melhor no número da casa); a seta marca uma linha e aí o Enter a escolhe. `desmarcar()` tira a marca
   * quando a pessoa volta a digitar, para o Enter não escolher uma linha do texto anterior.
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
      } else {
        campo.removeAttribute('aria-activedescendant');
      }
    }

    function desmarcar() {
      marcar(-1, false);
    }

    function fechar() {
      clearTimeout(adiado);
      lugares = [];
      lista.replaceChildren();
      lista.hidden = true;
      campo.setAttribute('aria-expanded', 'false');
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

    function mostrar(novos, marcarPrimeiro = true) {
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
        // mousemove, e não mouseenter: a lista nova que aparece sob o mouse parado não ganha linha marcada sozinha
        // (o Enter sem seta tem de ir para o Buscar).
        li.addEventListener('mousemove', () => { if (ativo !== i) marcar(i, false); });

        return li;
      }));
      lista.setAttribute('aria-label', t('lista', { n: String(novos.length) }));
      lista.hidden = false;
      campo.setAttribute('aria-expanded', 'true');
      lista.scrollTop = 0;
      marcar(marcarPrimeiro ? 0 : -1, marcarPrimeiro);
    }

    function teclar(e) {
      if (lista.hidden || !lugares.length) return false;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        const descendo = e.key === 'ArrowDown';
        const proximo = ativo < 0
          ? (descendo ? 0 : lugares.length - 1)
          : (ativo + (descendo ? 1 : lugares.length - 1)) % lugares.length;
        marcar(proximo, true);

        return true;
      }
      if (e.key === 'Enter') {
        if (ativo < 0) return false;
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

    return { mostrar, fechar, fecharDepois, desmarcar, teclar, aberta: () => !lista.hidden };
  }

  window.SedesBuscaLugar = Object.freeze({
    ehCep, pareceCep, montarUrl, resumir, buscarLugares, buscarPrimeiro, criarLista,
    montarUrlSugestao, resumirSugestao, lugaresDasSugestoes, criarSugestoes, t,
  });
})();
