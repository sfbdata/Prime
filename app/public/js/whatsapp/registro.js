/*
  Registro de atendimento do WhatsApp (PR 2.6, telas). As janelas "Exportar conversa", "Enviar vários arquivos" (pacote
  com link seguro) e "Auditoria e registro de uso" do desenho 22, com os componentes do desenho (.waC .waH .waB1 .waB2
  .waNota .waF .waKpi). Marcação em templates/whatsapp/_registro.html.twig. A central chama por globais:

    window.BJWhatsappRegistro.exportar(conversaId)
      -> Promise de {codigo, url, validacao} quando o servidor gerou o registro, ou null (cancelar, Esc, fundo, erro
         sem registro). O servidor já grava a nota na conversa: quem chamou só precisa recarregar a conversa.
    window.BJWhatsappRegistro.pacote(conversaId, anexos: [{id, nome}])
      -> Promise de {url, expiraEm, mensagemId} quando o pacote foi enviado, ou null. A mensagem já está na conversa.
    window.BJWhatsappRegistro.auditoria()
      -> Promise de null quando a janela fecha. Só o primário vê "Equipe".
  O token CSRF é o `whatsapp_exportar`, no cabeçalho X-CSRF-Token (contrato do ExportacaoDoWhatsappController).
*/
(function () {
  'use strict';

  const raiz = document.querySelector('[data-registro]');
  if (!raiz) {
    return;
  }
  const D = raiz.dataset;
  const ERRO_REDE = 'Não foi possível falar com o servidor. Verifique a conexão e tente de novo.';
  const MAX_ANEXOS = 50;
  const janelas = {
    exp: raiz.querySelector('[data-wr="exp"]'),
    pac: raiz.querySelector('[data-wr="pac"]'),
    aud: raiz.querySelector('[data-wr="aud"]')
  };
  const est = { aberta: null, resolver: null, valor: null, voltarFoco: null, ocupado: false };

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
  function limpar(no) {
    while (no.firstChild) {
      no.removeChild(no.firstChild);
    }
  }
  function aviso(tipo, iconeNome, texto) {
    const a = el('div', 'waAviso' + (tipo === 'erro' ? ' waAvisoRed' : tipo === 'ok' ? ' waAvisoOk' : ''));
    a.appendChild(icone(iconeNome));
    a.appendChild(el('span', null, texto));
    return a;
  }
  function urlDe(modelo, id) {
    return modelo.replace('__ID__', encodeURIComponent(String(id)));
  }
  function pedir(url, opcoes) {
    return fetch(url, Object.assign({ credentials: 'same-origin', headers: { Accept: 'application/json' } }, opcoes || {}))
      .then(function (r) {
        return r.json().catch(function () { return null; }).then(function (d) {
          return { ok: r.ok && !(d && d.ok === false), status: r.status, d: d };
        });
      });
  }
  function postar(url, corpo) {
    return pedir(url, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': D.csrf },
      body: JSON.stringify(corpo)
    });
  }
  function erroDe(res) {
    return res && res.d && res.d.erro ? res.d.erro : 'Não foi possível concluir. Tente de novo.';
  }
  function estado(j) {
    return j.querySelector('[data-wr-estado]');
  }

  // ---------- abrir e fechar ----------
  function fechar() {
    if (!est.aberta) {
      return;
    }
    janelas[est.aberta].hidden = true;
    est.aberta = null;
    est.ocupado = false;
    const r = est.resolver;
    const v = est.valor;
    est.resolver = null;
    est.valor = null;
    if (est.voltarFoco && typeof est.voltarFoco.focus === 'function') {
      est.voltarFoco.focus();
    }
    if (r) {
      r(v);
    }
  }
  // Fechar pela pessoa (Fechar, fundo, Esc) espera o pedido em voo: o servidor já pode ter gravado o registro ou
  // enviado o link, e quem abriu a janela precisa receber o resultado para recarregar a conversa.
  function fecharPeloUsuario() {
    if (!est.ocupado) {
      fechar();
    }
  }
  function abrir(chave, preparar) {
    if (est.aberta) {
      fechar();
    }
    est.voltarFoco = document.activeElement;
    est.aberta = chave;
    est.valor = null;
    est.ocupado = false;
    const j = janelas[chave];
    limpar(estado(j));
    j.hidden = false;
    const caixa = j.querySelector('.waC');
    if (caixa) {
      caixa.scrollTop = 0;
    }
    return new Promise(function (resolve) {
      est.resolver = resolve;
      preparar(j);
    });
  }

  // ---------- Exportar conversa ----------
  function exportar(conversaId) {
    return abrir('exp', function (j) {
      const botoes = j.querySelectorAll('[data-wr-notas]');
      const opcoes = j.querySelector('[data-wr-opcoes]');
      opcoes.hidden = false;
      botoes.forEach(function (b) { b.disabled = false; });
      j._conversaId = conversaId;
    });
  }
  function gerar(j, comNotas) {
    if (est.ocupado) {
      return;
    }
    est.ocupado = true;
    const caixa = estado(j);
    const botoes = j.querySelectorAll('[data-wr-notas]');
    botoes.forEach(function (b) { b.disabled = true; });
    limpar(caixa);
    caixa.appendChild(el('div', 'waNota', 'Gerando o documento.'));
    // A janela de conferência abre no clique (antes da espera), senão o navegador bloqueia o pop-up.
    let aba = null;
    try {
      aba = window.open('', '_blank');
    } catch (e) {
      aba = null;
    }
    const chave = est.aberta;
    postar(urlDe(D.urlExportar, j._conversaId), { notas: comNotas }).then(function (res) {
      if (est.aberta !== chave) {
        if (aba) { aba.close(); }
        return;
      }
      est.ocupado = false;
      limpar(caixa);
      if (!res.ok || !res.d || !res.d.codigo || !res.d.url) {
        if (aba) { aba.close(); }
        botoes.forEach(function (b) { b.disabled = false; });
        caixa.appendChild(aviso('erro', 'bi-exclamation-circle', erroDe(res)));
        return;
      }
      est.valor = { codigo: res.d.codigo, url: res.d.url, validacao: res.d.validacao || null };
      if (aba) {
        aba.location.href = res.d.url;
      }
      baixar(res.d.url, 'registro-atendimento-' + res.d.codigo + '.pdf');
      // Como no desenho: a janela fecha e o documento abre para conferência; o código aparece na nota da conversa.
      fechar();
    }).catch(function () {
      if (aba) { aba.close(); }
      est.ocupado = false;
      limpar(caixa);
      botoes.forEach(function (b) { b.disabled = false; });
      caixa.appendChild(aviso('erro', 'bi-exclamation-circle', ERRO_REDE));
    });
  }
  function baixar(url, nome) {
    const a = document.createElement('a');
    a.href = url;
    a.download = nome;
    a.hidden = true;
    document.body.appendChild(a);
    a.click();
    a.remove();
  }

  // ---------- Pacote com link seguro ----------
  function pacote(conversaId, anexos) {
    const lista = (Array.isArray(anexos) ? anexos : []).filter(function (a) {
      return a && Number.isInteger(a.id);
    });
    return abrir('pac', function (j) {
      j._conversaId = conversaId;
      const caixa = j.querySelector('[data-wr-lista]');
      const enviar = j.querySelector('[data-wr-enviar]');
      const contagem = j.querySelector('[data-wr-contagem]');
      const opcoes = j.querySelector('[data-wr-opcoes]');
      opcoes.hidden = false;
      limpar(caixa);
      const marcas = [];
      function atualizar() {
        const n = marcas.filter(function (m) { return m.checked; }).length;
        enviar.disabled = n < 1 || n > MAX_ANEXOS || est.ocupado;
        contagem.textContent = lista.length === 0
          ? 'Esta conversa ainda não tem arquivos.'
          : n + ' de ' + lista.length + ' arquivo(s) marcado(s). Escolha de 1 a ' + MAX_ANEXOS + '.';
      }
      lista.forEach(function (a) {
        const rot = el('label', 'waRot');
        const cx = document.createElement('input');
        cx.type = 'checkbox';
        cx.value = String(a.id);
        cx.addEventListener('change', atualizar);
        marcas.push(cx);
        rot.appendChild(cx);
        rot.appendChild(el('span', null, a.nome ? String(a.nome) : 'arquivo'));
        caixa.appendChild(rot);
      });
      j._marcas = marcas;
      j._atualizar = atualizar;
      atualizar();
    });
  }
  function enviarPacote(j) {
    if (est.ocupado) {
      return;
    }
    const ids = j._marcas.filter(function (m) { return m.checked; }).map(function (m) { return parseInt(m.value, 10); });
    if (ids.length < 1 || ids.length > MAX_ANEXOS) {
      return;
    }
    est.ocupado = true;
    const caixa = estado(j);
    const enviar = j.querySelector('[data-wr-enviar]');
    enviar.disabled = true;
    limpar(caixa);
    caixa.appendChild(el('div', 'waNota', 'Criando o pacote e enviando o link.'));
    const chave = est.aberta;
    postar(urlDe(D.urlPacote, j._conversaId), { anexos: ids }).then(function (res) {
      if (est.aberta !== chave) {
        return;
      }
      est.ocupado = false;
      limpar(caixa);
      if (!res.ok || !res.d || !res.d.url) {
        caixa.appendChild(aviso('erro', 'bi-exclamation-circle', erroDe(res)));
        j._atualizar();
        return;
      }
      est.valor = { url: res.d.url, expiraEm: res.d.expiraEm || null, mensagemId: res.d.mensagemId || null };
      // Como no desenho: a janela fecha; a mensagem com o link aparece na conversa.
      fechar();
    }).catch(function () {
      est.ocupado = false;
      limpar(caixa);
      caixa.appendChild(aviso('erro', 'bi-exclamation-circle', ERRO_REDE));
      j._atualizar();
    });
  }

  // ---------- Auditoria e registro de uso ----------
  function auditoria() {
    return abrir('aud', function (j) {
      j.querySelector('[data-wr-conteudo]').hidden = true;
      carregarAuditoria(j, 'meu');
    });
  }
  let pedidoDaAuditoria = 0;
  function carregarAuditoria(j, escopo) {
    const caixa = estado(j);
    const meu = ++pedidoDaAuditoria;
    limpar(caixa);
    j.querySelector('[data-wr-conteudo]').hidden = true;
    caixa.appendChild(el('div', 'waNota', 'Carregando o registro.'));
    pedir(D.urlAuditoria + '?escopo=' + encodeURIComponent(escopo)).then(function (res) {
      // Só a resposta do último clique entre Meus registros e Equipe vale.
      if (est.aberta !== 'aud' || meu !== pedidoDaAuditoria) {
        return;
      }
      limpar(caixa);
      if (!res.ok || !res.d || !Array.isArray(res.d.kpis)) {
        caixa.appendChild(aviso('erro', 'bi-exclamation-circle', erroDe(res)));
        return;
      }
      pintarAuditoria(j, res.d, escopo);
    }).catch(function () {
      if (est.aberta !== 'aud' || meu !== pedidoDaAuditoria) {
        return;
      }
      limpar(caixa);
      caixa.appendChild(aviso('erro', 'bi-exclamation-circle', ERRO_REDE));
    });
  }
  function pintarAuditoria(j, d, escopo) {
    const primario = d.papel === 'primario';
    j.querySelector('[data-wr-conteudo]').hidden = false;
    const ic = j.querySelector('[data-wr-aviso-ic]');
    ic.className = 'bi ' + (primario ? 'bi-info-circle-fill' : 'bi-shield-lock-fill');
    j.querySelector('[data-wr-aviso-t]').textContent = d.aviso && d.aviso.titulo ? d.aviso.titulo : '';
    j.querySelector('[data-wr-aviso-x]').textContent = d.aviso && d.aviso.texto ? d.aviso.texto : '';

    const chips = j.querySelector('[data-wr-chips]');
    limpar(chips);
    (primario ? [['meu', 'Meus registros'], ['equipe', 'Equipe']] : [['meu', 'Meus registros']]).forEach(function (c) {
      const b = el('button', 'waF' + (c[0] === escopo ? ' waFOn' : ''), c[1]);
      b.type = 'button';
      b.addEventListener('click', function () {
        if (c[0] !== escopo) {
          carregarAuditoria(j, c[0]);
        }
      });
      chips.appendChild(b);
    });
    j.querySelector('[data-wr-quem]').textContent = (d.quem || '') + ' · ' + (d.total || 0) + ' registros';

    const kpis = j.querySelector('[data-wr-kpis]');
    limpar(kpis);
    d.kpis.forEach(function (k) {
      const c = el('div', 'waKpi');
      const i = icone(k.icone || 'bi-dot');
      i.style.color = k.cor || '#5b7383';
      c.appendChild(i);
      c.appendChild(el('span', 'waKpiV', String(k.valor)));
      c.appendChild(el('span', 'waKpiR', k.rotulo));
      kpis.appendChild(c);
    });

    const linhas = Array.isArray(d.linhas) ? d.linhas : [];
    j.querySelector('[data-wr-vazio]').hidden = linhas.length > 0;
    const corpo = j.querySelector('[data-wr-linhas]');
    limpar(corpo);
    linhas.forEach(function (l) {
      const li = el('div', 'waAudL');
      li.appendChild(el('span', 'wrCQuando', l.quando));
      li.appendChild(el('span', 'wrCQuem', l.quem));
      const t = el('span', 'wrCTexto');
      const i = icone(l.icone || 'bi-dot');
      i.style.color = l.cor || '#5b7383';
      t.appendChild(i);
      t.appendChild(document.createTextNode(l.texto));
      li.appendChild(t);
      corpo.appendChild(li);
    });
    j.querySelector('[data-wr-rodape]').textContent = d.rodape || '';
  }

  // ---------- eventos ----------
  Object.keys(janelas).forEach(function (chave) {
    const j = janelas[chave];
    j.addEventListener('click', function (e) {
      if (e.target === j) {
        fecharPeloUsuario();
      }
    });
    j.querySelectorAll('[data-wr-fechar]').forEach(function (b) {
      b.addEventListener('click', fecharPeloUsuario);
    });
  });
  janelas.exp.querySelectorAll('[data-wr-notas]').forEach(function (b) {
    b.addEventListener('click', function () { gerar(janelas.exp, b.getAttribute('data-wr-notas') === '1'); });
  });
  janelas.pac.querySelector('[data-wr-enviar]').addEventListener('click', function () { enviarPacote(janelas.pac); });

  // Na captura, antes do Esc da central: com a janela aberta, o Esc só fecha a janela (nem a central nem a janela de
  // modelos, que escuta no mesmo lugar, recebem o mesmo Esc).
  document.addEventListener('keydown', function (e) {
    if (est.aberta && e.key === 'Escape') {
      e.preventDefault();
      e.stopImmediatePropagation();
      fecharPeloUsuario();
    }
  }, true);

  window.BJWhatsappRegistro = { exportar: exportar, pacote: pacote, auditoria: auditoria };

  // Selo "Auditoria" / "Uso monitorado" no topo da tela (desenho 22, L273: audAbrir).
  document.querySelectorAll('[data-wr-aud-abrir]').forEach(function (b) {
    b.addEventListener('click', function () { auditoria(); });
  });
})();
