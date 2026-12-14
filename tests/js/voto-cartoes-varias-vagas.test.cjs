const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');

/* Urna com mais de uma vaga: os cartões continuam na tela entre uma escolha e outra. Script real, DOM mínimo. */
const TEXTOS = {
    dica_varios: 'Você pode escolher até {n} nomes; para terminar antes, aperte CONFIRMA sem número.', dica_branco: 'DICA DE UMA VAGA',
    rodape_titulo: 'Aperte a tecla:', rodape_confirma: 'CONFIRMA para CONFIRMAR este voto', rodape_corrige: 'CORRIGE para REINICIAR este voto',
    nome_repetido: 'Você já escolheu este nome.', conhecer: 'Conhecer candidaturas',
};

function ambiente({ vagas = 3, eleicao = true, ids = [10, 11, 12] } = {}) {
    function elemento(tag = '') {
        const ouvintes = {}; const atributos = {};
        return {
            tag, children: [], textContent: '', className: '', disabled: false, atributos,
            classList: { add() {}, remove() {} }, focus() {}, appendChild(e) { this.children.push(e); },
            setAttribute(n, v) { atributos[n] = v; }, querySelector: () => null, querySelectorAll: () => [],
            addEventListener(tipo, f) { ouvintes[tipo] = f; }, clicar() { if (!this.disabled) { ouvintes.click(); } },
            insertBefore(e, ref) { this.children.splice(this.children.indexOf(ref), 0, e); return e; },
            get firstChild() { return this.children[0] || null; }, get childNodes() { return this.children; },
        };
    }
    const raiz = elemento();
    const pauta = { id: 5, titulo: 'Conselho', vagas, digitos: 1, eleicao, opcoes: [
        { id: ids[0], numero: 1, rotulo: 'Ana' }, { id: ids[1], numero: 2, rotulo: 'Bia' }, { id: ids[2], numero: 3, rotulo: 'Caio' },
        { id: 0, numero: 0, rotulo: 'Branco', abstencao: true },
    ] };
    const dados = { pautas: [pauta], simulacao: [pauta], csrf: 'x', urlVotar: '/pauta/__PAUTA__', textos: TEXTOS };
    const document = {
        querySelector: (s) => (s === '[data-vc-cabine]' ? raiz : { getAttribute: () => JSON.stringify(dados) }),
        querySelectorAll: () => [], createElement: elemento, createElementNS: (_, t) => elemento(t), createTextNode: (t) => ({ textContent: t }),
    };
    const contexto = vm.createContext({ window: { matchMedia: () => ({ matches: true }) }, document, URLSearchParams, sessionStorage: { removeItem() {} } });
    const codigo = readFileSync(path.resolve(__dirname, '../../app/public/js/voto-cabine.js'), 'utf8')
        .replace('    botoes.branco.addEventListener', `    som = false; desenhar = function () {}; gravar = function (votos) { globalThis.gravados = votos; };
    c = { fase: 'urna', sim: false, i: 0, dig: '', branco: false, escolhas: [], votos: [], ver: false };
    globalThis.cabine = { digito, confirma, corrige, telaVotando, estado: function () { return c; } }; return;
    botoes.branco.addEventListener`);
    vm.runInContext(codigo, contexto);

    return { cabine: contexto.cabine, tela: () => ler(contexto.cabine.telaVotando()), votos: () => contexto.gravados && JSON.parse(JSON.stringify(contexto.gravados)) };
}

function ler(wrap) {
    const todos = (no) => [no, ...(no.children || []).flatMap(todos)];
    const nos = todos(wrap);

    return {
        blocos: wrap.children.map((e) => e.className),
        cartoes: nos.filter((e) => e.className === 'uOpcao'),
        travados: nos.filter((e) => e.tag === 'button' && e.atributos['aria-disabled'] === 'true').map((e) => e.atributos['data-numero']),
        texto: nos.map((e) => e.textContent || '').join(' '),
    };
}

test('depois da 1ª escolha os cartões continuam, o escolhido fica travado e a orientação aparece', () => {
    const a = ambiente();
    a.tela().cartoes[0].clicar();
    a.cabine.confirma();
    const t = a.tela();
    assert.deepEqual(t.blocos, ['uFade uLinha', 'uOpcoes', 'uRod uRodDica', 'uRod uFade uRodSegue']);
    assert.deepEqual(t.cartoes.map((b) => [b.atributos['data-numero'], b.disabled]), [['1', true], ['2', false], ['3', false]]);
    assert.deepEqual(t.travados, ['1']);
    assert.match(t.texto, /para terminar antes, aperte CONFIRMA sem número/);
    assert.match(t.texto, /Aperte a tecla:.*CONFIRMA.*CORRIGE/);
});

test('dá para votar em todas as vagas só pelos cartões', () => {
    const a = ambiente();
    for (const k of [0, 1, 2]) {
        assert.equal(a.votos(), undefined, 'o voto só fecha na última vaga');
        a.tela().cartoes[k].clicar();
        a.cabine.confirma();
    }
    assert.deepEqual(a.votos(), [{ pauta: 5, opcoes: [10, 11, 12], nulos: [] }]);
});

test('com o número na tela os cartões saem e fica só o rodapé, como antes', () => {
    const a = ambiente();
    a.cabine.digito('1'); a.cabine.confirma(); a.cabine.digito('2');
    const t = a.tela();
    assert.deepEqual(t.blocos, ['uFade uLinha', 'uRod uFade']);
    assert.equal(t.cartoes.length, 0);
});

test('CONFIRMA sem número continua terminando com os nomes já escolhidos', () => {
    const a = ambiente();
    a.cabine.digito('2'); a.cabine.confirma(); a.cabine.confirma();
    assert.deepEqual(a.votos(), [{ pauta: 5, opcoes: [11], nulos: [] }]);
});

test('CORRIGE desfaz a última escolha e o cartão volta a valer', () => {
    const a = ambiente();
    a.cabine.digito('1'); a.cabine.confirma(); a.cabine.corrige();
    const t = a.tela();
    assert.deepEqual(t.blocos, ['uFade uLinha', 'uOpcoes', 'uRod uRodDica'], 'sem escolha, a tela é a da primeira vez');
    assert.deepEqual(t.travados, []);
});

test('simulação da equipe: opções com id 0 não travam os outros nomes', () => {
    const a = ambiente({ ids: [0, 0, 0] });
    a.cabine.digito('1'); a.cabine.confirma();
    assert.deepEqual(a.tela().travados, ['1']);
    a.cabine.digito('2');
    assert.doesNotMatch(a.tela().texto, /Você já escolheu este nome/);
    a.cabine.confirma();
    assert.equal(a.cabine.estado().escolhas.length, 2);
});

test('deliberação com várias vagas mantém a lista de opções em texto, sem cartões', () => {
    const a = ambiente({ eleicao: false });
    a.cabine.digito('1'); a.cabine.confirma();
    const t = a.tela();
    assert.equal(t.cartoes.length, 0);
    assert.match(t.texto, /1 = Ana {5}2 = Bia/);
});

test('uma vaga: cartões antes do número, só o rodapé depois, e CONFIRMA fecha a pauta', () => {
    const a = ambiente({ vagas: 1 });
    assert.deepEqual(a.tela().blocos, ['uFade uLinha', 'uOpcoes', 'uRod uRodDica']);
    assert.match(a.tela().texto, /DICA DE UMA VAGA/);
    a.cabine.digito('3');
    assert.deepEqual(a.tela().blocos, ['uFade uLinha', 'uRod uFade']);
    a.cabine.confirma();
    assert.deepEqual(a.votos(), [{ pauta: 5, opcoes: [12], nulos: [] }]);
});

test('mais vagas que candidatos: com todos escolhidos, os cartões ficam travados e CONFIRMA termina', () => {
    const a = ambiente({ vagas: 5 });
    for (const n of ['1', '2', '3']) { a.cabine.digito(n); a.cabine.confirma(); }
    const t = a.tela();
    assert.deepEqual(t.travados, ['1', '2', '3']);
    assert.match(t.texto, /para terminar antes, aperte CONFIRMA sem número/);
    a.cabine.confirma();
    assert.deepEqual(a.votos(), [{ pauta: 5, opcoes: [10, 11, 12], nulos: [] }]);
});

test('número repetido avisa e não conta; nulo entre escolhas não trava nenhum cartão', () => {
    const a = ambiente();
    a.cabine.digito('1'); a.cabine.confirma(); a.cabine.digito('1'); a.cabine.confirma();
    assert.match(a.tela().texto, /Você já escolheu este nome/);
    assert.equal(a.cabine.estado().escolhas.length, 1);
    a.cabine.corrige(); a.cabine.digito('9'); a.cabine.confirma();
    assert.deepEqual(a.tela().travados, ['1']);
    assert.equal(a.cabine.estado().escolhas.length, 2);
});
