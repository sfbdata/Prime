// Nível do cliente descoberto pela árvore no "Importar pastas em lote" (M1 do Farlei, 11/12; desenho 03 de 09/12,
// bj-lote.js `nivelCliente`). Roda o expediente-importar-lote.js de verdade num contexto do node, sem a tela:
// `render` vira nada e o módulo devolve as funções antes de ligar os ouvintes.
// Rodar: node --test tests/js/importar-lote-nivel.test.cjs
const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');

function modulo() {
    const raiz = { dataset: {}, hidden: true, querySelector: () => null, addEventListener() {} };
    const contexto = vm.createContext({
        document: { getElementById: () => raiz, addEventListener() {}, querySelector: () => null },
        window: { addEventListener() {} },
        BJ_T: { t: (chave, p) => chave + (p ? JSON.stringify(p) : '') },
    });
    let codigo = readFileSync(path.resolve(__dirname, '../../app/public/js/expediente-importar-lote.js'), 'utf8');
    const gancho = "    raiz.addEventListener('click'";
    assert.equal(codigo.split(gancho).length, 2, 'o gancho do teste precisa existir uma vez só');
    codigo = codigo.replace(gancho, `    render = function () {};
    globalThis.lote = { nivelDoCliente, lerPasta, niveisDe, estado: function () { return s; } }; return;
${gancho}`);
    vm.runInContext(codigo, contexto);

    return contexto.lote;
}

const arquivos = caminhos => caminhos.map(c => ({ webkitRelativePath: c, name: c.split('/').pop(), size: 1000 }));

function ler(caminhos) {
    const l = modulo();
    l.lerPasta(arquivos(caminhos));
    const s = l.estado();

    return { nivel: s.origem.nivel, clientes: JSON.parse(JSON.stringify(s.lote.map(p => p.cli))), niveis: l.niveisDe(arquivos(caminhos)).length };
}

test('pasta de um cliente só com arquivos soltos e subpasta: uma pasta só, nível 0', () => {
    const r = ler(['MARIA DA SILVA/RG.jpg', 'MARIA DA SILVA/procuracao.pdf', 'MARIA DA SILVA/Anexos/contrato.pdf']);
    assert.equal(r.nivel, 0);
    assert.deepEqual(r.clientes, ['MARIA DA SILVA']);
    assert.ok(r.niveis >= 2, 'o seletor aparece no nível 0 para a pessoa poder trocar');
});

test('pasta de um cliente só com subpastas internas (Anexos, Petições, Processo 1): uma pasta só', () => {
    const r = ler(['JOAO SOUZA/Anexos/rg.jpg', 'JOAO SOUZA/Petições/inicial.pdf', 'JOAO SOUZA/Processo 1/sentenca.pdf']);
    assert.equal(r.nivel, 0);
    assert.deepEqual(r.clientes, ['JOAO SOUZA']);
    assert.ok(r.niveis >= 2);
});

test('pasta de vários clientes: uma pasta por subpasta, 1º nível', () => {
    const r = ler(['Clientes/MARIA DA SILVA/rg.jpg', 'Clientes/JOAO SOUZA/Anexos/a.pdf']);
    assert.equal(r.nivel, 1);
    assert.deepEqual(r.clientes, ['JOAO SOUZA', 'MARIA DA SILVA']);
});

test('árvore de ano, letra e área: desce pelas divisórias até o cliente', () => {
    const r = ler([
        'Clientes/2024/A-M/Cível/MARIA DA SILVA/rg.jpg',
        'Clientes/2024/A-M/Trabalhista/ANA LIMA/ctps.pdf',
        'Clientes/2024/N ATÉ Z/Cível/PEDRO ALVES/Anexos/a.pdf',
        'Clientes/ANO 2023/A-M/Família/JOAO SOUZA/b.pdf',
    ]);
    assert.equal(r.nivel, 4);
    assert.deepEqual(r.clientes.slice().sort(), ['ANA LIMA', 'JOAO SOUZA', 'MARIA DA SILVA', 'PEDRO ALVES']);
});

test('escolhida a pasta do ano: cliente no 2º nível, abaixo da letra', () => {
    const r = ler(['2024/A/ANA LIMA/a.pdf', '2024/M/MARIA DA SILVA/b.pdf']);
    assert.equal(r.nivel, 2);
    assert.deepEqual(r.clientes, ['ANA LIMA', 'MARIA DA SILVA']);
});

test('nome de cliente acima de subpastas que também são clientes: não trata como um cliente só', () => {
    const r = ler(['ESCRITORIO SILVA/Clientes/ANA LIMA/a.pdf', 'ESCRITORIO SILVA/Clientes/PEDRO ALVES/b.pdf']);
    assert.equal(r.nivel, 2);
    assert.deepEqual(r.clientes, ['ANA LIMA', 'PEDRO ALVES']);
});

test('lixo de sistema não decide o nível nem entra na lista', () => {
    // Pasta oculta com cara de cliente (.SINCRONIA/ANA LIMA) faria parecer que há clientes abaixo: ela não conta.
    const r = ler(['MARIA DA SILVA/.DS_Store', 'MARIA DA SILVA/Thumbs.db', 'MARIA DA SILVA/Anexos/rg.jpg',
        'MARIA DA SILVA/Anexos/~$rascunho.docx', 'MARIA DA SILVA/.SINCRONIA/ANA LIMA/copia.pdf']);
    assert.equal(r.nivel, 0);
    assert.deepEqual(r.clientes, ['MARIA DA SILVA']);
});

// M5.2 do Farlei (26/12): "ao subir várias pastas ele está unificando em vez de subir individualmente". Pasta de
// vários clientes com um arquivo solto na raiz (uma planilha, um leia-me) não pode virar uma pasta só.
test('pasta de vários clientes com arquivo solto na raiz: uma pasta por cliente, 1º nível', () => {
    const r = ler(['MIGRACAO ESCRITORIO/lista de clientes.xlsx', 'MIGRACAO ESCRITORIO/MARIA DA SILVA/rg.jpg',
        'MIGRACAO ESCRITORIO/JOAO SOUZA/Anexos/a.pdf', 'MIGRACAO ESCRITORIO/ANA LIMA/b.pdf']);
    assert.equal(r.nivel, 1);
    // O arquivo solto fica na linha da própria pasta escolhida (regra do arquivo mais raso), que a pessoa desmarca.
    assert.deepEqual(r.clientes.slice().sort(), ['ANA LIMA', 'JOAO SOUZA', 'MARIA DA SILVA', 'MIGRACAO ESCRITORIO']);
});

test('pasta de um cliente com arquivo solto e subpastas de matéria ou peça: continua uma pasta só', () => {
    const r = ler(['MARIA DA SILVA/rg.jpg', 'MARIA DA SILVA/Ação de despejo/inicial.pdf', 'MARIA DA SILVA/Divórcio/acordo.pdf',
        'MARIA DA SILVA/Recurso/apelacao.pdf']);
    assert.equal(r.nivel, 0);
    assert.deepEqual(r.clientes, ['MARIA DA SILVA']);
});

test('pasta de um cliente com arquivo solto e uma subpasta com nome de gente: continua uma pasta só', () => {
    const r = ler(['MARIA DA SILVA/rg.jpg', 'MARIA DA SILVA/JOAO SOUZA (filho)/certidao.pdf']);
    assert.equal(r.nivel, 0);
    assert.deepEqual(r.clientes, ['MARIA DA SILVA']);
});

test('pasta de um cliente com arquivo solto e subpastas de documento ou bem: continua uma pasta só', () => {
    const r = ler(['MARIA SILVA/rg.jpg', 'MARIA SILVA/Documentos pessoais/cnh.pdf', 'MARIA SILVA/Documentos do processo/a.pdf',
        'MARIA SILVA/Imóvel Rua X/escritura.pdf', 'MARIA SILVA/Certidões/nascimento.pdf']);
    assert.equal(r.nivel, 0);
    assert.deepEqual(r.clientes, ['MARIA SILVA']);
});
