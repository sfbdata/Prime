/* =============================================================================
   expediente-arquivos.js: a seção "ARQUIVOS COM ESSE NOME" da busca do Acervo geral (desenho 03 VS 09.12.26).

   A página chama `ExpArquivos.atualizar()` depois de desenhar a lista de pastas: as pastas nunca esperam pelos arquivos.
   Só há pedido novo quando o texto da busca muda. Trocar de página, ordenar ou filtrar por responsável não mexe nos
   arquivos (no desenho esses filtros não valem para eles), então a seção fica como está.

   O HTML das linhas vem pronto do servidor, já com a permissão de quem busca.
   ============================================================================= */
(function () {
    'use strict';

    var MINIMO = 2;      // BuscarArquivosDoExpedienteUseCase::MINIMO_DE_LETRAS
    var termoAtual = ''; // o texto a que a seção na tela (ou o pedido em andamento) responde
    var caixaAtual = null;
    var pedido = null;

    function caixa() { return document.getElementById('arquivos-resultado'); }

    function termoDaBusca() {
        var campo = document.querySelector('#formFiltrosPasta [name="busca"]');
        var termo = campo ? campo.value.trim() : '';
        return termo.length >= MINIMO ? termo : '';
    }

    function cancelar() {
        if (pedido) pedido.abort();
        pedido = null;
    }

    function buscar(alvo, termo, desde) {
        cancelar();
        pedido = new AbortController();
        var sinal = pedido.signal;
        var url = alvo.dataset.url + '?' + new URLSearchParams({ busca: termo, desde: desde }).toString();
        return fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal: sinal })
            .then(function (r) {
                // Sessão vencida redireciona para o login: essa página não pode entrar na lista.
                if (!r.ok || r.redirected) throw new Error('HTTP ' + r.status);
                return r.text();
            })
            .then(function (html) {
                if (sinal.aborted) throw new Error('cancelado');
                return new DOMParser().parseFromString(html, 'text/html').querySelector('.exp-arq');
            })
            .catch(function (erro) {
                erro.cancelado = sinal.aborted;
                throw erro;
            });
    }

    function mostrarErro(alvo, dentro) {
        var linha = document.createElement('p');
        linha.className = 'exp-arq-erro';
        linha.setAttribute('role', 'alert');
        linha.textContent = alvo.dataset.erro;
        dentro.appendChild(linha);
    }

    /* Sem pasta e com arquivo, o vazio da lista muda de texto (dc `vazioTx`). A lista é redesenhada a cada filtro, então
       isto roda de novo depois de cada uma. */
    function ajustarVazio() {
        var alvo = caixa();
        var vazio = document.querySelector('#pastas-resultado .exp-vazio');
        if (!alvo || !vazio || !alvo.querySelector('.exp-arq-linha')) return;
        var icone = vazio.querySelector('.bi');
        vazio.textContent = alvo.dataset.vazio;
        if (icone) vazio.insertBefore(icone, vazio.firstChild);
    }

    function atualizar() {
        var alvo = caixa();
        if (!alvo) { // painel de um marcador: a seção é só do Acervo geral
            cancelar();
            caixaAtual = null;
            termoAtual = '';
            return;
        }
        var termo = termoDaBusca();
        if (alvo === caixaAtual && termo === termoAtual) {
            ajustarVazio();
            return;
        }
        caixaAtual = alvo;
        termoAtual = termo;
        if (termo === '') {
            cancelar();
            alvo.replaceChildren();
            alvo.classList.remove('is-carregando');
            return;
        }
        alvo.classList.add('is-carregando');
        buscar(alvo, termo, 0)
            .then(function (secao) {
                alvo.replaceChildren();
                if (secao) alvo.appendChild(secao);
                alvo.classList.remove('is-carregando');
                ajustarVazio();
            })
            .catch(function (erro) {
                if (erro.cancelado) return;
                termoAtual = null; // a próxima atualização da lista tenta de novo
                alvo.replaceChildren();
                alvo.classList.remove('is-carregando');
                mostrarErro(alvo, alvo);
            });
    }

    function mostrarMais(botao) {
        var alvo = caixa();
        var secao = botao.closest('.exp-arq');
        // Com uma busca nova a caminho, estas linhas são do texto anterior: continuar delas cancelaria a busca nova.
        if (!alvo || !secao || botao.disabled || alvo.classList.contains('is-carregando')) return;
        var erroAntigo = secao.querySelector('.exp-arq-erro');
        if (erroAntigo) erroAntigo.remove();
        botao.disabled = true;
        buscar(alvo, termoAtual, secao.dataset.proximo)
            .then(function (nova) {
                var linhas = nova ? Array.from(nova.querySelectorAll('.exp-arq-linha')) : [];
                secao.querySelector('.exp-arq-lista').append.apply(secao.querySelector('.exp-arq-lista'), linhas);
                if (nova) secao.querySelector('.exp-arq-resumo').textContent = nova.querySelector('.exp-arq-resumo').textContent;
                if (nova && nova.dataset.proximo) {
                    secao.dataset.proximo = nova.dataset.proximo;
                    botao.disabled = false;
                } else {
                    delete secao.dataset.proximo;
                    botao.remove();
                }
                // Quem usa o teclado segue da primeira linha nova; o botão pode ter saído da tela.
                if (linhas.length) linhas[0].focus({ preventScroll: true });
            })
            .catch(function (erro) {
                botao.disabled = false;
                if (!erro.cancelado) mostrarErro(alvo, secao);
            });
    }

    document.addEventListener('click', function (e) {
        var botao = e.target.closest ? e.target.closest('#arquivos-resultado .exp-arq-mais') : null;
        if (botao) mostrarMais(botao);
    });

    window.ExpArquivos = { atualizar: atualizar };
})();
