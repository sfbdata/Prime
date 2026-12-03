/* BlueJus · Lixeira do escritório no Expediente (pedido do Samuel, 03/11/2026; sem desenho).
   O botão "Lixeira" do cabeçalho abre a janela #expLixeira (expediente/_lixeira_modal.html.twig). A lista vem de
   `expediente_lixeira` (JSON, só leitura), uma pasta por grupo, da exclusão mais recente para a mais antiga, só as
   pastas em que quem olha pode restaurar. Cada grupo traz as URLs e o token de lote das rotas que JÁ existem na
   lixeira da pasta; as ações "Restaurar tudo" e "Excluir de vez tudo" leem os itens pela lixeira da própria pasta
   (`urlLixeira`, que já tira o contrato de honorários oculto) e mandam os ids por ela, em lotes de até `tetoPorLote`.
   Nenhuma regra nova aqui: quem decide é o servidor da pasta.
   "Abrir a lixeira da pasta" (03/11/2026, pedido do Samuel) abre AQUI o mesmo modal da lixeira da pasta
   (pasta-lixeira.js: restaurar, excluir de vez, selecionados, abrir o arquivo), sem sair da página; a cada
   leitura da lista o grupo é refeito com a contagem nova (ou sai, se a lixeira da pasta esvaziou). Tudo por createElement/textContent: nome de pasta e
   de pessoa é dado do usuário. */
(function () {
    'use strict';

    const janela = document.getElementById('expLixeira');
    const abrirBtn = document.getElementById('expLixeiraAbrir');
    if (!janela || !abrirBtn) return;

    const el = {
        lista: document.getElementById('expLixeiraLista'),
        vazia: document.getElementById('expLixeiraVazia'),
        aviso: document.getElementById('expLixeiraAviso'),
        mais: document.getElementById('expLixeiraMais'),
    };
    const MINIMO_NA_TELA = 20;          // abaixo disso, a próxima página vem sozinha
    const PAGINAS_SOZINHAS = 4;         // ... até este tanto de páginas seguidas por pedido
    let proximo = null;                 // '' = primeira página; "data|id" = continua depois dela; null = acabou
    let geracao = 0;                    // cada abertura é uma geração: resposta de abertura anterior é descartada
    let teto = 2000;
    let lendo = false;
    let avisoPendente = '';             // mensagem a mostrar quando a lista recarregada chegar (ver recarregarLista)
    let ocupado = false;
    let focoDeVolta = null;
    const vistas = new Set();

    // ------------------------------------------------------------ utilidades ---
    function h(tag, attrs, filhos) {
        const n = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            const v = attrs[k];
            if (v === null || v === undefined || v === false) return;
            if (k === 'text') n.textContent = v;
            else if (k === 'class') n.className = v;
            else if (v === true) n.setAttribute(k, '');
            else n.setAttribute(k, v);
        });
        (filhos || []).forEach(function (f) { if (f) n.appendChild(f); });
        return n;
    }
    function icone(classe) { return h('i', { class: 'bi ' + classe, 'aria-hidden': 'true' }); }
    function inteiro(n) { return Number(n || 0).toLocaleString('pt-BR'); }
    function dataHora(iso) {
        const d = iso ? new Date(iso) : null;
        if (!d || isNaN(d.getTime())) return '';
        return d.toLocaleDateString('pt-BR') + ' ' + d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
    }
    function lerJson(r) { return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok, j: j || {} }; }); }
    function getJson(url) {
        return fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' }).then(lerJson);
    }
    function postJson(url, corpo) {
        return fetch(url, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(corpo),
        }).then(lerJson);
    }
    // Restaurar a pasta: o servidor responde JSON quando o pedido diz que é fetch (X-Requested-With e Accept).
    function postForm(url, corpo) {
        return fetch(url, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
            credentials: 'same-origin',
            body: new URLSearchParams(corpo).toString(),
        }).then(lerJson);
    }
    function avisar(texto, erro) {
        el.aviso.hidden = !texto;
        el.aviso.textContent = texto || '';
        el.aviso.classList.toggle('exp-lix-aviso--erro', !!erro);
    }
    function confirmar(pergunta, perigo) {
        return window.confirmarUIPs ? window.confirmarUIPs(pergunta, perigo) : Promise.resolve(window.confirm(pergunta));
    }

    // --------------------------------------------------------------- abrir ---
    function abrir() {
        focoDeVolta = document.activeElement;
        janela.hidden = false;
        const x = janela.querySelector('.exp-modal-x');
        if (x) x.focus();
        recarregarLista();
    }
    /* Lê a lista do zero. `avisoPendente` é a mensagem que aparece quando a primeira página chega (a
       leitura limpa o aviso): serve para a pasta restaurada que ainda tem documentos na lixeira, que
       volta para a lista como pasta comum. */
    function recarregarLista() {
        el.lista.textContent = '';
        vistas.clear();
        geracao++;
        lendo = false;
        proximo = '';
        el.vazia.hidden = true;
        el.mais.hidden = true;
        avisar(BJ_T.t('expediente.js.lixeira.carregando'));
        lerPagina(PAGINAS_SOZINHAS);
    }
    function fechar() {
        if (janela.hidden) return;
        janela.hidden = true;
        if (focoDeVolta && focoDeVolta.focus) focoDeVolta.focus();
    }
    function confirmacaoAberta() {
        const cf = document.getElementById('psConfirmar');
        return !!cf && !cf.hidden;
    }
    // O modal da lixeira da pasta (Bootstrap) por cima: o Esc é dele.
    function modalDaPastaAberto(e) {
        return document.body.classList.contains('modal-open') || !!(e.target && e.target.closest && e.target.closest('.modal'));
    }
    abrirBtn.addEventListener('click', abrir);
    janela.addEventListener('click', function (e) {
        if (e.target === janela || e.target.closest('.js-lix-fechar')) fechar();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || janela.hidden || confirmacaoAberta() || modalDaPastaAberto(e)) return;
        e.preventDefault();
        // Exclusão em andamento: o Esc não finge cancelar o que já foi ao servidor.
        if (ocupado) return;
        // Com a faixa de confirmação aberta, o Esc só a fecha (como o Cancelar).
        const aberta = el.lista.querySelector('li[data-lix-pasta] .exp-lix-conf');
        if (aberta) cancelarExclusao(aberta.closest('li[data-lix-pasta]')); else fechar();
    });
    el.mais.addEventListener('click', function () { lerPagina(PAGINAS_SOZINHAS); });

    /* Uma página por vez. Pasta sem permissão não vem: com poucas na tela, a próxima página vem sozinha
       (até `sozinhas` páginas), para quem pode restaurar em poucas pastas não ter de clicar à toa. */
    function lerPagina(sozinhas) {
        if (lendo || proximo === null) return;
        lendo = true;
        el.mais.disabled = true;
        const minha = geracao;
        const url = new URL(janela.dataset.url, window.location.href);
        if (proximo) url.searchParams.set('apos', proximo);
        getJson(url.toString()).then(function (res) {
            if (minha !== geracao) return;      // a janela foi reaberta: esta resposta é da lista velha
            if (!res.ok || !res.j.ok) throw new Error(res.j.erro || BJ_T.t('expediente.js.lixeira.erro_carregar'));
            teto = Number(res.j.tetoPorLote) || teto;
            proximo = typeof res.j.proximo === 'string' && res.j.proximo !== '' ? res.j.proximo : null;
            (res.j.grupos || []).forEach(function (g) {
                if (vistas.has(g.pastaId)) return;
                vistas.add(g.pastaId);
                el.lista.appendChild(linhaDoGrupo(g));
            });
            avisar(avisoPendente);
            avisoPendente = '';
            lendo = false;
            if (proximo !== null && sozinhas > 1 && el.lista.children.length < MINIMO_NA_TELA) { lerPagina(sozinhas - 1); return; }
            atualizarRodape();
        }).catch(function (err) {
            if (minha !== geracao) return;
            lendo = false;
            avisar(err.message || BJ_T.t('expediente.js.lixeira.erro_comunicacao'), true);
            atualizarRodape();
        });
    }
    function atualizarRodape() {
        el.mais.hidden = proximo === null;
        el.mais.disabled = false;
        el.vazia.hidden = el.lista.children.length > 0 || proximo !== null;
    }

    // --------------------------------------------------------------- grupo ---
    function quantidade(docs, subs) {
        const a = docs === 1 ? BJ_T.t('expediente.js.lixeira.documentos_um') : BJ_T.t('expediente.js.lixeira.documentos_n', { n: inteiro(docs) });
        const b = subs === 1 ? BJ_T.t('expediente.js.lixeira.subpastas_um') : BJ_T.t('expediente.js.lixeira.subpastas_n', { n: inteiro(subs) });
        if (docs && subs) return BJ_T.t('expediente.js.lixeira.conjunto', { a: a, b: b });
        return subs ? b : a;
    }
    function quando(g) {
        const antiga = dataHora(g.maisAntiga);
        const recente = dataHora(g.maisRecente);
        return antiga === recente ? BJ_T.t('expediente.js.lixeira.excluido_em', { data: recente }) : BJ_T.t('expediente.js.lixeira.excluidos_entre', { antiga: antiga, recente: recente });
    }
    function quem(g) {
        return g.excluidoPor && g.excluidoPor.length ? BJ_T.t('expediente.js.lixeira.por', { nomes: g.excluidoPor.join(', ') }) : BJ_T.t('expediente.js.lixeira.sem_registro');
    }
    function linhaDoGrupo(g) {
        const li = h('li', { class: 'exp-lix-grupo', 'data-lix-pasta': String(g.pastaId) });
        li._grupo = g;
        montarGrupo(li);
        return li;
    }
    function montarGrupo(li) {
        const g = li._grupo;
        const nome = ' · ' + (g.nome || BJ_T.t('expediente.js.lixeira.sem_nome'));
        const escreve = !g.pastaExcluida && g.urlRestaurar && g.csrfLote;
        const restauraPasta = g.pastaExcluida && g.urlRestaurarPasta && g.csrfRestaurarPasta;
        const semItens = g.pastaExcluida && !g.documentos && !g.subpastas;
        li.textContent = '';
        li.appendChild(h('div', { class: 'exp-lix-txt' }, [
            // Em destaque, o que foi excluído (Samuel, 03/12/2026: com a pasta em destaque, achavam que ela tinha sido
            // excluída). A pasta só vem em destaque quando é ela mesma que está excluída.
            h('span', { class: 'exp-lix-titulo', text: g.pastaExcluida
                ? BJ_T.t('expediente.js.lixeira.pasta', { nup: g.nup }) + nome
                : BJ_T.t('expediente.js.lixeira.na_lixeira', { itens: quantidade(g.documentos, g.subpastas) }) }),
            g.pastaExcluida ? null : h('span', { class: 'exp-lix-sub', text: BJ_T.t('expediente.js.lixeira.da_pasta', { nup: g.nup }) + nome }),
            h('span', { class: 'exp-lix-sub', text: semItens || !g.pastaExcluida ? quando(g) : quantidade(g.documentos, g.subpastas) + ' · ' + quando(g) }),
            h('span', { class: 'exp-lix-sub', text: quem(g) }),
            g.pastaExcluida ? h('span', { class: 'exp-lix-lapide', text: BJ_T.t('expediente.js.lixeira.lapide') }) : null,
            modalDaPasta()
                ? h('button', { type: 'button', class: 'exp-lix-link', 'data-lix-acao': 'ver', text: BJ_T.t('expediente.js.lixeira.abrir') })
                : h('a', { class: 'exp-lix-link', href: g.urlPasta, text: BJ_T.t('expediente.js.lixeira.abrir') }),
        ]));
        if (restauraPasta) {
            li.appendChild(h('div', { class: 'exp-lix-acoes' }, [
                h('button', { type: 'button', class: 'exp-btn exp-lix-restaurar-pasta', 'data-lix-acao': 'restaurar-pasta', 'data-tip': BJ_T.t('expediente.js.lixeira.restaurar_pasta_titulo'), disabled: ocupado }, [icone('bi-arrow-counterclockwise'), h('span', { text: BJ_T.t('expediente.js.lixeira.restaurar_pasta') })]),
            ]));
            return;
        }
        if (!escreve) return;
        // Confirmação NA LINHA (dc L.449-450): a faixa troca os botões; quem confirma faz o mesmo que a janela de antes fazia.
        if (li._confirmando) {
            li.appendChild(h('div', { class: 'exp-lix-conf', role: 'alert' }, [
                icone('bi-exclamation-triangle'),
                h('span', { class: 'exp-lix-conf-txt', text: BJ_T.t('expediente.js.lixeira.confirmar_excluir_de_vez', { n: inteiro(g.documentos + g.subpastas) }) }),
                h('button', { type: 'button', class: 'exp-lix-conf-cancelar', 'data-lix-acao': 'excluir-cancelar', text: BJ_T.t('expediente.js.lixeira.confirmar_cancelar'), disabled: ocupado }),
                h('button', { type: 'button', class: 'exp-lix-conf-ok', 'data-lix-acao': 'excluir-confirmar', text: BJ_T.t('expediente.js.lixeira.confirmar_excluir'), disabled: ocupado }),
            ]));
            return;
        }
        li.appendChild(h('div', { class: 'exp-lix-acoes' }, [
            h('button', { type: 'button', class: 'exp-btn exp-lix-restaurar', 'data-lix-acao': 'restaurar', 'data-tip': BJ_T.t('expediente.js.lixeira.restaurar_tudo_titulo'), disabled: ocupado }, [icone('bi-arrow-counterclockwise'), h('span', { text: BJ_T.t('expediente.js.lixeira.restaurar_tudo') })]),
            g.urlExcluirDeVez ? h('button', { type: 'button', class: 'exp-btn exp-lix-excluir-de-vez', 'data-lix-acao': 'excluir', 'data-tip': BJ_T.t('expediente.js.lixeira.excluir_de_vez_titulo'), disabled: ocupado }, [icone('bi-trash3'), h('span', { text: BJ_T.t('expediente.js.lixeira.excluir_de_vez_tudo') })]) : null,
        ]));
    }
    // Sem o modal (script ou Bootstrap ausentes), o link leva à lixeira na própria pasta, como antes.
    function modalDaPasta() { return !!window.BJ_LixeiraDaPasta && !!window.bootstrap; }
    function travar(sim) {
        ocupado = sim;
        el.lista.querySelectorAll('button[data-lix-acao]').forEach(function (b) { b.disabled = sim; });
    }
    el.lista.addEventListener('click', function (e) {
        const b = e.target.closest('button[data-lix-acao]');
        if (!b || ocupado) return;
        const li = b.closest('li[data-lix-pasta]');
        if (!li || !li._grupo) return;
        if (b.dataset.lixAcao === 'ver') abrirLixeiraDaPasta(li);
        else if (b.dataset.lixAcao === 'restaurar-pasta') restaurarPasta(li);
        else if (b.dataset.lixAcao === 'restaurar') restaurarTudo(li);
        else if (b.dataset.lixAcao === 'excluir-cancelar') cancelarExclusao(li);
        else if (b.dataset.lixAcao === 'excluir-confirmar') excluirDeVezTudo(li);
        else pedirExclusao(li);
    });

    /* O mesmo modal da lixeira da pasta, aberto por cima desta janela. As rotas e o token são os do grupo
       (os da lixeira da pasta); lápide só se olha (sem URLs de escrita). Cada leitura da lista refaz o
       grupo; ao fechar, o foco volta ao botão do grupo (ou à janela, se o grupo saiu). */
    function abrirLixeiraDaPasta(li) {
        const g = li._grupo;
        const pastaId = g.pastaId;
        window.BJ_LixeiraDaPasta.abrir({
            urlLixeira:      g.urlLixeira,
            urlRestaurar:    g.pastaExcluida ? '' : (g.urlRestaurar || ''),
            urlExcluirDeVez: g.pastaExcluida ? '' : (g.urlExcluirDeVez || ''),
            csrfLote:        g.csrfLote || '',
            pastaExcluida:   !!g.pastaExcluida,
            titulo:          BJ_T.t('expediente.js.lixeira.pasta', { nup: g.nup }) + ' · ' + (g.nome || BJ_T.t('expediente.js.lixeira.sem_nome')),
            teto:            teto,
            listaAoFechar:   false,
            aoLer:           function (itens) { if (li.isConnected) atualizarGrupo(li, itens); },
            aoFechar:        function () {
                const atual = el.lista.querySelector('li[data-lix-pasta="' + String(pastaId) + '"] button[data-lix-acao="ver"]');
                const volta = atual || janela.querySelector('.exp-modal-x');
                if (volta) volta.focus({ preventScroll: true });
            },
        });
    }

    // ------------------------------------------------------------- ações ---
    function itensDaPasta(g) {
        return getJson(g.urlLixeira).then(function (res) {
            if (!res.ok || !res.j.ok) throw new Error(res.j.erro || BJ_T.t('expediente.js.lixeira.erro_carregar'));
            return res.j.itens || [];
        });
    }
    /* A raiz de cada bloco, pelo mesmo critério da lixeira da pasta (`arvoreDaLixeira` em pasta-explorador.js):
       o item está DENTRO quando o pai (subpasta) ou a seção (arquivo) também está na lixeira e aparece na lista.
       Só as raízes vão ao servidor: a subpasta já leva a subárvore (restaurar devolve o que saiu junto com ela;
       excluir de vez apaga tudo de dentro), e mandar num lote seguinte um id que já voltou ou já saiu daria 404
       no lote inteiro. Raízes não dependem umas das outras: podem ir em lotes separados, em qualquer ordem. */
    function raizesDaLixeira(itens) {
        const pastasNaLista = {};
        itens.forEach(function (it) { if (it.tipo === 'pasta') pastasNaLista[Number(it.id)] = true; });
        return itens.filter(function (it) {
            const pai = it.tipo === 'pasta'
                ? (it.paiNaLixeira && it.paiId != null ? Number(it.paiId) : null)
                : (it.secaoNaLixeira && it.secaoId != null ? Number(it.secaoId) : null);
            return !(pai != null && pastasNaLista[pai] && !(it.tipo === 'pasta' && pai === Number(it.id)));
        });
    }
    function lotes(itens) {
        const saida = [];
        for (let i = 0; i < itens.length; i += teto) {
            const fatia = itens.slice(i, i + teto);
            saida.push({
                documentos: fatia.filter(function (it) { return it.tipo !== 'pasta'; }).map(function (it) { return Number(it.id); }),
                secoes: fatia.filter(function (it) { return it.tipo === 'pasta'; }).map(function (it) { return Number(it.id); }),
            });
        }
        return saida;
    }
    // Os lotes um depois do outro; a soma das contagens que o servidor devolve. Erro para no lote que falhou.
    function enviarEmLotes(url, token, listaDeLotes, somar, inicio) {
        return listaDeLotes.reduce(function (anterior, lote) {
            return anterior.then(function (total) {
                return postJson(url, { _token: token, documentos: lote.documentos, secoes: lote.secoes }).then(function (res) {
                    if (!res.ok || !res.j.ok) throw new Error(res.j.erro || '');
                    return somar(total, res.j);
                });
            });
        }, Promise.resolve(inicio));
    }
    function contar(par) { return (Number((par || {}).documentos) || 0) + (Number((par || {}).secoes) || 0); }
    /* Rodadas: manda as raízes, relê a lixeira da pasta e repete com as raízes novas (o que estava dentro de uma
       subpasta com outro carimbo fica na lixeira quando ela volta, e vira raiz). Para quando a lista esvazia, quando
       uma rodada não muda nada (tudo pulado) ou depois de RODADAS rodadas. */
    const RODADAS = 10;
    function emRodadas(g, url, somar, itens) {
        function rodada(n, total, atuais) {
            const raizes = raizesDaLixeira(atuais);
            if (!raizes.length || n >= RODADAS) return Promise.resolve(total);
            return enviarEmLotes(url, g.csrfLote, lotes(raizes), somar, total).then(function (t) {
                // Nada mudou: o que sobrou foi pulado. Depois da 1ª rodada, os pulados já foram contados nela.
                if (t.n === total.n) return n === 0 ? t : total;
                return itensDaPasta(g).then(function (novos) { return rodada(n + 1, t, novos); });
            });
        }
        return rodada(0, { n: 0, pulados: 0 }, itens);
    }

    /* Restaura a PASTA (lápide). Com o número ocupado, a pergunta já avisa que ela volta com o próximo livre;
       a resposta traz o texto final (com o número novo) e a lista sai desta pasta. */
    function restaurarPasta(li) {
        const g = li._grupo;
        let pergunta = BJ_T.t('expediente.js.lixeira.confirmar_restaurar_pasta', { nup: g.nup });
        if (g.numeroOcupado) pergunta += '\n\n' + BJ_T.t('expediente.js.lixeira.numero_ocupado', { nup: g.nup });
        confirmar(pergunta, false).then(function (sim) {
            if (!sim) return;
            travar(true);
            avisar(BJ_T.t('expediente.js.lixeira.restaurando_pasta'));
            postForm(g.urlRestaurarPasta, { _token: g.csrfRestaurarPasta }).then(function (res) {
                if (!res.ok || !res.j.ok) throw new Error(res.j.mensagem || BJ_T.t('expediente.js.lixeira.erro_restaurar_pasta'));
                const mensagem = res.j.mensagem || BJ_T.t('expediente.js.lixeira.restaurada_pasta', { nup: g.nup });
                // Com documentos na lixeira, a pasta volta para a lista como pasta comum (com as ações deles).
                if (g.documentos + g.subpastas > 0) { avisoPendente = mensagem; recarregarLista(); return; }
                li.remove();
                atualizarRodape();
                avisar(mensagem);
            }).catch(function (err) {
                avisar(err.message || BJ_T.t('expediente.js.lixeira.erro_restaurar_pasta'), true);
            }).then(function () { travar(false); });
        });
    }
    function restaurarTudo(li) {
        const g = li._grupo;
        confirmar(BJ_T.t('expediente.js.lixeira.confirmar_restaurar', { nup: g.nup, n: inteiro(g.documentos + g.subpastas) }), false).then(function (sim) {
            if (!sim) return;
            executar(li, BJ_T.t('expediente.js.lixeira.restaurando'), BJ_T.t('expediente.js.lixeira.erro_restaurar'), function (itens) {
                return emRodadas(g, g.urlRestaurar, function (t, j) { return { n: t.n + contar(j.restaurados), pulados: 0 }; }, itens)
                    .then(function (t) { return BJ_T.t('expediente.js.lixeira.restaurados', { n: inteiro(t.n), nup: g.nup }); });
            });
        });
    }
    // "Excluir de vez tudo" só abre a faixa de confirmação da linha; nada vai ao servidor até o botão da faixa.
    function pedirExclusao(li) {
        // Uma faixa por vez: abrir esta fecha a de outra pasta.
        el.lista.querySelectorAll('li[data-lix-pasta]').forEach(function (outra) {
            if (outra !== li && outra._confirmando) { outra._confirmando = false; montarGrupo(outra); }
        });
        li._confirmando = true;
        montarGrupo(li);
        const cancelar = li.querySelector('[data-lix-acao="excluir-cancelar"]');
        if (cancelar) cancelar.focus();
    }
    function cancelarExclusao(li) {
        li._confirmando = false;
        montarGrupo(li);
        const volta = li.querySelector('[data-lix-acao="excluir"]');
        if (volta) volta.focus();
    }
    // A mesma chamada de sempre ao servidor; só a forma de confirmar mudou (dc L.449-450).
    function excluirDeVezTudo(li) {
        const g = li._grupo;
        li._confirmando = false;
        executar(li, BJ_T.t('expediente.js.lixeira.excluindo_de_vez'), BJ_T.t('expediente.js.lixeira.erro_excluir_de_vez'), function (itens) {
            return emRodadas(g, g.urlExcluirDeVez, function (t, j) { return { n: t.n + contar(j.excluidos), pulados: t.pulados + contar(j.pulados) }; }, itens)
                .then(function (t) {
                    const texto = BJ_T.t('expediente.js.lixeira.excluidos_de_vez', { n: inteiro(t.n), nup: g.nup });
                    return t.pulados ? BJ_T.t('expediente.js.lixeira.pulados', { texto: texto, n: inteiro(t.pulados) }) : texto;
                });
        });
    }
    /* O passo comum: lê os itens da lixeira da pasta, faz a ação e relê, para o grupo mostrar o que sobrou (ou
       sair da lista). Um erro no meio deixa o grupo como o servidor o vê depois. */
    function executar(li, texto, textoDeErro, acao) {
        if (ocupado) return;
        travar(true);
        avisar(texto);
        itensDaPasta(li._grupo).then(function (itens) {
            if (!itens.length) return BJ_T.t('expediente.js.lixeira.ja_vazia');
            return acao(itens);
        }).then(function (fim) {
            avisar(fim);
        }, function (err) {
            avisar(err.message || textoDeErro, true);
        }).then(function () {
            return itensDaPasta(li._grupo).then(function (itens) { atualizarGrupo(li, itens); }, function () { /* fica como estava */ });
        }).then(function () {
            travar(false);
            // O botão que tinha o foco pode ter saído com o grupo: o foco volta ao Fechar da janela.
            if (!janela.contains(document.activeElement)) {
                const botoes = janela.querySelectorAll('.js-lix-fechar');
                if (botoes.length) botoes[botoes.length - 1].focus();
            }
        });
    }
    function atualizarGrupo(li, itens) {
        if (!itens.length && !(li._grupo.pastaExcluida && li._grupo.urlRestaurarPasta)) {
            li.remove();
            atualizarRodape();
            return;
        }
        const g = li._grupo;
        if (!itens.length) {
            // Lápide: a pasta continua na lixeira mesmo sem itens dentro dela.
            g.documentos = 0;
            g.subpastas = 0;
            montarGrupo(li);
            return;
        }
        const datas = itens.map(function (it) { return it.excluidoEm; }).filter(Boolean).sort();
        const nomes = [];
        itens.forEach(function (it) { const n = it.excluidoPor && it.excluidoPor.nome; if (n && nomes.indexOf(n) === -1) nomes.push(n); });
        nomes.sort(function (a, b) { return a.localeCompare(b, 'pt-BR'); });
        g.documentos = itens.filter(function (it) { return it.tipo !== 'pasta'; }).length;
        g.subpastas = itens.length - g.documentos;
        if (datas.length) { g.maisAntiga = datas[0]; g.maisRecente = datas[datas.length - 1]; }
        g.excluidoPor = nomes;
        montarGrupo(li);
    }
})();
