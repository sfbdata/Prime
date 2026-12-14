const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');

/*
 * js/auth/segunda-etapa.js: a janela do código na entrada (spec docs/specs/duas-etapas.md). DOM de mentira, só com o
 * que o script usa; a marcação de verdade é conferida em JanelaDoCodigoNaEntradaTest.
 */
function elemento(extra = {}) {
    const ouvintes = {};
    const atributos = {};

    return {
        value: '', textContent: '', hidden: false, disabled: false, offsetParent: {}, dataset: {}, isConnected: true, focado: 0,
        classes: [], get classList() { return { add: (c) => this.classes.push(c) }; },
        addEventListener(tipo, f) { (ouvintes[tipo] ||= []).push(f); },
        async disparar(tipo, evento = {}) {
            const e = { impedido: false, parado: false, preventDefault() { this.impedido = true; }, stopImmediatePropagation() { this.parado = true; }, ...evento };
            for (const f of ouvintes[tipo] || []) { await f(e); }
            await new Promise((r) => setImmediate(r));

            return e;
        },
        setAttribute(n, v) { atributos[n] = v; }, removeAttribute(n) { delete atributos[n]; }, getAttribute: (n) => atributos[n] ?? null,
        focus() { this.focado++; }, remove() { this.isConnected = false; },
        querySelector: () => null, querySelectorAll: () => [], contains: () => true, ...extra,
    };
}

function ambiente(respostas = [], segundo = 1000) {
    const blocoCodigo = elemento(); blocoCodigo.setAttribute('data-2f-modo', 'codigo');
    const blocoRecuperacao = elemento({ hidden: true }); blocoRecuperacao.setAttribute('data-2f-modo', 'recuperacao');
    const relogio = elemento(); relogio.setAttribute('data-2f-modo', 'codigo');
    const x = elemento(); const cancelar = elemento();
    const ids = {
        lg2fCodigo: elemento(), lg2fRecuperacao: elemento(), lg2fErro: elemento({ hidden: true }), lg2fRelogio: relogio,
        lg2fTroca: elemento(), lg2fEntrar: elemento(), lgErro: elemento({ hidden: true }), lgSenha: elemento(), lgCartao: elemento(), lg2fCancelar: elemento(),
        lg2fForm: elemento({ action: '/login/segunda-etapa', querySelector: () => ({ value: 'token-ficticio' }) }),
        lg2f: elemento({
            dataset: { cancelar: '/login/segunda-etapa/cancelar' },
            querySelectorAll: (s) => ({ '[data-2f-modo]': [blocoCodigo, blocoRecuperacao, relogio], '[data-2f-cancelar]': [x, cancelar] }[s] || [x, ids.lg2fCodigo, cancelar, ids.lg2fEntrar]),
        }),
    };
    const documento = elemento({ getElementById: (id) => ids[id] || null, activeElement: null });
    const envios = []; const nativos = []; const destinos = []; const esperas = [];
    const janela = elemento({
        BJ_T: { t: (chave, campos) => chave + (campos ? ':' + JSON.stringify(campos) : '') },
        location: { assign: (u) => destinos.push(u), reload: () => destinos.push('recarregou') },
    });
    const contexto = vm.createContext({
        window: janela, document: documento, URLSearchParams,
        HTMLFormElement: { prototype: { submit() { nativos.push(this); } } },
        Date: { now: () => segundo * 1000 }, setInterval: () => 1, clearInterval() {},
        setTimeout: (f, ms) => { if (ms === 350) { esperas.push(f); } else { f(); } },
        fetch: async (url, opcoes) => {
            envios.push({ url, corpo: opcoes.body.toString(), token: opcoes.headers['X-CSRF-Token'] });
            const r = respostas.shift();
            if (!r) { throw new Error('sem rede'); }

            return { json: async () => r };
        },
    });
    vm.runInContext(readFileSync(path.resolve(__dirname, '../../app/public/js/auth/segunda-etapa.js'), 'utf8'), contexto);

    return { ids, x, cancelar, blocoCodigo, blocoRecuperacao, documento, janela, envios, nativos, destinos, esperas };
}

test('sem a janela na página o script não faz nada', () => {
    const contexto = vm.createContext({ document: { getElementById: () => null } });
    vm.runInContext(readFileSync(path.resolve(__dirname, '../../app/public/js/auth/segunda-etapa.js'), 'utf8'), contexto);
});

test('abre no campo do código, com o contador da troca', () => {
    const a = ambiente();
    assert.equal(a.ids.lg2fCodigo.focado, 1);
    // 1000 s: faltam 20 para o próximo passo de 30.
    assert.equal(a.ids.lg2fRelogio.textContent, 'entrada.js.duas_etapas.troca_em:{"segundos":20}');
    // 1019 s: falta 1.
    assert.equal(ambiente([], 1019).ids.lg2fRelogio.textContent, 'entrada.js.duas_etapas.troca_em_um');
});

test('código certo: envia com o token, o cartão sai e só depois vai ao destino', async () => {
    const a = ambiente([{ ok: true, destino: '/login/entrando' }]);
    a.ids.lg2fCodigo.value = '123456';
    const e = await a.ids.lg2fForm.disparar('submit');
    assert.ok(e.impedido);
    assert.deepEqual(a.envios, [{ url: '/login/segunda-etapa', corpo: 'codigo=123456', token: 'token-ficticio' }]);
    assert.deepEqual(a.ids.lgCartao.classes, ['lg-sai']);
    assert.equal(a.ids.lg2f.isConnected, false);
    assert.deepEqual(a.destinos, []);
    a.esperas.forEach((f) => f());
    assert.deepEqual(a.destinos, ['/login/entrando']);
});

test('código errado: aviso na janela, campo limpo e o botão volta', async () => {
    const a = ambiente([{ erro: 'codigo', mensagem: 'Código incorreto' }]);
    a.ids.lg2fCodigo.value = '000000';
    await a.ids.lg2fForm.disparar('submit');
    assert.equal(a.ids.lg2fErro.textContent, 'Código incorreto');
    assert.equal(a.ids.lg2fErro.hidden, false);
    assert.equal(a.ids.lg2fCodigo.getAttribute('aria-invalid'), 'true');
    assert.equal(a.ids.lg2fCodigo.value, '');
    assert.equal(a.ids.lg2fEntrar.disabled, false);
    assert.ok(a.ids.lg2f.isConnected);
});

for (const [caso, respostas, aviso] of [
    ['sem rede', [], 'entrada.js.erro_generico'],
    ['servidor indisponível', [{ erro: 'indisponivel', mensagem: 'Tente mais tarde' }], 'Tente mais tarde'],
]) {
    test(`${caso}: aviso na janela, que continua aberta, e o código digitado fica`, async () => {
        const a = ambiente(respostas);
        a.ids.lg2fCodigo.value = '123456';
        await a.ids.lg2fForm.disparar('submit');
        assert.equal(a.ids.lg2fErro.textContent, aviso);
        assert.equal(a.ids.lg2fCodigo.value, '123456');
        assert.equal(a.ids.lg2fCodigo.getAttribute('aria-invalid'), null);
        assert.equal(a.ids.lg2fEntrar.disabled, false);
        assert.ok(a.ids.lg2f.isConnected);
    });
}

test('código de recuperação recusado: aviso, campo limpo e marcado', async () => {
    const a = ambiente([{ erro: 'recuperacao', mensagem: 'Não confere' }]);
    await a.ids.lg2fTroca.disparar('click');
    a.ids.lg2fRecuperacao.value = 'ABCD-EFGH';
    await a.ids.lg2fForm.disparar('submit');
    assert.equal(a.ids.lg2fErro.textContent, 'Não confere');
    assert.equal(a.ids.lg2fRecuperacao.value, '');
    assert.equal(a.ids.lg2fRecuperacao.getAttribute('aria-invalid'), 'true');
});

for (const erro of ['expirada', 'tentativas', 'recusada', 'google']) {
    test(`recusa que acaba com a espera (${erro}): a janela fecha e o aviso vai para o cartão`, async () => {
        const a = ambiente([{ erro, mensagem: 'Entre com a senha de novo.' }]);
        await a.ids.lg2fForm.disparar('submit');
        assert.equal(a.ids.lg2f.isConnected, false);
        assert.equal(a.ids.lgErro.textContent, 'Entre com a senha de novo.');
        assert.equal(a.ids.lgErro.hidden, false);
        assert.equal(a.ids.lgSenha.focado, 1);
    });
}

test('token vencido: volta ao login pelo envio comum, para ganhar token novo', async () => {
    const a = ambiente([{ erro: 'token', mensagem: 'x' }, { erro: 'token', mensagem: 'x' }]);
    await a.ids.lg2fForm.disparar('submit');
    assert.deepEqual(a.nativos, [a.ids.lg2fForm]);

    const b = ambiente([{ erro: 'token', mensagem: 'x' }]);
    await b.x.disparar('click');
    assert.deepEqual(b.nativos, [b.ids.lg2fCancelar]);
});

test('código de recuperação: troca os blocos, limpa o aviso e envia o outro campo', async () => {
    const a = ambiente([{ erro: 'codigo', mensagem: 'Código incorreto' }, { erro: 'recuperacao', mensagem: 'Não confere' }]);
    await a.ids.lg2fForm.disparar('submit');
    await a.ids.lg2fTroca.disparar('click');
    assert.equal(a.blocoCodigo.hidden, true);
    assert.equal(a.blocoRecuperacao.hidden, false);
    assert.equal(a.ids.lg2fRelogio.hidden, true, 'o contador é do código do aplicativo');
    assert.equal(a.ids.lg2fErro.hidden, true);
    assert.equal(a.ids.lg2fTroca.textContent, 'entrada.js.duas_etapas.voltar_ao_codigo');
    a.ids.lg2fRecuperacao.value = 'ABCD-EFGH';
    await a.ids.lg2fForm.disparar('submit');
    assert.equal(a.envios[1].corpo, 'recuperacao=ABCD-EFGH');
    await a.ids.lg2fTroca.disparar('click');
    assert.equal(a.ids.lg2fTroca.textContent, 'entrada.js.duas_etapas.usar_recuperacao');
});

test('o campo do código só aceita seis números', async () => {
    const a = ambiente();
    a.ids.lg2fCodigo.value = '12a 34567';
    await a.ids.lg2fCodigo.disparar('input');
    assert.equal(a.ids.lg2fCodigo.value, '123456');
});

test('Cancelar, X e Esc desistem no servidor e mostram o aviso no cartão', async () => {
    const desistir = [
        (a) => a.cancelar.disparar('click'),
        (a) => a.x.disparar('click'),
        async (a) => { const e = await a.documento.disparar('keydown', { key: 'Escape' }); assert.ok(e.parado, 'o Esc não chega às janelas de trás'); },
    ];
    for (const desiste of desistir) {
        const a = ambiente([{ ok: true, mensagem: 'Entrada cancelada' }]);
        await desiste(a);
        assert.equal(a.envios[0].url, '/login/segunda-etapa/cancelar');
        assert.equal(a.ids.lg2f.isConnected, false);
        assert.equal(a.ids.lgErro.textContent, 'Entrada cancelada');
    }
});

test('clicar fora desiste sem aviso; clicar dentro não desiste', async () => {
    const a = ambiente([{ ok: true, mensagem: 'Entrada cancelada' }]);
    await a.ids.lg2f.disparar('mousedown', { target: a.ids.lg2fCodigo });
    assert.equal(a.envios.length, 0);
    await a.ids.lg2f.disparar('mousedown', { target: a.ids.lg2f });
    assert.equal(a.envios.length, 1);
    assert.equal(a.ids.lg2f.isConnected, false);
    assert.equal(a.ids.lgErro.hidden, true);
});

test('com um envio em andamento, o segundo Enter, o Cancelar e a troca de modo não fazem nada', async () => {
    const a = ambiente([{ ok: true, destino: '/x' }]);
    a.ids.lg2fCodigo.value = '123456';
    await Promise.all([a.ids.lg2fForm.disparar('submit'), a.ids.lg2fForm.disparar('submit'), a.cancelar.disparar('click'), a.ids.lg2fTroca.disparar('click')]);
    assert.equal(a.envios.length, 1);
    assert.equal(a.ids.lg2fCodigo.value, '123456');
    assert.equal(a.blocoCodigo.hidden, false);
});

test('Tab dá a volta dentro da janela', async () => {
    const a = ambiente();
    a.documento.activeElement = a.ids.lg2fEntrar;
    const e = await a.documento.disparar('keydown', { key: 'Tab' });
    assert.ok(e.impedido);
    assert.equal(a.x.focado, 1);
    a.documento.activeElement = a.x;
    await a.documento.disparar('keydown', { key: 'Tab', shiftKey: true });
    assert.equal(a.ids.lg2fEntrar.focado, 1);
});

test('voltar do navegador com a página do cache pergunta de novo ao servidor', async () => {
    const a = ambiente();
    await a.janela.disparar('pageshow', { persisted: false });
    assert.deepEqual(a.destinos, []);
    await a.janela.disparar('pageshow', { persisted: true });
    assert.deepEqual(a.destinos, ['recarregou']);
});
