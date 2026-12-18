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
        this.disabled = false; this.offsetParent = {}; this.dataset = {}; this.classes = new Set(); this.style = {};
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
    get classList() {
        return { toggle: (c, sim) => (sim ? this.classes.add(c) : this.classes.delete(c)), add: (c) => this.classes.add(c), remove: (c) => this.classes.delete(c) };
    }
    getAttribute(n) { return this.atributos[n] ?? null; }
    setAttribute(n, v) { this.atributos[n] = v; }
    removeAttribute(n) { delete this.atributos[n]; }
    todos() { return this.childNodes.filter((n) => n instanceof No).flatMap((n) => [n, ...n.todos()]); }
    closest(seletor) { for (let n = this; n; n = n.parentElement) { if (seletor === '[hidden]' ? n.hidden : n.bate(seletor)) { return n; } } return null; }
    appendChild(n) { this.append(n); }
    remove() { this.parentElement.childNodes = this.parentElement.childNodes.filter((n) => n !== this); }
    select() { this.selecionado = true; }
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

// `master` (o padrão aqui) vai direto ao aplicativo, como antes da forma e-mail; `master: false` passa pela escolha.
function ambiente(respostas = [], { ligada = false, area = true, comando = true, master = true, forma = 'aplicativo' } = {}) {
    const ids = {};
    const com = (id, n) => { ids[id] = n; return n; };
    const mostra = (estado, extra = {}) => ({ 'data-df-mostra': estado, ...((estado === 'ativa') === ligada ? {} : { hidden: '' }), ...extra });
    const submeter = () => no({ tag: 'button', type: 'submit' });
    const fechar = () => no({ tag: 'button', 'data-df-fechar': '' });
    const entrada = (id) => com(id, no({ tag: 'input', class: 'bj2f__entrada' }));

    const cartao = no({
        'data-df-cartao': '', 'data-email': 'ana@adv.com', 'data-url-ativacao': '/a', 'data-url-confirmar': '/a/c', 'data-url-desativar': '/d', 'data-url-codigos': '/n',
        'data-url-email-enviar': '/e', 'data-url-email-confirmar': '/e/c', 'data-master': master ? '1' : '0', 'data-forma': forma,
    },
    no(mostra('ativa'), no({ 'data-df-quando': '' }), no({ 'data-df-forma-nome': '' })), no(mostra('desativada')),
    no(mostra('ativa', { tag: 'button', 'data-df': 'desativar' })), no(mostra('desativada', { tag: 'button', 'data-df': 'ativar' })),
    no(mostra('ativa'), no({ 'data-df-restam': '' }), no({ tag: 'button', 'data-df': 'novos' })),
    no({ 'data-df-msg': '', hidden: '' }));

    const lista = () => no({ 'data-df-codigos': '' });
    const radio = (valor) => Object.assign(no({ tag: 'input', name: 'dfForma', value: valor }), { value: valor, checked: false });
    const ativar = com('dfAtivar', no({ hidden: '' }, no({ role: 'dialog' },
        no({ 'data-df-passo': '0', hidden: '' }, radio('aplicativo'), radio('email'), no({ 'data-df-erro': '', hidden: '' }), fechar(), submeter()),
        no({ 'data-df-passo': 'email', hidden: '' }, no({ tag: 'p' }, no({ 'data-df-destino': '' })),
            no({}, entrada('dfEmailCodigo'), com('dfEmailErro', no({ 'data-df-erro': '', hidden: '' }))),
            com('dfEmailRelogio', no({})), com('dfEmailReenviar', no({ tag: 'button' })), no({ tag: 'button', 'data-df-voltar-escolha': '' }), submeter()),
        no({ 'data-df-passo': '1' }, com('dfConta', no({ tag: 'input' })), com('dfCodigoManual', no({ tag: 'input' })),
            no({ tag: 'button', 'data-df-copiar': 'chave' }), no({ tag: 'button', 'data-df-copiar': 'endereco' }), no({ 'data-df-erro': '', hidden: '' }), fechar(), submeter()),
        no({ 'data-df-passo': '2', hidden: '' }, no({}, entrada('dfCodigo'), com('dfCodigoErro', no({ 'data-df-erro': '', hidden: '' }))), no({ tag: 'button', 'data-df-voltar': '' }), submeter()),
        no({ 'data-df-passo': '3', hidden: '' }, no({ 'data-df-forma': 'aplicativo' }), no({ 'data-df-forma': 'email', hidden: '' }), lista(), no({ tag: 'button', 'data-df-copiar': 'codigos' }), no({ tag: 'button', 'data-df-baixar': '' }), fechar()))));
    const confirmar = com('dfConfirmar', no({
        hidden: '', 'data-desativar-titulo': 'Desativar', 'data-desativar-sub': 'sub desativar', 'data-novos-titulo': 'Gerar', 'data-novos-sub': 'sub gerar',
        'data-desativar-sub-email': 'sub desativar email', 'data-novos-sub-email': 'sub gerar email',
    }, no({ role: 'dialog' }, com('dfConfirmarTitulo', no({})), no({ class: 'bj2f__sub' }), no({ tag: 'form' },
        no({ 'data-2f-modo': 'codigo' }, no({ tag: 'p', 'data-2f-forma': 'aplicativo' }), no({ tag: 'p', 'data-2f-forma': 'email', hidden: '' }, no({ 'data-2f-destino': '' })), entrada('df2fCodigo')), no({ 'data-2f-modo': 'recuperacao', hidden: '' }, entrada('df2fRecuperacao')),
        com('df2fErro', no({ hidden: '' })), com('df2fRelogio', no({ 'data-2f-modo': 'codigo' })),
        no({ 'data-2f-modo': 'codigo' }, com('df2fReenviar', no({ tag: 'button', 'data-2f-forma': 'email', hidden: '' }))), com('df2fTroca', no({ tag: 'button' })), fechar(), submeter()))));
    const novos = com('dfNovos', no({ hidden: '' }, no({ role: 'dialog' }, lista(), fechar())));

    const documento = new No();
    documento.append(cartao, ativar, confirmar, novos);
    Object.assign(documento, {
        documentElement: { lang: 'pt-BR' }, activeElement: null, getElementById: (id) => ids[id],
        createElement: () => no({}), body: no({}),
        execCommand: () => { const c = documento.body.childNodes[0]; if (comando && c.selecionado) { copiados.push('campo:' + c.value); } return comando; },
    });
    const seletorComum = documento.querySelector.bind(documento);
    documento.querySelector = (s) => (s === 'meta[name="csrf-token"]' ? { content: 'token-ajax' } : seletorComum(s));
    const envios = []; const copiados = []; const pendentes = []; const parados = []; const depois = []; let relogios = 0;
    const contexto = vm.createContext({
        document: documento, window: {
            BJ_T: { t: (chave, campos) => chave.split('.').pop() + (campos ? ':' + Object.values(campos).join() : '') },
            BJFormato: { data: (v) => 'data(' + new Date(v).toISOString().slice(0, 10) + ')', dataHora: () => 'dataHora' },
        },
        navigator: area ? { clipboard: { writeText: async (t) => { copiados.push(t); } } } : {},
        setInterval: () => ++relogios, clearInterval: (n) => parados.push(n), setTimeout: (f, ms) => { if (ms === 40) { f(); } else { depois.push(f); } },
        fetch: async (url, opcoes) => {
            envios.push({ url, corpo: JSON.parse(opcoes.body), token: opcoes.headers['X-CSRF-Token'] });
            const r = respostas.shift();
            if (r === 'espera') { await new Promise((solta) => pendentes.push(solta)); return { ok: true, status: 200, json: async () => ({ chave: 'TARDE', endereco: 'x', nomeDaConta: 'y' }) }; }
            if (r === 'html') { return { ok: false, status: 502, json: async () => { throw new SyntaxError('<html>'); } }; }
            if (!r) { throw new Error('sem rede'); }

            return { ok: r.status === 200, status: r.status, json: async () => r.dados };
        },
    });
    vm.runInContext(readFileSync(path.resolve(__dirname, '../../app/public/js/duas-etapas-config.js'), 'utf8'), contexto);

    const botao = (qual) => cartao.querySelector(`[data-df="${qual}"]`);
    const passo = (n) => ativar.querySelector(`[data-df-passo="${n}"]`);

    return { ids, cartao, ativar, confirmar, novos, documento, envios, copiados, pendentes, parados, depois, botao, passo, aviso: () => cartao.querySelector('[data-df-msg]'), formulario: confirmar.querySelector('form') };
}

const SEGREDO = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
const EM_BLOCOS = 'ABCD EFGH IJKL MNOP QRST UVWX YZ23 4567';
const CHAVE = { status: 200, dados: { chave: SEGREDO, endereco: 'otpauth://totp/x', nomeDaConta: 'BlueJus: ana@adv.com' } };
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
    assert.equal(a.ids.dfCodigoManual.value, EM_BLOCOS, 'em blocos de quatro, como no desenho');
    assert.equal(a.ids.dfConta.value, 'BlueJus: ana@adv.com');
    await a.ativar.querySelector('[data-df-copiar="endereco"]').click();
    await a.ativar.querySelector('[data-df-copiar="chave"]').click();
    assert.deepEqual(a.copiados, ['otpauth://totp/x', SEGREDO], 'a cópia leva a chave sem espaços');
    assert.match(a.ativar.querySelector('[data-df-copiar="chave"]').textContent, /copiado$/);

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
    assert.match(a.cartao.querySelector('[data-df-quando]').textContent, /^ativada_em:data\(\d{4}-\d\d-\d\d\)$/);
    assert.equal(a.aviso().textContent, 'ativada');

    await a.passo(3).querySelector('[data-df-copiar="codigos"]').click();
    assert.match(a.copiados[2], /^arquivo_titulo:ana@adv\.com\narquivo_quando:dataHora\n\nAAAA-0001\n[\s\S]+AAAA-0008\n\narquivo_aviso$/);

    await a.passo(3).querySelector('[data-df-fechar]').click();
    assert.equal(a.ativar.hidden, true);
    ['dfConta', 'dfCodigoManual', 'dfCodigo', 'df2fCodigo', 'df2fRecuperacao'].forEach((c) => assert.equal(a.ids[c].value, '', c));
    const antes = a.copiados.length;
    a.depois.splice(0).forEach((f) => f());
    assert.doesNotMatch(a.ativar.querySelector('[data-df-copiar="chave"]').textContent, /copiado/, 'o botão volta ao que era');
    await a.passo(3).querySelector('[data-df-copiar="codigos"]').click();
    await a.ativar.querySelector('[data-df-copiar="endereco"]').click();
    assert.equal(a.copiados.length, antes, 'fechada, não há mais o que copiar');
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
    assert.equal(a.ids.dfCodigoManual.value, EM_BLOCOS, 'voltar mantém a chave já cadastrada');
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
    assert.equal(a.ids.dfCodigoManual.value, '');
});

test('enquanto o servidor confere, nada fecha a janela (os códigos só aparecem uma vez)', async () => {
    const a = ambiente([CHAVE, 'espera']);
    await a.botao('ativar').click();
    await a.passo(1).disparar('submit');
    a.passo(2).disparar('submit');
    await new Promise((r) => setImmediate(r));
    a.passo(2).disparar('submit');
    await new Promise((r) => setImmediate(r));
    assert.equal(a.envios.length, 2, 'o segundo Enter não envia de novo');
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
    assert.ok(a.parados.includes(1), 'o contador para ao fechar');
    assert.equal(a.ids.df2fCodigo.value, '');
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

test('nos códigos novos, o Esc não fecha nem passa adiante; clicar dentro não fecha e clicar fora fecha', async () => {
    const a = ambiente([CODIGOS], { ligada: true });
    await a.botao('novos').click();
    await a.formulario.disparar('submit');
    assert.equal((await a.documento.disparar('keydown', { key: 'Escape' })).parado, true);
    await a.novos.disparar('mousedown', { target: a.novos.querySelector('[data-df-codigos]') });
    assert.equal(a.novos.hidden, false);
    await a.novos.disparar('mousedown');
    assert.equal(a.novos.hidden, true);
    assert.deepEqual(a.novos.querySelector('[data-df-codigos]').childNodes, []);
});

test('durante a conferência, trocar de modo e enviar de novo não fazem nada', async () => {
    const a = ambiente(['espera'], { ligada: true });
    await a.botao('desativar').click();
    a.ids.df2fCodigo.value = '123456';
    a.formulario.disparar('submit');
    await new Promise((r) => setImmediate(r));
    await a.ids.df2fTroca.click();
    a.formulario.disparar('submit');
    await new Promise((r) => setImmediate(r));
    assert.equal(a.envios.length, 1);
    assert.equal(a.ids.df2fCodigo.value, '123456');
    assert.equal(a.ids.df2fRelogio.hidden, false);
});

test('fora de ordem: o cartão passa a mostrar o estado que vale no servidor', async () => {
    const ativa = ambiente([{ status: 409, dados: { erro: 'Já está ativa', estado: { ativa: true, ativadaEm: '2026-12-01T12:00:00+00:00', restantes: 2 } } }]);
    await ativa.botao('ativar').click();
    assert.equal(ativa.cartao.dataset.estado, 'ativa');
    assert.equal(ativa.cartao.querySelector('[data-df-quando]').textContent, 'ativada_em:data(2026-12-01)');
    assert.equal(ativa.cartao.querySelector('[data-df-restam]').classes.has('bjcf-df-poucos'), true);
    await ativa.passo(1).querySelector('[data-df-fechar]').click();
    assert.equal(ativa.botao('desativar').focado, 1);

    const desligada = ambiente([{ status: 409, dados: { erro: 'Não está ativa', estado: { ativa: false, ativadaEm: null, restantes: 0 } } }], { ligada: true });
    await desligada.botao('novos').click();
    await desligada.formulario.disparar('submit');
    assert.equal(desligada.ids.df2fErro.textContent, 'Não está ativa');
    assert.equal(desligada.cartao.dataset.estado, 'desativada');
    await desligada.confirmar.querySelector('[data-df-fechar]').click();
    assert.equal(desligada.botao('ativar').focado, 1, 'o botão que abriu sumiu com o bloco dos códigos');
});

for (const [caso, respostas] of [['sem rede', []], ['resposta que não é JSON', ['html']]]) {
    test(`${caso}: o aviso aparece, a janela fica e o código digitado também`, async () => {
        const a = ambiente(respostas, { ligada: true });
        await a.botao('desativar').click();
        a.ids.df2fCodigo.value = '123456';
        await a.formulario.disparar('submit');
        assert.equal(a.ids.df2fErro.textContent, 'falha');
        assert.equal(a.ids.df2fErro.hidden, false);
        assert.equal(a.ids.df2fCodigo.value, '123456');
        assert.equal(a.ids.df2fCodigo.getAttribute('aria-invalid'), null);
        assert.equal(a.formulario.querySelector('[type="submit"]').disabled, false);
        assert.equal(a.confirmar.hidden, false);
    });
}

test('sem a área de transferência, copia por um campo temporário; se nem assim der, o botão não diz que copiou', async () => {
    for (const comando of [true, false]) {
        const a = ambiente([CHAVE], { area: false, comando });
        await a.botao('ativar').click();
        const botao = a.ativar.querySelector('[data-df-copiar="chave"]');
        await botao.click();
        assert.deepEqual(a.copiados, comando ? ['campo:' + SEGREDO] : []);
        assert.equal(/copiado$/.test(botao.textContent), comando);
        assert.deepEqual(a.documento.body.childNodes, [], 'a chave não fica num campo esquecido');
        assert.equal(botao.focado, 1);
    }
});

test('Tab dá a volta dentro da janela', async () => {
    const a = ambiente([], { ligada: true });
    await a.botao('desativar').click();
    const alvos = a.confirmar.querySelectorAll('button, input');
    a.documento.activeElement = alvos[alvos.length - 1];
    const antes = alvos[0].focado;
    await a.documento.disparar('keydown', { key: 'Tab' });
    assert.equal(alvos[0].focado, antes + 1);
    a.documento.activeElement = alvos[0];
    await a.documento.disparar('keydown', { key: 'Tab', shiftKey: true });
    assert.equal(alvos[alvos.length - 1].focado, 1);
});

/* ----------------------------------- forma e-mail (spec entrada-google-apple-codigo-por-email) ----- */
const ENVIADO = (falta = 60) => ({ status: 200, dados: { ok: true, destino: 'a•••@adv.com', reenvioFalta: falta } });

test('ativar sem ser Master: a escolha vem primeiro, e o aplicativo segue o caminho de sempre', async () => {
    const a = ambiente([CHAVE], { master: false });
    await a.botao('ativar').click();
    assert.equal(a.passo(0).hidden, false);
    assert.equal(a.passo(1).hidden, true);
    assert.equal(a.envios.length, 0, 'nada vai ao servidor antes da escolha');
    assert.equal(a.passo(0).querySelectorAll('[name="dfForma"]').find((r) => r.checked).value, 'aplicativo', 'o aplicativo vem marcado');
    await a.passo(0).disparar('submit');
    assert.equal(a.passo(1).hidden, false);
    assert.equal(a.envios[0].url, '/a');
    assert.equal(a.ids.dfCodigoManual.value, EM_BLOCOS);
});

test('ativar pelo e-mail: manda o código, mostra o endereço, confere e mostra os códigos de recuperação', async () => {
    const a = ambiente([ENVIADO(), CODIGOS], { master: false });
    await a.botao('ativar').click();
    a.passo(0).querySelectorAll('[name="dfForma"]').forEach((r) => { r.checked = r.value === 'email'; });
    await a.passo(0).disparar('submit');
    assert.equal(a.passo('email').hidden, false);
    assert.deepEqual(a.envios[0], { url: '/e', corpo: { finalidade: 'ativacao' }, token: 'token-ajax' });
    assert.equal(a.passo('email').querySelector('[data-df-destino]').textContent, 'a•••@adv.com');
    assert.equal(a.ids.dfEmailReenviar.disabled, true, 'o reenvio espera os 60 segundos');
    assert.match(a.ids.dfEmailRelogio.textContent, /^reenviar_em:\d+$/);

    a.ids.dfEmailCodigo.value = '654321';
    await a.passo('email').disparar('submit');
    assert.deepEqual(a.envios[1], { url: '/e/c', corpo: { codigo: '654321' }, token: 'token-ajax' });
    assert.equal(a.passo(3).hidden, false);
    assert.equal(a.passo(3).querySelector('[data-df-forma="email"]').hidden, false);
    assert.equal(a.passo(3).querySelector('[data-df-forma="aplicativo"]').hidden, true);
    assert.equal(a.cartao.dataset.estado, 'ativa');
    assert.equal(a.cartao.dataset.forma, 'email');
    assert.equal(a.cartao.querySelector('[data-df-forma-nome]').textContent, 'forma_email');
    assert.equal(a.aviso().textContent, 'ativada_email');
    await a.passo(3).querySelector('[data-df-fechar]').click();
    assert.equal(a.ids.dfEmailCodigo.value, '');
});

test('ativar pelo e-mail: código recusado marca o campo; reenviar manda outro e avisa', async () => {
    const a = ambiente([ENVIADO(0), { status: 422, dados: { erro: 'Código incorreto' } }, ENVIADO()], { master: false });
    await a.botao('ativar').click();
    a.passo(0).querySelectorAll('[name="dfForma"]').forEach((r) => { r.checked = r.value === 'email'; });
    await a.passo(0).disparar('submit');
    a.ids.dfEmailCodigo.value = '000000';
    await a.passo('email').disparar('submit');
    assert.equal(a.ids.dfEmailErro.textContent, 'Código incorreto');
    assert.equal(a.ids.dfEmailCodigo.getAttribute('aria-invalid'), 'true');
    assert.equal(a.ids.dfEmailReenviar.disabled, false);
    await a.ids.dfEmailReenviar.click();
    assert.deepEqual(a.envios[2].corpo, { finalidade: 'ativacao' });
    assert.equal(a.ids.dfEmailErro.textContent, 'reenviado');
    assert.equal(a.ids.dfEmailErro.classes.has('bj2f__erro--aviso'), true);
    assert.equal(a.ids.dfEmailReenviar.disabled, true);

    await a.passo('email').querySelector('[data-df-voltar-escolha]').click();
    assert.equal(a.passo(0).hidden, false);
});

test('ativar pelo e-mail: recusa do envio aparece na janela', async () => {
    const a = ambiente([{ status: 429, dados: { erro: 'Limite de códigos' } }], { master: false });
    await a.botao('ativar').click();
    a.passo(0).querySelectorAll('[name="dfForma"]').forEach((r) => { r.checked = r.value === 'email'; });
    await a.passo(0).disparar('submit');
    assert.equal(a.ids.dfEmailErro.textContent, 'Limite de códigos');
    assert.equal(a.ids.dfEmailErro.hidden, false);
});

test('desativar na forma e-mail: abrir manda o código, o texto é o do e-mail e o código confere', async () => {
    const a = ambiente([ENVIADO(), { status: 200, dados: { ok: true } }], { ligada: true, forma: 'email', master: false });
    await a.botao('desativar').click();
    assert.deepEqual(a.envios[0].corpo, { finalidade: 'confirmacao' });
    assert.equal(a.confirmar.querySelector('.bj2f__sub').textContent, 'sub desativar email');
    assert.equal(a.confirmar.querySelector('[data-2f-forma="email"]').hidden, false);
    assert.equal(a.confirmar.querySelector('[data-2f-forma="aplicativo"]').hidden, true);
    assert.equal(a.ids.df2fReenviar.hidden, false);
    assert.equal(a.confirmar.querySelector('[data-2f-destino]').textContent, 'a•••@adv.com');
    a.ids.df2fCodigo.value = '123456';
    await a.formulario.disparar('submit');
    assert.deepEqual(a.envios[1], { url: '/d', corpo: { codigo: '123456' }, token: 'token-ajax' });
    assert.equal(a.cartao.dataset.estado, 'desativada');
    assert.equal(a.cartao.dataset.forma, 'aplicativo', 'desligada, a forma volta ao padrão');
});

test('gerar códigos na forma aplicativo não manda e-mail', async () => {
    const a = ambiente([CODIGOS], { ligada: true, master: false });
    await a.botao('novos').click();
    assert.equal(a.confirmar.querySelector('.bj2f__sub').textContent, 'sub gerar');
    assert.equal(a.ids.df2fReenviar.hidden, true);
    a.ids.df2fCodigo.value = '123456';
    await a.formulario.disparar('submit');
    assert.equal(a.envios.length, 1);
    assert.equal(a.envios[0].url, '/n');
});
