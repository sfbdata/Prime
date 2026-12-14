/*
   Central do Med BlueJus, /master/med (spec docs/specs/master-med-perfil-e-casca.md, PR 2; desenho
   docs/design/master-med-07-12-26/21 - Master MED - VS 07.12.26.html, ir/ligar/hashchange nas L583-593 e L732).

   Troca de aba sem recarregar: a faixa (.mmed-secs), a lista suspensa da tela estreita (.mmed-secs-pq) e os
   indicadores da Visão geral ([data-mmed-ir]) abrem a aba; a aba atual vai no endereço (#sec=chave) e é lida dele ao
   abrir a página, no Voltar e no Avançar. Chave desconhecida ou ausente abre a Visão geral.
   Só mostra e esconde o que o servidor já montou: não grava nada, não usa localStorage e não tem texto próprio.

   Contas e Usuários e CRMs (PR 6): a busca (texto em minúsculas que o servidor põe em data-mmed-busca, como o
   `casa()` do desenho L310) e os filtros escondem linhas; a contagem "N de TOTAL" usa o modelo que o servidor manda
   em data-mmed-modelo. Trocar de aba zera busca e filtro, como o `ir()` do desenho (L588). "Ver detalhes" copia o
   <template data-mmed-detalhes> da conta para a janela (janela do desenho 05).

   Ações (P5b): suspender, reativar, excluir e "Marcar como conferido" são formulários POST de verdade (o servidor confere
   tudo; suspender e excluir só pedem com `confirmada=1`, reativar segue com um clique); o script só abre a janela de confirmação do desenho 05 nos formulários com data-mmed-confirmar, preenchendo-a
   com os data-mmed-conf-* (só textContent), e evita o envio duplo. Ao confirmar um formulário com campo
   escondido `sem_rqe`, ele passa a 1 antes de enviar.

   Chamados e orçamentos (P8a): "Lançar ou revisar orçamento" é um formulário POST com `horas` e `valor` vazios; o script
   abre a janela do orçamento (a pergunta do desenho, L616-624, virou janela do painel), com as horas e o valor da hora
   que o servidor mandou em data-mmed-orc-horas e data-mmed-orc-valor (textContent e value, nunca HTML), e só então grava
   o digitado nos campos e envia. Sem script, o servidor recusa o pedido sem horas. A busca da aba usa a mesma da Contas.

   Patrocínio (P8b): "Novo patrocínio" abre a janela do painel (a pergunta do desenho, L714-721). A janela já é um formulário
   POST de verdade, com o token e os campos; o script só a abre e a fecha (e o envio sem clique duplo é o de todo formulário
   data-mmed-envio). O ligar e desligar do patrocínio é um formulário POST comum, como o reativar.

   Notificações (P9b): "Novo aviso" abre a janela do painel (a pergunta do desenho, L709-713), um formulário POST de verdade com o
   token e os campos, como a do patrocínio: o script só a abre e a fecha, prende o Tab nela e devolve o foco ao botão. Aviso
   publicado não volta atrás, e o texto da janela diz isso antes de enviar. O envio sem clique duplo é o de todo formulário
   data-mmed-envio.

   Artigos (P9a): o botão "Liberar ou bloquear" da linha abre a janela do painel (o `data-art` do desenho, L636, que trocava a
   situação sem perguntar). O script a preenche com os data-mmed-art-* do botão (título, situação, aviso, ação e token de cada
   ação que cabe), só com textContent e value, e mostra só as ações que cabem; o servidor valida tudo de novo. Sem script, o
   botão não faz nada e o resto da página segue igual.
*/
(function () {
  'use strict';

  const raiz = document.querySelector('[data-mmed-painel]');
  if (!raiz) return;

  const botoes = Array.from(raiz.querySelectorAll('.mmed-secs > [data-mmed-sec]'));
  const secoes = Array.from(raiz.querySelectorAll('[data-mmed-secao]'));
  const lista = raiz.querySelector('[data-mmed-secs-pq]');
  const chaves = botoes.map(b => b.dataset.mmedSec);
  const PADRAO = chaves[0];
  let atual = null;

  const doEndereco = () => {
    const achada = (location.hash.match(/sec=(\w+)/) || [])[1];
    return chaves.indexOf(achada) > -1 ? achada : PADRAO;
  };

  function mostrar(chave) {
    atual = chave;
    botoes.forEach(b => {
      const on = b.dataset.mmedSec === chave;
      b.setAttribute('aria-selected', on ? 'true' : 'false');
      b.tabIndex = on ? 0 : -1;
    });
    secoes.forEach(s => { s.hidden = s.dataset.mmedSecao !== chave; });
    if (lista && lista.value !== chave) lista.value = chave;
  }

  /* ---------- busca e filtros das tabelas ---------- */
  const listas = Array.from(raiz.querySelectorAll('[data-mmed-filtravel]')).map(cartao => {
    const campo = cartao.querySelector('[data-mmed-busca-campo]');
    const filtros = Array.from(cartao.querySelectorAll('[data-mmed-filtro]'));
    const linhas = Array.from(cartao.querySelectorAll('[data-mmed-linha]'));
    const contagem = cartao.querySelector('[data-mmed-contagem]');
    const vazio = cartao.querySelector('[data-mmed-vazio-filtro]');
    const cabecalho = cartao.querySelector('.mmed-th');
    let filtro = '';

    function casaComFiltro(linha) {
      if (!filtro) return true;
      if (filtro === 'retidas') return linha.dataset.mmedRetida === '1';
      return linha.dataset.mmedSituacao === filtro;
    }

    function aplicar() {
      const q = campo ? campo.value.toLowerCase() : '';
      let visiveis = 0;
      linhas.forEach(linha => {
        const mostra = (!q || (linha.dataset.mmedBusca || '').indexOf(q) > -1) && casaComFiltro(linha);
        linha.hidden = !mostra;
        linha.classList.toggle('mmed-par', mostra && visiveis % 2 === 1);
        if (mostra) visiveis += 1;
      });
      /* Como o `tabela()` do desenho: sem linha, só o vazio, sem o cabeçalho. */
      if (vazio) vazio.hidden = visiveis > 0;
      if (cabecalho) cabecalho.hidden = visiveis === 0;
      if (contagem && contagem.dataset.mmedModelo) {
        contagem.textContent = contagem.dataset.mmedModelo.replace('{n}', String(visiveis)).replace('{total}', contagem.dataset.mmedTotal || String(linhas.length));
      }
    }

    function definirFiltro(valor) {
      filtro = valor;
      filtros.forEach(b => b.setAttribute('aria-pressed', b.dataset.mmedFiltro === valor ? 'true' : 'false'));
      aplicar();
    }

    if (campo) campo.addEventListener('input', aplicar);
    filtros.forEach(b => b.addEventListener('click', () => definirFiltro(b.dataset.mmedFiltro)));
    return { zerar() { if (campo) campo.value = ''; definirFiltro(''); } };
  });

  /* ---------- janela "Ver detalhes" ---------- */
  const janela = raiz.querySelector('[data-mmed-jan]');
  const corpoDaJanela = janela ? janela.querySelector('[data-mmed-jan-corpo]') : null;
  let quemAbriu = null;

  function fecharJanela() {
    if (!janela || janela.hidden) return;
    janela.hidden = true;
    corpoDaJanela.replaceChildren();
    if (quemAbriu) quemAbriu.focus();
    quemAbriu = null;
  }

  function abrirJanela(idDaConta, botao) {
    if (!janela) return;
    const modelo = Array.from(raiz.querySelectorAll('template[data-mmed-detalhes]')).find(t => t.dataset.mmedDetalhes === idDaConta);
    if (!modelo) return;
    corpoDaJanela.replaceChildren(modelo.content.cloneNode(true));
    quemAbriu = botao;
    janela.hidden = false;
    const fechar = janela.querySelector('.mmed-jan-x');
    if (fechar) fechar.focus();
  }

  if (janela) {
    janela.querySelectorAll('[data-mmed-jan-fechar]').forEach(el => el.addEventListener('click', fecharJanela));
    document.addEventListener('keydown', e => {
      if (janela.hidden) return;
      if (e.key === 'Escape') { fecharJanela(); return; }
      if (e.key !== 'Tab') return;
      /* aria-modal: o Tab circula dentro da janela aberta. */
      const focaveis = Array.from(janela.querySelectorAll('button, [href], input, [tabindex]:not([tabindex="-1"])')).filter(el => !el.disabled);
      if (!focaveis.length) return;
      const primeiro = focaveis[0];
      const ultimo = focaveis[focaveis.length - 1];
      if (e.shiftKey && document.activeElement === primeiro) { e.preventDefault(); ultimo.focus(); }
      else if (!e.shiftKey && document.activeElement === ultimo) { e.preventDefault(); primeiro.focus(); }
    });
    raiz.querySelectorAll('[data-mmed-ver]').forEach(b => b.addEventListener('click', () => abrirJanela(b.dataset.mmedVer, b)));
  }

  /* ---------- ações: confirmação (janela do desenho 05) e envio sem clique duplo ---------- */
  const confirmacao = raiz.querySelector('[data-mmed-conf]');
  let formularioEmConfirmacao = null;
  let quemAbriuAConfirmacao = null;

  function fecharConfirmacao() {
    if (!confirmacao || confirmacao.hidden) return;
    confirmacao.hidden = true;
    formularioEmConfirmacao = null;
    if (quemAbriuAConfirmacao) quemAbriuAConfirmacao.focus();
    quemAbriuAConfirmacao = null;
  }

  function abrirConfirmacao(formulario) {
    const perigo = formulario.dataset.mmedConfCor === 'perigo';
    const topo = confirmacao.querySelector('[data-mmed-conf-topo]');
    const ok = confirmacao.querySelector('[data-mmed-conf-ok]');
    topo.classList.toggle('mmed-conf-perigo', perigo);
    ok.classList.toggle('mmed-conf-perigo', perigo);
    confirmacao.querySelector('[data-mmed-conf-icone]').className = 'bi ' + (formulario.dataset.mmedConfIcone || '');
    confirmacao.querySelector('[data-mmed-conf-titulo]').textContent = formulario.dataset.mmedConfTitulo || '';
    confirmacao.querySelector('[data-mmed-conf-texto]').textContent = formulario.dataset.mmedConfTexto || '';
    ok.textContent = formulario.dataset.mmedConfBotao || '';
    formularioEmConfirmacao = formulario;
    quemAbriuAConfirmacao = formulario.querySelector('button[type="submit"]');
    confirmacao.hidden = false;
    ok.focus();
  }

  /* Depois do envio começar, trava os botões da página que pedem ao Med (um clique só). */
  function travarEnvios() {
    setTimeout(() => raiz.querySelectorAll('[data-mmed-envio] button[type="submit"]').forEach(b => { b.disabled = true; }), 0);
  }

  function enviar(formulario) {
    if (formulario.dataset.mmedEnviando === '1') return;
    formulario.dataset.mmedEnviando = '1';
    travarEnvios();
    formulario.submit();
  }

  /* ---------- orçamento do chamado: janela com as horas e o valor da hora ---------- */
  const orcamento = raiz.querySelector('[data-mmed-orc]');
  const campoHoras = orcamento ? orcamento.querySelector('[data-mmed-orc-campo-horas]') : null;
  const campoValor = orcamento ? orcamento.querySelector('[data-mmed-orc-campo-valor]') : null;
  const erroDoOrcamento = orcamento ? orcamento.querySelector('[data-mmed-orc-erro]') : null;
  let formularioEmOrcamento = null;
  let quemAbriuOOrcamento = null;

  function fecharOrcamento() {
    if (!orcamento || orcamento.hidden) return;
    orcamento.hidden = true;
    formularioEmOrcamento = null;
    if (quemAbriuOOrcamento) quemAbriuOOrcamento.focus();
    quemAbriuOOrcamento = null;
  }

  function abrirOrcamento(formulario) {
    orcamento.querySelector('[data-mmed-orc-assunto]').textContent = formulario.dataset.mmedOrcAssunto || '';
    campoHoras.value = formulario.dataset.mmedOrcHoras || '';
    campoValor.value = formulario.dataset.mmedOrcValor || '';
    erroDoOrcamento.hidden = true;
    formularioEmOrcamento = formulario;
    quemAbriuOOrcamento = formulario.querySelector('button[type="submit"]');
    orcamento.hidden = false;
    campoHoras.focus();
    campoHoras.select();
  }

  raiz.querySelectorAll('form[data-mmed-envio]').forEach(formulario => {
    formulario.addEventListener('submit', e => {
      if (formulario.dataset.mmedEnviando === '1') { e.preventDefault(); return; }
      if (orcamento && formulario.hasAttribute('data-mmed-orcamento') && formulario.dataset.mmedConfirmado !== '1') {
        e.preventDefault();
        abrirOrcamento(formulario);
        return;
      }
      if (confirmacao && formulario.hasAttribute('data-mmed-confirmar') && formulario.dataset.mmedConfirmado !== '1') {
        e.preventDefault();
        abrirConfirmacao(formulario);
        return;
      }
      formulario.dataset.mmedEnviando = '1';
      travarEnvios();
    });
  });

  if (confirmacao) {
    confirmacao.querySelectorAll('[data-mmed-conf-fechar]').forEach(el => el.addEventListener('click', fecharConfirmacao));
    confirmacao.querySelector('[data-mmed-conf-ok]').addEventListener('click', () => {
      const formulario = formularioEmConfirmacao;
      if (!formulario) return;
      // O servidor só aceita excluir e conferir sem RQE com este campo em 1.
      formulario.querySelectorAll('input[name="confirmada"], input[name="sem_rqe"]').forEach(campo => { campo.value = '1'; });
      formulario.dataset.mmedConfirmado = '1';
      confirmacao.hidden = true;
      quemAbriuAConfirmacao = null;
      enviar(formulario);
    });
    document.addEventListener('keydown', e => {
      if (confirmacao.hidden) return;
      if (e.key === 'Escape') { fecharConfirmacao(); return; }
      if (e.key !== 'Tab') return;
      const focaveis = Array.from(confirmacao.querySelectorAll('button')).filter(el => !el.disabled);
      const primeiro = focaveis[0];
      const ultimo = focaveis[focaveis.length - 1];
      if (e.shiftKey && document.activeElement === primeiro) { e.preventDefault(); ultimo.focus(); }
      else if (!e.shiftKey && document.activeElement === ultimo) { e.preventDefault(); primeiro.focus(); }
    });
  }

  if (orcamento) {
    orcamento.querySelectorAll('[data-mmed-orc-fechar]').forEach(el => el.addEventListener('click', fecharOrcamento));
    const enviarOrcamento = () => {
      const formulario = formularioEmOrcamento;
      if (!formulario) return;
      /* O servidor confere de novo (horas e valor maiores que zero); aqui só se evita mandar vazio. */
      if (campoHoras.value.trim() === '' || campoValor.value.trim() === '') { erroDoOrcamento.hidden = false; return; }
      formulario.querySelector('input[name="horas"]').value = campoHoras.value.trim();
      formulario.querySelector('input[name="valor"]').value = campoValor.value.trim();
      formulario.dataset.mmedConfirmado = '1';
      orcamento.hidden = true;
      quemAbriuOOrcamento = null;
      enviar(formulario);
    };
    orcamento.querySelector('[data-mmed-orc-ok]').addEventListener('click', enviarOrcamento);
    [campoHoras, campoValor].forEach(campo => campo.addEventListener('keydown', e => {
      if (e.key === 'Enter') { e.preventDefault(); enviarOrcamento(); }
    }));
    document.addEventListener('keydown', e => {
      if (orcamento.hidden) return;
      if (e.key === 'Escape') { fecharOrcamento(); return; }
      if (e.key !== 'Tab') return;
      const focaveis = Array.from(orcamento.querySelectorAll('button, input')).filter(el => !el.disabled);
      const primeiro = focaveis[0];
      const ultimo = focaveis[focaveis.length - 1];
      if (e.shiftKey && document.activeElement === primeiro) { e.preventDefault(); ultimo.focus(); }
      else if (!e.shiftKey && document.activeElement === ultimo) { e.preventDefault(); primeiro.focus(); }
    });
  }

  /* ---------- novo patrocínio: janela com o formulário ---------- */
  const novoPatrocinio = raiz.querySelector('[data-mmed-pat]');
  let quemAbriuOPatrocinio = null;

  function fecharPatrocinio() {
    if (!novoPatrocinio || novoPatrocinio.hidden) return;
    novoPatrocinio.hidden = true;
    if (quemAbriuOPatrocinio) quemAbriuOPatrocinio.focus();
    quemAbriuOPatrocinio = null;
  }

  if (novoPatrocinio) {
    raiz.querySelectorAll('[data-mmed-pat-abrir]').forEach(botao => botao.addEventListener('click', () => {
      quemAbriuOPatrocinio = botao;
      novoPatrocinio.hidden = false;
      const primeiro = novoPatrocinio.querySelector('[data-mmed-pat-primeiro]');
      if (primeiro) primeiro.focus();
    }));
    novoPatrocinio.querySelectorAll('[data-mmed-pat-fechar]').forEach(el => el.addEventListener('click', fecharPatrocinio));
    document.addEventListener('keydown', e => {
      if (novoPatrocinio.hidden) return;
      if (e.key === 'Escape') { fecharPatrocinio(); return; }
      if (e.key !== 'Tab') return;
      const focaveis = Array.from(novoPatrocinio.querySelectorAll('button, input, select')).filter(el => !el.disabled && el.type !== 'hidden');
      if (!focaveis.length) return;
      const primeiro = focaveis[0];
      const ultimo = focaveis[focaveis.length - 1];
      if (e.shiftKey && document.activeElement === primeiro) { e.preventDefault(); ultimo.focus(); }
      else if (!e.shiftKey && document.activeElement === ultimo) { e.preventDefault(); primeiro.focus(); }
    });
  }

  /* ---------- novo aviso: janela com o formulário ---------- */
  const novoAviso = raiz.querySelector('[data-mmed-aviso-jan]');
  let quemAbriuOAviso = null;

  function fecharAviso() {
    if (!novoAviso || novoAviso.hidden) return;
    novoAviso.hidden = true;
    if (quemAbriuOAviso) quemAbriuOAviso.focus();
    quemAbriuOAviso = null;
  }

  if (novoAviso) {
    raiz.querySelectorAll('[data-mmed-aviso-abrir]').forEach(botao => botao.addEventListener('click', () => {
      quemAbriuOAviso = botao;
      novoAviso.hidden = false;
      const primeiro = novoAviso.querySelector('[data-mmed-aviso-primeiro]');
      if (primeiro) primeiro.focus();
    }));
    novoAviso.querySelectorAll('[data-mmed-aviso-fechar]').forEach(el => el.addEventListener('click', fecharAviso));
    document.addEventListener('keydown', e => {
      if (novoAviso.hidden) return;
      if (e.key === 'Escape') { fecharAviso(); return; }
      if (e.key !== 'Tab') return;
      const focaveis = Array.from(novoAviso.querySelectorAll('button, input, textarea')).filter(el => !el.disabled && el.type !== 'hidden');
      if (!focaveis.length) return;
      const primeiro = focaveis[0];
      const ultimo = focaveis[focaveis.length - 1];
      if (e.shiftKey && document.activeElement === primeiro) { e.preventDefault(); ultimo.focus(); }
      else if (!e.shiftKey && document.activeElement === ultimo) { e.preventDefault(); primeiro.focus(); }
    });
  }

  /* ---------- artigo: janela "Liberar ou bloquear" ---------- */
  const janelaDoArtigo = raiz.querySelector('[data-mmed-art]');
  let quemAbriuOArtigo = null;

  function fecharArtigo() {
    if (!janelaDoArtigo || janelaDoArtigo.hidden) return;
    janelaDoArtigo.hidden = true;
    if (quemAbriuOArtigo) quemAbriuOArtigo.focus();
    quemAbriuOArtigo = null;
  }

  if (janelaDoArtigo) {
    const formularioDoArtigo = janelaDoArtigo.querySelector('[data-mmed-art-form]');
    const botaoLiberar = janelaDoArtigo.querySelector('[data-mmed-art-liberar]');
    const botaoBloquear = janelaDoArtigo.querySelector('[data-mmed-art-bloquear]');
    const blocoDoMotivo = janelaDoArtigo.querySelector('[data-mmed-art-motivo-bloco]');
    const campoDoMotivo = janelaDoArtigo.querySelector('[data-mmed-art-motivo]');
    const avisoDoArtigo = janelaDoArtigo.querySelector('[data-mmed-art-aviso]');

    /* Cada botão de envio leva a ação (formaction) e o token da ação dele; a ação que não cabe fica escondida. */
    const prepararAcao = (botao, url, token) => {
      botao.hidden = !url;
      botao.disabled = !url;
      botao.formAction = url || '';
      botao.dataset.mmedArtToken = token || '';
    };

    const abrirArtigo = botao => {
      const d = botao.dataset;
      janelaDoArtigo.querySelector('[data-mmed-art-nome]').textContent = d.mmedArtTitulo || '';
      janelaDoArtigo.querySelector('[data-mmed-art-situacao]').textContent = d.mmedArtSituacao || '';
      prepararAcao(botaoLiberar, d.mmedArtLiberarUrl, d.mmedArtLiberarToken);
      prepararAcao(botaoBloquear, d.mmedArtBloquearUrl, d.mmedArtBloquearToken);
      blocoDoMotivo.hidden = !d.mmedArtBloquearUrl;
      campoDoMotivo.disabled = !d.mmedArtBloquearUrl;
      campoDoMotivo.selectedIndex = 0;
      /* O aviso só vale ao liberar: a conferência automática não aprovou este artigo, mas a decisão é do Master. */
      avisoDoArtigo.textContent = d.mmedArtAviso || '';
      avisoDoArtigo.hidden = !d.mmedArtAviso || !d.mmedArtLiberarUrl;
      quemAbriuOArtigo = botao;
      janelaDoArtigo.hidden = false;
      (d.mmedArtBloquearUrl ? campoDoMotivo : botaoLiberar).focus();
    };

    /* O token vai no campo escondido do formulário no momento do envio, o da ação do botão clicado. */
    [botaoLiberar, botaoBloquear].forEach(botao => botao.addEventListener('click', () => {
      formularioDoArtigo.querySelector('input[name="_token"]').value = botao.dataset.mmedArtToken || '';
    }));
    raiz.querySelectorAll('[data-mmed-art-abrir]').forEach(botao => botao.addEventListener('click', () => abrirArtigo(botao)));
    janelaDoArtigo.querySelectorAll('[data-mmed-art-fechar]').forEach(el => el.addEventListener('click', fecharArtigo));
    document.addEventListener('keydown', e => {
      if (janelaDoArtigo.hidden) return;
      if (e.key === 'Escape') { fecharArtigo(); return; }
      if (e.key !== 'Tab') return;
      const focaveis = Array.from(janelaDoArtigo.querySelectorAll('button, select')).filter(el => !el.disabled && !el.hidden && !el.closest('[hidden]'));
      if (!focaveis.length) return;
      const primeiro = focaveis[0];
      const ultimo = focaveis[focaveis.length - 1];
      if (e.shiftKey && document.activeElement === primeiro) { e.preventDefault(); ultimo.focus(); }
      else if (!e.shiftKey && document.activeElement === ultimo) { e.preventDefault(); primeiro.focus(); }
    });
  }

  /* O aviso da última ação (toast): fecha no X e some sozinho depois de um tempo, como o do desenho. */
  const aviso = raiz.querySelector('[data-mmed-toast]');
  if (aviso) {
    const fecharAviso = () => { aviso.hidden = true; };
    const x = aviso.querySelector('[data-mmed-toast-fechar]');
    if (x) x.addEventListener('click', fecharAviso);
    if (aviso.dataset.mmedToast === 'ok') setTimeout(fecharAviso, 8000);
  }

  /* Abre a aba e grava no endereço com entrada no histórico (o Voltar do navegador volta à aba anterior). */
  function ir(chave) {
    if (chaves.indexOf(chave) < 0 || chave === atual) return;
    listas.forEach(l => l.zerar());
    mostrar(chave);
    history.pushState(null, '', '#sec=' + chave);
  }

  botoes.forEach(b => b.addEventListener('click', () => ir(b.dataset.mmedSec)));
  if (lista) lista.addEventListener('change', () => ir(lista.value));

  raiz.querySelectorAll('[data-mmed-ir]').forEach(el => {
    el.addEventListener('click', () => ir(el.dataset.mmedIr));
    el.addEventListener('keydown', e => {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      e.preventDefault();
      ir(el.dataset.mmedIr);
      /* A Visão geral some com a troca: o foco vai para a aba aberta, em vez de se perder. */
      const aba = botoes.find(b => b.dataset.mmedSec === atual);
      if (aba) aba.focus();
    });
  });

  /* Setas na faixa de abas, como nas abas do navegador. */
  raiz.querySelector('.mmed-secs').addEventListener('keydown', e => {
    if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
    const i = chaves.indexOf(atual) + (e.key === 'ArrowRight' ? 1 : -1);
    const alvo = chaves[(i + chaves.length) % chaves.length];
    ir(alvo);
    botoes[chaves.indexOf(alvo)].focus();
  });

  /* Voltar/Avançar do navegador troca a aba como o clique: zera busca e filtro (o ir() do desenho, L588). */
  const sincronizar = () => {
    const chave = doEndereco();
    if (chave === atual) return;
    listas.forEach(l => l.zerar());
    mostrar(chave);
  };
  window.addEventListener('hashchange', sincronizar);
  window.addEventListener('popstate', sincronizar);

  mostrar(doEndereco());
  /* Como o desenho (L583), o endereço sempre diz a aba aberta; aqui sem entrada nova no histórico. */
  if (location.hash !== '#sec=' + atual) history.replaceState(null, '', '#sec=' + atual);
})();
