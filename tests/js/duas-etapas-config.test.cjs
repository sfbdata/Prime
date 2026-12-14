const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');

/*
 * js/duas-etapas-config.js: ativar, desativar e gerar códigos nas Configurações (spec docs/specs/duas-etapas.md). DOM
 * de mentira com a mesma estrutura das marcações; a de verdade é conferida em SegurancaDaEntradaNasConfiguracoesTest.
 */
class No {
    constructor(atributos = {}, filhos = []) {
        this.atributos = { ...atributos }; this.childNodes = []; this.ouvintes = {}; this.texto = ''; this.value = ''; this.focado = 0;
        this.disabled = false; this.offsetParent = {}; this.dataset = {}; this.classes = new Set();
        this.hidden = 'hidden' in atributos;
        Object.keys(atributos).filter((a) => a.startsWith('data-')).forEach((a) => {
            this.dataset[a.slice(5).replace(/-(\w)/g, (_, l) => l.toUpperCase())] = atributos[a];
        });
        this.append(...filhos);
    }
    append(...nos) { nos.forEach((n) => { if (n instanceof No) { n.parentElement = this; } this.childNodes.push(n); }); }
    replaceChildren(...nos) { this.childNodes = []; this.texto = ''; this.append(...nos); }
    get textContent() { return this.texto + this.childNodes.map((n) => (n instanceof No ? n.textContent : n)).join(''); }
    set textContent(t) { this.childNodes = []; this.texto = String(t); }
    get classList() { return { toggle: (c, sim) => (sim ? this.classes.add(c) : this.classes.delete(c)) }; }
    getAttribute(n) { return this.atributos[n] ?? null; }
    setAttribute(n, v) { this.atributos[n] = v; }
    removeAttribute(n) { delete this.atributos[n]; }
    todos() { return this.childNodes.filter((n) => n instanceof No).flatMap((n) => [n, ...n.todos()]); }
    contains(no) { return no === this || this.todos().includes(no); }
    bate(seletor) {
        return seletor.split(',').some((s) => {
            let resto = s.trim();
            if (resto.endsWith(':not([hidden])')) { if (this.hidden) { return false; } resto = resto.slice(0, -':not([hidden])'.length); }
            const tag = /^[a-z]+/.exec(resto);
            if (tag && this.atributos.tag !== tag[0]) { return false; }
            return [...resto.matchAll(/\.([\w-]+)/g)].every((m) => (this.atributos.class || '').split(' ').includes(m[1]))
                && [...resto.matchAll(/\[([\w-]+)(?:="([^"]*)")?\]/g)].every((m) => m[1] in this.atributos && (m[2] === undefined || this.atributos[m[1]] === m[2]));
        });
    }
    querySelectorAll(seletor) {
        const partes = seletor.split(/ (?![^[]*\])/);
        if (partes.length > 1 && !seletor.includes(',')) {
            return this.querySelectorAll(partes[0]).flatMap((n) => n.querySelectorAll(partes.slice(1).join(' ')));
        }
        return this.todos().filter((n) => n.bate(seletor));
    }
    querySelector(seletor) { return this.querySelectorAll(seletor)[0] || null; }
    addEventListener(tipo, f) { (this.ouvintes[tipo] ||= []).push(f); }
    focus() { this.focado++; }
    click() { return this.disparar('click'); }
    async disparar(tipo, evento = {}) {
        const e = { target: this, parado: false, preventDefault() {}, stopImmediatePropagation() { this.parado = true; }, ...evento };
        for (const f of this.ouvintes[tipo] || []) { await f(e); }
        await new Promise((r) => setImmediate(r));

        return e;
    }
}

const no = (atributos, ...filhos) => new No(atributos, filhos);

function ambiente(respostas = [], { ligada = false } = {}) {
    const ids = {};
    const com = (id, n) => { ids[id] = n; return n; };
    const mostra = (estado, extra = {}) => ({ 'data-df-mostra': estado, ...((estado === 'ativa') === ligada ? {} : { hidden: '' }), ...extra });
    const submeter = () => no({ tag: 'button', type: 'submit' });
    const fechar = () => no({ tag: 'button', 'data-df-fechar': '' });
    const entrada = (id) => com(id, no({ tag: 'input', class: 'bj2f__entrada' }));

    const cartao = no({
        'data-df-cartao': '', 'data-email': 'ana@adv.com', 'data-url-ativacao': '/a', 'data-url-confirmar': '/a/c', 'data-url-desativar': '/d', 'data-url-codigos': '/n',
    },
    no(mostra('ativa'), no({ 'data-df-quando': '' })), no(mostra('desativada')),
    no(mostra('ativa', { tag: 'button', 'data-df': 'desativar' })), no(mostra('desativada', { tag: 'button', 'data-df': 'ativar' })),
    no(mostra('ativa'), no({ 'data-df-restam': '' }), no({ tag: 'button', 'data-df': 'novos' })),
    no({ 'data-df-msg': '', hidden: '' }));

    const lista = () => no({ 'data-df-codigos': '' });
    const ativar = com('dfAtivar', no({ hidden: '' }, no({ role: 'dialog' },
        no({ 'data-df-passo': '1' }, com('dfConta', no({ tag: 'input' })), com('dfChave', no({ tag: 'input' })),
            no({ tag: 'button', 'data-df-copiar': 'chave' }), no({ tag: 'button', 'data-df-copiar': 'endereco' }), no({ 'data-df-erro': '', hidden: '' }), fechar(), submeter()),
        no({ 'data-df-passo': '2', hidden: '' }, no({}, entrada('dfCodigo'), com('dfCodigoErro', no({ 'data-df-erro': '', hidden: '' }))), no({ tag: 'button', 'data-df-voltar': '' }), submeter()),
        no({ 'data-df-passo': '3', hidden: '' }, lista(), no({ tag: 'button', 'data-df-copiar': 'codigos' }), no({ tag: 'button', 'data-df-baixar': '' }), fechar()))));
    const confirmar = com('dfConfirmar', no({
        hidden: '', 'data-desativar-titulo': 'Desativar', 'data-desativar-sub': 'sub desativar', 'data-novos-titulo': 'Gerar', 'data-novos-sub': 'sub gerar',
    }, no({ role: 'dialog' }, com('dfConfirmarTitulo', no({})), no({ class: 'bj2f__sub' }), no({ tag: 'form' },
        no({ 'data-2f-modo': 'codigo' }, entrada('df2fCodigo')), no({ 'data-2f-modo': 'recuperacao', hidden: '' }, entrada('df2fRecuperacao')),
        com('df2fErro', no({ hidden: '' })), com('df2fRelogio', no({ 'data-2f-modo': 'codigo' })), com('df2fTroca', no({ tag: 'button' })), fechar(), submeter()))));
    const novos = com('dfNovos', no({ hidden: '' }, no({ role: 'dialog' }, lista(), fechar())));

    const documento = new No();
    documento.append(cartao, ativar, confirmar, novos);
    Object.assign(documento, {
        documentElement: { lang: 'pt-BR' }, activeElement: null, getElementById: (id) => ids[id],
        createElement: () => no({}),
    });
    const seletorComum = documento.querySelector.bind(documento);
    documento.querySelector = (s) => (s === 'meta[name="csrf-token"]' ? { content: 'token-ajax' } : seletorComum(s));
    const envios = []; const copiados = []; const pendentes = [];
    const contexto = vm.createContext({
        document: documento, window: { BJ_T: { t: (chave, campos) => chave.split('.').pop() + (campos ? ':' + Object.values(campos).join() : '') } },
        navigator: { clipboard: { writeText: async (t) => { copiados.push(t); } } },
        setInterval: () => 1, clearInterval() {}, setTimeout: (f, ms) => { if (ms === 40) { f(); } },
        fetch: async (url, opcoes) => {
            envios.push({ url, corpo: JSON.parse(opcoes.body), token: opcoes.headers['X-CSRF-Token'] });
            const r = respostas.shift();
            if (r === 'espera') { await new Promise((solta) => pendentes.push(solta)); return { ok: true, status: 200, json: async () => ({ chave: 'TARDE', endereco: 'x', nomeDaConta: 'y' }) }; }
            if (!r) { throw new Error('sem rede'); }

            return { ok: r.status === 200, status: r.status, json: async () => r.dados };
        },
    });
    vm.runInContext(readFileSync(path.resolve(__dirname, '../../app/public/js/duas-etapas-config.js'), 'utf8'), contexto);

    const botao = (qual) => cartao.querySelector(`[data-df="${qual}"]`);
    const passo = (n) => ativar.querySelector(`[data-df-passo="${n}"]`);

    return { ids, cartao, ativar, confirmar, novos, documento, envios, copiados, pendentes, botao, passo, aviso: () => cartao.querySelector('[data-df-msg]'), formulario: confirmar.querySelector('form') };
}

const CHAVE = { status: 200, dados: { chave: 'ABCD EFGH', endereco: 'otpauth://totp/x', nomeDaConta: 'BlueJus: ana@adv.com' } };
const OITO = ['AAAA-0001', 'AAAA-0002', 'AAAA-0003', 'AAAA-0004', 'AAAA-0005', 'AAAA-0006', 'AAAA-0007', 'AAAA-0008'];
const CODIGOS = { status: 200, dados: { ok: true, codigosDeRecuperacao: OITO } };

test('sem o cartão na página o script não faz nada', () => {
    vm.runInContext(readFileSync(path.resolve(__dirname, '../../app/public/js/duas-etapas-config.js'), 'utf8'), vm.createContext({ document: { querySelector: () => null } }));
});

test('ativar: chave, código e códigos de recuperação; o cartão muda e tudo sai da página ao fechar', async () => {
    const a = ambiente([CHAVE, CODIGOS]);
    await a.botao('ativar').click();
    assert.equal(a.ativar.hidden, false);
    assert.deepEqual(a.envios[0], { url: '/a', corpo: {}, token: 'token-ajax' });
    assert.equal(a.ids.dfChave.value, 'ABCD EFGH');
    assert.equal(a.ids.dfConta.value, 'BlueJus: ana@adv.com');
    await a.ativar.querySelector('[data-df-copiar="endereco"]').click();
    assert.deepEqual(a.copiados, ['otpauth://totp/x']);

    await a.passo(1).disparar('submit');
    assert.equal(a.passo(1).hidden, true);
    assert.equal(a.passo(2).hidden, false);
    a.ids.dfCodigo.value = '123456';
    await a.passo(2).disparar('submit');
    assert.deepEqual(a.envios[1], { url: '/a/c', corpo: { codigo: '123456' }, token: 'token-ajax' });
    assert.equal(a.passo(3).hidden, false);
    assert.deepEqual(a.passo(3).querySelector('[data-df-codigos]').childNodes.map((n) => n.textContent), OITO);

    assert.equal(a.cartao.dataset.estado, 'ativa');
    assert.equal(a.botao('ativar').hidden, true);
    assert.equal(a.botao('desativar').hidden, false);
    assert.equal(a.cartao.querySelector('[data-df-restam]').textContent, '8');
    assert.match(a.cartao.querySelector('[data-df-quando]').textContent, /^ativada_em:\d\d\/\d\d\/\d{4}$/);
    assert.equal(a.aviso().textContent, 'ativada');

    await a.passo(3).querySelector('[data-df-copiar="codigos"]').click();
    assert.match(a.copiados[1], /^arquivo_titulo:ana@adv\.com\narquivo_quando:.+\n\nAAAA-0001\n[\s\S]+AAAA-0008\n\narquivo_aviso$/);

    await a.passo(3).querySelector('[data-df-fechar]').click();
    assert.equal(a.ativar.hidden, true);
    assert.equal(a.ids.dfChave.value, '');
    assert.deepEqual(a.passo(3).querySelector('[data-df-codigos]').childNodes, []);
    assert.equal(a.botao('desativar').focado, 1, 'o Ativar sumiu: o foco vai para o Desativar');
});

test('ativar: código recusado limpa e marca o campo; falha do servidor não', async () => {
    const a = ambiente([CHAVE, { status: 422, dados: { erro: 'Código incorreto' } }, { status: 503, dados: { erro: 'Indisponível' } }]);
    await a.botao('ativar').click();
    await a.passo(1).disparar('submit');
    a.ids.dfCodigo.value = '000000';
    await a.passo(2).disparar('submit');
    assert.equal(a.ids.dfCodigoErro.textContent, 'Código incorreto');
    assert.equal(a.ids.dfCodigo.value, '');
    assert.equal(a.ids.dfCodigo.getAttribute('aria-invalid'), 'true');
    a.ids.dfCodigo.value = '111111';
    await a.passo(2).disparar('submit');
    assert.equal(a.ids.dfCodigoErro.textContent, 'Indisponível');
    assert.equal(a.ids.dfCodigo.value, '111111');
    assert.equal(a.ids.dfCodigo.getAttribute('aria-invalid'), null);
    assert.equal(a.cartao.dataset.estado, undefined, 'o cartão não mudou');

    await a.passo(2).querySelector('[data-df-voltar]').click();
    assert.equal(a.passo(1).hidden, false);
    assert.equal(a.ids.dfChave.value, 'ABCD EFGH', 'voltar mantém a chave já cadastrada');
});

test('ativar: sem a chave não há como continuar', async () => {
    const a = ambiente([{ status: 409, dados: { erro: 'Já está ativa' } }]);
    await a.botao('ativar').click();
    assert.equal(a.passo(1).querySelector('[data-df-erro]').textContent, 'Já está ativa');
    assert.equal(a.passo(1).querySelector('[type="submit"]').disabled, true);
    await a.passo(1).disparar('submit');
    assert.equal(a.passo(1).hidden, false);
});

test('ativar: a chave que chega depois de fechar não entra na página', async () => {
    const a = ambiente(['espera']);
    const abrindo = a.botao('ativar').click();
    await new Promise((r) => setImmediate(r));
    await a.passo(1).querySelector('[data-df-fechar]').click();
    a.pendentes.forEach((solta) => solta());
    await abrindo;
    await new Promise((r) => setImmediate(r));
    assert.equal(a.ids.dfChave.value, '');
});

test('enquanto o servidor confere, nada fecha a janela (os códigos só aparecem uma vez)', async () => {
    const a = ambiente([CHAVE, 'espera']);
    await a.botao('ativar').click();
    await a.passo(1).disparar('submit');
    a.passo(2).disparar('submit');
    await new Promise((r) => setImmediate(r));
    await a.documento.disparar('keydown', { key: 'Escape' });
    await a.ativar.disparar('mousedown');
    await a.passo(2).querySelector('[data-df-voltar]').click();
    assert.equal(a.ativar.hidden, false);
    assert.equal(a.passo(2).hidden, false);
});

test('desativar: pede o código e o cartão volta para desligado', async () => {
    const a = ambiente([{ status: 200, dados: { ok: true } }], { ligada: true });
    await a.botao('desativar').click();
    assert.equal(a.ids.dfConfirmarTitulo.textContent, 'Desativar');
    assert.equal(a.confirmar.querySelector('.bj2f__sub').textContent, 'sub desativar');
    a.ids.df2fCodigo.value = '123456';
    await a.formulario.disparar('submit');
    assert.deepEqual(a.envios[0], { url: '/d', corpo: { codigo: '123456' }, token: 'token-ajax' });
    assert.equal(a.confirmar.hidden, true);
    assert.equal(a.cartao.dataset.estado, 'desativada');
    assert.equal(a.botao('ativar').hidden, false);
    assert.equal(a.aviso().textContent, 'desativada');
});

test('gerar novos códigos: com um de recuperação, e os novos aparecem na própria janela', async () => {
    const a = ambiente([{ status: 422, dados: { erro: 'Não confere' } }, CODIGOS], { ligada: true });
    await a.botao('novos').click();
    assert.equal(a.ids.dfConfirmarTitulo.textContent, 'Gerar');
    await a.ids.df2fTroca.click();
    assert.equal(a.ids.df2fRelogio.hidden, true);
    a.ids.df2fRecuperacao.value = 'ABCD-EFGH';
    await a.formulario.disparar('submit');
    assert.deepEqual(a.envios[0].corpo, { recuperacao: 'ABCD-EFGH' });
    assert.equal(a.ids.df2fErro.textContent, 'Não confere');
    assert.equal(a.ids.df2fRecuperacao.getAttribute('aria-invalid'), 'true');
    a.ids.df2fRecuperacao.value = 'ABCD-EFGI';
    await a.formulario.disparar('submit');
    assert.equal(a.envios[1].url, '/n');
    assert.equal(a.confirmar.hidden, true);
    assert.equal(a.novos.hidden, false);
    assert.deepEqual(a.novos.querySelector('[data-df-codigos]').childNodes.map((n) => n.textContent), OITO);
    assert.equal(a.aviso().textContent, 'novos');
    assert.equal(a.cartao.querySelector('[data-df-restam]').classes.has('bjcf-df-poucos'), false);
});

test('Esc fecha só a janela de cima e não chega ao modal Configurações; fechada, o Esc passa', async () => {
    const a = ambiente([], { ligada: true });
    await a.botao('desativar').click();
    assert.equal((await a.documento.disparar('keydown', { key: 'Escape' })).parado, true);
    assert.equal(a.confirmar.hidden, true);
    assert.equal(a.botao('desativar').focado, 1);
    assert.equal((await a.documento.disparar('keydown', { key: 'Escape' })).parado, false);
});
