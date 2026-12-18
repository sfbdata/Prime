const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const { Selecao, no, esperar, FormDataFalso, fetchFalso, bjT } = require('./whatsapp-dom-falso.cjs');

/*
 * js/whatsapp/conexao.js: aba "Conexão e conformidade" do WhatsApp (PR 1.2; desenho 22, C01 a C12). DOM de mentira com
 * a estrutura de templates/whatsapp/_aba_conexao_conteudo.html.twig; a de verdade é conferida em AbaDaConexaoTelaTest.
 */
const ARQUIVO = path.resolve(__dirname, '../../app/public/js/whatsapp/conexao.js');
const CONFIG = { dias: 'todos', inicio: '08:00', fim: '12:00', boasVindasLigada: true, boasVindasTexto: 'Oi {primeiro_nome}', ausenciaLigada: false, ausenciaTexto: 'Fora' };

function ambiente(rotas = {}, { prompt = null } = {}) {
    const opcao = (v, r) => { const o = no({ tag: 'option', value: v }); o.textContent = r; return o; };
    const dias = new Selecao({ tag: 'select', 'data-cx-dias': '', value: 'seg_sex' }, [opcao('seg_sex', 'Segunda a sexta'), opcao('seg_sab', 'Segunda a sábado'), opcao('todos', 'Todos os dias')]);
    const auto = (qual, ligada, texto) => no({ 'data-cx-auto': qual }, no({ tag: 'input', 'data-cx-ligada': '', ...(ligada ? { checked: '' } : {}) }), no({ tag: 'textarea', 'data-cx-texto': '', value: texto }));
    const msg = (qual) => no({ 'data-cx-msg': qual, hidden: '' });
    const valor = no({ 'data-cx-valor': '' });
    valor.textContent = 'linha do servidor';
    const raiz = no({
        'data-wa-conexao': '', 'data-url-horario': '/h', 'data-url-automaticas': '/a', 'data-url-nome': '/n', 'data-url-foto': '/f',
        'data-url-perfil': '/p', 'data-url-desconectar': '/d', 'data-token': 'TK', 'data-escritorio': 'Advocacia Rocha', 'data-usuario': 'Ana Souza', 'data-fuso': 'America/Sao_Paulo',
    },
    no({ 'data-cx-linha': 'horario' }, valor),
    no({ 'data-cx-horario': '' }, dias, no({ tag: 'input', 'data-cx-inicio': '', value: '09:00' }), no({ tag: 'input', 'data-cx-fim': '', value: '18:00' }), no({ 'data-cx-exp': '' }), msg('horario')),
    auto('boas_vindas', true, 'Olá, {primeiro_nome}! Aqui é o escritório {ESCRITORIO}. {desconhecida} {pasta}'),
    no({}, auto('ausencia', true, 'Fora do horário'), no({ 'data-cx-previa': '' }), msg('automaticas')),
    no({ 'data-cx-foto': '' }, no({ tag: 'img', 'data-cx-foto-img': '', hidden: '' }), no({ 'data-cx-foto-ini': '' }), no({ tag: 'input', 'data-cx-foto-arquivo': '' }), no({ 'data-cx-foto-txt': '' }), msg('foto')),
    no({ 'data-cx-nome': '' }, no({ 'data-cx-nome-valor': '' }, 'Escritório de Teste'), no({ tag: 'button', 'data-cx-nome-alterar': '' }), no({ 'data-cx-nome-analise': '', hidden: '' }), msg('nome')),
    no({}, no({ tag: 'button', 'data-cx-desconectar': '' }), msg('desconectar')),
    no({ 'data-cx-janela': '', hidden: '' }, no({ role: 'dialog' }, no({ tag: 'button', 'data-cx-janela-cancelar': '' }), no({ tag: 'button', 'data-cx-janela-confirmar': '' }))));

    const envios = []; const recargas = []; const perguntas = [];
    const documento = { querySelector: (s) => (s === '[data-wa-conexao]' ? raiz : null), documentElement: { lang: 'pt-BR' } };
    const contexto = vm.createContext({
        document: documento,
        window: { BJ_T: bjT, location: { reload: () => recargas.push(1) }, prompt: (...a) => { perguntas.push(a); return prompt; } },
        fetch: fetchFalso({ '/p': [{ status: 200, dados: { fotoUrl: null } }], ...rotas }, envios),
        FormData: FormDataFalso,
        setTimeout, Intl, Date,
    });
    vm.runInContext(readFileSync(ARQUIVO, 'utf8'), contexto);
    const $ = (s) => raiz.querySelector(s);

    return { raiz, $, envios, recargas, perguntas, dias, posts: () => envios.filter((e) => e.metodo === 'POST') };
}

test('sem a aba na página o script não faz nada', () => {
    vm.runInContext(readFileSync(ARQUIVO, 'utf8'), vm.createContext({ document: { querySelector: () => null } }));
});

test('horário (C07 a C09): mudar grava na hora com o token da aba; a resposta repõe os campos e a linha da tabela', async () => {
    const a = ambiente({ '/h': [{ status: 200, dados: { configuracao: CONFIG, mensagem: 'Horário de atendimento salvo.' } }] });
    await esperar();
    a.$('[data-cx-fim]').value = '12:00';
    await a.$('[data-cx-fim]').disparar('change');
    await esperar();

    assert.deepEqual(a.posts(), [{ url: '/h', metodo: 'POST', corpo: { dias: 'seg_sex', inicio: '09:00', fim: '12:00' }, cabecalhos: a.posts()[0].cabecalhos }]);
    assert.equal(a.posts()[0].cabecalhos['X-CSRF-Token'], 'TK');
    assert.equal(a.dias.value, 'todos', 'o que vale é o que o servidor gravou');
    assert.equal(a.$('[data-cx-inicio]').value, '08:00');
    assert.match(a.$('[data-cx-exp]').textContent, /^horario_(aberto|fechado):Todos os dias\|08:00\|12:00$/);
    assert.equal(a.$('[data-cx-linha="horario"] [data-cx-valor]').textContent, 'linha_horario_sem_aviso:Todos os dias|08:00|12:00', 'ausência desligada na resposta');
    assert.equal(a.$('[data-cx-msg="horario"]').textContent, 'Horário de atendimento salvo.');
    assert.equal(a.$('[data-cx-msg="horario"]').hidden, false);
});

test('horário recusado (fim antes do início): a mensagem do servidor aparece como erro e a linha da tabela não muda', async () => {
    const a = ambiente({ '/h': [{ status: 422, dados: { erro: 'O fim do atendimento precisa ser depois do início.' } }] });
    await esperar();
    await a.dias.disparar('change');
    await esperar();

    const msg = a.$('[data-cx-msg="horario"]');
    assert.equal(msg.textContent, 'O fim do atendimento precisa ser depois do início.');
    assert.equal(msg.classList.contains('is-erro'), true);
    assert.equal(a.$('[data-cx-linha="horario"] [data-cx-valor]').textContent, 'linha do servidor');
});

test('automáticas (C10 e C11): checkbox ou texto gravam os quatro campos', async () => {
    const a = ambiente({ '/a': [{ status: 200, dados: { configuracao: { ...CONFIG, ausenciaLigada: true }, mensagem: 'ok' } }] });
    await esperar();
    const caixa = a.$('[data-cx-auto="ausencia"] [data-cx-ligada]');
    caixa.checked = false;
    await caixa.disparar('change');
    await esperar();

    assert.deepEqual(a.posts()[0].corpo, {
        boasVindasLigada: true, boasVindasTexto: 'Olá, {primeiro_nome}! Aqui é o escritório {ESCRITORIO}. {desconhecida} {pasta}', ausenciaLigada: false, ausenciaTexto: 'Fora do horário',
    });
    assert.equal(a.posts()[0].url, '/a');
    assert.equal(caixa.checked, true, 'repõe o que o servidor gravou');
    assert.match(a.$('[data-cx-linha="horario"] [data-cx-valor]').textContent, /^linha_horario_com_aviso:/);
});

test('prévia (C12): troca as chaves sem olhar maiúsculas, com o contato de exemplo do desenho; chave desconhecida fica', async () => {
    const a = ambiente();
    await esperar();
    assert.equal(a.$('[data-cx-previa]').textContent, 'Olá, Marcos! Aqui é o escritório Advocacia Rocha. {desconhecida} previa_sem_pasta');

    const texto = a.$('[data-cx-auto="boas_vindas"] [data-cx-texto]');
    texto.value = '{nome} {telefone} {advogado} {Responsavel} {horario}';
    await texto.disparar('input');
    assert.equal(a.$('[data-cx-previa]').textContent, 'Marcos Andrade +55 61 99812-3344 Ana Souza Ana Souza previa_horario:09:00|18:00');
});

test('foto (C05, A20): lida na Meta ao abrir; com foto, a imagem e "Trocar"; sem foto, as iniciais e "Enviar"', async () => {
    const com = ambiente({ '/p': [{ status: 200, dados: { fotoUrl: 'https://pps.whatsapp.net/v/foto.jpg' } }] });
    await esperar();
    assert.equal(com.$('[data-cx-foto-img]').src, 'https://pps.whatsapp.net/v/foto.jpg');
    assert.equal(com.$('[data-cx-foto-img]').hidden, false);
    assert.equal(com.$('[data-cx-foto-ini]').hidden, true);
    assert.equal(com.$('[data-cx-foto-txt]').textContent, 'foto_trocar');

    const sem = ambiente();
    await esperar();
    assert.equal(sem.$('[data-cx-foto-img]').hidden, true);
    assert.equal(sem.$('[data-cx-foto-ini]').hidden, false);
    assert.equal(sem.$('[data-cx-foto-txt]').textContent, 'foto_enviar');

    const estranha = ambiente({ '/p': [{ status: 200, dados: { fotoUrl: 'javascript:alert(1)' } }] });
    await esperar();
    assert.equal(estranha.$('[data-cx-foto-img]').src, undefined, 'só endereço https vira imagem');
    assert.equal(estranha.$('[data-cx-foto-ini]').hidden, false);
});

test('foto: o arquivo sobe no campo "arquivo" com o token e a foto é lida de novo', async () => {
    const a = ambiente({
        '/p': [{ status: 200, dados: { fotoUrl: null } }, { status: 200, dados: { fotoUrl: 'https://pps.whatsapp.net/nova.jpg' } }],
        '/f': [{ status: 200, dados: { ok: true, mensagem: 'Foto do perfil atualizada.' } }],
    });
    await esperar();
    const campo = a.$('[data-cx-foto-arquivo]');
    campo.files = [{ name: 'logo.png' }];
    campo.value = 'C:\\fakepath\\logo.png';
    await campo.disparar('change');
    await esperar();

    const envio = a.posts()[0];
    assert.equal(envio.url, '/f');
    assert.deepEqual(envio.corpo.itens, [['arquivo', { name: 'logo.png' }]]);
    assert.equal(envio.cabecalhos['X-CSRF-Token'], 'TK');
    assert.equal(envio.cabecalhos['Content-Type'], undefined, 'o navegador põe o multipart');
    assert.equal(campo.value, '');
    assert.equal(a.envios.filter((e) => e.url === '/p').length, 2);
    assert.equal(a.$('[data-cx-foto-img]').src, 'https://pps.whatsapp.net/nova.jpg');
    assert.equal(a.$('[data-cx-msg="foto"]').textContent, 'Foto do perfil atualizada.');
});

test('nome (C06, A5): o prompt do desenho; o pedido vai à Meta e aparece "em análise"', async () => {
    const a = ambiente({ '/n': [{ status: 200, dados: { conexao: { nomeExibido: 'Escritório de Teste', nomeEmAnalise: 'Rocha Advocacia' }, mensagem: 'Nome enviado à Meta.' } }] }, { prompt: '  Rocha Advocacia ' });
    await esperar();
    await a.$('[data-cx-nome-alterar]').click();
    await esperar();

    assert.deepEqual(a.perguntas, [['nome_pergunta', 'Escritório de Teste']]);
    assert.deepEqual(a.posts().map((e) => [e.url, e.corpo]), [['/n', { nome: 'Rocha Advocacia' }]]);
    assert.equal(a.$('[data-cx-nome-analise]').textContent, 'nome_em_analise:Rocha Advocacia');
    assert.equal(a.$('[data-cx-nome-analise]').hidden, false);
    assert.equal(a.$('[data-cx-msg="nome"]').textContent, 'Nome enviado à Meta.');
});

test('nome: cancelar o prompt ou repetir o nome não envia nada', async () => {
    for (const resposta of [null, '', 'Escritório de Teste']) {
        const a = ambiente({}, { prompt: resposta });
        await esperar();
        await a.$('[data-cx-nome-alterar]').click();
        assert.deepEqual(a.posts(), [], String(resposta));
    }
});

test('desconectar (C03, A15): a janela confirma antes; cancelar não envia; confirmar envia e recarrega', async () => {
    const a = ambiente({ '/d': [{ status: 200, dados: { conexao: {}, mensagem: 'Número desconectado.' } }] });
    await esperar();
    const janela = a.$('[data-cx-janela]');

    await a.$('[data-cx-desconectar]').click();
    assert.equal(janela.hidden, false);
    assert.equal(a.posts().length, 0, 'abrir a janela não desconecta');
    await a.$('[data-cx-janela-cancelar]').click();
    assert.equal(janela.hidden, true);
    assert.equal(a.posts().length, 0);

    await a.$('[data-cx-desconectar]').click();
    await janela.disparar('keydown', { key: 'Escape' });
    assert.equal(janela.hidden, true, 'Esc fecha');

    await a.$('[data-cx-desconectar]').click();
    await a.$('[data-cx-janela-confirmar]').click();
    await esperar();
    assert.deepEqual(a.posts().map((e) => [e.url, e.cabecalhos['X-CSRF-Token']]), [['/d', 'TK']]);
    assert.equal(a.recargas.length, 1);
});

test('desconectar recusado: a janela fecha e o erro fica no rodapé, sem recarregar', async () => {
    const a = ambiente({ '/d': [{ status: 403, dados: { erro: 'Token CSRF inválido. Recarregue a página.' } }] });
    await esperar();
    await a.$('[data-cx-desconectar]').click();
    await a.$('[data-cx-janela-confirmar]').click();
    await esperar();

    assert.equal(a.$('[data-cx-janela]').hidden, true);
    assert.equal(a.recargas.length, 0);
    assert.equal(a.$('[data-cx-msg="desconectar"]').textContent, 'Token CSRF inválido. Recarregue a página.');
    assert.equal(a.$('[data-cx-msg="desconectar"]').classList.contains('is-erro'), true);
});

test('sem rede: o texto do catálogo, nada quebra', async () => {
    const a = ambiente({ '/h': ['rede'] });
    await esperar();
    await a.dias.disparar('change');
    await esperar();
    assert.equal(a.$('[data-cx-msg="horario"]').textContent, 'falha');
});
