const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');

/* A cédula só se recarrega quando ninguém está votando: nem na cabine, nem na reserva (voto simples). Script real. */
const ler = (nome) => readFileSync(path.resolve(__dirname, '../../app/public/js/' + nome), 'utf8');

function ambiente(guardado = {}) {
    const campos = [{ type: 'hidden', value: 'csrf' }, { type: 'checkbox', checked: false, value: '7' }, { type: 'text', value: '' }];
    const reserva = { hidden: true, contains: (e) => campos.includes(e), querySelectorAll: () => campos };
    const classes = new Set();
    const timers = [];
    const pecas = { janela: null };
    const votar = { focos: 0, focus() { this.focos += 1; } };
    const ouvintes = {};
    const form = { addEventListener: (t, f) => { ouvintes[t] = f; } };
    const relogio = { agora: 1000 };
    let recargas = 0;
    const document = {
        body: { classList: { contains: (c) => classes.has(c) }, getAttribute: () => '30' },
        activeElement: { closest: () => null },
        querySelector: (s) => (s.startsWith('[data-voto-janela-raiz]') ? pecas.janela : s === '[data-vc-liberada="2"] [data-vc-abrir-cabine]' ? votar : null),
        querySelectorAll: (s) => ({ '[data-vc-reserva]': [reserva], '[data-vc-comprovante-email]': [form] }[s] || []),
    };
    const sessionStorage = { getItem: (k) => guardado[k] ?? null, setItem: (k, v) => { guardado[k] = v; }, removeItem: (k) => { delete guardado[k]; } };
    const window = { location: { reload() { recargas += 1; } } };
    vm.runInContext(ler('voto-cedula.js'), vm.createContext({ window, document, sessionStorage, Date: { now: () => relogio.agora }, setTimeout: (f) => timers.push(f), setInterval() {} }));

    return { pecas, votar, guardado, relogio, digitaEmail: () => ouvintes.input(), campos, reserva, classes, document, window, recargas: () => recargas, passa: () => timers.splice(0).forEach((f) => f()) };
}

test('sem ninguém votando, recarrega', () => {
    const a = ambiente();
    a.passa();
    assert.equal(a.recargas(), 1);
});

test('reserva com caixa marcada, número digitado ou em foco segura a recarga até ser solta', () => {
    for (const usar of [(a, v) => { a.campos[1].checked = v; }, (a, v) => { a.campos[2].value = v ? '9' : ''; }, (a, v) => { a.document.activeElement = v ? a.campos[2] : { closest: () => null }; }]) {
        const a = ambiente();
        a.reserva.hidden = false;
        a.campos[2].closest = () => null;
        usar(a, true);
        a.passa(); a.passa();
        assert.equal(a.recargas(), 0);
        usar(a, false);
        a.passa();
        assert.equal(a.recargas(), 1);
    }
});

test('a recarga pedida quando uma pauta termina também espera a cabine fechar', () => {
    const a = ambiente();
    a.classes.add('uAberta');
    a.window.VotoCedula.recarregar();
    a.passa();
    assert.equal(a.recargas(), 0);
    a.classes.delete('uAberta');
    a.passa();
    assert.equal(a.recargas(), 1);
});

test('janela aberta segura a recarga até fechar', () => {
    const a = ambiente();
    a.pecas.janela = {};
    a.passa();
    assert.equal(a.recargas(), 0);
    a.pecas.janela = null;
    a.passa();
    assert.equal(a.recargas(), 1);
});

test('e-mail digitado e não enviado segura a recarga, por até um minuto', () => {
    const a = ambiente();
    a.digitaEmail();
    a.passa();
    assert.equal(a.recargas(), 0);
    a.relogio.agora += 60000;
    a.passa();
    assert.equal(a.recargas(), 1);
});

test('quem estava num Votar da lista volta a ele depois da recarga', () => {
    const antes = ambiente();
    antes.document.activeElement = { closest: (s) => (s === '[data-vc-liberada]' ? { getAttribute: () => '2' } : null) };
    antes.passa();
    assert.equal(antes.recargas(), 1);
    const depois = ambiente(antes.guardado);
    assert.equal(depois.votar.focos, 1);
    assert.deepEqual(depois.guardado, {});
    assert.equal(ambiente().votar.focos, 0, 'sem foco guardado, nada muda');
});

/* voto-acompanhar.js inteiro, com uma pauta que a mesa acabou de encerrar. */
async function pautaTermina(window) {
    const timers = [];
    const peca = () => ({ textContent: '', style: {}, classList: { add() {}, remove() {} }, setAttribute() {} });
    const atributos = { 'data-vc-acomp': '1', 'data-vc-acomp-url': '/p', 'data-vc-acomp-estado': 'aberta', 'data-vc-acomp-modelo-participacao': '', 'data-vc-acomp-modelo-percentual': '', 'data-vc-acomp-estados': '{}' };
    const caixa = { getAttribute: (n) => atributos[n], setAttribute: (n, v) => { atributos[n] = v; }, querySelector: peca };
    const contexto = vm.createContext({
        window, document: { hidden: false, querySelectorAll: () => [caixa], addEventListener() {} },
        setTimeout: (f) => timers.push(f), clearTimeout() {},
        fetch: async () => ({ ok: true, status: 200, json: async () => ({ pautas: [{ id: 1, estado: 'encerrada', terminou: true, votaram: 1, aptas: 2, percentual: 50 }] }) }),
    });
    vm.runInContext(ler('voto-acompanhar.js'), contexto);
    timers.splice(0).forEach((f) => f());
    await new Promise((ok) => setTimeout(ok, 10));
    timers.splice(0).forEach((f) => f());

    return atributos['data-vc-acomp-estado'];
}

test('pauta encerrada: o Acompanhar recarrega pela cédula e, sem ela, direto', async () => {
    const chamadas = [];
    const location = { reload() { chamadas.push('direto'); } };
    assert.equal(await pautaTermina({ location, VotoCedula: { recarregar() { chamadas.push('cedula'); } } }), 'encerrada');
    assert.deepEqual(chamadas, ['cedula']);
    await pautaTermina({ location });
    assert.deepEqual(chamadas, ['cedula', 'direto']);
});
