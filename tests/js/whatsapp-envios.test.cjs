const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const { No, Selecao, no, esperar, FormDataFalso, fetchFalso } = require('./whatsapp-dom-falso.cjs');

/*
 * js/whatsapp/envios.js: aba "Envios" do WhatsApp (PR 3.1; desenho 22, F105 a F115 e F113). DOM de mentira com a
 * estrutura de templates/whatsapp/_aba_envios_conteudo.html.twig; a de verdade é conferida em AbaDeEnviosTelaTest.
 */
const ARQUIVO = path.resolve(__dirname, '../../app/public/js/whatsapp/envios.js');

// O que o script usa e o DOM comum dos testes do WhatsApp não tem: tirar e inserir nó, e o style da barra.
No.prototype.remove = function () {
    const pai = this.parentElement;
    if (pai) { pai.childNodes = pai.childNodes.filter((n) => n !== this); }
};
No.prototype.insertBefore = function (novo, referencia) {
    novo.parentElement = this;
    const i = this.childNodes.indexOf(referencia);
    this.childNodes.splice(i < 0 ? this.childNodes.length : i, 0, novo);
};

const ANDAMENTO = { id: 7, situacao: 'enviando', modelo: 'atualizacao_processual', feitos: 0, total: 2, enviadas: 0, agendadaPara: null };

function ambiente(rotas = {}, { andamento = null, agendadas = [], confirmar = true, elegiveis = '2' } = {}) {
    const opcao = (v, r, categoria, texto, variaveis = 0, exemplos = []) => {
        const o = no({ tag: 'option', value: v, 'data-categoria': categoria, 'data-texto': texto, 'data-variaveis': String(variaveis), 'data-exemplos': JSON.stringify(exemplos) });
        o.textContent = r;
        return o;
    };
    const modelo = new Selecao({ tag: 'select', 'data-ev-modelo': '', value: '1' }, [
        opcao('1', 'atualizacao_processual', 'utilidade', 'Olá.'),
        opcao('2', 'oferta_do_mes', 'marketing', 'Oferta para Maria.'),
        opcao('3', 'lembrete', 'utilidade', 'Olá, {{1}}. Sua audiência é {{2}}.', 2, ['Maria']),
    ]);
    const kpi = (k, v) => no({ 'data-ev-kpi': k }, no({ class: 'waKpiV' }, v));
    const barra = no({ 'data-ev-barra': '' });
    barra.style = {};
    const arquivo = no({ tag: 'input', 'data-ev-arquivo': '' });
    arquivo.disabled = true;
    const raiz = no({
        'data-wa-envios': '', 'data-url-previa': '/previa', 'data-url-criar': '/criar', 'data-url-campanha': '/c/__ID__',
        'data-url-controlar': '/c/__ID__/__ACAO__', 'data-url-teste': '/teste', 'data-url-importar': '/importar',
        'data-url-modelo-planilha': '/modelo.csv', 'data-token': 'TK', 'data-ritmo': '3', 'data-limite': '',
        'data-andamento': JSON.stringify(andamento), 'data-agendadas': JSON.stringify(agendadas), 'data-contato': 'Ana',
    },
    no({}, modelo, no({ 'data-ev-categoria': '' }, 'Categoria utilidade.')),
    no({ 'data-ev-campos': '', hidden: '' }, no({ 'data-ev-campos-l': '' }), no({ class: 'waNota' }, 'Escreva {nome} num campo e ele vira o nome de cada contato.')),
    no({ 'data-ev-previa': '' }, 'Olá.'),
    no({}, kpi('elegiveis', elegiveis), kpi('fora', '1'), kpi('limite', 'Não informado'),
        no({}, no({ tag: 'button', 'data-ev-teste': '', 'data-ev-sem-fila': '' }), no({ tag: 'button', 'data-ev-agendar': '', 'data-ev-sem-fila': '' }))),
    no({ 'data-ev-quando': '', hidden: '' }, no({ tag: 'input', 'data-ev-quando-valor': '' }), no({ tag: 'button', 'data-ev-quando-ok': '' }), no({ tag: 'button', 'data-ev-quando-nao': '' })),
    no({ 'data-ev-fora': '' }, 'Contato bloqueado'),
    no({ 'data-ev-imp-h': '' }),
    no({}, no({ tag: 'input', 'data-ev-decl': '' }), no({ 'data-ev-escolher': '' }, arquivo), no({ tag: 'button', 'data-ev-modelo-planilha': '' }), no({ 'data-ev-imp-txt': '' }, 'Marque a declaração para liberar a importação.')),
    no({ 'data-ev-fila': '', hidden: '' }, no({ 'data-ev-fila-txt': '' }), no({ tag: 'button', 'data-ev-pausar': '' }, no({ tag: 'i', 'data-ev-pausar-ic': '' }), no({ 'data-ev-pausar-txt': '' }, 'Pausar')), no({ tag: 'button', 'data-ev-cancelar': '' }), barra),
    no({ 'data-ev-final': '' }, no({ tag: 'button', 'data-ev-enviar': '' }), no({ 'data-ev-aviso': '' })));

    const envios = []; const perguntas = []; const relogios = []; const location = { href: '' };
    const documento = {
        querySelector: (s) => (s === '[data-wa-envios]' ? raiz : null),
        createElement: (tag) => no({ tag }),
        hidden: false,
    };
    const contexto = vm.createContext({
        document: documento,
        window: { location, confirm: (texto) => { perguntas.push(texto); return confirmar; } },
        fetch: fetchFalso(rotas, envios),
        FormData: FormDataFalso,
        setTimeout: (f, ms) => { f.ms = ms; relogios.push(f); return relogios.length; },
        clearTimeout: () => {},
        Date, Number, JSON, Math, encodeURIComponent, String, Array, parseInt,
    });
    vm.runInContext(readFileSync(ARQUIVO, 'utf8'), contexto);
    const $ = (s) => raiz.querySelector(s);

    return { raiz, $, envios, perguntas, relogios, location, modelo, arquivo, barra, posts: () => envios.filter((e) => e.metodo === 'POST') };
}

const nota = (a) => a.$('[data-ev-imp-txt]').textContent;
const linhasAgendadas = (a) => a.raiz.querySelectorAll('[data-ev-agendada]').map((l) => [l.getAttribute('data-ev-agendada'), l.querySelector('b').textContent]);

test('sem a aba na página o script não faz nada', () => {
    vm.runInContext(readFileSync(ARQUIVO, 'utf8'), vm.createContext({ document: { querySelector: () => null } }));
});

test('trocar o modelo: categoria do modelo, prévia, KPIs, fora da lista e aviso vêm do servidor', async () => {
    const previa = { elegiveis: 3, fora: 2, limite: 2000, previa: 'Oferta para Maria.', fora_por_motivo: [{ motivo: 'descadastrado', rotulo: 'Pediu descadastramento', quantos: 2 }] };
    const a = ambiente({ '/previa?modelo=2': [{ status: 200, dados: previa }] });
    a.modelo.value = '2';
    await a.modelo.disparar('change');
    await esperar();

    assert.equal(a.$('[data-ev-categoria]').textContent, 'Categoria marketing.');
    assert.equal(a.$('[data-ev-previa]').textContent, 'Oferta para Maria.');
    assert.equal(a.$('[data-ev-kpi="elegiveis"] .waKpiV').textContent, '3');
    assert.equal(a.$('[data-ev-kpi="fora"] .waKpiV').textContent, '2');
    assert.equal(a.$('[data-ev-kpi="limite"] .waKpiV').textContent, '2.000');
    const fora = a.raiz.querySelectorAll('[data-ev-fora]');
    assert.equal(fora.length, 1);
    assert.equal(fora[0].textContent, 'Pediu descadastramento2 contato(s)');
    assert.equal(a.raiz.childNodes.indexOf(fora[0]) + 1, a.raiz.childNodes.indexOf(a.$('[data-ev-imp-h]')), 'a linha fica logo antes de Importar');
    assert.equal(a.$('[data-ev-aviso]').textContent, 'Serão 3 destinatários únicos, dentro do limite de 2.000 em 24 horas, enviados em fila com intervalo. Tudo fica registrado com autor, modelo e horário.');
    assert.equal(a.$('[data-ev-enviar]').disabled, false);
});

test('sem elegíveis no modelo novo: aviso do servidor e Enviar em fila desabilitado', async () => {
    const a = ambiente({ '/previa?modelo=2': [{ status: 200, dados: { elegiveis: 0, fora: 0, limite: null, previa: 'x', fora_por_motivo: [] } }] });
    a.modelo.value = '2';
    await a.modelo.disparar('change');
    await esperar();

    assert.equal(a.$('[data-ev-aviso]').textContent, 'Nenhum contato elegível neste público. Ajuste o público ou importe contatos.');
    assert.equal(a.$('[data-ev-enviar]').disabled, true);
    assert.equal(a.raiz.querySelectorAll('[data-ev-fora]').length, 0);
});

test('Enviar em fila: confirm do desenho sem "consentimento" (B14), a campanha nasce no servidor e a fila aparece', async () => {
    const a = ambiente({ '/criar': [{ status: 200, dados: { andamento: ANDAMENTO } }] });
    await a.$('[data-ev-enviar]').click();
    await esperar();

    assert.deepEqual(a.perguntas, ['Enviar o modelo atualizacao_processual para 2 contato(s)?\n\nCada mensagem entregue é cobrada pela Meta e conta no limite de destinatários únicos em 24 horas.']);
    assert.deepEqual(a.posts().map((p) => [p.url, p.corpo, p.cabecalhos['X-CSRF-Token']]), [['/criar', { modelo: 1, valores: [] }, 'TK']]);
    assert.equal(a.$('[data-ev-fila]').hidden, false);
    assert.equal(a.$('[data-ev-fila-txt]').textContent, 'Enviando 1 de 2 · próxima em 3s');
    assert.equal(a.$('[data-ev-enviar]').hidden, true);
    assert.equal(a.$('[data-ev-teste]').hidden, true);
    assert.equal(a.$('[data-ev-agendar]').hidden, true);
    assert.equal(a.barra.style.width, '0%');
});

test('Enviar em fila cancelado no confirm: nada vai ao servidor', async () => {
    const a = ambiente({}, { confirmar: false });
    await a.$('[data-ev-enviar]').click();

    assert.equal(a.posts().length, 0);
});

test('recusa do servidor ao enviar: o texto aparece na nota, como erro', async () => {
    const a = ambiente({ '/criar': [{ status: 422, dados: { erro: 'Já há um envio em andamento. Aguarde terminar, ou cancele, para começar outro.' } }] });
    await a.$('[data-ev-enviar]').click();
    await esperar();

    assert.equal(nota(a), 'Já há um envio em andamento. Aguarde terminar, ou cancele, para começar outro.');
    assert.equal(a.$('[data-ev-imp-txt]').classList.contains('is-erro'), true);
    assert.equal(a.$('[data-ev-fila]').hidden, true);
});

test('fila do servidor: pausar e retomar pelo servidor; cancelar mostra o texto do desenho e esconde a barra', async () => {
    const a = ambiente({
        '/c/7/pausar': [{ status: 200, dados: { andamento: { ...ANDAMENTO, situacao: 'pausada', feitos: 1 } } }],
        '/c/7/retomar': [{ status: 200, dados: { andamento: { ...ANDAMENTO, feitos: 1 } } }],
        '/c/7/cancelar': [{ status: 200, dados: { andamento: { ...ANDAMENTO, situacao: 'cancelada', feitos: 1 } } }],
        '/previa?modelo=1': [{ status: 200, dados: { elegiveis: 2, fora: 0, limite: null, previa: 'Olá.', fora_por_motivo: [] } }],
    }, { andamento: ANDAMENTO });
    assert.equal(a.$('[data-ev-fila]').hidden, false, 'a fila que já estava no servidor aparece ao abrir');

    await a.$('[data-ev-pausar]').click();
    await esperar();
    assert.equal(a.$('[data-ev-fila-txt]').textContent, 'Pausado em 1 de 2');
    assert.equal(a.$('[data-ev-pausar-txt]').textContent, 'Retomar');
    assert.equal(a.$('[data-ev-pausar-ic]').className, 'bi bi-play-fill');
    assert.equal(a.barra.style.width, '50%');

    await a.$('[data-ev-pausar]').click();
    await esperar();
    assert.equal(a.$('[data-ev-fila-txt]').textContent, 'Enviando 2 de 2 · próxima em 3s');
    assert.equal(a.$('[data-ev-pausar-txt]').textContent, 'Pausar');

    await a.$('[data-ev-cancelar]').click();
    await esperar();
    assert.deepEqual(a.posts().map((p) => p.url), ['/c/7/pausar', '/c/7/retomar', '/c/7/cancelar']);
    assert.equal(nota(a), 'Campanha cancelada. O que já saiu permanece registrado.');
    assert.equal(a.$('[data-ev-fila]').hidden, true);
    assert.equal(a.$('[data-ev-enviar]').hidden, false);
});

test('acompanhar: enquanto envia, consulta o servidor no ritmo; ao concluir, o texto do desenho com as enviadas', async () => {
    const a = ambiente({
        '/c/7': [{ status: 200, dados: { andamento: { ...ANDAMENTO, feitos: 1, enviadas: 1 } } }, { status: 200, dados: { andamento: { ...ANDAMENTO, situacao: 'concluida', feitos: 2, enviadas: 2 } } }],
        '/previa?modelo=1': [{ status: 200, dados: { elegiveis: 2, fora: 0, limite: null, previa: 'Olá.', fora_por_motivo: [] } }],
    }, { andamento: ANDAMENTO });

    await a.relogios.shift()();
    await esperar();
    assert.equal(a.$('[data-ev-fila-txt]').textContent, 'Enviando 2 de 2 · próxima em 3s');
    await a.relogios.shift()();
    await esperar();

    assert.equal(nota(a), 'atualizacao_processual concluída: 2 mensagens enviadas em fila.');
    assert.equal(a.$('[data-ev-fila]').hidden, true);
    assert.equal(a.relogios.length, 0, 'concluída, para de consultar');
});

test('Enviar teste: vai ao servidor e o resultado aparece na nota; recusa aparece como erro', async () => {
    const a = ambiente({ '/teste': [{ status: 200, dados: { ok: true } }, { status: 422, dados: { erro: 'Cadastre o telefone do escritório em Meu Escritório para enviar o teste.' } }] });
    await a.$('[data-ev-teste]').click();
    await esperar();
    assert.deepEqual(a.posts()[0].corpo, { modelo: 1, valores: [] });
    assert.equal(nota(a), 'Teste do modelo atualizacao_processual enviado para o número do escritório.');

    await a.$('[data-ev-teste]').click();
    await esperar();
    assert.equal(nota(a), 'Cadastre o telefone do escritório em Meu Escritório para enviar o teste.');
});

test('Agendar envio: abre o campo de data e hora (amanhã 09:30), agenda no servidor em ISO e mostra o texto do desenho', async () => {
    const a = ambiente({ '/criar': [{ status: 200, dados: { andamento: { ...ANDAMENTO, situacao: 'agendada', total: 2, agendadaPara: '2026-12-19T09:30:00-03:00' } } }] });
    await a.$('[data-ev-agendar]').click();
    assert.equal(a.$('[data-ev-quando]').hidden, false);
    assert.match(a.$('[data-ev-quando-valor]').value, /^\d{4}-\d{2}-\d{2}T09:30$/);

    a.$('[data-ev-quando-valor]').value = '2026-12-19T09:30';
    await a.$('[data-ev-quando-ok]').click();
    await esperar();

    const corpo = a.posts()[0].corpo;
    assert.equal(corpo.modelo, 1);
    assert.equal(corpo.agendadaPara, new Date('2026-12-19T09:30').toISOString());
    assert.equal(a.$('[data-ev-quando]').hidden, true);
    assert.equal(a.$('[data-ev-fila]').hidden, true, 'a fila do envio imediato não muda');
    assert.deepEqual(linhasAgendadas(a), [['7', 'Campanha agendada para 19/12/2026 09:30, com 2 destinatário(s). O servidor dispara no horário, respeitando o expediente e o limite de 24 horas.']]);
    assert.deepEqual(['[data-ev-teste]', '[data-ev-agendar]', '[data-ev-enviar]'].map((b) => a.$(b).hidden), [false, false, false]);
});

test('Agendar sem elegíveis não abre o campo (como o desenho)', async () => {
    const a = ambiente({}, { elegiveis: '0' });
    await a.$('[data-ev-agendar]').click();

    assert.equal(a.$('[data-ev-quando]').hidden, true);
});

test('Importar: a declaração libera a planilha; a planilha sobe com a declaração e as contagens voltam na nota', async () => {
    const a = ambiente({
        '/importar': [{ status: 200, dados: { resultado: { importados: 3, jaExistiam: 1, totalDeInvalidos: 2 } } }],
        '/previa?modelo=1': [{ status: 200, dados: { elegiveis: 5, fora: 1, limite: null, previa: 'Olá.', fora_por_motivo: [] } }],
    });
    assert.equal(a.arquivo.disabled, true);
    assert.equal(nota(a), 'Marque a declaração para liberar a importação.');

    a.$('[data-ev-decl]').checked = true;
    await a.$('[data-ev-decl]').disparar('change');
    assert.equal(a.arquivo.disabled, false);
    assert.equal(a.$('[data-ev-escolher]').classList.contains('is-liberado'), true);
    assert.equal(nota(a), 'Pronto para importar.');

    a.arquivo.files = [{ name: 'contatos.csv' }];
    await a.arquivo.disparar('change');
    await esperar();

    const post = a.posts()[0];
    assert.equal(post.url, '/importar');
    assert.deepEqual(post.corpo.itens, [['planilha', { name: 'contatos.csv' }], ['declaracao', '1']]);
    assert.equal(post.cabecalhos['X-CSRF-Token'], 'TK');
    assert.equal(nota(a), '3 importado(s) · 1 já existiam · 2 inválido(s).');
    assert.equal(a.$('[data-ev-kpi="elegiveis"] .waKpiV').textContent, '5', 'os KPIs voltam do servidor');
});

test('Baixar modelo da planilha: leva à rota do CSV', async () => {
    const a = ambiente();
    await a.$('[data-ev-modelo-planilha]').click();

    assert.equal(a.location.href, '/modelo.csv');
});

const PREVIA_3 = { elegiveis: 2, fora: 0, limite: null, previa: 'Olá, {{1}}. Sua audiência é {{2}}.', contato_da_previa: 'Ana', fora_por_motivo: [] };
const escrever = (campo, texto) => { campo.value = texto; return campo.disparar('input'); };

test('modelo com variáveis: um campo por {{n}} como no 2.5b, prévia a cada tecla, {nome} vira o contato e os envios travam até preencher', async () => {
    const a = ambiente({ '/previa?modelo=3': [{ status: 200, dados: PREVIA_3 }] });
    assert.equal(a.$('[data-ev-campos]').hidden, true, 'modelo sem variável: sem campos');
    a.modelo.value = '3';
    await a.modelo.disparar('change');
    await esperar();

    const campos = a.raiz.querySelectorAll('[data-ev-var]');
    assert.equal(a.$('[data-ev-campos]').hidden, false);
    assert.deepEqual(a.raiz.querySelectorAll('[data-ev-campos-l] label').map((l) => [l.textContent, l.getAttribute('for')]), [['Campo 1 ({{1}})', 'wa-ev-var-1'], ['Campo 2 ({{2}})', 'wa-ev-var-2']]);
    assert.deepEqual(campos.map((c) => [c.id, c.className, c.type, c.maxLength, c.placeholder]), [['wa-ev-var-1', 'waIn', 'text', 1024, 'Por exemplo: Maria'], ['wa-ev-var-2', 'waIn', 'text', 1024, '']]);
    assert.equal(a.$('[data-ev-previa]').textContent, 'Olá, {{1}}. Sua audiência é {{2}}.');
    assert.equal(a.$('[data-ev-enviar]').disabled, true);
    assert.equal(a.$('[data-ev-teste]').disabled, true);
    assert.equal(a.$('[data-ev-quando-ok]').disabled, true);

    await escrever(campos[0], '{nome}');
    assert.equal(a.$('[data-ev-previa]').textContent, 'Olá, Ana. Sua audiência é {{2}}.');
    assert.equal(a.$('[data-ev-enviar]').disabled, true, 'falta o campo 2');
    await escrever(campos[1], ' amanhã às 14h ');

    assert.equal(a.$('[data-ev-previa]').textContent, 'Olá, Ana. Sua audiência é amanhã às 14h.');
    assert.equal(a.$('[data-ev-enviar]').disabled, false);
    assert.equal(a.$('[data-ev-teste]').disabled, false);
    assert.equal(a.$('[data-ev-quando-ok]').disabled, false);
});

test('os valores dos campos vão em valores: Enviar em fila, Enviar teste e Agendar', async () => {
    const a = ambiente({
        '/previa?modelo=3': [{ status: 200, dados: PREVIA_3 }],
        '/criar': [{ status: 200, dados: { andamento: { ...ANDAMENTO, situacao: 'agendada' } } }],
        '/teste': [{ status: 200, dados: { ok: true } }],
    });
    a.modelo.value = '3';
    await a.modelo.disparar('change');
    await esperar();
    const campos = a.raiz.querySelectorAll('[data-ev-var]');
    await escrever(campos[0], '{nome}');
    await escrever(campos[1], 'sexta');

    await a.$('[data-ev-teste]').click();
    await esperar();
    await a.$('[data-ev-agendar]').click();
    a.$('[data-ev-quando-valor]').value = '2026-12-19T09:30';
    await a.$('[data-ev-quando-ok]').click();
    await esperar();
    await a.$('[data-ev-enviar]').click();
    await esperar();

    assert.deepEqual(a.posts().map((p) => [p.url, p.corpo.modelo, p.corpo.valores]), [
        ['/teste', 3, ['{nome}', 'sexta']],
        ['/criar', 3, ['{nome}', 'sexta']],
        ['/criar', 3, ['{nome}', 'sexta']],
    ]);
});

test('com campo vazio nada vai ao servidor; voltar a um modelo sem variáveis tira os campos', async () => {
    const a = ambiente({
        '/previa?modelo=3': [{ status: 200, dados: PREVIA_3 }],
        '/previa?modelo=1': [{ status: 200, dados: { elegiveis: 2, fora: 0, limite: null, previa: 'Olá.', fora_por_motivo: [] } }],
    });
    a.modelo.value = '3';
    await a.modelo.disparar('change');
    await esperar();
    await a.$('[data-ev-enviar]').click();
    await a.$('[data-ev-teste]').click();
    await a.$('[data-ev-quando-ok]').click();
    assert.equal(a.posts().length, 0);
    assert.deepEqual(a.perguntas, []);

    a.modelo.value = '1';
    await a.modelo.disparar('change');
    await esperar();
    assert.equal(a.raiz.querySelectorAll('[data-ev-var]').length, 0);
    assert.equal(a.$('[data-ev-campos]').hidden, true);
    assert.equal(a.$('[data-ev-previa]').textContent, 'Olá.');
    assert.equal(a.$('[data-ev-enviar]').disabled, false);
});

const AGENDADA = { ...ANDAMENTO, situacao: 'agendada', total: 3, agendadaPara: '2026-12-19T09:30:00-03:00' };
const OUTRA = { ...ANDAMENTO, id: 8, situacao: 'agendada', total: 3, agendadaPara: '2026-12-20T14:00:00-03:00' };

test('agendadas ao abrir: uma linha da barra da fila para cada, com o texto do F112 e só o Cancelar; nenhum botão some', () => {
    const a = ambiente({}, { agendadas: [AGENDADA, OUTRA] });

    assert.deepEqual(linhasAgendadas(a), [
        ['7', 'Campanha agendada para 19/12/2026 09:30, com 3 destinatário(s). O servidor dispara no horário, respeitando o expediente e o limite de 24 horas.'],
        ['8', 'Campanha agendada para 20/12/2026 14:00, com 3 destinatário(s). O servidor dispara no horário, respeitando o expediente e o limite de 24 horas.'],
    ]);
    assert.equal(a.raiz.querySelectorAll('[data-ev-agendada] [data-ev-cancelar-agendada]').length, 2);
    assert.equal(a.$('[data-ev-fila]').hidden, true);
    assert.deepEqual(['[data-ev-teste]', '[data-ev-agendar]', '[data-ev-enviar]'].map((b) => a.$(b).hidden), [false, false, false]);
    assert.equal(a.$('[data-ev-enviar]').disabled, false);
    const final = a.$('[data-ev-final]');
    assert.equal(a.raiz.childNodes.indexOf(a.raiz.querySelectorAll('[data-ev-agendada]')[1]) + 1, a.raiz.childNodes.indexOf(final), 'as agendadas ficam logo antes de Enviar em fila');
    assert.deepEqual(a.relogios.map((f) => f.ms), [60000], 'agendadas: consulta a cada minuto');
});

test('Cancelar uma agendada: pedido ao servidor só daquela, e só ela sai', async () => {
    const a = ambiente({ '/c/7/cancelar': [{ status: 200, dados: { andamento: { ...AGENDADA, situacao: 'cancelada' } } }] }, { agendadas: [AGENDADA, OUTRA] });
    await a.$('[data-ev-agendada="7"] [data-ev-cancelar-agendada]').click();
    await esperar();

    assert.deepEqual(a.posts().map((p) => p.url), ['/c/7/cancelar']);
    assert.deepEqual(linhasAgendadas(a).map((l) => l[0]), ['8']);
    assert.equal(nota(a), 'Campanha cancelada. O que já saiu permanece registrado.');
});

test('a cada minuto: a agendada que o servidor disparou vira a fila; a que segue agendada fica', async () => {
    const a = ambiente({
        '/c/7': [{ status: 200, dados: { andamento: { ...AGENDADA, situacao: 'enviando', feitos: 1 } } }],
        '/c/8': [{ status: 200, dados: { andamento: OUTRA } }],
    }, { agendadas: [AGENDADA, OUTRA] });
    await a.relogios.shift()();
    await esperar();

    assert.deepEqual(linhasAgendadas(a).map((l) => l[0]), ['8']);
    assert.equal(a.$('[data-ev-fila]').hidden, false);
    assert.equal(a.$('[data-ev-fila-txt]').textContent, 'Enviando 2 de 3 · próxima em 3s');
    assert.deepEqual(a.relogios.map((f) => f.ms).sort(), [3000, 60000], 'a fila no ritmo; a agendada que sobrou, a cada minuto');
});

test('a cada minuto: recusa do servidor para a consulta das agendadas e vai para a nota; falha de rede tenta de novo', async () => {
    const a = ambiente({ '/c/7': [{ status: 422, dados: { erro: 'Envio não encontrado.' } }] }, { agendadas: [AGENDADA] });
    await a.relogios.shift()();
    await esperar();
    assert.equal(a.relogios.length, 0);
    assert.equal(nota(a), 'Envio não encontrado.');

    const rede = ambiente({ '/c/7': ['rede'] }, { agendadas: [AGENDADA] });
    await rede.relogios.shift()();
    await esperar();
    assert.equal(rede.relogios.length, 1);
    assert.deepEqual(linhasAgendadas(rede).map((l) => l[0]), ['7']);
});

test('acompanhar: recusa do servidor (403, 409, 422) para a consulta e vai para a nota; falha de rede tenta de novo', async () => {
    for (const status of [403, 409, 422]) {
        const a = ambiente({ '/c/7': [{ status, dados: { erro: 'Envio não encontrado.' } }] }, { andamento: ANDAMENTO });
        await a.relogios.shift()();
        await esperar();
        assert.equal(a.relogios.length, 0, status + ': não repete');
        assert.equal(nota(a), 'Envio não encontrado.');
        assert.equal(a.$('[data-ev-imp-txt]').classList.contains('is-erro'), true);
    }

    const rede = ambiente({ '/c/7': ['rede'] }, { andamento: ANDAMENTO });
    await rede.relogios.shift()();
    await esperar();
    assert.equal(rede.relogios.length, 1, 'sem rede: tenta de novo');
    assert.equal(nota(rede), 'Marque a declaração para liberar a importação.');
});
