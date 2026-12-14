const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');

/*
 * js/configuracoes-usuario.js: o menu lateral do modal Configurações (desenho bj-config.js de 14/12/26). DOM de mentira,
 * só com o que as abas usam; a marcação de verdade é conferida em ModalDeConfiguracoesTest.
 */
function ambiente({ comAtalhos = true } = {}) {
    const no = (dataset = {}, marcas = []) => {
        const atributos = {};

        return {
            dataset, hidden: false, scrollTop: 0, focado: 0, setAttribute: (n, v) => { atributos[n] = v; }, getAttribute: (n) => atributos[n] ?? null,
            focus() { this.focado++; }, closest(s) { return marcas.includes(s) ? this : null; }, matches: () => false, querySelector: () => null, querySelectorAll: () => [],
        };
    };
    const chaves = ['conta', 'tela', 'visual', 'escritorio', 'ajuda'];
    const abas = chaves.map((k) => no({ bjcfAba: k }, ['[data-bjcf-aba]']));
    const paginas = chaves.map((k) => Object.assign(no({ bjcfPagina: k }), { hidden: k !== 'conta' }));
    const painel = no(); const x = no({}, ['[data-bjcf-x]']); const cookies = no({}, ['[data-bjcf-cookies]']); const abridor = no({}, ['[data-bj-cfg]']);
    const modal = Object.assign(no(), {
        hidden: true,
        querySelector: (s) => ({ '[data-bjcf-painel]': painel, '[data-bjcf-x]': x, '[data-bjcf-lista]': comAtalhos ? { querySelectorAll: () => [] } : null }[s] || null),
        querySelectorAll: (s) => ({ '[data-bjcf-aba]': abas, '[data-bjcf-pagina]': paginas }[s] || []),
    });
    const ouvintes = {};
    const documento = {
        getElementById: (id) => (id === 'bjcf-ov' ? modal : null), querySelector: () => null, querySelectorAll: () => [],
        addEventListener: (tipo, f) => { (ouvintes[tipo] ||= []).push(f); },
    };
    const janela = { addEventListener() {} };
    vm.runInContext(readFileSync(path.resolve(__dirname, '../../app/public/js/configuracoes-usuario.js'), 'utf8'), vm.createContext({
        window: janela, document: documento, clearTimeout() {}, setTimeout: () => 1, clearInterval() {}, setInterval: () => 1,
    }));
    const clicar = (alvo) => {
        const e = { target: alvo, impedido: false, parado: false, preventDefault() { this.impedido = true; }, stopPropagation() { this.parado = true; } };
        ouvintes.click.forEach((f) => f(e));

        return e;
    };

    return {
        modal, painel, x, cookies, abridor, clicar, aba: (k) => abas[chaves.indexOf(k)], janela,
        aberta: () => paginas.filter((p) => !p.hidden).map((p) => p.dataset.bjcfPagina),
        marcada: () => abas.filter((b) => b.getAttribute('aria-current') === 'true').map((b) => b.dataset.bjcfAba),
    };
}

test('clicar na aba mostra só a página dela, marca a aba e volta a rolagem ao começo', () => {
    const a = ambiente();
    a.clicar(a.abridor);
    assert.equal(a.modal.hidden, false);
    assert.deepEqual(a.aberta(), ['conta']);
    a.painel.scrollTop = 120;
    a.clicar(a.aba('escritorio'));
    assert.deepEqual(a.aberta(), ['escritorio']);
    assert.deepEqual(a.marcada(), ['escritorio']);
    assert.equal(a.aba('conta').getAttribute('aria-current'), 'false');
    assert.equal(a.painel.scrollTop, 0);
    assert.equal(a.modal.hidden, false);
});

test('fechar e abrir de novo na mesma página volta na aba em que a pessoa estava', () => {
    const a = ambiente();
    a.clicar(a.abridor);
    a.clicar(a.aba('visual'));
    a.clicar(a.x);
    assert.equal(a.modal.hidden, true);
    a.clicar(a.abridor);
    assert.deepEqual(a.aberta(), ['visual']);
    assert.deepEqual(a.marcada(), ['visual']);
});

test('Preferências de cookies fecha o modal e deixa o clique seguir até o cookies.js', () => {
    const a = ambiente();
    a.clicar(a.abridor);
    const e = a.clicar(a.cookies);
    assert.equal(a.modal.hidden, true);
    assert.equal(e.parado, false);
    assert.equal(e.impedido, false);
});

test('sem o Expediente não há a lista de atalhos: a janela abre e o foco vai para o X', () => {
    const a = ambiente({ comAtalhos: false });
    a.clicar(a.abridor);
    assert.equal(a.modal.hidden, false);
    assert.equal(a.x.focado, 1);
});
