/* =============================================================================
   Checklist de documentação da aba Documentos da pasta
   (templates/pasta/_documentos_checklist.html.twig; desenho 02 - EXPEDIENTES 1.2.3,
   dc L2079-2179).

   Extraído do bloco inline da pasta/show, com o MESMO comportamento e os MESMOS ids:
     - marcar/desmarcar (POST /pasta/{id}/checklist/{item}/toggle);
     - modo de edição (✎): remover, renomear com duplo clique, reordenar arrastando a alça
       (SortableJS, carregado antes deste arquivo);
     - adicionar (+): faixa com campo; Enter confirma, Esc cancela;
     - modelos do escritório: listar, aplicar, salvar, renomear, excluir;
     - selo "N/M itens" e barra de progresso sempre juntos;
     - interruptor "Ativo" (desativar com motivo / reativar): bloco próprio no fim do
       arquivo, porque com o checklist desativado não há #checklistLista.

   O que mudou na extração: o id da pasta e o token vêm de `data-*` de #pexChecklist (o
   arquivo é estático); toda linha nasce por createElement/textContent (título de item e
   nome de modelo são dado do usuário — só textContent, nunca HTML cru); o estado "concluído" mora em
   `data-concluido` em vez de ser deduzido da cor do ícone.

   Selo "sem anexo": a regra é do SERVIDOR (ConferenciaDeAnexosDoChecklist) e chega em
   `data-tem-anexo`. Aqui só se mostra ou esconde o selo conforme o item é marcado. Item
   criado ou renomeado nesta tela não tem conferência até recarregar — não se duplica a
   regra no navegador (duas cópias da mesma regra divergem).

   Nenhum estado guardado no navegador: tudo é gravado no servidor.

   E7: as perguntas (excluir item, substituir e excluir modelo) saem na janela da tela
   (pasta-dialogos.js `confirmarUIPs`, regra do desenho: vermelha para perigo). Sem ela, o
   confirm do navegador com o mesmo texto. Nada é enviado antes do "sim".
   ============================================================================= */
(function () {
    'use strict';

    function perguntar(mensagem, perigo) {
        return window.confirmarUIPs
            ? window.confirmarUIPs(mensagem, perigo)
            : Promise.resolve(window.confirm(mensagem.replace(/^[^\n]*\n/, '')));
    }

    var raiz  = document.getElementById('pexChecklist');
    var lista = document.getElementById('checklistLista');
    if (!raiz || !lista) { return; }

    // DOC-118: a flag `podeEditar` do explorador (permissão de EDITAR a pasta e pasta fora da
    // lápide, decidida no servidor) chega em `data-pode-editar` do #pexExplorador. Sem ela, os
    // controles de escrita (✎, +, modelos, alça, marcar) saem antes de qualquer listener: o
    // checklist só se olha.
    var explorador = document.getElementById('pexExplorador');
    if (!explorador || explorador.getAttribute('data-pode-editar') !== '1') {
        ['btnChecklistEditar', 'btnChecklistAdicionar', 'checklistFormAdicionar', 'btnChecklistModelos', 'checklistModelosPainel'].forEach(function (id) {
            var n = document.getElementById(id);
            if (n) { n.remove(); }
        });
        lista.querySelectorAll('.checklist-drag-handle').forEach(function (n) { n.remove(); });
        lista.querySelectorAll('.js-checklist-toggle').forEach(function (b) {
            b.disabled = true;
            b.setAttribute('aria-disabled', 'true');
            b.removeAttribute('title');
        });
        return;
    }

    var PASTA_ID    = raiz.getAttribute('data-pasta-id');
    var CSRF_PASTA  = raiz.getAttribute('data-csrf-pasta');
    var URL_ADD     = '/pasta/' + PASTA_ID + '/checklist';
    var URL_REORDER = '/pasta/' + PASTA_ID + '/checklist/reordenar';
    function URL_TOGGLE(id) { return '/pasta/' + PASTA_ID + '/checklist/' + id + '/toggle'; }
    function URL_EDIT(id)   { return '/pasta/' + PASTA_ID + '/checklist/' + id + '/editar'; }
    function URL_DELETE(id) { return '/pasta/' + PASTA_ID + '/checklist/' + id + '/excluir'; }

    var badge         = document.getElementById('checklistBadge');
    var barra         = document.getElementById('checklistBarra');
    var btnEditar     = document.getElementById('btnChecklistEditar');
    var btnAdicionar  = document.getElementById('btnChecklistAdicionar');
    var formAdicionar = document.getElementById('checklistFormAdicionar');
    var inputNovo     = document.getElementById('checklistNovoTitulo');
    var btnSalvarNovo = document.getElementById('btnChecklistSalvarNovo');
    var erroNovo      = document.getElementById('checklistErroNovo');

    var modoEdicao = false;
    var sortable   = null;

    function el(tag, classe, texto) {
        var e = document.createElement(tag);
        if (classe) { e.className = classe; }
        if (texto !== undefined && texto !== null) { e.textContent = texto; }
        return e;
    }

    function icone(classe) {
        var i = el('i', 'bi ' + classe);
        i.setAttribute('aria-hidden', 'true');
        return i;
    }

    function itens() {
        return lista.querySelectorAll('.checklist-item');
    }

    // ── Selo "N/M itens" + barra ──────────────────────────────────────────────

    function atualizarBadge() {
        var todos      = itens();
        var total      = todos.length;
        var concluidos = [].filter.call(todos, function (li) { return li.dataset.concluido === '1'; }).length;
        // 0/0 NÃO é completo: é documentação não listada, não conferida.
        var completo = total > 0 && concluidos === total;

        if (badge) {
            badge.textContent = BJ_T.t('pasta_scripts.js.checklist.selo_itens', { concluidos: concluidos, total: total });
            badge.className   = 'pex-ck-selo ' + (completo ? 'completo' : 'incompleto');
        }

        // A barra vive no mesmo lugar que a contagem; atualizar uma e esquecer a
        // outra deixaria as duas dizendo coisas diferentes na mesma linha.
        if (barra) {
            barra.className   = 'pex-ck-barra-fill ' + (completo ? 'completo' : 'incompleto');
            barra.style.width = (total > 0 ? Math.round(concluidos / total * 100) : 0) + '%';
            var trilho = barra.parentElement;
            if (trilho) {
                trilho.setAttribute('aria-valuenow', concluidos);
                trilho.setAttribute('aria-valuemax', total);
            }
        }
    }

    function aplicarEstado(li, concluido) {
        var toggle = li.querySelector('.js-checklist-toggle');
        li.dataset.concluido = concluido ? '1' : '0';
        li.classList.toggle('concluido', concluido);
        if (toggle) {
            toggle.setAttribute('aria-pressed', concluido ? 'true' : 'false');
            toggle.title = concluido ? BJ_T.t('pasta_scripts.js.checklist.marcar_pendente') : BJ_T.t('pasta_scripts.js.checklist.marcar_concluido');
        }
        // O selo só existe quando o servidor conferiu e não achou arquivo; aparece com o item marcado.
        var selo = li.querySelector('.pex-ck-sem-anexo');
        if (selo) { selo.hidden = !concluido; }
    }

    function mostrarVazio() {
        if (lista.querySelector('.checklist-item') || document.getElementById('checklistVazio')) { return; }
        var vazio = el('li', 'pex-ck-vazio');
        vazio.id = 'checklistVazio';
        vazio.appendChild(document.createTextNode(BJ_T.t('pasta_scripts.js.checklist.vazio_antes')));
        vazio.appendChild(icone('bi-plus-lg'));
        vazio.appendChild(document.createTextNode(BJ_T.t('pasta_scripts.js.checklist.vazio_depois')));
        lista.appendChild(vazio);
    }

    function removerVazio() {
        var vazio = document.getElementById('checklistVazio');
        if (vazio) { vazio.remove(); }
    }

    // ── Marcar / desmarcar ───────────────────────────────────────────────────

    lista.addEventListener('click', function (e) {
        var btn = e.target.closest('.js-checklist-toggle');
        if (!btn || !lista.contains(btn)) { return; }
        // No modo de edição o clique é de remover/renomear/arrastar, não de marcar: o
        // duplo clique que abre o renomear seria, antes, dois toggles.
        if (modoEdicao) { return; }

        var li = btn.closest('.checklist-item');
        btn.disabled = true;

        var fd = new FormData();
        fd.append('_token', li.dataset.csrfItem);

        fetch(URL_TOGGLE(li.dataset.itemId), {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.ok) { throw new Error(data.erro || BJ_T.t('pasta_scripts.js.checklist.erro')); }
            aplicarEstado(li, !!data.concluido);
            atualizarBadge();
        })
        .catch(function (err) { console.error('Erro no toggle:', err); })
        .finally(function () { btn.disabled = false; });
    });

    // ── Modo edição ──────────────────────────────────────────────────────────

    function aplicarModoEdicaoNoItem(li) {
        li.querySelector('.checklist-drag-handle').classList.toggle('d-none', !modoEdicao);
        li.querySelector('.js-checklist-excluir').classList.toggle('d-none', !modoEdicao);
    }

    btnEditar.addEventListener('click', function () {
        modoEdicao = !modoEdicao;
        btnEditar.classList.toggle('active', modoEdicao);
        btnEditar.setAttribute('aria-pressed', modoEdicao ? 'true' : 'false');
        btnEditar.title = modoEdicao ? BJ_T.t('pasta_scripts.js.checklist.concluir_edicao') : BJ_T.t('pasta_scripts.js.checklist.editar_checklist');
        lista.classList.toggle('editando', modoEdicao);

        itens().forEach(aplicarModoEdicaoNoItem);

        if (modoEdicao && typeof window.Sortable === 'function') {
            sortable = new window.Sortable(lista, {
                handle: '.checklist-drag-handle',
                draggable: '.checklist-item',
                animation: 150,
                onEnd: function () {
                    var ids = [].map.call(itens(), function (li) {
                        return parseInt(li.dataset.itemId, 10);
                    });
                    fetch(URL_REORDER, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify({ ids: ids, _token: CSRF_PASTA }),
                    })
                    .catch(function (err) { console.error('Erro ao reordenar:', err); });
                },
            });
        } else if (sortable) {
            sortable.destroy();
            sortable = null;
        }
    });

    // ── Renomear (duplo clique no modo de edição) ────────────────────────────

    lista.addEventListener('dblclick', function (e) {
        if (!modoEdicao) { return; }
        var li = e.target.closest('.checklist-item');
        if (!li || e.target.closest('.js-checklist-excluir')) { return; }

        var toggle = li.querySelector('.js-checklist-toggle');
        var input  = li.querySelector('.checklist-item-input');
        toggle.classList.add('d-none');
        input.classList.remove('d-none');
        input.focus();
        input.select();
    });

    lista.addEventListener('keydown', function (e) {
        var input = e.target.closest ? e.target.closest('.checklist-item-input') : null;
        if (!input) { return; }
        if (e.key === 'Enter')  { e.preventDefault(); salvarEdicaoItem(input); }
        if (e.key === 'Escape') { cancelarEdicaoItem(input); }
    });

    lista.addEventListener('blur', function (e) {
        var input = e.target.closest ? e.target.closest('.checklist-item-input') : null;
        if (input && !input.classList.contains('d-none')) { salvarEdicaoItem(input); }
    }, true);

    function salvarEdicaoItem(input) {
        // Guarda de requisição em voo: Enter salva e, enquanto o POST não volta, o blur (clique
        // fora, troca de foco) chamaria de novo — dois POSTs do mesmo renomear.
        if (input.dataset.salvando === '1') { return; }

        var li     = input.closest('.checklist-item');
        var titulo = input.value.trim();

        if (titulo === '') { cancelarEdicaoItem(input); return; }

        input.dataset.salvando = '1';

        var fd = new FormData();
        fd.append('titulo', titulo);
        fd.append('_token', li.dataset.csrfItem);

        fetch(URL_EDIT(li.dataset.itemId), {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.ok) { throw new Error(data.erro || BJ_T.t('pasta_scripts.js.checklist.erro')); }
            li.querySelector('.checklist-item-titulo').textContent = data.titulo;
            input.value = data.titulo;
            cancelarEdicaoItem(input);
        })
        .catch(function (err) {
            console.error('Erro ao editar item:', err);
            cancelarEdicaoItem(input);
        })
        .finally(function () { delete input.dataset.salvando; });
    }

    function cancelarEdicaoItem(input) {
        var li = input.closest('.checklist-item');
        input.classList.add('d-none');
        li.querySelector('.js-checklist-toggle').classList.remove('d-none');
    }

    // ── Remover ──────────────────────────────────────────────────────────────

    lista.addEventListener('click', function (e) {
        var btn = e.target.closest('.js-checklist-excluir');
        if (!btn || !lista.contains(btn)) { return; }

        perguntar(BJ_T.t('pasta_scripts.js.checklist.excluir_item_pergunta'), true).then(function (sim) {
            if (sim && document.contains(btn)) { excluirItem(btn); }
        });
    });

    function excluirItem(btn) {
        var li = btn.closest('.checklist-item');
        var fd = new FormData();
        fd.append('_token', li.dataset.csrfItem);

        fetch(URL_DELETE(li.dataset.itemId), {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.ok) { throw new Error(data.erro || BJ_T.t('pasta_scripts.js.checklist.erro')); }
            li.remove();
            atualizarBadge();
            mostrarVazio();
        })
        .catch(function (err) { console.error('Erro ao excluir item:', err); });
    }

    // ── Adicionar ────────────────────────────────────────────────────────────

    function abrirAdicionar(abrir) {
        formAdicionar.classList.toggle('d-none', !abrir);
        btnAdicionar.setAttribute('aria-expanded', abrir ? 'true' : 'false');
        if (abrir) {
            inputNovo.focus();
            return;
        }
        inputNovo.value = '';
        erroNovo.classList.add('d-none');
    }

    btnAdicionar.addEventListener('click', function () {
        abrirAdicionar(formAdicionar.classList.contains('d-none'));
    });

    btnSalvarNovo.addEventListener('click', salvarNovoItem);

    inputNovo.addEventListener('keydown', function (e) {
        if (e.key === 'Enter')  { e.preventDefault(); salvarNovoItem(); }
        if (e.key === 'Escape') { abrirAdicionar(false); }
    });

    function salvarNovoItem() {
        var titulo = inputNovo.value.trim();
        if (titulo === '') {
            erroNovo.textContent = BJ_T.t('pasta_scripts.js.checklist.titulo_vazio');
            erroNovo.classList.remove('d-none');
            return;
        }

        btnSalvarNovo.disabled = true;
        erroNovo.classList.add('d-none');

        var fd = new FormData();
        fd.append('titulo', titulo);
        fd.append('_token', CSRF_PASTA);

        fetch(URL_ADD, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.ok) { throw new Error(data.erro || BJ_T.t('pasta_scripts.js.checklist.erro')); }
            removerVazio();
            lista.appendChild(criarItemLi(data));
            abrirAdicionar(false);
            atualizarBadge();
        })
        .catch(function (err) {
            erroNovo.textContent = err.message || BJ_T.t('pasta_scripts.js.checklist.erro_adicionar');
            erroNovo.classList.remove('d-none');
        })
        .finally(function () { btnSalvarNovo.disabled = false; });
    }

    /** A mesma linha que o template desenha — sem `data-tem-anexo` (não conferida). */
    function criarItemLi(data) {
        var li = el('li', 'checklist-item pex-ck-item');
        li.dataset.itemId    = data.id;
        li.dataset.csrfItem  = data.csrfItem;
        li.dataset.concluido = '0';

        var alca = el('span', 'checklist-drag-handle pex-ck-alca d-none');
        alca.title = BJ_T.t('pasta_scripts.js.checklist.arrastar');
        alca.setAttribute('aria-hidden', 'true');
        alca.appendChild(icone('bi-grip-vertical'));

        var toggle = el('button', 'pex-ck-linha js-checklist-toggle');
        toggle.type = 'button';
        var caixa = el('span', 'pex-ck-caixa');
        caixa.setAttribute('aria-hidden', 'true');
        caixa.appendChild(icone('bi-check2'));
        toggle.appendChild(caixa);
        toggle.appendChild(el('span', 'checklist-item-titulo pex-ck-texto', data.titulo));

        var input = el('input', 'checklist-item-input pex-ck-renomear d-none');
        input.type      = 'text';
        input.value     = data.titulo;
        input.maxLength = 255;
        input.setAttribute('aria-label', BJ_T.t('pasta_scripts.js.checklist.renomear_item'));

        var remover = el('button', 'pex-ck-remover js-checklist-excluir d-none');
        remover.type  = 'button';
        remover.title = BJ_T.t('pasta_scripts.js.checklist.remover_item');
        remover.setAttribute('aria-label', BJ_T.t('pasta_scripts.js.checklist.remover_item'));
        remover.appendChild(icone('bi-trash3'));

        li.appendChild(alca);
        li.appendChild(toggle);
        li.appendChild(input);
        li.appendChild(remover);

        aplicarEstado(li, !!data.concluido);
        aplicarModoEdicaoNoItem(li);

        return li;
    }

    // ── Modelos de checklist ─────────────────────────────────────────────────
    //
    // No mesmo IIFE de propósito: aplicar um modelo insere itens na mesma lista e
    // precisa das mesmas peças (`criarItemLi`, `atualizarBadge`, `modoEdicao`).
    // Duplicá-las num bloco separado é como as duas metades de uma tela divergem.

    var painelModelos = document.getElementById('checklistModelosPainel');
    var btnModelos    = document.getElementById('btnChecklistModelos');

    if (!painelModelos || !btnModelos) { return; }

    var listaModelos      = document.getElementById('checklistModelosLista');
    var modelosVazio      = document.getElementById('checklistModelosVazio');
    var modelosCarregando = document.getElementById('checklistModelosCarregando');
    var modelosErro       = document.getElementById('checklistModelosErro');
    var modelosAviso      = document.getElementById('checklistModelosAviso');
    var inputNomeModelo   = document.getElementById('checklistModeloNome');
    var btnSalvarModelo   = document.getElementById('btnChecklistModeloSalvar');
    var btnFecharModelos  = document.getElementById('btnChecklistModelosFechar');

    var URL_MODELOS_LISTAR = painelModelos.dataset.urlListar;
    var URL_MODELOS_SALVAR = painelModelos.dataset.urlSalvar;
    var CSRF_MODELOS_PASTA = painelModelos.dataset.csrfPasta;

    function URL_MODELO_APLICAR(id)  { return URL_MODELOS_LISTAR + '/' + id + '/aplicar'; }
    function URL_MODELO_RENOMEAR(id) { return URL_MODELOS_LISTAR + '/' + id + '/renomear'; }
    function URL_MODELO_EXCLUIR(id)  { return URL_MODELOS_LISTAR + '/' + id + '/excluir'; }

    var modelosCarregados = false;

    function mostrarErroModelos(msg) {
        modelosAviso.classList.add('d-none');
        modelosErro.textContent = msg;
        modelosErro.classList.remove('d-none');
    }

    function mostrarAvisoModelos(msg) {
        modelosErro.classList.add('d-none');
        modelosAviso.textContent = msg;
        modelosAviso.classList.remove('d-none');
    }

    function limparRecados() {
        modelosErro.classList.add('d-none');
        modelosAviso.classList.add('d-none');
    }

    // Erro do servidor vem como JSON com `erro`; fora isso, a mensagem genérica.
    function lerResposta(r) {
        return r.json()
            .catch(function () { throw new Error(BJ_T.t('pasta_scripts.js.checklist.erro_comunicacao')); })
            .then(function (data) {
                if (!r.ok) { throw new Error(data.erro || data.mensagem || BJ_T.t('pasta_scripts.js.checklist.erro_ponto')); }
                return data;
            });
    }

    function botaoModelo(classe, rotulo, titulo, classeIcone) {
        var b = el('button', classe);
        b.type = 'button';
        if (titulo) { b.title = titulo; }
        if (classeIcone) { b.appendChild(icone(classeIcone)); }
        if (rotulo) { b.appendChild(document.createTextNode(rotulo)); }
        return b;
    }

    function renderModelos(modelos) {
        listaModelos.textContent = '';
        modelosVazio.classList.toggle('d-none', modelos.length > 0);

        modelos.forEach(function (modelo) {
            var li = el('li', 'pex-modelo');
            li.dataset.modeloId = modelo.id;
            li.dataset.csrf     = modelo.csrf;

            var info = el('div', 'pex-modelo-info');
            var nome = el('span', 'pex-modelo-nome', modelo.nome);
            nome.title = (modelo.itens || []).join(' · ');
            var qtd = el('span', 'pex-modelo-qtd', modelo.totalItens === 1 ? BJ_T.t('pasta_scripts.js.checklist.modelo_itens_um', { total: modelo.totalItens }) : BJ_T.t('pasta_scripts.js.checklist.modelo_itens_varios', { total: modelo.totalItens }));
            var input = el('input', 'pex-modelo-input form-control form-control-sm d-none');
            input.type      = 'text';
            input.value     = modelo.nome;
            input.maxLength = 120;
            info.appendChild(nome);
            info.appendChild(qtd);
            info.appendChild(input);

            var acoes = el('div', 'pex-modelo-acoes');
            acoes.appendChild(botaoModelo('pex-modelo-aplicar js-modelo-aplicar', BJ_T.t('pasta_scripts.js.checklist.aplicar'), null, null));
            acoes.appendChild(botaoModelo('pex-modelo-icone js-modelo-renomear', null, BJ_T.t('pasta_scripts.js.checklist.renomear_modelo'), 'bi-pencil'));
            acoes.appendChild(botaoModelo('pex-modelo-icone perigo js-modelo-excluir', null, BJ_T.t('pasta_scripts.js.checklist.excluir_modelo'), 'bi-trash'));

            li.appendChild(info);
            li.appendChild(acoes);
            listaModelos.appendChild(li);
        });
    }

    function carregarModelos() {
        modelosCarregando.classList.remove('d-none');
        modelosVazio.classList.add('d-none');

        return fetch(URL_MODELOS_LISTAR, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(lerResposta)
            .then(function (data) {
                renderModelos(data.modelos || []);
                modelosCarregados = true;
            })
            .catch(function (err) { mostrarErroModelos(err.message || BJ_T.t('pasta_scripts.js.checklist.erro_carregar_modelos')); })
            .finally(function () { modelosCarregando.classList.add('d-none'); });
    }

    btnModelos.addEventListener('click', function () {
        var abrindo = painelModelos.classList.contains('d-none');

        painelModelos.classList.toggle('d-none', !abrindo);
        btnModelos.classList.toggle('active', abrindo);
        btnModelos.setAttribute('aria-expanded', abrindo ? 'true' : 'false');

        if (abrindo && !modelosCarregados) { carregarModelos(); }
    });

    btnFecharModelos.addEventListener('click', function () {
        painelModelos.classList.add('d-none');
        btnModelos.classList.remove('active');
        btnModelos.setAttribute('aria-expanded', 'false');
    });

    // ── Salvar o checklist desta pasta como modelo ───────────────────────────

    function salvarModelo(substituir) {
        var nome = inputNomeModelo.value.trim();

        if (nome === '') {
            mostrarErroModelos(BJ_T.t('pasta_scripts.js.checklist.modelo_sem_nome'));
            return;
        }

        btnSalvarModelo.disabled = true;
        limparRecados();

        var fd = new FormData();
        fd.append('nome', nome);
        fd.append('_token', CSRF_MODELOS_PASTA);
        if (substituir) { fd.append('substituir', '1'); }

        fetch(URL_MODELOS_SALVAR, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
        })
        .then(function (r) {
            // 409 = o escritório já tem um modelo com esse nome. É a única resposta de
            // erro que vira PERGUNTA em vez de recado: sem ela não haveria como corrigir
            // um modelo salvo errado, só excluir e refazer.
            if (r.status === 409) {
                return r.json().then(function (data) {
                    // Outra conta entrou no navegador (ContaDaPaginaListener): é recado, não pergunta.
                    if (data.codigo === 'conta_trocada') { throw new Error(data.erro); }
                    // Substituir apaga os itens do modelo existente: janela vermelha, com título próprio.
                    perguntar(BJ_T.t('pasta_scripts.js.checklist.substituir_pergunta', { nome: data.nome }), true)
                        .then(function (sim) { if (sim) { salvarModelo(true); } });
                    return null;
                });
            }
            return lerResposta(r);
        })
        .then(function (data) {
            if (!data) { return; }
            inputNomeModelo.value = '';
            mostrarAvisoModelos(BJ_T.t('pasta_scripts.js.checklist.modelo_salvo', { nome: data.modelo.nome, total: data.modelo.totalItens }));
            return carregarModelos();
        })
        .catch(function (err) { mostrarErroModelos(err.message || BJ_T.t('pasta_scripts.js.checklist.erro_salvar_modelo')); })
        .finally(function () { btnSalvarModelo.disabled = false; });
    }

    btnSalvarModelo.addEventListener('click', function () { salvarModelo(false); });

    inputNomeModelo.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); salvarModelo(false); }
    });

    // ── Aplicar / renomear / excluir ─────────────────────────────────────────

    listaModelos.addEventListener('click', function (e) {
        var li = e.target.closest('.pex-modelo');
        if (!li) { return; }

        if (e.target.closest('.js-modelo-aplicar'))  { aplicarModelo(li); return; }
        if (e.target.closest('.js-modelo-renomear')) { abrirRenomear(li);  return; }
        if (e.target.closest('.js-modelo-excluir'))  { excluirModelo(li); }
    });

    function aplicarModelo(li) {
        var btn = li.querySelector('.js-modelo-aplicar');
        btn.disabled = true;
        limparRecados();

        var fd = new FormData();
        fd.append('_token', li.dataset.csrf);

        fetch(URL_MODELO_APLICAR(li.dataset.modeloId), {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
        })
        .then(lerResposta)
        .then(function (data) {
            if (data.criados.length > 0) { removerVazio(); }

            data.criados.forEach(function (item) { lista.appendChild(criarItemLi(item)); });
            atualizarBadge();

            mostrarAvisoModelos(recadoDoAplicar(data));
        })
        .catch(function (err) { mostrarErroModelos(err.message || BJ_T.t('pasta_scripts.js.checklist.erro_aplicar_modelo')); })
        .finally(function () { btn.disabled = false; });
    }

    // O que já existia é CONTADO, não escondido: sem esse número, aplicar um modelo
    // cujos itens a pasta já tinha pareceria um botão que não fez nada.
    function recadoDoAplicar(data) {
        if (data.totalCriados === 0 && data.totalIgnorados > 0) {
            return BJ_T.t('pasta_scripts.js.checklist.nada_a_adicionar', { nome: data.nome });
        }

        var recado = data.totalCriados === 1
            ? BJ_T.t('pasta_scripts.js.checklist.criados_um', { total: data.totalCriados })
            : BJ_T.t('pasta_scripts.js.checklist.criados_varios', { total: data.totalCriados });

        if (data.totalIgnorados > 0) {
            recado = data.totalIgnorados === 1
                ? BJ_T.t('pasta_scripts.js.checklist.ignorados_um', { recado: recado, total: data.totalIgnorados })
                : BJ_T.t('pasta_scripts.js.checklist.ignorados_varios', { recado: recado, total: data.totalIgnorados });
        }

        return BJ_T.t('pasta_scripts.js.checklist.recado_fim', { recado: recado });
    }

    function abrirRenomear(li) {
        var input = li.querySelector('.pex-modelo-input');
        li.querySelector('.pex-modelo-nome').classList.add('d-none');
        li.querySelector('.pex-modelo-qtd').classList.add('d-none');
        input.classList.remove('d-none');
        input.focus();
        input.select();
    }

    function fecharRenomear(li) {
        li.querySelector('.pex-modelo-input').classList.add('d-none');
        li.querySelector('.pex-modelo-nome').classList.remove('d-none');
        li.querySelector('.pex-modelo-qtd').classList.remove('d-none');
    }

    listaModelos.addEventListener('keydown', function (e) {
        var input = e.target.closest('.pex-modelo-input');
        if (!input) { return; }

        var li = input.closest('.pex-modelo');
        if (e.key === 'Escape') { input.value = li.querySelector('.pex-modelo-nome').textContent.trim(); fecharRenomear(li); }
        if (e.key === 'Enter')  { e.preventDefault(); salvarRenomear(li); }
    });

    function salvarRenomear(li) {
        var input = li.querySelector('.pex-modelo-input');
        var nome  = input.value.trim();

        if (nome === '') { fecharRenomear(li); return; }

        limparRecados();

        var fd = new FormData();
        fd.append('nome', nome);
        fd.append('_token', li.dataset.csrf);

        fetch(URL_MODELO_RENOMEAR(li.dataset.modeloId), {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
        })
        .then(lerResposta)
        .then(function (data) {
            li.querySelector('.pex-modelo-nome').textContent = data.nome;
            input.value = data.nome;
            fecharRenomear(li);
        })
        .catch(function (err) {
            mostrarErroModelos(err.message || BJ_T.t('pasta_scripts.js.checklist.erro_renomear_modelo'));
            fecharRenomear(li);
        });
    }

    function excluirModelo(li) {
        var nome = li.querySelector('.pex-modelo-nome').textContent.trim();

        perguntar(BJ_T.t('pasta_scripts.js.checklist.excluir_modelo_pergunta', { nome: nome }), true).then(function (sim) {
            if (sim && document.contains(li)) { excluirModeloConfirmado(li); }
        });
    }

    function excluirModeloConfirmado(li) {
        limparRecados();

        var fd = new FormData();
        fd.append('_token', li.dataset.csrf);

        fetch(URL_MODELO_EXCLUIR(li.dataset.modeloId), {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
        })
        .then(lerResposta)
        .then(function () {
            li.remove();
            modelosVazio.classList.toggle('d-none', listaModelos.children.length > 0);
        })
        .catch(function (err) { mostrarErroModelos(err.message || BJ_T.t('pasta_scripts.js.checklist.erro_excluir_modelo')); });
    }
}());

/* =============================================================================
   Interruptor "Ativo" do checklist (DOC-73; dc L2093-2117, `ckcVals` L4047-4079).

   Bloco separado de propósito: com o checklist DESATIVADO o corpo (e #checklistLista)
   não é desenhado, e o bloco de cima sai cedo. Este só precisa de #pexChecklist.

   - Ativo: o interruptor abre a confirmação (#checklistDesativarPainel). O motivo é
     obrigatório: "Desativar" só habilita depois de escolher um dos quatro.
     "Manter ativo" fecha; "Atualizar o checklist" fecha e abre as sugestões.
   - Desativado: o interruptor e o "Reativar" reativam direto (ckReativar, L4084).
   - Grava em POST /pasta/{id}/checklist/estado {_token, ativo, motivo} e recarrega na
     aba Documentos: o estado (quem, quando, motivo) volta do servidor, sem montar a
     faixa aqui.
   ============================================================================= */
(function () {
    'use strict';

    var raiz = document.getElementById('pexChecklist');
    if (!raiz) { return; }

    var url    = raiz.getAttribute('data-url-estado');
    var token  = raiz.getAttribute('data-csrf-pasta');
    var ativo  = raiz.getAttribute('data-checklist-ativo') === '1';
    var botao  = document.getElementById('btnChecklistEstado');
    var painel = document.getElementById('checklistDesativarPainel');
    var erro   = document.getElementById('checklistEstadoErro');
    var reativ = document.getElementById('btnChecklistReativar');
    var conf   = document.getElementById('btnChecklistDesativar');
    var manter = document.getElementById('btnChecklistManterAtivo');
    var emVez  = document.getElementById('btnChecklistAtualizarEmVez');
    var motivo = '';

    if (!url || !botao) { return; }

    // DOC-118: só leitura — o interruptor, a confirmação e o Reativar saem; o estado só se mostra.
    var explorador = document.getElementById('pexExplorador');
    if (!explorador || explorador.getAttribute('data-pode-editar') !== '1') {
        [botao, painel, reativ].forEach(function (n) { if (n) { n.remove(); } });
        return;
    }

    function recarregarNaAbaDocumentos() {
        if (window.location.hash !== '#documentos') {
            window.location.hash = 'documentos';
        }
        window.location.reload();
    }

    function mostrarErro(texto) {
        if (!erro) { return; }
        erro.textContent = texto;
        erro.hidden = false;
    }

    function gravar(ligado, gatilho) {
        var fd = new FormData();
        fd.append('_token', token);
        fd.append('ativo', ligado ? '1' : '0');
        if (!ligado) { fd.append('motivo', motivo); }

        if (gatilho) { gatilho.disabled = true; }
        if (erro) { erro.hidden = true; }

        fetch(url, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
            credentials: 'same-origin'
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (dados) {
                if (!r.ok || !dados.sucesso) {
                    // O listener de somente-leitura (lápide) responde `mensagem`, não `erro`.
                    throw new Error(dados.erro || dados.mensagem || BJ_T.t('pasta_scripts.js.checklist.erro_alterar_checklist'));
                }
                recarregarNaAbaDocumentos();
            });
        }).catch(function (e) {
            mostrarErro(e.message);
            if (gatilho) { gatilho.disabled = gatilho === conf ? motivo === '' : false; }
        });
    }

    function abrirConfirmacao(abrir) {
        if (!painel) { return; }
        painel.hidden = !abrir;
        botao.setAttribute('aria-expanded', abrir ? 'true' : 'false');
        if (!abrir) {
            motivo = '';
            painel.querySelectorAll('.pex-ck-motivo').forEach(function (b) { b.setAttribute('aria-pressed', 'false'); });
            if (conf) { conf.disabled = true; }
            if (erro) { erro.hidden = true; }
        }
    }

    botao.addEventListener('click', function () {
        if (!ativo) {
            gravar(true, botao);
            return;
        }
        abrirConfirmacao(painel ? painel.hidden : false);
    });

    if (reativ) {
        reativ.addEventListener('click', function () { gravar(true, reativ); });
    }

    if (painel) {
        painel.addEventListener('click', function (ev) {
            var escolha = ev.target.closest('.pex-ck-motivo');
            if (!escolha || !painel.contains(escolha)) { return; }
            motivo = escolha.getAttribute('data-motivo') || '';
            painel.querySelectorAll('.pex-ck-motivo').forEach(function (b) {
                b.setAttribute('aria-pressed', b === escolha ? 'true' : 'false');
            });
            if (conf) { conf.disabled = motivo === ''; }
        });
    }

    if (manter) {
        manter.addEventListener('click', function () {
            abrirConfirmacao(false);
            botao.focus();
        });
    }

    if (emVez) {
        emVez.addEventListener('click', function () {
            abrirConfirmacao(false);
            var sugerir = document.getElementById('btnDocumentosSugeridos');
            var sugeridos = document.getElementById('documentosSugeridos');
            if (sugerir && sugeridos && sugeridos.classList.contains('d-none')) { sugerir.click(); }
            if (sugeridos) { sugeridos.scrollIntoView({ block: 'nearest' }); }
        });
    }

    if (conf) {
        conf.addEventListener('click', function () {
            if (motivo === '') { return; }
            gravar(false, conf);
        });
    }
}());
