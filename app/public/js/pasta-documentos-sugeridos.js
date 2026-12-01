/* =============================================================================
   Painel "Documentos sugeridos" da aba Documentos da pasta
   (templates/pasta/_documentos_sugeridos.html.twig), dentro do cartão do checklist.

   - "Sugerir documentos" (no cabeçalho do checklist) abre e fecha o painel; o X fecha.
     Nasce fechado, como no desenho.
   - "Atualizar" NÃO recarrega a página (M9.2/P6, desenho `dsAtualizar`): busca o painel refeito
     em GET `data-url-atualizar` (o mesmo parcial da aba, só leitura) e troca o `#documentosSugeridos`
     no lugar. Durante a busca o botão fica desligado ("Atualizando…"); duplo clique não dispara duas
     vezes; em erro o painel antigo fica e a mensagem sai dentro dele. Depois da troca o painel segue
     aberto e o foco volta ao botão Atualizar.
   - Como o painel é trocado, TODOS os handlers dele são delegados no `document` e leem o painel
     atual a cada clique: nada fica preso ao nó antigo.
   - "Organização sugerida para esta fase" abre e fecha a lista de pastas (só mostra).
   - "+ Checklist" e "Adicionar N faltante(s)" gravam pelo endpoint que o checklist
     já usa (POST /pasta/{id}/checklist, campos `titulo` e `_token`), UM item por
     requisição, em série. Ao fim, recarrega a página na aba Documentos: o checklist
     e as sugestões voltam do servidor, sem duplicar aqui a montagem da lista.
   - Erro de um item para a fila e mostra a mensagem do servidor; o que já foi
     gravado fica gravado (e aparece no recarregamento).
   - "Origem: …" de um item exigido pelo juízo abre o teor da publicação na aba Push.
   ============================================================================= */
(function () {
    'use strict';

    if (!document.getElementById('documentosSugeridos')) { return; }

    var atualizando = false;

    function painelAtual() { return document.getElementById('documentosSugeridos'); }

    function abrirPainel(abrir) {
        var painel = painelAtual();
        var botao  = document.getElementById('btnDocumentosSugeridos');
        if (painel) { painel.classList.toggle('d-none', !abrir); }
        if (botao) {
            botao.setAttribute('aria-expanded', abrir ? 'true' : 'false');
            botao.classList.toggle('active', abrir);
        }
    }

    // O botão "Sugerir documentos" mora no cabeçalho do checklist, fora do painel: não é trocado.
    var botaoAbrir = document.getElementById('btnDocumentosSugeridos');
    if (botaoAbrir) {
        botaoAbrir.addEventListener('click', function () {
            var painel = painelAtual();
            if (painel) { abrirPainel(painel.classList.contains('d-none')); }
        });
    }

    function elementoDeErro() {
        var erro = document.getElementById('documentosSugeridosErro');
        if (erro) { return erro; }
        // Painel sem catálogo não tem a linha de erro: cria no fim do corpo.
        var corpo = document.getElementById('documentosSugeridosCorpo');
        if (!corpo) { return null; }
        erro = document.createElement('div');
        erro.className = 'ds-sug-erro d-none';
        erro.id = 'documentosSugeridosErro';
        erro.setAttribute('role', 'alert');
        corpo.appendChild(erro);
        return erro;
    }

    function mostrarErro(texto) {
        var erro = elementoDeErro();
        if (!erro) { return; }
        erro.textContent = texto;
        erro.classList.remove('d-none');
    }

    function esconderErro() {
        var erro = document.getElementById('documentosSugeridosErro');
        if (erro) { erro.classList.add('d-none'); }
    }

    function atualizarPainel(botao) {
        var painel = painelAtual();
        var urlAtualizar = painel ? painel.getAttribute('data-url-atualizar') : null;
        if (atualizando || !painel || !urlAtualizar) { return; }
        atualizando = true;

        var rotulo = botao.innerHTML;
        botao.disabled = true;
        botao.innerHTML = '<i class="bi bi-arrow-repeat" aria-hidden="true"></i>' + escapar(BJ_T.t('pasta_documentos.js.sugeridos_atualizando'));
        painel.setAttribute('aria-busy', 'true');
        esconderErro();

        fetch(urlAtualizar, {
            method: 'GET',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            redirect: 'manual',
            credentials: 'same-origin'
        }).then(function (r) {
            if (!r.ok) { throw new Error('http ' + r.status); }
            return r.text();
        }).then(function (html) {
            var molde = document.createElement('template');
            molde.innerHTML = html.trim();
            var novo = molde.content.querySelector('#documentosSugeridos');
            if (!novo) { throw new Error('painel ausente'); }

            // Mantém aberto: quem clicou em Atualizar estava com o painel aberto.
            novo.classList.remove('d-none');
            // A "Organização sugerida" aberta continua aberta depois da troca.
            var orgAberta = painel.querySelector('#documentosSugeridosPastas:not([hidden])');
            painel.replaceWith(novo);
            var orgBotao = document.getElementById('btnDocumentosSugeridosOrganizacao');
            if (orgAberta && orgBotao) { alternarOrganizacao(orgBotao); }
            var novoBotao = document.getElementById('btnDocumentosSugeridosAtualizar');
            if (novoBotao) { novoBotao.focus(); }
        }).catch(function () {
            // O painel antigo fica; só volta o botão e aparece a mensagem.
            painel.removeAttribute('aria-busy');
            botao.disabled = false;
            botao.innerHTML = rotulo;
            mostrarErro(BJ_T.t('pasta_documentos.js.sugeridos_erro_atualizar'));
            botao.focus();
        }).then(function () {
            atualizando = false;
        });
    }

    function escapar(texto) {
        var d = document.createElement('div');
        d.textContent = texto;
        return d.innerHTML;
    }

    function alternarOrganizacao(orgBotao) {
        var orgLista = document.getElementById('documentosSugeridosPastas');
        if (!orgLista) { return; }
        var abrir = orgLista.hidden;
        orgLista.hidden = !abrir;
        orgBotao.setAttribute('aria-expanded', abrir ? 'true' : 'false');
        var seta = orgBotao.querySelector('.bi');
        if (seta) { seta.className = 'bi ' + (abrir ? 'bi-chevron-down' : 'bi-chevron-right'); }
    }

    function adicionar(titulo) {
        var painel = painelAtual();
        var url = painel.getAttribute('data-url-adicionar');
        var token = painel.getAttribute('data-csrf');
        var fd = new FormData();
        fd.append('titulo', titulo);
        fd.append('_token', token);

        return fetch(url, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
            credentials: 'same-origin'
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (dados) {
                if (!r.ok || !dados.ok) {
                    throw new Error(dados.erro || BJ_T.t('pasta_documentos.js.sugeridos_erro_adicionar', { titulo: titulo }));
                }
                return dados;
            });
        });
    }

    function recarregarNaAbaDocumentos() {
        if (window.location.hash !== '#documentos') {
            window.location.hash = 'documentos';
        }
        window.location.reload();
    }

    function adicionarEmSerie(titulos, gatilho) {
        if (!titulos.length) { return; }
        if (gatilho) { gatilho.disabled = true; }
        esconderErro();

        var gravados = 0;
        var fila = titulos.reduce(function (anterior, titulo) {
            return anterior.then(function () {
                return adicionar(titulo).then(function () { gravados++; });
            });
        }, Promise.resolve());

        fila.then(recarregarNaAbaDocumentos).catch(function (e) {
            mostrarErro(e.message);
            if (gravados > 0) {
                // O que já entrou no checklist tem de aparecer: recarrega depois de dar tempo de ler.
                setTimeout(recarregarNaAbaDocumentos, 2500);
                return;
            }
            if (gatilho) { gatilho.disabled = false; }
        });
    }

    // "Origem: Decisão de dd/mm/aaaa" (dc L2149, `abrirOrigem`): vai para a aba Push e abre o teor
    // daquela publicação no acordeão que já existe (o cabeçalho `.ps-push-cab` carrega o
    // `_push_teor`). Sem o acordeão na página, segue o link (aba Push da pasta).
    function abrirOrigem(link, ev) {
        var id        = link.getAttribute('data-push-id');
        var gatilho   = document.getElementById('push-tab');
        var cabecalho = id ? document.querySelector('.ps-push-cab[aria-controls="push-teor-' + id + '"]') : null;
        if (!gatilho || !cabecalho || !window.bootstrap) { return; }

        ev.preventDefault();

        function abrirTeor() {
            if (cabecalho.getAttribute('aria-expanded') !== 'true') { cabecalho.click(); }
            cabecalho.scrollIntoView({ block: 'start', behavior: 'smooth' });
            cabecalho.focus({ preventScroll: true });
        }

        if (gatilho.classList.contains('active')) {
            abrirTeor();
            return;
        }
        gatilho.addEventListener('shown.bs.tab', abrirTeor, { once: true });
        bootstrap.Tab.getOrCreateInstance(gatilho).show();
    }

    document.addEventListener('click', function (ev) {
        var painel = painelAtual();
        if (!painel || !ev.target.closest) { return; }

        var fechar = ev.target.closest('#btnDocumentosSugeridosFechar');
        if (fechar && painel.contains(fechar)) {
            abrirPainel(false);
            var botao = document.getElementById('btnDocumentosSugeridos');
            if (botao) { botao.focus(); }
            return;
        }

        var atualizar = ev.target.closest('#btnDocumentosSugeridosAtualizar');
        if (atualizar && painel.contains(atualizar)) {
            atualizarPainel(atualizar);
            return;
        }

        var org = ev.target.closest('#btnDocumentosSugeridosOrganizacao');
        if (org && painel.contains(org)) {
            alternarOrganizacao(org);
            return;
        }

        var origem = ev.target.closest('.ds-sug-origem');
        if (origem && painel.contains(origem)) {
            abrirOrigem(origem, ev);
            return;
        }

        var um = ev.target.closest('.ds-sug-add-um');
        if (um && painel.contains(um)) {
            adicionarEmSerie([um.getAttribute('data-titulo')], um);
            return;
        }

        var todos = ev.target.closest('.ds-sug-add-todos');
        if (todos && painel.contains(todos)) {
            var titulos = [];
            try { titulos = JSON.parse(todos.getAttribute('data-titulos') || '[]'); } catch (e) { titulos = []; }
            adicionarEmSerie(titulos, todos);
        }
    });
}());
