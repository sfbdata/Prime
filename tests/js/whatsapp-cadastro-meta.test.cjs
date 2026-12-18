const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const { no, esperar, FormDataFalso, fetchFalso, bjT } = require('./whatsapp-dom-falso.cjs');

/*
 * js/whatsapp/cadastro-meta.js: Embedded Signup da Meta (PR 1.2; spec whatsapp-api-oficial-1812, B1). FB e janela da
 * Meta de mentira; a marcação de verdade (templates/whatsapp/_cadastro_meta.html.twig) é conferida em AbaDaConexaoTelaTest.
 */
const ARQUIVO = path.resolve(__dirname, '../../app/public/js/whatsapp/cadastro-meta.js');
const PIN = '654321';
const CADASTRO = { status: 200, dados: { appId: '111', configId: '222', versao: 'v24.0' } };

function ambiente(rotas = {}, { comFb = true } = {}) {
    const botao = no({ tag: 'button', 'data-whatsapp-cadastro': '', 'data-url-aceite': '/whatsapp/aceite' });
    const form = no({ tag: 'form' }, botao);
    botao.form = form;
    const raiz = no({ 'data-whatsapp-cadastro-meta': '', 'data-url-cadastro': '/cad', 'data-url-concluir': '/fim', 'data-token': 'TK' },
        no({ 'data-cm-aviso': '', hidden: '' }),
        no({ 'data-cm-janela': '', hidden: '' }, no({ role: 'dialog' },
            no({ tag: 'input', 'data-cm-pin': '' }), no({ 'data-cm-erro': '', hidden: '' }),
            no({ tag: 'button', 'data-cm-cancelar': '' }), no({ tag: 'button', 'data-cm-concluir': '' }))));

    const envios = []; const recargas = []; const console_ = []; const logins = []; const inits = []; const scripts = []; const relogios = [];
    const ouvintesDaJanela = {};
    const FB = { init: (o) => inits.push(o), login: (cb, opcoes) => logins.push({ cb, opcoes }) };
    const janela = {
        BJ_T: bjT,
        location: { reload: () => recargas.push(1) },
        addEventListener: (tipo, f) => { (ouvintesDaJanela[tipo] ||= []).push(f); },
        ...(comFb ? { FB } : {}),
    };
    const corpo = no({});
    corpo.appendChild = (s) => { scripts.push(s); };
    const documento = {
        querySelector: (s) => (s === '[data-whatsapp-cadastro-meta]' ? raiz : s === '[data-whatsapp-cadastro]' ? botao : null),
        createElement: (tag) => ({ tag }),
        body: corpo,
    };
    const espiao = new Proxy({}, { get: (_, nome) => (...args) => console_.push([nome, ...args]) });
    const contexto = vm.createContext({
        document: documento, window: janela, console: espiao, URL, JSON,
        fetch: fetchFalso({ '/whatsapp/aceite': [{ status: 200, dados: { ok: true } }], '/cad': [CADASTRO], ...rotas }, envios),
        FormData: FormDataFalso,
        setTimeout: (f, ms) => relogios.push({ f, ms }),
    });
    vm.runInContext(readFileSync(ARQUIVO, 'utf8'), contexto);

    const $ = (s) => raiz.querySelector(s);
    const meta = async (origem, dados) => {
        for (const f of ouvintesDaJanela.message || []) { f({ origin: origem, data: typeof dados === 'string' ? dados : JSON.stringify(dados) }); }
        await esperar();
    };
    const voltar = async (resposta) => { logins[logins.length - 1].cb(resposta); await esperar(); };

    return { botao, form, raiz, $, envios, recargas, console_, logins, inits, scripts, relogios, janela, meta, voltar, FB };
}

const FINISH = { type: 'WA_EMBEDDED_SIGNUP', event: 'FINISH', data: { waba_id: '2002', phone_number_id: '1001' } };

async function ateOPin(a) {
    await a.botao.click();
    await esperar();
    await a.meta('https://www.facebook.com', FINISH);
    await a.voltar({ authResponse: { code: 'CODIGO-UNICO' } });
}

test('sem a marcação ou sem o botão, o script não faz nada', () => {
    vm.runInContext(readFileSync(ARQUIVO, 'utf8'), vm.createContext({ document: { querySelector: () => null } }));
});

test('clique: aceite por JSON com o formulário, cadastro, FB.init e FB.login com o config_id e o código', async () => {
    const a = ambiente();
    const evento = await a.botao.click();
    await esperar();

    assert.equal(evento.padraoImpedido, true, 'o formulário não é enviado do jeito comum');
    assert.deepEqual(a.envios.map((e) => [e.url, e.metodo, e.cabecalhos.Accept]), [['/whatsapp/aceite', 'POST', 'application/json'], ['/cad', 'GET', 'application/json']]);
    assert.equal(a.envios[0].corpo.form, a.form, 'o aceite leva o formulário da tela (termos, número e token do aceite)');
    assert.deepEqual(JSON.parse(JSON.stringify(a.inits)), [{ appId: '111', autoLogAppEvents: true, xfbml: false, version: 'v24.0' }]);
    assert.equal(a.logins.length, 1);
    assert.deepEqual(JSON.parse(JSON.stringify(a.logins[0].opcoes)), { config_id: '222', response_type: 'code', override_default_response_type: true, extras: { setup: {} } });
    assert.equal(a.botao.disabled, true, 'duplo clique não abre duas janelas');
});

test('FINISH e o código: a janela do PIN abre; o POST leva os quatro campos com o token da aba e recarrega', async () => {
    const a = ambiente({ '/fim': [{ status: 200, dados: { conexao: {}, mensagem: 'Número conectado.' } }] });
    await ateOPin(a);
    assert.equal(a.$('[data-cm-janela]').hidden, false);
    assert.equal(a.$('[data-cm-pin]').focado, 1);

    a.$('[data-cm-pin]').value = PIN;
    await a.$('[data-cm-concluir]').click();
    await esperar();

    const fim = a.envios.filter((e) => e.url === '/fim');
    assert.equal(fim.length, 1);
    assert.deepEqual(fim[0].corpo, { code: 'CODIGO-UNICO', waba_id: '2002', phone_number_id: '1001', pin: PIN });
    assert.equal(fim[0].cabecalhos['X-CSRF-Token'], 'TK');
    assert.equal(a.recargas.length, 1);
    assert.equal(a.$('[data-cm-pin]').value, '', 'o PIN sai do campo');
    assert.equal(JSON.stringify(a.console_).includes(PIN), false, 'o PIN nunca vai ao console');
});

test('o código pode chegar antes do FINISH: a janela só abre com os três', async () => {
    const a = ambiente();
    await a.botao.click();
    await esperar();
    await a.voltar({ authResponse: { code: 'C' } });
    assert.equal(a.$('[data-cm-janela]').hidden, true);
    await a.meta('https://business.facebook.com', FINISH);
    assert.equal(a.$('[data-cm-janela]').hidden, false);
});

test('PIN que não tem 6 dígitos: avisa na janela e não envia', async () => {
    const a = ambiente();
    await ateOPin(a);
    for (const pin of ['12345', '1234567', '12a456', '']) {
        a.$('[data-cm-pin]').value = pin;
        await a.$('[data-cm-concluir]').click();
        assert.equal(a.$('[data-cm-erro]').textContent, 'cadastro_pin_invalido', pin);
    }
    assert.equal(a.envios.filter((e) => e.url === '/fim').length, 0);
});

test('Enter no campo do PIN conclui, sem enviar o formulário do aceite', async () => {
    const a = ambiente({ '/fim': [{ status: 200, dados: {} }] });
    await ateOPin(a);
    a.$('[data-cm-pin]').value = PIN;
    const e = await a.$('[data-cm-pin]').disparar('keydown', { key: 'Enter' });
    await esperar();
    assert.equal(e.padraoImpedido, true);
    assert.equal(a.envios.filter((x) => x.url === '/fim').length, 1);
});

test('CANCEL da Meta: aviso, nenhum POST de conclusão e o botão volta', async () => {
    const a = ambiente();
    await a.botao.click();
    await esperar();
    await a.meta('https://www.facebook.com', { type: 'WA_EMBEDDED_SIGNUP', event: 'CANCEL', data: { current_step: 'PHONE_NUMBER_SETUP' } });
    await a.voltar({ authResponse: null, status: 'unknown' });

    assert.equal(a.$('[data-cm-aviso]').textContent, 'cadastro_cancelado');
    assert.equal(a.$('[data-cm-aviso]').hidden, false);
    assert.equal(a.$('[data-cm-janela]').hidden, true);
    assert.equal(a.envios.filter((e) => e.url === '/fim').length, 0);
    assert.equal(a.botao.disabled, false);
});

test('ERROR da Meta: aviso próprio, sem conclusão', async () => {
    const a = ambiente();
    await a.botao.click();
    await esperar();
    await a.meta('https://www.facebook.com', { type: 'WA_EMBEDDED_SIGNUP', event: 'ERROR', data: { error_message: 'x' } });
    await a.voltar({ authResponse: { code: 'C' } });
    assert.equal(a.$('[data-cm-aviso]').textContent, 'cadastro_erro_meta');
    assert.equal(a.$('[data-cm-janela]').hidden, true);
});

test('mensagem de outra origem ou de outro tipo é ignorada', async () => {
    const a = ambiente();
    await a.botao.click();
    await esperar();
    await a.meta('https://facebook.com.golpe.example', FINISH);
    await a.meta('http://www.facebook.com', FINISH);
    await a.meta('https://www.facebook.com', { type: 'OUTRO', event: 'FINISH', data: FINISH.data });
    await a.meta('https://www.facebook.com', 'não é json');
    await a.voltar({ authResponse: { code: 'C' } });
    assert.equal(a.$('[data-cm-janela]').hidden, true);
    assert.equal(a.relogios.length, 1, 'fica esperando o FINISH de verdade');
    a.relogios[0].f();
    assert.equal(a.$('[data-cm-aviso]').textContent, 'cadastro_sem_numero');
});

test('servidor sem configuração (503): aviso com o texto do servidor e a Meta nem abre', async () => {
    const a = ambiente({ '/cad': [{ status: 503, dados: { erro: 'A conexão com a Meta ainda não está configurada neste servidor.' } }] });
    await a.botao.click();
    await esperar();
    assert.equal(a.$('[data-cm-aviso]').textContent, 'A conexão com a Meta ainda não está configurada neste servidor.');
    assert.equal(a.logins.length, 0);
    assert.equal(a.inits.length, 0);
    assert.equal(a.botao.disabled, false);
});

test('aceite recusado: o erro do servidor, sem pedir o cadastro', async () => {
    const a = ambiente({ '/whatsapp/aceite': [{ status: 422, dados: { ok: false, erro: 'Marque as quatro declarações.' } }] });
    await a.botao.click();
    await esperar();
    assert.equal(a.$('[data-cm-aviso]').textContent, 'Marque as quatro declarações.');
    assert.deepEqual(a.envios.map((e) => e.url), ['/whatsapp/aceite']);
});

test('o SDK da Meta só carrega no clique, em pt_BR', async () => {
    const a = ambiente({}, { comFb: false });
    assert.equal(a.scripts.length, 0, 'nada da Meta antes do clique');
    a.botao.click();
    await esperar();
    assert.equal(a.scripts.length, 1);
    assert.equal(a.scripts[0].src, 'https://connect.facebook.net/pt_BR/sdk.js');
    a.janela.FB = a.FB;
    a.scripts[0].onload();
    await esperar();
    assert.equal(a.inits.length, 1);
    assert.equal(a.logins.length, 1);
});

test('SDK que não carrega: aviso e o botão volta', async () => {
    const a = ambiente({}, { comFb: false });
    a.botao.click();
    await esperar();
    a.scripts[0].onerror();
    await esperar();
    assert.equal(a.$('[data-cm-aviso]').textContent, 'cadastro_sdk_falhou');
    assert.equal(a.botao.disabled, false);
});

test('a Meta recusa a conclusão (502): a janela fecha, o PIN some e recomeça pelo botão; PIN recusado (422) fica na janela', async () => {
    const a = ambiente({ '/fim': [{ status: 422, dados: { erro: 'O PIN precisa ter 6 dígitos.' } }, { status: 502, dados: { erro: 'A Meta não concluiu o pedido.' } }] });
    await ateOPin(a);
    a.$('[data-cm-pin]').value = PIN;
    await a.$('[data-cm-concluir]').click();
    await esperar();
    assert.equal(a.$('[data-cm-janela]').hidden, false);
    assert.equal(a.$('[data-cm-erro]').textContent, 'O PIN precisa ter 6 dígitos.');
    assert.equal(a.$('[data-cm-pin]').value, '');

    a.$('[data-cm-pin]').value = PIN;
    await a.$('[data-cm-concluir]').click();
    await esperar();
    assert.equal(a.$('[data-cm-janela]').hidden, true);
    assert.equal(a.$('[data-cm-pin]').value, '');
    assert.equal(a.$('[data-cm-aviso]').textContent, 'A Meta não concluiu o pedido.');
    assert.equal(a.botao.disabled, false);
    assert.equal(a.recargas.length, 0);
});

test('o código não guarda nada no navegador nem escreve no console', () => {
    const fonte = readFileSync(ARQUIVO, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '');
    assert.doesNotMatch(fonte, /console\.|localStorage|sessionStorage|document\.cookie|history\.|location\.(href|search|hash)\s*=/);
});
