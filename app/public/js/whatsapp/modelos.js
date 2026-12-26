/*
  Modelos de mensagem do WhatsApp (PR 2.5b). Janela "Modelos aprovados" do desenho 22 e a gestão do primário
  (listar, sincronizar, criar, editar, excluir), com os componentes do desenho (.waC .waH .waL .waIn .waSel .waTa
  .waNota .waAviso .waB1 .waB2 .waTag). Marcação em templates/whatsapp/_modelos.html.twig.

  Contrato (fechado com o PR 2.5c):
    window.BJWhatsappModelos.escolher({conversaId: int|null, contato: {nome, telefone}|null})
      -> Promise de {modeloId, nome, idioma, variaveis: string[], previa} ou null (cancelar, Esc, fundo). NUNCA envia.
    window.BlueJusWhatsapp.modelos.abrir({conversaId} | {telefone, nome}) -> o mesmo objeto, pelo escolher.
    window.BJWhatsappModelos.enviar(conversaId, resultado) -> POST do modelo numa conversa existente (usado pela central).
*/
(function () {
  'use strict';

  const raiz = document.querySelector('[data-modelos]');
  if (!raiz) {
    return;
  }
  const D = raiz.dataset;
  const PODE_GERENCIAR = D.podeGerenciar === '1';
  const caixa = raiz.querySelector('[data-wm-caixa]');
  const elTitulo = raiz.querySelector('[data-wm-titulo]');
  const vistaLista = raiz.querySelector('[data-wm-vista="lista"]');
  const vistaOutra = raiz.querySelector('[data-wm-vista="outra"]');
  const elEstado = raiz.querySelector('[data-wm-estado]');
  const elItens = raiz.querySelector('[data-wm-itens]');

  const est = { aberto: false, resolver: null, opcoes: null, modelos: [], podeGerenciar: false, voltarFoco: null };
  const ERRO_REDE = 'Não foi possível falar com o servidor. Verifique a conexão e tente de novo.';

  // ---------- apoio ----------
  function el(tag, cls, texto) {
    const n = document.createElement(tag);
    if (cls) {
      n.className = cls;
    }
    if (texto !== undefined && texto !== null) {
      n.textContent = texto;
    }
    return n;
  }
  function icone(nome) {
    const i = document.createElement('i');
    i.className = 'bi ' + nome;
    return i;
  }
  function botao(cls, iconeNome, texto) {
    const b = el('button', cls);
    b.type = 'button';
    if (iconeNome) {
      b.appendChild(icone(iconeNome));
    }
    b.appendChild(document.createTextNode(texto));
    return b;
  }
  function dica(no, texto) {
    no.setAttribute('data-tip', texto);
    no.title = texto;
    return no;
  }
  function aviso(vermelho, iconeNome, texto) {
    const a = el('div', 'waAviso' + (vermelho ? ' waAvisoRed' : ''));
    a.appendChild(icone(iconeNome));
    a.appendChild(el('span', null, texto));
    return a;
  }
  function limpar(no) {
    while (no.firstChild) {
      no.removeChild(no.firstChild);
    }
  }
  function titulo(texto) {
    elTitulo.textContent = texto;
  }
  function mostrar(vista) {
    vistaLista.hidden = vista !== 'lista';
    vistaOutra.hidden = vista === 'lista';
    caixa.classList.toggle('wmLarga', vista === 'gestao' || vista === 'form');
    caixa.scrollTop = 0;
  }
  function pedir(url, opcoes) {
    return fetch(url, Object.assign({ credentials: 'same-origin', headers: { Accept: 'application/json' } }, opcoes || {}))
      .then(function (r) {
        if (r.status === 204) {
          return { ok: true, status: 204, d: null };
        }
        return r.json().catch(function () { return null; }).then(function (d) {
          return { ok: r.ok && !(d && d.ok === false), status: r.status, d: d };
        });
      });
  }
  function postar(url, corpo) {
    return pedir(url, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify(Object.assign({ _token: D.csrf }, corpo || {}))
    });
  }
  function erroDe(res) {
    return res && res.d && res.d.erro ? res.d.erro : 'Não foi possível concluir. Tente de novo.';
  }
  function urlDe(modelo, id) {
    return modelo.replace('__ID__', encodeURIComponent(String(id)));
  }
  function qtdVariaveis(texto) {
    let n = 0;
    (String(texto).match(/\{\{(\d+)\}\}/g) || []).forEach(function (m) {
      n = Math.max(n, parseInt(m.slice(2, -2), 10) || 0);
    });
    return Math.min(n, 20);
  }
  function preencher(texto, valores) {
    return String(texto).replace(/\{\{(\d+)\}\}/g, function (m, n) {
      const v = valores[parseInt(n, 10) - 1];
      return v ? v : m;
    });
  }

  // ---------- abrir e fechar ----------
  function fechar(valor) {
    if (!est.aberto) {
      return;
    }
    est.aberto = false;
    raiz.hidden = true;
    const r = est.resolver;
    est.resolver = null;
    if (est.voltarFoco && typeof est.voltarFoco.focus === 'function') {
      est.voltarFoco.focus();
    }
    if (r) {
      r(valor === undefined ? null : valor);
    }
  }
  function escolher(opcoes) {
    if (est.aberto) {
      fechar(null);
    }
    est.opcoes = opcoes || {};
    est.voltarFoco = document.activeElement;
    est.aberto = true;
    raiz.hidden = false;
    return new Promise(function (resolve) {
      est.resolver = resolve;
      carregar();
    });
  }

  // ---------- lista ("Modelos aprovados") ----------
  function carregar() {
    titulo('Modelos aprovados');
    mostrar('lista');
    limpar(elItens);
    limpar(elEstado);
    elEstado.appendChild(el('div', 'waNota', 'Carregando os modelos.'));
    return pedir(D.urlLista).then(function (res) {
      if (!est.aberto) {
        return;
      }
      if (!res.ok || !res.d || !Array.isArray(res.d.modelos)) {
        limpar(elEstado);
        elEstado.appendChild(aviso(true, 'bi-exclamation-circle', erroDe(res)));
        return;
      }
      aplicarLista(res.d);
      pintarLista();
    }).catch(function () {
      limpar(elEstado);
      elEstado.appendChild(aviso(true, 'bi-exclamation-circle', ERRO_REDE));
    });
  }
  function aplicarLista(d) {
    est.modelos = d.modelos;
    est.podeGerenciar = PODE_GERENCIAR && d.podeGerenciar === true;
  }
  function pintarLista() {
    titulo('Modelos aprovados');
    mostrar('lista');
    limpar(elEstado);
    limpar(elItens);
    const usaveis = est.modelos.filter(function (m) { return m.podeSerEnviado; });
    if (usaveis.length === 0) {
      elEstado.appendChild(el('div', 'waNota', est.podeGerenciar
        ? 'Nenhum modelo aprovado ainda. Crie um modelo em Gerenciar modelos e espere a aprovação da Meta.'
        : 'Nenhum modelo aprovado ainda. O usuário primário do escritório cria os modelos.'));
    }
    usaveis.forEach(function (m) {
      const b = el('button', 'waB2 wmItem');
      b.type = 'button';
      b.appendChild(el('b', null, m.nome));
      b.appendChild(el('div', 'wmDesc', m.texto));
      b.addEventListener('click', function () { usar(m); });
      elItens.appendChild(b);
    });
    const g = raiz.querySelector('[data-wm-gerenciar]');
    if (g) {
      g.hidden = !est.podeGerenciar;
    }
  }
  function usar(m) {
    if (m.quantidadeDeVariaveis === 0) {
      fechar({ modeloId: m.id, nome: m.nome, idioma: m.idioma, variaveis: [], previa: m.texto });
      return;
    }
    vistaPreencher(m);
  }

  // ---------- valores das variáveis ----------
  function vistaPreencher(m) {
    titulo('Modelos aprovados');
    limpar(vistaOutra);
    mostrar('preencher');
    const ct = est.opcoes && est.opcoes.contato;
    vistaOutra.appendChild(el('div', 'wmSub', ct && (ct.nome || ct.telefone)
      ? 'Modelo ' + m.nome + ' para ' + (ct.nome || ct.telefone) + '. Preencha cada campo para montar a mensagem.'
      : 'Modelo ' + m.nome + '. Preencha cada campo para montar a mensagem.'));
    const campos = [];
    for (let i = 0; i < m.quantidadeDeVariaveis; i++) {
      const w = el('div', 'wmCampo');
      const l = el('label', 'waL', 'Campo ' + (i + 1) + ' (' + '{{' + (i + 1) + '}}' + ')');
      const inp = el('input', 'waIn');
      inp.type = 'text';
      inp.maxLength = 1024;
      inp.id = 'wm-var-' + (i + 1);
      l.setAttribute('for', inp.id);
      inp.placeholder = m.exemplos && m.exemplos[i] ? 'Por exemplo: ' + m.exemplos[i] : '';
      inp.addEventListener('input', atualizar);
      w.appendChild(l);
      w.appendChild(inp);
      vistaOutra.appendChild(w);
      campos.push(inp);
    }
    const prev = el('div', 'wmPrevia');
    prev.appendChild(el('div', 'waSecT', 'Prévia da mensagem'));
    const caixaPrev = el('div', 'wmPreviaCaixa');
    prev.appendChild(caixaPrev);
    vistaOutra.appendChild(prev);
    const rodape = el('div', 'wmRodape');
    const voltar = botao('waB2', null, 'Voltar');
    const ok = botao('waB1', 'bi-check2', 'Usar este modelo');
    rodape.appendChild(voltar);
    rodape.appendChild(ok);
    vistaOutra.appendChild(rodape);
    function valores() {
      return campos.map(function (c) { return c.value.trim(); });
    }
    function atualizar() {
      const v = valores();
      caixaPrev.textContent = preencher(m.texto, v);
      ok.disabled = v.some(function (x) { return x === ''; });
    }
    voltar.addEventListener('click', pintarLista);
    ok.addEventListener('click', function () {
      const v = valores();
      if (v.some(function (x) { return x === ''; })) {
        return;
      }
      fechar({ modeloId: m.id, nome: m.nome, idioma: m.idioma, variaveis: v, previa: preencher(m.texto, v) });
    });
    atualizar();
    if (campos[0]) {
      campos[0].focus();
    }
  }

  // ---------- gestão (só o primário) ----------
  function vistaGestao(mensagem) {
    titulo('Gerenciar modelos');
    limpar(vistaOutra);
    mostrar('gestao');
    const barra = el('div', 'wmBarra');
    const novo = botao('waB1', 'bi-plus-lg', 'Novo modelo');
    const sinc = botao('waB2', 'bi-arrow-repeat', 'Sincronizar com a Meta');
    dica(sinc, 'Traz da Meta a situação atual de cada modelo');
    const nota = el('span', 'waNota', mensagem || '');
    nota.setAttribute('aria-live', 'polite');
    barra.appendChild(novo);
    barra.appendChild(sinc);
    barra.appendChild(nota);
    vistaOutra.appendChild(barra);
    if (est.modelos.length === 0) {
      vistaOutra.appendChild(el('div', 'waNota', 'Nenhum modelo ainda. Crie o primeiro em Novo modelo.'));
    }
    est.modelos.forEach(function (m) {
      vistaOutra.appendChild(linhaDoModelo(m, nota));
    });
    const rodape = el('div', 'wmRodape');
    const voltar = botao('waB2', null, 'Voltar');
    voltar.addEventListener('click', pintarLista);
    rodape.appendChild(voltar);
    vistaOutra.appendChild(rodape);
    novo.addEventListener('click', function () { vistaForm(null); });
    sinc.addEventListener('click', function () {
      sinc.disabled = true;
      nota.textContent = 'Sincronizando com a Meta.';
      postar(D.urlSincronizar, {}).then(function (res) {
        if (res.ok && res.d && Array.isArray(res.d.modelos)) {
          aplicarLista(res.d);
          vistaGestao('Modelos atualizados com a Meta.');
        } else {
          sinc.disabled = false;
          nota.textContent = erroDe(res);
        }
      }).catch(function () {
        sinc.disabled = false;
        nota.textContent = ERRO_REDE;
      });
    });
  }
  function dicaDaEdicao(m) {
    if (!m.editavel) {
      return 'Este modelo tem botões ou outros blocos que só o WhatsApp Manager edita.';
    }
    if (m.categoria === 'AUTHENTICATION') {
      return 'Autenticação é o modelo de código de uso único e se edita no WhatsApp Manager.';
    }
    if (m.situacao === 'PENDING') {
      return 'O modelo está em análise na Meta. Espere a resposta para editar.';
    }
    return 'Este modelo ainda não chegou à Meta. Sincronize os modelos e tente de novo.';
  }
  function linhaDoModelo(m, nota) {
    const linha = el('div', 'wmLinha');
    const topo = el('div', 'wmLinhaTop');
    topo.appendChild(el('b', null, m.nome));
    topo.appendChild(el('span', 'waTag waTag-' + m.situacaoTag, m.situacaoRotulo));
    topo.appendChild(el('span', 'waNota', m.categoriaRotulo + ' · ' + m.idiomaRotulo));
    linha.appendChild(topo);
    linha.appendChild(el('div', 'wmLinhaTexto', m.texto));
    if (m.situacao === 'REJECTED' && m.motivoDaRejeicao) {
      linha.appendChild(aviso(true, 'bi-slash-circle', 'Rejeitado pela Meta: ' + m.motivoDaRejeicao));
    }
    const acoes = el('div', 'wmLinhaAcoes');
    const ed = botao('waB2', 'bi-pencil', 'Editar');
    const ex = botao('waB2 wmPerigo', 'bi-trash', 'Excluir');
    const editavel = m.podeEditar && m.categoria !== 'AUTHENTICATION';
    if (!editavel) {
      ed.disabled = true;
      dica(ed, dicaDaEdicao(m));
    }
    ed.addEventListener('click', function () { vistaForm(m); });
    ex.addEventListener('click', function () {
      // O desenho confirma ações que apagam com o confirm() do navegador.
      if (!window.confirm('Excluir o modelo ' + m.nome + '? Ele também sai da conta do escritório na Meta e não pode mais ser enviado. As mensagens já enviadas continuam na conversa.')) {
        return;
      }
      ex.disabled = true;
      postar(urlDe(D.urlExcluir, m.id), {}).then(function (res) {
        if (res.ok) {
          est.modelos = est.modelos.filter(function (x) { return x.id !== m.id; });
          vistaGestao('Modelo ' + m.nome + ' excluído.');
        } else {
          ex.disabled = false;
          nota.textContent = erroDe(res);
        }
      }).catch(function () {
        ex.disabled = false;
        nota.textContent = ERRO_REDE;
      });
    });
    acoes.appendChild(ed);
    acoes.appendChild(ex);
    linha.appendChild(acoes);
    return linha;
  }

  // ---------- criar e editar ----------
  function campo(rotulo, controle, nota) {
    const w = el('div', 'wmCampo');
    const l = el('label', 'waL', rotulo);
    if (controle.id) {
      l.setAttribute('for', controle.id);
    }
    w.appendChild(l);
    w.appendChild(controle);
    if (nota) {
      w.appendChild(el('div', 'waNota', nota));
    }
    return w;
  }
  function opcao(valor, texto) {
    const o = el('option', null, texto);
    o.value = valor;
    return o;
  }
  function vistaForm(m) {
    const edicao = m !== null;
    titulo(edicao ? 'Editar modelo' : 'Novo modelo');
    limpar(vistaOutra);
    mostrar('form');
    vistaOutra.appendChild(aviso(false, 'bi-info-circle', 'A Meta analisa o modelo antes de liberar o envio. Enquanto estiver em análise, ele não pode ser usado nem editado.'));
    const erro = el('div');
    erro.setAttribute('role', 'alert');
    vistaOutra.appendChild(erro);

    const nome = el('input', 'waIn');
    nome.type = 'text';
    nome.id = 'wm-nome';
    nome.maxLength = 512;
    nome.placeholder = 'aviso_de_audiencia';
    nome.value = edicao ? m.nome : '';
    nome.disabled = edicao;
    vistaOutra.appendChild(campo('Nome do modelo', nome, 'Só letras minúsculas sem acento, números e sublinhado (_). Depois de criado, o nome não muda.'));

    const idioma = el('select', 'waSel');
    idioma.id = 'wm-idioma';
    idioma.appendChild(opcao('pt_BR', 'Português (Brasil)'));
    idioma.appendChild(opcao('en_US', 'Inglês (EUA)'));
    idioma.appendChild(opcao('es', 'Espanhol'));
    if (edicao) {
      if (!Array.prototype.some.call(idioma.options, function (o) { return o.value === m.idioma; })) {
        idioma.appendChild(opcao(m.idioma, m.idiomaRotulo));
      }
      idioma.value = m.idioma;
      idioma.disabled = true;
    }
    vistaOutra.appendChild(campo('Idioma', idioma));

    const cat = el('select', 'waSel');
    cat.id = 'wm-categoria';
    cat.appendChild(opcao('UTILITY', 'Utilidade'));
    cat.appendChild(opcao('MARKETING', 'Marketing'));
    if (edicao) {
      cat.value = m.categoria;
    }
    vistaOutra.appendChild(campo('Categoria', cat, 'Autenticação é o modelo de código de uso único e se cria no WhatsApp Manager.'));

    const texto = el('textarea', 'waTa');
    texto.id = 'wm-texto';
    texto.maxLength = 1024;
    texto.rows = 4;
    texto.value = edicao ? m.texto : '';
    vistaOutra.appendChild(campo('Texto do modelo', texto, 'Use {{1}}, {{2}} e assim por diante para as partes que mudam a cada envio, em ordem e sem pular. O texto não pode começar nem terminar com uma variável. Máximo de 1024 caracteres.'));

    const blocoEx = el('div');
    vistaOutra.appendChild(blocoEx);
    const exemplos = (edicao && Array.isArray(m.exemplos)) ? m.exemplos.slice() : [];
    function pintarExemplos() {
      blocoEx.querySelectorAll('input').forEach(function (inp) {
        exemplos[parseInt(inp.dataset.i, 10)] = inp.value;
      });
      limpar(blocoEx);
      const n = qtdVariaveis(texto.value);
      for (let i = 0; i < n; i++) {
        const inp = el('input', 'waIn');
        inp.type = 'text';
        inp.id = 'wm-ex-' + (i + 1);
        inp.maxLength = 200;
        inp.dataset.i = String(i);
        inp.value = exemplos[i] || '';
        inp.addEventListener('input', pintarPrevia);
        blocoEx.appendChild(campo('Exemplo para {{' + (i + 1) + '}}', inp, i === 0 ? 'A Meta usa os exemplos para avaliar o modelo. De 1 a 200 caracteres cada um.' : ''));
      }
      pintarPrevia();
    }
    const prev = el('div', 'wmPrevia');
    prev.appendChild(el('div', 'waSecT', 'Prévia da mensagem'));
    const caixaPrev = el('div', 'wmPreviaCaixa');
    prev.appendChild(caixaPrev);
    vistaOutra.appendChild(prev);
    function valoresEx() {
      return Array.prototype.map.call(blocoEx.querySelectorAll('input'), function (i) { return i.value.trim(); });
    }
    function pintarPrevia() {
      caixaPrev.textContent = texto.value.trim() === '' ? 'O texto do modelo aparece aqui.' : preencher(texto.value, valoresEx());
    }
    texto.addEventListener('input', pintarExemplos);

    const rodape = el('div', 'wmRodape');
    const cancelar = botao('waB2', null, 'Cancelar');
    const salvar = botao('waB1', 'bi-send', edicao ? 'Salvar e enviar para a Meta' : 'Enviar para a Meta');
    rodape.appendChild(cancelar);
    rodape.appendChild(salvar);
    vistaOutra.appendChild(rodape);
    cancelar.addEventListener('click', function () { vistaGestao(''); });
    salvar.addEventListener('click', function () {
      salvar.disabled = true;
      limpar(erro);
      const corpo = {
        nome: nome.value.trim(),
        idioma: idioma.value,
        categoria: cat.value,
        texto: texto.value,
        exemplos: valoresEx()
      };
      postar(edicao ? urlDe(D.urlEditar, m.id) : D.urlCriar, corpo).then(function (res) {
        if (res.ok && res.d && res.d.id) {
          const i = est.modelos.findIndex(function (x) { return x.id === res.d.id; });
          if (i >= 0) {
            est.modelos[i] = res.d;
          } else {
            est.modelos.push(res.d);
          }
          vistaGestao(edicao ? 'Modelo ' + res.d.nome + ' enviado de novo para a Meta.' : 'Modelo ' + res.d.nome + ' enviado para a Meta. Ele fica em análise até a resposta.');
        } else {
          salvar.disabled = false;
          erro.appendChild(aviso(true, 'bi-exclamation-circle', erroDe(res)));
        }
      }).catch(function () {
        salvar.disabled = false;
        erro.appendChild(aviso(true, 'bi-exclamation-circle', ERRO_REDE));
      });
    });
    pintarExemplos();
    if (edicao) {
      texto.focus();
    } else {
      nome.focus();
    }
  }

  // ---------- eventos ----------
  raiz.addEventListener('click', function (e) {
    if (e.target === raiz) {
      fechar(null);
    }
  });
  raiz.querySelector('[data-wm-fechar]').addEventListener('click', function () { fechar(null); });
  const g = raiz.querySelector('[data-wm-gerenciar]');
  if (g) {
    g.addEventListener('click', function () {
      if (est.podeGerenciar) {
        vistaGestao('');
      }
    });
  }
  // Na captura, antes do Esc da central: com a janela aberta, o Esc só fecha a janela (não limpa a busca por trás).
  document.addEventListener('keydown', function (e) {
    if (est.aberto && e.key === 'Escape') {
      e.preventDefault();
      e.stopImmediatePropagation();
      fechar(null);
    }
  }, true);

  // ---------- envio numa conversa existente (a central chama depois do escolher) ----------
  function enviar(conversaId, r) {
    return postar(urlDe(D.urlEnviar, conversaId), { modeloId: r.modeloId, variaveis: r.variaveis || [] }).then(function (res) {
      return { ok: res.ok && !!(res.d && res.d.ok), mensagem: res.d && res.d.mensagem ? res.d.mensagem : null, erro: res.ok ? '' : erroDe(res) };
    }).catch(function () {
      return { ok: false, mensagem: null, erro: ERRO_REDE };
    });
  }

  window.BJWhatsappModelos = { escolher: escolher, enviar: enviar };
  window.BlueJusWhatsapp = window.BlueJusWhatsapp || {};
  window.BlueJusWhatsapp.modelos = {
    abrir: function (alvo) {
      const a = alvo || {};
      if (a.conversaId !== undefined && a.conversaId !== null) {
        return escolher({ conversaId: a.conversaId, contato: null });
      }
      return escolher({ conversaId: null, contato: { nome: a.nome || '', telefone: a.telefone || '' } });
    }
  };
})();
