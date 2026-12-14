/*
 * De qual conta é esta página (spec docs/specs/protecao-das-abas-na-troca-de-conta.md). O navegador tem uma sessão só:
 * se outra conta entra numa aba, as abas antigas passariam a gravar em nome dela. Aqui todo envio da mesma origem leva a
 * conta da página, e o servidor (ContaDaPaginaListener) recusa com 409 quando a sessão já é de outra.
 *
 * - fetch e XMLHttpRequest (POST, PUT, PATCH, DELETE): cabeçalho X-Conta-Da-Pagina;
 * - formulário nativo POST, inclusive o form.submit() dos scripts: campo _conta_da_pagina, só durante o envio;
 * - resposta com X-Conta-Trocada: faixa com "Recarregar". Ela não cobre a tela, para a pessoa copiar o que escreveu.
 */
(function () {
    'use strict';

    var marca = document.querySelector('meta[name="conta-da-pagina"]');
    var conta = marca ? marca.getAttribute('content') : '';
    // Uma vez por página: tela que injeta HTML recria os <script>, e duas voltas mandariam "7, 7" no cabeçalho.
    if (!conta || window.bjContaDaPagina) { return; }
    window.bjContaDaPagina = true;

    var CABECALHO = 'X-Conta-Da-Pagina';
    var CABECALHO_DA_RECUSA = 'X-Conta-Trocada';
    var CAMPO = '_conta_da_pagina';
    var GRAVA = /^(POST|PUT|PATCH|DELETE)$/i;

    function mesmaOrigem(url) {
        try { return new URL(url || '', document.baseURI).origin === window.location.origin; }
        catch (e) { return false; }
    }

    // ---- A faixa ----
    function avisar() {
        if (document.getElementById('bjContaTrocada') || !document.body) { return; }
        var faixa = document.createElement('div');
        faixa.id = 'bjContaTrocada';
        faixa.setAttribute('role', 'alert');
        // Estilo aqui, e não no app.css: a tela dos Termos e a do Chat I.A. não o carregam. Medidas da bj-recurso-faixa.
        faixa.style.cssText = 'position:fixed;z-index:2147483100;left:50%;top:8px;transform:translateX(-50%);display:flex;align-items:center;'
            + 'gap:12px;width:max-content;max-width:calc(100vw - 24px);box-sizing:border-box;background:#c0392b;color:#fff;'
            + 'font:bold 12.5px Arial,Helvetica,sans-serif;line-height:1.45;padding:9px 14px;border-radius:4px;box-shadow:0 6px 18px rgba(0,0,0,.2)';
        var texto = document.createElement('span');
        texto.textContent = marca.getAttribute('data-aviso') || '';
        var botao = document.createElement('button');
        botao.type = 'button';
        botao.style.cssText = 'flex:none;height:30px;padding:0 12px;border:0;border-radius:3px;background:#fff;color:#a3232b;font:inherit;cursor:pointer';
        botao.textContent = marca.getAttribute('data-recarregar') || '';
        botao.addEventListener('click', function () { window.location.reload(); });
        faixa.appendChild(texto);
        faixa.appendChild(botao);
        document.body.appendChild(faixa);
    }

    // ---- fetch ----
    if (window.fetch) {
        var fetchOriginal = window.fetch;
        window.fetch = function (entrada, opcoes) {
            var pedido = entrada && typeof entrada === 'object' && 'method' in entrada ? entrada : null;
            var metodo = (opcoes && opcoes.method) || (pedido && pedido.method) || 'GET';
            if (!GRAVA.test(metodo) || !mesmaOrigem(pedido ? pedido.url : String(entrada))) {
                return fetchOriginal.apply(this, arguments);
            }
            var novas = Object.assign({}, opcoes);
            novas.headers = new Headers((opcoes && opcoes.headers) || (pedido && pedido.headers) || {});
            novas.headers.set(CABECALHO, conta);

            return fetchOriginal.call(this, entrada, novas).then(function (resposta) {
                if (resposta.headers.get(CABECALHO_DA_RECUSA) === '1') { avisar(); }

                return resposta;
            });
        };
    }

    // ---- XMLHttpRequest (e o jQuery) ----
    var abrir = XMLHttpRequest.prototype.open;
    var enviar = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.open = function (metodo, url) {
        this.__levaConta = GRAVA.test(metodo || '') && mesmaOrigem(String(url));

        return abrir.apply(this, arguments);
    };
    XMLHttpRequest.prototype.send = function () {
        if (this.__levaConta) {
            this.setRequestHeader(CABECALHO, conta);
            this.addEventListener('load', function () {
                if (this.getResponseHeader(CABECALHO_DA_RECUSA) === '1') { avisar(); }
            }, { once: true });
        }

        return enviar.apply(this, arguments);
    };

    // ---- Formulário nativo ----
    // O campo entra só durante o envio: o navegador monta o corpo na hora, e deixá-lo no formulário o levaria para
    // um FormData que outro script monte depois.
    function anotar(form, botao) {
        function atributo(doBotao, doForm) {
            return (botao && botao.getAttribute && botao.getAttribute(doBotao)) || form.getAttribute(doForm) || '';
        }
        if (atributo('formmethod', 'method').toLowerCase() !== 'post' || !mesmaOrigem(atributo('formaction', 'action'))) { return; }
        var campo = document.createElement('input');
        campo.type = 'hidden';
        campo.name = CAMPO;
        campo.value = conta;
        form.appendChild(campo);
        setTimeout(function () { campo.remove(); }, 0);
    }

    // No window, na subida: os ouvintes da tela já rodaram, e quem envia por fetch já chamou o preventDefault.
    window.addEventListener('submit', function (evento) {
        if (!evento.defaultPrevented) { anotar(evento.target, evento.submitter); }
    });
    var submeter = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () {
        anotar(this, null);

        return submeter.call(this);
    };
})();
