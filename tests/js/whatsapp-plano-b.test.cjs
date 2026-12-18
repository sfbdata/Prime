const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const { Selecao, no, esperar, fetchFalso, bjT } = require('./whatsapp-dom-falso.cjs');

/*
 * js/master/whatsapp-plano-b.js: plano B do WhatsApp no Painel do Master (PR 1.2; spec whatsapp-api-oficial-1812,
 * §2.2 e B5). A marcação de verdade (templates/master/_whatsapp_plano_b.html.twig) é conferida em AbaDaConexaoTelaTest.
 */
const ARQUIVO = path.resolve(__dirname, '../../app/public/js/master/whatsapp-plano-b.js');
const CONEXAO = {
    situacao: 'conectada', origem: 'manual', numero: '+5561900000000', phoneNumberId: '1001', wabaId: '2002',
    conectadaEm: '2026-12-18T10:00:00-03:00', desconectadaEm: null, atualizadaEm: '2026-12-18T10:00:00-03:00', token: 'NUNCA', ultimaMensagem: 'NUNCA',
};

function ambiente(rotas = {}, { hash = '', comLista = true } = {}) {
    const lista = new Selecao({ tag: 'select', 'data-pb-escritorio-lista': '', value: '' }, [no({ tag: 'option', value: '' })]);
    const raiz = no({
        'data-mp-whatsapp-pb': '', 'data-url-ver': '/master/whatsapp/escritorios/0/conexao',
        'data-url-manual': '/master/whatsapp/escritorios/0/conexao-manual', 'data-url-desconectar': '/master/whatsapp/escritorios/0/conexao/desconectar', 'data-token': 'MT',
    },
    no({ 'data-pb-msg': '', hidden: '' }),
    no({ 'data-pb-lista': '', hidden: '' }, lista),
    no({ 'data-pb-id': '' }, no({ tag: 'input', 'data-pb-escritorio-id': '' })),
    no({ tag: 'input', 'data-pb-token': '' }), no({ tag: 'input', 'data-pb-waba': '' }), no({ tag: 'input', 'data-pb-numero': '' }),
    no({ tag: 'button', 'data-pb-ver': '' }), no({ tag: 'button', 'data-pb-conectar': '' }), no({ tag: 'button', 'data-pb-desconectar': '' }),
    no({ 'data-pb-estado': '', hidden: '' }, no({ 'data-pb-dl': '' })));
    const abaDoUm = no({ 'data-mp-whatsapp': '', 'data-url-dados': '/master/whatsapp' });
    const envios = []; const confirmacoes = [];
    const documento = {
        querySelector: (s) => (s === '[data-mp-whatsapp-pb]' ? raiz : s === '[data-mp-whatsapp]' ? (comLista ? abaDoUm : null) : null),
        createElement: (tag) => no({ tag }),
        documentElement: { lang: 'pt-BR' },
    };
    const janela = {
        BJ_T: bjT, addEventListener: () => {}, BJFormato: { dataHora: (v) => 'dh(' + v.slice(0, 10) + ')' },
        BJMasterConf: { abrir: (op) => confirmacoes.push(op), fechar: () => {} },
    };
    vm.runInContext(readFileSync(ARQUIVO, 'utf8'), vm.createContext({
        document: documento, window: janela, location: { hash },
        fetch: fetchFalso({ '/master/whatsapp': [{ status: 200, dados: { escritorios: [{ tenantId: 7, nome: 'Rocha', liberado: true }] } }], ...rotas }, envios),
    }));
    const $ = (s) => raiz.querySelector(s);

    return { raiz, $, lista, envios, confirmacoes };
}

test('sem a marcação o script não faz nada', () => {
    vm.runInContext(readFileSync(ARQUIVO, 'utf8'), vm.createContext({ document: { querySelector: () => null } }));
});

test('com a aba aberta, a lista de escritórios do PR 1.1 troca o campo do id', async () => {
    const a = ambiente({}, { hash: '#aba=whatsapp' });
    await esperar();
    assert.equal(a.$('[data-pb-lista]').hidden, false);
    assert.equal(a.$('[data-pb-id]').hidden, true);
    assert.deepEqual(a.lista.options.map((o) => [o.value, o.textContent]), [['', ''], ['7', 'Rocha (#7)']]);
});

test('sem a lista, vale o campo do id; sem escritório, avisa e não pede nada', async () => {
    const a = ambiente({}, { comLista: false, hash: '#aba=whatsapp' });
    await esperar();
    await a.$('[data-pb-ver]').click();
    assert.equal(a.$('[data-pb-msg]').textContent, 'escolha');
    assert.equal(a.envios.length, 0);
});

test('conectar: token, waba_id e phone_number_id com o token do painel; o campo do token é limpo; o estado mostra só B5', async () => {
    const a = ambiente({ '/master/whatsapp/escritorios/7/conexao-manual': [{ status: 200, dados: { conexao: CONEXAO, mensagem: 'Número conectado.' } }] }, { comLista: false });
    a.$('[data-pb-escritorio-id]').value = '7';
    a.$('[data-pb-token]').value = ' EAAG-segredo ';
    a.$('[data-pb-waba]').value = '2002';
    a.$('[data-pb-numero]').value = '1001';
    await a.$('[data-pb-conectar]').click();
    await esperar();

    assert.equal(a.envios[0].url, '/master/whatsapp/escritorios/7/conexao-manual');
    assert.deepEqual(a.envios[0].corpo, { token: 'EAAG-segredo', waba_id: '2002', phone_number_id: '1001' });
    assert.equal(a.envios[0].cabecalhos['X-CSRF-Token'], 'MT');
    assert.equal(a.$('[data-pb-token]').value, '');
    const dl = a.$('[data-pb-dl]').textContent;
    assert.match(dl, /situacaosituacao_conectada/);
    assert.match(dl, /origemorigem_manual/);
    assert.match(dl, /desconectada_emnao_informado/);
    assert.match(dl, /conectada_emdh\(2026-12-18\)/);
    assert.doesNotMatch(dl, /NUNCA/, 'só os campos de B5 aparecem');
    assert.equal(a.$('[data-pb-msg]').textContent, 'Número conectado.');
});

test('conectar recusado: o token sai do campo do mesmo jeito', async () => {
    const a = ambiente({ '/master/whatsapp/escritorios/7/conexao-manual': [{ status: 502, dados: { erro: 'A Meta não concluiu o pedido.' } }] }, { comLista: false });
    a.$('[data-pb-escritorio-id]').value = '7';
    a.$('[data-pb-token]').value = 'EAAG';
    await a.$('[data-pb-conectar]').click();
    await esperar();
    assert.equal(a.$('[data-pb-token]').value, '');
    assert.equal(a.$('[data-pb-msg]').textContent, 'A Meta não concluiu o pedido.');
});

test('desconectar: pergunta na confirmação do painel antes de enviar', async () => {
    const a = ambiente({ '/master/whatsapp/escritorios/7/conexao/desconectar': [{ status: 200, dados: { conexao: { ...CONEXAO, situacao: 'desconectada' }, mensagem: 'ok' } }] }, { comLista: false });
    a.$('[data-pb-escritorio-id]').value = '7';
    await a.$('[data-pb-desconectar]').click();
    assert.equal(a.envios.length, 0);
    assert.equal(a.confirmacoes.length, 1);
    assert.equal(a.confirmacoes[0].texto, 'desconectar_texto:#7');

    a.confirmacoes[0].aoConfirmar();
    await esperar();
    assert.deepEqual(a.envios.map((e) => [e.url, e.metodo]), [['/master/whatsapp/escritorios/7/conexao/desconectar', 'POST']]);
    assert.match(a.$('[data-pb-dl]').textContent, /situacao_desconectada/);
});

test('ver estado de escritório sem conexão', async () => {
    const a = ambiente({ '/master/whatsapp/escritorios/7/conexao': [{ status: 200, dados: { conexao: null } }] }, { comLista: false });
    a.$('[data-pb-escritorio-id]').value = '7';
    await a.$('[data-pb-ver]').click();
    await esperar();
    assert.equal(a.$('[data-pb-estado]').hidden, false);
    assert.equal(a.$('[data-pb-dl]').textContent, 'sem_conexao');
});
