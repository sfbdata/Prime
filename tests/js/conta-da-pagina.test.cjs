const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');

/*
 * js/conta-da-pagina.js: todo envio da mesma origem leva a conta da página (spec
 * docs/specs/protecao-das-abas-na-troca-de-conta.md). DOM de mentira, só com o que o script usa; a recusa do servidor
 * é conferida em ContaDaPaginaTest.
 */
const ORIGEM = 'https://bluejus.test';

function elemento(nome, atributos = {}) {
    return {
        nome, filhos: [], style: {}, ouvintes: {}, pai: null,
        getAttribute: (n) => atributos[n] ?? null,
        setAttribute(n, v) { atributos[n] = v; },
        addEventListener(tipo, f) { this.ouvintes[tipo] = f; },
        appendChild(filho) { filho.pai = this; this.filhos.push(filho); },
        remove() { this.pai.filhos = this.pai.filhos.filter((f) => f !== this); },
    };
}

function ambiente({ conta = '7', cabecalhosDaResposta = {} } = {}) {
    const pedidos = []; const nativos = []; const recargas = []; const depois = [];
    const body = elemento('body');
    const marca = conta === null ? null : elemento('meta', { content: conta, 'data-aviso': 'Você trocou de conta', 'data-recarregar': 'Recarregar' });
    class Xhr {
        constructor() { this.cabecalhos = {}; this.ouvintes = {}; }
        open(metodo, url) { this.metodo = metodo; this.url = url; }
        setRequestHeader(n, v) { this.cabecalhos[n] = v; }
        addEventListener(tipo, f) { this.ouvintes[tipo] = f; }
        getResponseHeader(n) { return cabecalhosDaResposta[n] ?? null; }
        send() { if (this.ouvintes.load) { this.ouvintes.load.call(this); } }
    }
    class Formulario {}
    Formulario.prototype.submit = function () { nativos.push(this.filhos.map((f) => [f.name, f.value])); };
    const janela = {
        ouvintes: {}, location: { origin: ORIGEM, reload: () => recargas.push(1) },
        addEventListener(tipo, f) { this.ouvintes[tipo] = f; },
        fetch: async (entrada, opcoes) => { pedidos.push({ entrada, opcoes }); return { status: 409, headers: new Headers(cabecalhosDaResposta) }; },
    };
    const contexto = vm.createContext({
        window: janela, URL, Headers, Object, String, XMLHttpRequest: Xhr, HTMLFormElement: Formulario, setTimeout: (f) => depois.push(f),
        document: {
            baseURI: ORIGEM + '/pasta/1', body, querySelector: () => marca, createElement: (n) => elemento(n),
            getElementById: (id) => body.filhos.find((f) => f.id === id) ?? null,
        },
    });
    const rodar = () => vm.runInContext(readFileSync(path.join(__dirname, '../../app/public/js/conta-da-pagina.js'), 'utf8'), contexto);
    rodar();
    const formulario = (atributos) => Object.assign(Object.create(Formulario.prototype), elemento('form', atributos));

    return { janela, pedidos, nativos, recargas, depois, body, Xhr, formulario, rodar };
}

const conta = (pedido) => new Headers(pedido.opcoes?.headers).get('X-Conta-Da-Pagina');

test('fetch que grava leva a conta da página e preserva os outros cabeçalhos', async () => {
    const a = ambiente();
    const opcoes = { method: 'post', headers: { 'X-CSRF-Token': 't' }, body: '{}' };
    await a.janela.fetch('/perfil/idioma', opcoes);

    assert.equal(conta(a.pedidos[0]), '7');
    assert.equal(a.pedidos[0].opcoes.headers.get('X-CSRF-Token'), 't');
    assert.equal(a.pedidos[0].opcoes.body, '{}');
    assert.deepEqual(opcoes.headers, { 'X-CSRF-Token': 't' }, 'as opções de quem chamou não mudam');
});

test('fetch com Request e com URL também leva a conta', async () => {
    const a = ambiente();
    await a.janela.fetch(new Request(ORIGEM + '/x', { method: 'DELETE', headers: { Accept: 'application/json' } }));
    await a.janela.fetch(new URL(ORIGEM + '/y'), { method: 'PATCH' });

    assert.equal(conta(a.pedidos[0]), '7');
    assert.equal(a.pedidos[0].opcoes.headers.get('Accept'), 'application/json');
    assert.equal(conta(a.pedidos[1]), '7');
});

test('leitura e outro site não recebem a conta', async () => {
    const a = ambiente();
    await a.janela.fetch('/notificacoes/count');
    await a.janela.fetch('https://viacep.com.br/ws', { method: 'POST' });

    assert.equal(conta(a.pedidos[0]), null);
    assert.equal(conta(a.pedidos[1]), null);
});

test('XMLHttpRequest que grava leva a conta; leitura e outro site, não', () => {
    const a = ambiente();
    const enviar = (metodo, url) => { const x = new a.Xhr(); x.open(metodo, url); x.send(); return x.cabecalhos; };

    assert.deepEqual(enviar('POST', '/x'), { 'X-Conta-Da-Pagina': '7' });
    assert.deepEqual(enviar('GET', '/x'), {});
    assert.deepEqual(enviar('POST', 'https://outro.site/x'), {});
});

test('a recusa mostra a faixa uma vez só, e o botão recarrega', async () => {
    const a = ambiente({ cabecalhosDaResposta: { 'X-Conta-Trocada': '1' } });
    const resposta = await a.janela.fetch('/x', { method: 'POST' });
    const x = new a.Xhr(); x.open('POST', '/y'); x.send();

    assert.equal(resposta.status, 409, 'a tela recebe a resposta como veio');
    assert.equal(a.body.filhos.length, 1);
    const [texto, botao] = a.body.filhos[0].filhos;
    assert.equal(texto.textContent, 'Você trocou de conta');
    assert.equal(botao.textContent, 'Recarregar');
    botao.ouvintes.click();
    assert.equal(a.recargas.length, 1);
});

test('um 409 da própria tela não mostra a faixa', async () => {
    const a = ambiente();
    await a.janela.fetch('/x', { method: 'POST' });

    assert.equal(a.body.filhos.length, 0);
});

test('formulário POST leva o campo só durante o envio', () => {
    const a = ambiente();
    const form = a.formulario({ method: 'post', action: '/servicedesk/novo' });
    a.janela.ouvintes.submit({ target: form, submitter: null, defaultPrevented: false });

    assert.deepEqual(form.filhos.map((f) => [f.type, f.name, f.value]), [['hidden', '_conta_da_pagina', '7']]);
    a.depois.forEach((f) => f());
    assert.equal(form.filhos.length, 0);
});

test('form.submit() dos scripts também leva o campo', () => {
    const a = ambiente();
    a.formulario({ method: 'POST' }).submit();

    assert.deepEqual(a.nativos, [[['_conta_da_pagina', '7']]]);
});

test('busca (GET), outro site e envio que a tela assumiu não recebem o campo', () => {
    const a = ambiente();
    const casos = [
        [{ method: 'get', action: '/busca' }, false], [{}, false],
        [{ method: 'post', action: 'https://outro.site/' }, false], [{ method: 'post', action: '/x' }, true],
    ];
    for (const [atributos, defaultPrevented] of casos) {
        const form = a.formulario(atributos);
        a.janela.ouvintes.submit({ target: form, submitter: null, defaultPrevented });
        assert.equal(form.filhos.length, 0, JSON.stringify(atributos));
    }
});

test('o botão com formaction e formmethod decide no lugar do formulário', () => {
    const a = ambiente();
    const form = a.formulario({ method: 'get', action: '/x' });
    a.janela.ouvintes.submit({ target: form, submitter: elemento('button', { formmethod: 'post', formaction: '/y' }), defaultPrevented: false });

    assert.equal(form.filhos.length, 1);
});

test('página sem a marca (ninguém logado) não muda nada', async () => {
    const a = ambiente({ conta: null });
    await a.janela.fetch('/x', { method: 'POST' });

    assert.equal(conta(a.pedidos[0]), null);
    assert.equal(a.janela.ouvintes.submit, undefined);
});

test('script injetado de novo na mesma página não dobra a conta', () => {
    const a = ambiente();
    const enviarAntes = a.Xhr.prototype.send;
    const submeterAntes = a.formulario({ method: 'post' }).submit;
    a.rodar();

    assert.equal(a.Xhr.prototype.send, enviarAntes);
    assert.equal(a.formulario({ method: 'post' }).submit, submeterAntes);
});
