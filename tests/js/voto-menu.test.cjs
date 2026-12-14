/* Menu de três pontos do Voto (app/public/js/voto-menu.js): o mouse leva o foco ao item, para só um ficar destacado. */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');

const CODIGO = readFileSync(path.resolve(__dirname, '../../app/public/js/voto-menu.js'), 'utf8');

function ambiente() {
    const ouvintes = {};
    const document = {
        activeElement: null,
        addEventListener(tipo, f) { (ouvintes[tipo] = ouvintes[tipo] || []).push(f); },
        querySelectorAll: () => [],
    };
    function item(nome) {
        return {
            nome, focos: [],
            focus(opcoes) { this.focos.push(opcoes); document.activeElement = this; },
            closest(seletor) { return seletor === '.vKm a, .vKm button' ? this : null; },
        };
    }
    vm.runInContext(CODIGO, vm.createContext({ document, window: {} }));
    return { document, item, passar: alvo => ouvintes.mouseover.forEach(f => f({ target: alvo })) };
}

test('passar o mouse em outro item leva o foco para ele', () => {
    const a = ambiente();
    const primeiro = a.item('Assistir ao vivo');
    const ultimo = a.item('Documento de auditoria');
    primeiro.focus();
    a.passar(ultimo);
    assert.equal(a.document.activeElement, ultimo);
    assert.equal(ultimo.focos[0].preventScroll, true, 'a página não rola com o mouse');
});

test('mouse dentro do item já focado não repete o foco', () => {
    const a = ambiente();
    const item = a.item('Assistir ao vivo');
    item.focus();
    a.passar(item);
    assert.equal(item.focos.length, 1);
});

test('mouse fora do menu não mexe no foco', () => {
    const a = ambiente();
    const item = a.item('Assistir ao vivo');
    item.focus();
    a.passar({ closest: () => null });
    a.passar({});
    assert.equal(a.document.activeElement, item);
});
