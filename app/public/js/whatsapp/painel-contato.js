// Painel "Dados do contato" da central do WhatsApp (PR 2.4b). Desenho 22 - WhatsApp - VS 17.12.26.dc.html, L432-485
// (inventário, seção 10; F76 a F88): dados do contato, editar nome e telefone, foto, pasta, observações, mídia, e as
// janelas "Vincular a uma pasta" (L686-697) e do arquivo (L589-609). Os botões do cabeçalho ("Nomear contato", pasta,
// três pontinhos) vêm de _painel_contato_topo.html.twig. A conversa aberta chega pelo evento `whatsapp:conversa` que o
// central.js dispara. Para o 2.4a (botão direito da mensagem): window.BJWhatsappPainel.registrarNaPasta(mensagemId).
(function () {
  'use strict';

  const raiz = document.querySelector('[data-whatsapp-central]');
  const painel = raiz ? raiz.querySelector('[data-painel-contato]') : null;
  if (!raiz || !painel) {
    return;
  }
  const CSRF = raiz.dataset.csrf;
  const U = painel.dataset;
  const $ = function (sel) { return painel.querySelector(sel); };
  const topo = raiz.querySelector('[data-chat-topo]');
  const btNome = topo ? topo.querySelector('.waChatBtn') : null;
  const btNomear = raiz.querySelector('[data-painel-nomear]');
  const btPastaTopo = raiz.querySelector('[data-painel-pasta-abrir]');
  const btKebab = raiz.querySelector('[data-painel-kebab]');
  const chat = raiz.querySelector('.waChat');

  const estado = { aberto: false, convId: null, conv: null, dados: null, seq: 0 };
  let menu = null;
  let janela = null;

  // ---------- helpers ----------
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
  function icone(nome, estilo) {
    const i = el('i', 'bi ' + nome);
    if (estilo) {
      i.setAttribute('style', estilo);
    }
    return i;
  }
  function dica(no, texto) {
    no.setAttribute('data-tip', texto);
    no.title = texto;
    return no;
  }
  function urlDe(modelo, id) {
    return modelo.replace('__ID__', encodeURIComponent(String(id)));
  }
  function resposta(r) {
    return r.json().catch(function () { return null; }).then(function (d) { return { ok: r.ok, d: d }; });
  }
  function pedir(url) {
    return fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(resposta);
  }
  function postar(url, corpo) {
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
      body: JSON.stringify(corpo || {})
    }).then(resposta);
  }
  function erroDe(res) {
    return (res && res.d && res.d.erro) || 'Não foi possível concluir. Tente de novo.';
  }
  function mostrarErro(sel, texto) {
    const n = $(sel);
    n.textContent = texto || '';
    n.hidden = !texto;
  }
  // Tipos de arquivo do desenho (`tipoArq`, L838): ícone, cor e nome do tipo.
  function tipoArq(nome, mime) {
    const e = String(nome || '').toLowerCase().split('.').pop();
    const doc = function (ic, cor, t) { return [ic, cor, t]; };
    const M = {
      pdf: doc('bi-file-earmark-pdf', '#b3261e', 'Documento PDF'), doc: doc('bi-file-earmark-word', '#1b5fb4', 'Documento do Word'),
      docx: doc('bi-file-earmark-word', '#1b5fb4', 'Documento do Word'), xls: doc('bi-file-earmark-excel', '#1e7b45', 'Planilha do Excel'),
      xlsx: doc('bi-file-earmark-excel', '#1e7b45', 'Planilha do Excel'), csv: doc('bi-file-earmark-spreadsheet', '#1e7b45', 'Planilha CSV'),
      ppt: doc('bi-file-earmark-slides', '#c2410c', 'Apresentação'), pptx: doc('bi-file-earmark-slides', '#c2410c', 'Apresentação'),
      jpg: doc('bi-file-earmark-image', '#6a3f9c', 'Imagem'), jpeg: doc('bi-file-earmark-image', '#6a3f9c', 'Imagem'),
      png: doc('bi-file-earmark-image', '#6a3f9c', 'Imagem'), webp: doc('bi-file-earmark-image', '#6a3f9c', 'Imagem'),
      mp4: doc('bi-file-earmark-play', '#6a3f9c', 'Vídeo'), mov: doc('bi-file-earmark-play', '#6a3f9c', 'Vídeo'),
      mp3: doc('bi-file-earmark-music', '#6a3f9c', 'Áudio'), ogg: doc('bi-file-earmark-music', '#6a3f9c', 'Áudio'),
      zip: doc('bi-file-earmark-zip', '#7a5200', 'Arquivo compactado'), rar: doc('bi-file-earmark-zip', '#7a5200', 'Arquivo compactado'),
      txt: doc('bi-file-earmark-text', '#34505f', 'Texto')
    };
    if (M[e]) {
      return M[e];
    }
    const m = String(mime || '');
    if (m.indexOf('image/') === 0) {
      return M.jpg;
    }
    if (m.indexOf('video/') === 0) {
      return M.mp4;
    }
    if (m.indexOf('audio/') === 0) {
      return M.mp3;
    }
    return ['bi-file-earmark', '#34505f', 'Arquivo'];
  }

  // ---------- abrir, fechar, carregar ----------
  function carregar() {
    if (estado.convId === null) {
      return Promise.resolve();
    }
    const eu = ++estado.seq;
    const id = estado.convId;
    return pedir(urlDe(U.urlPainel, id)).then(function (res) {
      if (eu === estado.seq && estado.convId === id && res.ok && res.d) {
        pintar(res.d);
      }
    }).catch(function () { /* mantém o painel como está */ });
  }
  function abrir(comEdicao) {
    if (estado.convId === null) {
      return;
    }
    estado.aberto = true;
    painel.hidden = false;
    carregar().then(function () {
      if (comEdicao) {
        abrirEdicao();
      }
    });
  }
  function fechar() {
    estado.aberto = false;
    painel.hidden = true;
    fecharEdicao();
  }
  function alternar() {
    if (estado.aberto) {
      fechar();
    } else {
      abrir(false);
    }
  }

  // ---------- pintar ----------
  function pintar(d) {
    estado.dados = d;
    const c = d.contato;
    const av = $('[data-painel-avatar]');
    const novo = c.foto ? el('img', 'waAv') : el('div', 'waAv', c.iniciais || '');
    if (c.foto) {
      novo.src = c.foto;
      novo.alt = '';
      novo.setAttribute('style', 'width:72px; height:72px; margin:0 auto 8px; display:block;');
    } else {
      novo.setAttribute('style', 'background:' + (c.cor || '#0a6fa0') + '; width:72px; height:72px; font-size:24px; margin:0 auto 8px;');
    }
    av.replaceChildren(novo);
    $('[data-painel-foto-txt]').textContent = c.foto ? 'Trocar foto' : 'Adicionar foto';
    $('[data-painel-nome-txt]').textContent = c.nome || '';
    $('[data-painel-tel-txt]').textContent = c.telefone || '';
    $('[data-painel-desde]').textContent = 'Primeiro contato em ' + c.desde;
    const prot = $('[data-painel-protocolo]');
    prot.textContent = c.protocolo ? 'Protocolo ' + c.protocolo : '';
    prot.hidden = !c.protocolo;
    const obs = $('[data-painel-obs]');
    if (document.activeElement !== obs) {
      obs.value = c.observacoes || '';
    }
    obs.disabled = !d.podeMudar;
    $('[data-painel-editar]').hidden = !d.podeMudar;
    $('[data-painel-foto]').disabled = !d.podeMudar;
    pintarPasta(d);
    pintarArquivos(d.arquivos);
  }
  function pintarPasta(d) {
    const p = d.pasta;
    const link = $('[data-painel-pasta-link]');
    const txt = $('[data-painel-pasta-txt]');
    $('[data-painel-pasta-tem]').hidden = !p;
    $('[data-painel-pasta-nao]').hidden = !!p || !d.podePasta || !d.podeMudar;
    link.hidden = !(p && p.url);
    txt.hidden = !(p && !p.url);
    if (p && p.url) {
      link.href = p.url;
      link.textContent = p.texto;
      dica(link, 'Abrir a pasta');
    } else {
      txt.textContent = p ? p.texto : '';
    }
    $('[data-painel-secao-pasta]').hidden = !p && (!d.podePasta || !d.podeMudar);
    $('[data-painel-acoes]').hidden = !d.podePasta || !d.podeMudar;
    if (btPastaTopo) {
      btPastaTopo.hidden = !d.podePasta || !d.podeMudar;
    }
  }
  function pintarArquivos(a) {
    const grade = $('[data-painel-arq]');
    $('[data-painel-arq-n]').textContent = String(a.total || 0);
    $('[data-painel-arq-vazio]').hidden = a.itens.length > 0;
    grade.replaceChildren.apply(grade, a.itens.map(peca));
  }
  function peca(f) {
    const TA = tipoArq(f.nome, f.mime);
    const ext = String(f.nome || '').toLowerCase().split('.').pop().toUpperCase().slice(0, 4);
    const ehImg = /^image\//.test(String(f.mime || ''));
    const b = dica(el('button', 'waMidTile'), TA[2] + ' · clique para abrir');
    b.type = 'button';
    const thumb = el('span', 'waMidThumb' + (ehImg ? '' : ' waMidDoc'));
    if (ehImg) {
      const img = el('img');
      img.src = f.url;
      img.alt = '';
      img.loading = 'lazy';
      thumb.appendChild(img);
    } else {
      thumb.appendChild(icone(TA[0], 'color:' + TA[1] + ';'));
      const selo = el('span', 'waMidBadge', ext);
      selo.style.background = TA[1];
      thumb.appendChild(selo);
    }
    b.appendChild(thumb);
    b.appendChild(el('span', 'waMidN', f.nome));
    b.addEventListener('click', function () { janelaArquivo(f); });
    return b;
  }

  // ---------- edição (F77) ----------
  function abrirEdicao() {
    const d = estado.dados;
    if (!d || !d.podeMudar) {
      return;
    }
    $('[data-painel-nome]').value = d.contato.nomeDado || '';
    $('[data-painel-tel]').value = d.contato.telefone || '';
    mostrarErro('[data-painel-erro-edicao]', '');
    $('[data-painel-edicao]').hidden = false;
    $('[data-painel-nome]').focus();
  }
  function fecharEdicao() {
    $('[data-painel-edicao]').hidden = true;
  }
  // Trocar o telefone muda para onde vão as próximas mensagens: pede confirmação antes (confirm, como no desenho 22).
  function confirmaTrocaDeTelefone() {
    const d = estado.dados;
    const digitos = function (t) { return String(t || '').replace(/\D/g, ''); };
    const novo = $('[data-painel-tel]').value;
    if (!d || digitos(novo) === digitos(d.contato.telefone)) {
      return true;
    }
    return confirm('Trocar o telefone do contato para ' + novo.trim() + '?\n\nAs próximas mensagens desta conversa vão para o número novo. A troca fica registrada na conversa e na auditoria do WhatsApp.');
  }
  function salvarEdicao() {
    if (!confirmaTrocaDeTelefone()) {
      return;
    }
    const id = estado.convId;
    const bt = $('[data-painel-salvar]');
    bt.disabled = true;
    postar(urlDe(U.urlEditar, id), { nome: $('[data-painel-nome]').value, telefone: $('[data-painel-tel]').value }).then(function (res) {
      bt.disabled = false;
      if (res.ok && res.d && res.d.painel) {
        fecharEdicao();
        aplicarMudanca(res.d.painel);
      } else {
        mostrarErro('[data-painel-erro-edicao]', erroDe(res));
      }
    }).catch(function () {
      bt.disabled = false;
      mostrarErro('[data-painel-erro-edicao]', erroDe(null));
    });
  }
  // Depois de uma escrita: o painel novo e a central recarrega a lista e a conversa no ciclo dela.
  function aplicarMudanca(dados) {
    if (estado.convId === dados.conversaId) {
      pintar(dados);
    }
    raiz.dispatchEvent(new CustomEvent('whatsapp:recarregar'));
  }

  // ---------- foto (F78): recorte quadrado central, 96 x 96, JPEG .72, como no desenho (`lerFoto`) ----------
  function recortar(arquivo) {
    return new Promise(function (ok, falha) {
      const url = URL.createObjectURL(arquivo);
      const img = new Image();
      img.onload = function () {
        const lado = Math.min(img.naturalWidth, img.naturalHeight);
        const tela = document.createElement('canvas');
        tela.width = 96;
        tela.height = 96;
        tela.getContext('2d').drawImage(img, (img.naturalWidth - lado) / 2, (img.naturalHeight - lado) / 2, lado, lado, 0, 0, 96, 96);
        URL.revokeObjectURL(url);
        tela.toBlob(function (b) { return b ? ok(b) : falha(new Error('foto')); }, 'image/jpeg', 0.72);
      };
      img.onerror = function () {
        URL.revokeObjectURL(url);
        falha(new Error('foto'));
      };
      img.src = url;
    });
  }
  function enviarFoto(arquivo) {
    const id = estado.convId;
    mostrarErro('[data-painel-erro-foto]', '');
    recortar(arquivo).then(function (blob) {
      const corpo = new FormData();
      corpo.append('foto', blob, 'foto.jpg');
      return fetch(urlDe(U.urlFoto, id), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-Token': CSRF }, body: corpo }).then(resposta);
    }).then(function (res) {
      if (res.ok && res.d && res.d.painel) {
        aplicarMudanca(res.d.painel);
      } else {
        mostrarErro('[data-painel-erro-foto]', erroDe(res));
      }
    }).catch(function () {
      mostrarErro('[data-painel-erro-foto]', 'Escolha uma imagem JPG, PNG ou WEBP.');
    });
  }

  // ---------- observações (F83): grava ao sair do campo ----------
  function salvarObservacoes() {
    const d = estado.dados;
    const obs = $('[data-painel-obs]');
    if (!d || !d.podeMudar || obs.value === (d.contato.observacoes || '')) {
      return;
    }
    postar(urlDe(U.urlObservacoes, estado.convId), { observacoes: obs.value }).then(function (res) {
      if (res.ok && res.d && res.d.painel) {
        mostrarErro('[data-painel-erro-obs]', '');
        aplicarMudanca(res.d.painel);
      } else {
        mostrarErro('[data-painel-erro-obs]', erroDe(res));
      }
    }).catch(function () { mostrarErro('[data-painel-erro-obs]', erroDe(null)); });
  }

  // ---------- janelas do desenho ----------
  function fecharJanela() {
    if (janela) {
      janela.remove();
      janela = null;
    }
  }
  function moldura(cabecalho) {
    fecharJanela();
    const fundo = el('div', 'waJanela');
    fundo.addEventListener('click', function (e) {
      if (e.target === fundo) {
        fecharJanela();
      }
    });
    const caixa = el('div', 'waC');
    caixa.setAttribute('role', 'dialog');
    caixa.setAttribute('aria-modal', 'true');
    caixa.appendChild(cabecalho);
    fundo.appendChild(caixa);
    raiz.appendChild(fundo);
    janela = fundo;
    return caixa;
  }
  // "Vincular a uma pasta" (F88, L686-697). A busca é a do sistema: a lista fixa do protótipo vira o resultado.
  function janelaPasta() {
    const d = estado.dados;
    if (estado.convId === null || (d && (!d.podePasta || !d.podeMudar))) {
      return;
    }
    const cab = el('div', 'waH');
    cab.appendChild(icone('bi-folder-plus'));
    cab.appendChild(document.createTextNode('Vincular a uma pasta'));
    const caixa = moldura(cab);
    caixa.setAttribute('style', 'width:min(520px, 100%); max-height:86vh; overflow:auto;');
    caixa.setAttribute('aria-label', 'Vincular a uma pasta');
    const corpo = el('div');
    corpo.setAttribute('style', 'padding:14px 16px;');
    const sub = el('div', null, 'Buscar entre as pastas do escritório. O vínculo deixa a conversa visível no histórico da pasta.');
    sub.setAttribute('style', 'font-size:13px; color:#5b7383; margin-bottom:10px;');
    const busca = el('input', 'waIn');
    busca.placeholder = 'Número, cliente ou ação';
    busca.setAttribute('aria-label', 'Buscar pasta');
    busca.style.marginBottom = '10px';
    const lista = el('div');
    const erro = el('div', 'waNota waPainelErro');
    erro.hidden = true;
    const rodape = el('div');
    rodape.setAttribute('style', 'display:flex; justify-content:flex-end; margin-top:6px;');
    const fechar = el('button', 'waB2', 'Fechar');
    fechar.type = 'button';
    fechar.addEventListener('click', fecharJanela);
    rodape.appendChild(fechar);
    [sub, busca, lista, erro, rodape].forEach(function (n) { corpo.appendChild(n); });
    caixa.appendChild(corpo);
    let timer = null;
    busca.addEventListener('input', function () {
      clearTimeout(timer);
      timer = setTimeout(function () { buscarPastas(busca.value, lista, erro); }, 300);
    });
    buscarPastas('', lista, erro);
    busca.focus();
  }
  function buscarPastas(termo, lista, erro) {
    pedir(U.urlPastas + '?q=' + encodeURIComponent(termo)).then(function (res) {
      const pastas = res.ok && res.d && Array.isArray(res.d.pastas) ? res.d.pastas : [];
      lista.replaceChildren.apply(lista, pastas.map(function (p) { return opcaoPasta(p, erro); }));
      if (!pastas.length) {
        const vazio = el('div', null, 'Nenhuma pasta encontrada.');
        vazio.setAttribute('style', 'font-size:12.5px; color:#5b7383; margin-bottom:7px;');
        lista.appendChild(vazio);
      }
    }).catch(function () { /* a próxima digitação tenta de novo */ });
  }
  function opcaoPasta(p, erro) {
    const b = el('button', 'waB2');
    b.type = 'button';
    b.setAttribute('style', 'width:100%; height:auto; padding:9px 11px; text-align:left; margin-bottom:7px; display:block;');
    b.appendChild(el('b', null, p.titulo));
    const det = el('div', null, p.detalhe || '');
    det.setAttribute('style', 'font-size:12px; color:#5b7383;');
    b.appendChild(det);
    b.addEventListener('click', function () {
      b.disabled = true;
      postar(urlDe(U.urlVincular, estado.convId), { pastaId: p.id }).then(function (res) {
        b.disabled = false;
        if (res.ok && res.d && res.d.painel) {
          fecharJanela();
          aplicarMudanca(res.d.painel);
        } else {
          erro.textContent = erroDe(res);
          erro.hidden = false;
        }
      }).catch(function () { b.disabled = false; });
    });
    return b;
  }
  // Janela do arquivo (F86, L589-609): ficha, Baixar, Copiar nome e Guardar na pasta.
  function janelaArquivo(f) {
    const d = estado.dados;
    const TA = tipoArq(f.nome, f.mime);
    const cab = el('div', 'waH');
    cab.appendChild(icone(TA[0]));
    const titulo = el('span', null, f.nome);
    titulo.style.flex = '1';
    cab.appendChild(titulo);
    const x = el('button', 'waIc');
    x.type = 'button';
    x.style.color = '#fff';
    x.setAttribute('aria-label', 'Fechar');
    dica(x, 'Fechar');
    x.appendChild(icone('bi-x-lg'));
    x.addEventListener('click', fecharJanela);
    cab.appendChild(x);
    const caixa = moldura(cab);
    caixa.setAttribute('style', 'width:min(520px, 100%); overflow:hidden;');
    caixa.setAttribute('aria-label', f.nome);
    caixa.appendChild(fichaDoArquivo(f, d, TA));
    caixa.appendChild(botoesDoArquivo(f, d));
  }
  function fichaDoArquivo(f, d, TA) {
    const ficha = el('div');
    ficha.setAttribute('style', 'padding:16px; display:flex; gap:16px; align-items:center; border-bottom:1px solid #eef3f6;');
    const capa = el('div');
    capa.setAttribute('style', 'width:84px; height:96px; border:1px solid #d3dde4; border-radius:4px; display:flex; align-items:center; justify-content:center; background:#f8fbfd; flex:0 0 auto;');
    capa.appendChild(icone(TA[0], 'font-size:40px; color:' + TA[1] + ';'));
    const info = el('div');
    info.setAttribute('style', 'flex:1; min-width:0; font-size:13px; line-height:1.7;');
    const tipo = el('div');
    tipo.appendChild(el('b', null, TA[2]));
    info.appendChild(tipo);
    const quando = f.quando ? new Date(f.quando).toLocaleString('pt-BR') : '';
    ['Enviado por ' + f.quem, quando, d && d.pasta ? 'Pasta ' + d.pasta.texto : 'Conversa sem pasta vinculada'].forEach(function (t) {
      const linha = el('div', null, t);
      linha.style.color = '#5b7383';
      info.appendChild(linha);
    });
    ficha.appendChild(capa);
    ficha.appendChild(info);
    return ficha;
  }
  function botoesDoArquivo(f, d) {
    const barra = el('div');
    barra.setAttribute('style', 'padding:12px 16px; display:flex; gap:7px; flex-wrap:wrap;');
    const baixar = el('a', 'waB1');
    baixar.href = f.url;
    baixar.setAttribute('download', f.nome);
    baixar.setAttribute('style', 'height:34px; font-size:13px; text-decoration:none;');
    baixar.appendChild(icone('bi-download'));
    baixar.appendChild(document.createTextNode('Baixar'));
    const copiar = el('button', 'waB2');
    copiar.type = 'button';
    copiar.appendChild(icone('bi-clipboard'));
    copiar.appendChild(document.createTextNode('Copiar nome'));
    copiar.addEventListener('click', function () {
      try { navigator.clipboard.writeText(f.nome); } catch (e) { /* sem área de transferência */ }
      fecharJanela();
    });
    barra.appendChild(baixar);
    barra.appendChild(copiar);
    if (d && d.podePasta && d.podeMudar) {
      barra.appendChild(botaoGuardar(f, d));
    }
    // Gancho do 2.4a: o "Apagar" do arquivo (F86) vem de lá, quando a tela tem o módulo das mensagens.
    const apagar = window.BJWhatsappMensagens && window.BJWhatsappMensagens.botaoApagarArquivo
      ? window.BJWhatsappMensagens.botaoApagarArquivo(f, fecharJanela) : null;
    if (apagar) {
      barra.appendChild(apagar);
    }
    const nota = el('div', 'waLin waNota');
    nota.setAttribute('style', 'background:#f8fbfd; font-size:12px; color:#5b7383;');
    nota.hidden = true;
    const caixa = el('div');
    caixa.appendChild(barra);
    caixa.appendChild(nota);
    return caixa;
  }
  function botaoGuardar(f, d) {
    const b = el('button', 'waB2');
    b.type = 'button';
    b.appendChild(icone('bi-folder-plus'));
    b.appendChild(document.createTextNode('Guardar na pasta'));
    b.addEventListener('click', function () {
      if (!d.pasta) {
        janelaPasta();
        return;
      }
      b.disabled = true;
      postar(urlDe(U.urlGuardar, estado.convId), { anexoId: f.id }).then(function (res) {
        const nota = janela ? janela.querySelector('.waLin') : null;
        if (res.ok && res.d && res.d.painel) {
          fecharJanela();
          aplicarMudanca(res.d.painel);
        } else if (nota) {
          b.disabled = false;
          nota.textContent = erroDe(res);
          nota.hidden = false;
        }
      }).catch(function () { b.disabled = false; });
    });
    return b;
  }

  // ---------- menu dos três pontinhos (5.15, 5.16): "Dados do contato" neste PR ----------
  function fecharMenu() {
    if (menu) {
      menu.captura.remove();
      menu.menu.remove();
      menu = null;
    }
    if (btKebab) {
      btKebab.setAttribute('aria-expanded', 'false');
    }
  }
  function abrirMenu() {
    if (menu) {
      fecharMenu();
      return;
    }
    const captura = el('div', 'waCapt');
    captura.addEventListener('click', fecharMenu);
    const m = el('div', 'waMenu');
    m.setAttribute('role', 'menu');
    m.setAttribute('data-menu-keb', '');
    const item = el('button', 'waMenuIt');
    item.type = 'button';
    item.setAttribute('role', 'menuitem');
    item.appendChild(icone('bi-person-vcard'));
    item.appendChild(document.createTextNode('Dados do contato'));
    item.addEventListener('click', function () {
      fecharMenu();
      abrir(false);
    });
    m.appendChild(item);
    chat.appendChild(captura);
    chat.appendChild(m);
    menu = { captura: captura, menu: m };
    btKebab.setAttribute('aria-expanded', 'true');
  }

  // ---------- ligações ----------
  raiz.addEventListener('whatsapp:conversa', function (e) {
    const c = e.detail || {};
    if (btNomear) {
      btNomear.hidden = !c.semNome;
    }
    if (estado.convId !== c.id) {
      estado.convId = c.id;
      estado.dados = null;
      fecharMenu();
      fecharJanela();
      fecharEdicao();
      if (estado.aberto) {
        carregar();
      }
    }
    estado.conv = c;
  });
  if (btNome) {
    dica(btNome, 'Dados do contato');
    btNome.addEventListener('click', alternar);
  }
  if (btNomear) {
    btNomear.addEventListener('click', function () { abrir(true); });
  }
  if (btPastaTopo) {
    btPastaTopo.addEventListener('click', janelaPasta);
  }
  if (btKebab) {
    btKebab.addEventListener('click', abrirMenu);
  }
  $('[data-painel-fechar]').addEventListener('click', fechar);
  $('[data-painel-editar]').addEventListener('click', abrirEdicao);
  $('[data-painel-salvar]').addEventListener('click', salvarEdicao);
  $('[data-painel-cancelar]').addEventListener('click', fecharEdicao);
  $('[data-painel-pasta-nao]').addEventListener('click', janelaPasta);
  $('[data-painel-acao-pasta]').addEventListener('click', janelaPasta);
  $('[data-painel-obs]').addEventListener('change', salvarObservacoes);
  $('[data-painel-foto]').addEventListener('change', function (e) {
    const arquivo = e.target.files && e.target.files[0];
    e.target.value = '';
    if (arquivo) {
      enviarFoto(arquivo);
    }
  });
  ['[data-painel-nome]', '[data-painel-tel]'].forEach(function (sel) {
    $(sel).addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        salvarEdicao();
      }
    });
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && janela) {
      fecharJanela();
    }
  });

  // Para o 2.4a: o item "Registrar na pasta" do botão direito da mensagem chama aqui. Sem pasta, abre a janela.
  window.BJWhatsappPainel = {
    registrarNaPasta: function (mensagemId) {
      if (estado.dados && !estado.dados.pasta) {
        janelaPasta();
        return Promise.resolve({ ok: false, d: null });
      }
      return postar(urlDe(U.urlRegistrar, estado.convId), { mensagemId: mensagemId }).then(function (res) {
        if (res.ok && res.d && res.d.painel) {
          aplicarMudanca(res.d.painel);
        }
        return res;
      });
    },
    vincularPasta: janelaPasta,
    // Para o 2.4a (F69, Enviar contato, Encaminhar): a pasta da conversa aberta, carregando os dados se o painel ainda
    // não os tem. Resolve { id, numero, texto, url } (id, numero e url nulos quando a pasta existe mas a pessoa não a
    // acessa; numero é o NUP, "Registrar na pasta 1361") ou null quando a conversa não tem pasta.
    pastaDaConversa: function () {
      return (estado.dados ? Promise.resolve() : carregar()).then(function () {
        return estado.dados && estado.dados.pasta ? estado.dados.pasta : null;
      });
    },
    // Para o 2.4a: o balão de arquivo da conversa (F62) abre a mesma janela. f = { id (do anexo), mensagemId, nome,
    // mime, url, quando (ISO 8601), quem }, o formato dos arquivos do painel.
    // Com o painel fechado, os dados da conversa (pasta, permissões) vêm antes, para a ficha e o "Guardar na pasta".
    abrirArquivo: function (f) {
      (estado.dados ? Promise.resolve() : carregar()).then(function () { janelaArquivo(f); });
    },
    abrir: function () { abrir(false); }
  };
})();
