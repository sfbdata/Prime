// Documentos da pasta: soltar pastas do computador (M5.2 do Farlei, 26/12, "ao subir várias pastas ele está unificando
// em vez de subir individualmente"). Cada pasta solta vira uma pasta dos Documentos, com as subpastas, e cada arquivo
// sobe para a pasta dele. Roda as funções de verdade do pasta-explorador.js num contexto do node, sem a tela: o
// explorador inteiro precisa do DOM da aba, então o teste tira do arquivo só as funções do envio.
// Rodar: node --test tests/js/pasta-soltar-pastas.test.cjs
const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');

const JS = readFileSync(path.resolve(__dirname, '../../app/public/js/pasta-explorador.js'), 'utf8');

function funcao(nome) {
    const inicio = JS.indexOf('    function ' + nome + '(');
    assert.notEqual(inicio, -1, `a função ${nome} existe`);
    const fim = JS.indexOf('\n    }\n', inicio);

    return JS.slice(inicio, fim + 6);
}

function linha(comeco) {
    const inicio = JS.indexOf(comeco);
    assert.notEqual(inicio, -1, `${comeco} existe`);

    return JS.slice(inicio, JS.indexOf('\n', inicio) + 1);
}

// Entradas do navegador (FileSystemEntry) de mentira: { nome: conteúdo } é pasta, string é arquivo, null é arquivo que
// o navegador não deixa ler.
function entrada(nome, conteudo) {
    if (typeof conteudo === 'string' || conteudo === null) {
        return { name: nome, isFile: true, isDirectory: false, file: (ok, falha) => (conteudo === null ? falha(new Error('sem acesso')) : ok({ name: nome, size: conteudo.length })) };
    }
    const filhas = Object.keys(conteudo).map(n => entrada(n, conteudo[n]));

    return {
        name: nome, isFile: false, isDirectory: true,
        createReader() {
            let lido = false;
            // Em lotes de 2, como o navegador faz com 100: o leitor tem de chamar até vir vazio.
            const lotes = []; for (let i = 0; i < filhas.length; i += 2) lotes.push(filhas.slice(i, i + 2));
            return { readEntries: (ok) => { ok(lido || !lotes.length ? [] : lotes.shift()); if (!lotes.length) lido = true; } };
        },
    };
}

function ambiente({ caminho = [], pastas = [], falhar = [] } = {}) {
    const criadas = []; const enviados = []; const erros = [];
    let proximoId = 100;
    const contexto = vm.createContext({
        caminho, pastas, arquivos: [], totalArquivos: 0,
        cfg: { urlCriarSecao: '/secao', csrfCriarSecao: 'TK', urlUpload: '/upload', csrfUpload: 'UP', urlRenomearTpl: '__ID__', urlExcluirTpl: '__ID__', urlMoverTpl: '__ID__' },
        el: { uploadBar: {}, uploadNome: {}, uploadCont: {}, uploadProg: { style: {}, classList: { add() {} } } },
        BJ_T: { t: (chave, p) => chave + (p ? JSON.stringify(p) : '') },
        window: {
            enviarArquivoComProgresso(file, opts) {
                enviados.push({ nome: file.name, secaoId: opts.secaoId });
                return Promise.resolve({ documento: { id: enviados.length, viewUrl: '/v', nome: file.name, secaoId: opts.secaoId } });
            },
        },
        postForm(url, campos) {
            if (falhar.includes(campos.nome)) return Promise.resolve({ ok: false, j: { erro: 'Não é possível passar de 10 níveis de pasta.' } });
            const id = proximoId++;
            criadas.push({ id, nome: campos.nome, paiId: campos.paiId === undefined ? null : Number(campos.paiId) });
            return Promise.resolve({ ok: true, j: { id, nome: campos.nome, paiId: campos.paiId === undefined ? null : Number(campos.paiId) } });
        },
        pastaAtualId: () => (caminho.length ? caminho[caminho.length - 1] : null),
        normalizar: t => String(t).toLowerCase(),
        arquivoPorId: () => null,
        toast() {}, toastErro: m => erros.push(m), limparSelecao() {}, renderizar() {}, definirSelecao() {}, gravarCaminho() {},
        clearTimeout() {}, setTimeout() {},
    });
    vm.runInContext([
        linha('    const LIXO_DO_SO = '), 'let uploadTimer = null;',
        funcao('nomeLivre'), funcao('registrarPastaCriada'), funcao('entradasComPasta'), funcao('lerEntradas'),
        funcao('inserirArquivoEnviado'), funcao('enviarArquivos'),
        'globalThis.t = { entradasComPasta, lerEntradas, enviarArquivos };',
    ].join('\n'), contexto);

    return { ...contexto.t, criadas, enviados, erros, contexto };
}

// `arvore` é { nome: conteúdo } ou, para nomes repetidos, [[nome, conteúdo], ...].
async function soltar(amb, arvore) {
    const pares = Array.isArray(arvore) ? arvore : Object.keys(arvore).map(n => [n, arvore[n]]);
    const entradas = pares.map(([n, c]) => entrada(n, c));
    const itens = entradas.map(en => ({ kind: 'file', webkitGetAsEntry: () => en }));
    const achadas = amb.entradasComPasta({ items: itens });
    assert.ok(achadas, 'com pasta no que foi solto, o envio é o das pastas');
    amb.enviarArquivos(await amb.lerEntradas(achadas));
    for (let i = 0; i < 50; i++) await new Promise(r => setImmediate(r));
}

const pastaDe = (amb, nome) => amb.criadas.find(c => c.nome === nome);

test('duas pastas soltas na raiz viram duas pastas, cada uma com os seus arquivos e subpastas', async () => {
    const amb = ambiente();
    await soltar(amb, {
        'MARIA DA SILVA': { 'rg.pdf': 'x', Anexos: { 'contrato.pdf': 'x' } },
        'JOAO SOUZA': { 'cpf.pdf': 'x', 'ctps.pdf': 'x', Petições: { 'inicial.docx': 'x' } },
    });
    const maria = pastaDe(amb, 'MARIA DA SILVA'); const joao = pastaDe(amb, 'JOAO SOUZA');
    assert.equal(maria.paiId, null); assert.equal(joao.paiId, null);
    assert.equal(pastaDe(amb, 'Anexos').paiId, maria.id);
    assert.equal(pastaDe(amb, 'Petições').paiId, joao.id);
    assert.equal(amb.criadas.length, 4, 'cada pasta é criada uma vez só');
    const em = Object.fromEntries(amb.enviados.map(e => [e.nome, Number(e.secaoId)]));
    assert.deepEqual(em, {
        'rg.pdf': maria.id, 'contrato.pdf': pastaDe(amb, 'Anexos').id,
        'cpf.pdf': joao.id, 'ctps.pdf': joao.id, 'inicial.docx': pastaDe(amb, 'Petições').id,
    });
});

test('soltas dentro de uma subpasta aberta, as pastas novas ficam dentro dela; arquivo solto junto fica nela', async () => {
    const amb = ambiente({ caminho: [7], pastas: [{ id: 7, nome: 'Clientes', paiId: null }] });
    await soltar(amb, { 'ANA LIMA': { 'a.pdf': 'x' }, 'lista.xlsx': 'x' });
    assert.equal(pastaDe(amb, 'ANA LIMA').paiId, 7);
    const em = Object.fromEntries(amb.enviados.map(e => [e.nome, e.secaoId]));
    assert.equal(em['lista.xlsx'], '7');
    assert.equal(Number(em['a.pdf']), pastaDe(amb, 'ANA LIMA').id);
});

test('pasta solta com o nome de uma que já existe ganha "(2)" em vez de misturar os arquivos', async () => {
    const amb = ambiente({ pastas: [{ id: 3, nome: 'MARIA DA SILVA', paiId: null }] });
    await soltar(amb, { 'MARIA DA SILVA': { 'rg.pdf': 'x' } });
    assert.equal(amb.criadas[0].nome, 'MARIA DA SILVA (2)');
    assert.notEqual(Number(amb.enviados[0].secaoId), 3);
});

test('lixo de sistema e pasta oculta não sobem', async () => {
    const amb = ambiente();
    await soltar(amb, { 'ANA LIMA': { '.DS_Store': 'x', 'Thumbs.db': 'x', '~$rascunho.docx': 'x', '.git': { config: 'x' }, 'a.pdf': 'x' } });
    assert.deepEqual(amb.enviados.map(e => e.nome), ['a.pdf']);
    assert.deepEqual(amb.criadas.map(c => c.nome), ['ANA LIMA']);
});

test('pasta que o servidor recusa: ela e as de baixo ficam de fora, os arquivos vão para a de cima, um aviso só', async () => {
    const amb = ambiente({ falhar: ['Recusada'] });
    await soltar(amb, { 'ANA LIMA': { Recusada: { 'b.pdf': 'x', Anexos: { 'c.pdf': 'x' } } } });
    const ana = pastaDe(amb, 'ANA LIMA').id;
    assert.deepEqual(amb.enviados.map(e => Number(e.secaoId)), [ana, ana]);
    assert.deepEqual(amb.criadas.map(c => c.nome), ['ANA LIMA'], 'a subpasta da recusada não sobe para a de cima');
    assert.equal(amb.erros.length, 1);
});

test('pasta vazia também vira pasta, e a vazia dentro de outra fica no lugar dela', async () => {
    const amb = ambiente();
    await soltar(amb, { 'ANA LIMA': { Vazia: {}, 'a.pdf': 'x' }, 'PEDRO ALVES': {} });
    assert.equal(pastaDe(amb, 'PEDRO ALVES').paiId, null);
    assert.equal(pastaDe(amb, 'Vazia').paiId, pastaDe(amb, 'ANA LIMA').id);
    assert.deepEqual(amb.enviados.map(e => e.nome), ['a.pdf']);
});

test('duas pastas soltas de mesmo nome (de lugares diferentes) viram duas, sem juntar os arquivos', async () => {
    const amb = ambiente();
    await soltar(amb, [['ANA LIMA', { 'a.pdf': 'x' }], ['ANA LIMA', { 'b.pdf': 'x' }]]);
    assert.deepEqual(amb.criadas.map(c => c.nome), ['ANA LIMA', 'ANA LIMA (2)']);
    const em = Object.fromEntries(amb.enviados.map(e => [e.nome, Number(e.secaoId)]));
    assert.notEqual(em['a.pdf'], em['b.pdf']);
});

test('arquivo que o navegador não deixa ler fica de fora com aviso, e os outros sobem', async () => {
    const amb = ambiente();
    await soltar(amb, { 'ANA LIMA': { 'bloqueado.pdf': null, 'a.pdf': 'x' } });
    assert.deepEqual(amb.enviados.map(e => e.nome), ['a.pdf']);
    assert.equal(amb.erros.length, 1);
    assert.match(amb.erros[0], /falha_ler_arquivos/);
});

test('passando de 10 níveis contando a pasta aberta, o arquivo fica na mais funda permitida', async () => {
    const amb = ambiente({ caminho: [1, 2, 3, 4, 5, 6, 7, 8], pastas: [] });
    await soltar(amb, { A: { B: { C: { 'fundo.pdf': 'x' } } } });
    assert.deepEqual(amb.criadas.map(c => c.nome), ['A', 'B']);
    assert.equal(Number(amb.enviados[0].secaoId), pastaDe(amb, 'B').id);
});

test('só arquivos soltos: continua o envio de sempre, na pasta aberta', () => {
    const amb = ambiente();
    const en = entrada('a.pdf', 'x');
    assert.equal(amb.entradasComPasta({ items: [{ kind: 'file', webkitGetAsEntry: () => en }] }), null);
});
