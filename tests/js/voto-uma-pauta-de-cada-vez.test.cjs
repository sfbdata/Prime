const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const path = require('node:path');

/* Várias pautas abertas: o Votar de cada linha abre a urna só naquela pauta, em qualquer ordem. Script real e inteiro, DOM mínimo. */
const TEXTOS = {
    inicio_aperte: 'Aperte {confirma} para iniciar', confirma: 'CONFIRMA', fim: 'FIM', fala_fim: 'Voto registrado. Fim.', concluir: 'Concluir', proxima: 'Próxima votação',
    pendente: 'Pendente: {nome}', voltar: 'Voltar', erro_titulo: 'Voto não registrado', erro_rede: 'Sem resposta do servidor.', comprovante_titulo: 'Comprovantes', voto_nulo: 'VOTO NULO', conhecer: 'Conhecer candidaturas', fechar_candidaturas: 'Fechar e voltar à urna',
    rodape_confirma: 'CONFIRMA para CONFIRMAR', rodape_corrige: 'CORRIGE para REINICIAR',
};

function elemento(tag = '', atributos = {}) {
    const ouvintes = {};
    return {
        tag, atributos, children: [], textContent: '', className: '', hidden: false,
        classList: { add() {}, remove() {}, toggle(n, v) { this[n] = v; } }, focos: 0, focus() { this.focos += 1; },
        appendChild(e) { this.children.push(e); return e; },
        removeChild(e) { this.children.splice(this.children.indexOf(e), 1); },
        insertBefore(e, ref) { this.children.splice(this.children.indexOf(ref), 0, e); return e; },
        setAttribute(n, v) { atributos[n] = v; }, getAttribute: (n) => (n in atributos ? atributos[n] : null), hasAttribute: (n) => n in atributos,
        addEventListener(tipo, f) { ouvintes[tipo] = f; }, clicar() { ouvintes.click(); },
        querySelector: () => elemento(), querySelectorAll: () => [],
        get firstChild() { return this.children[0] || null; }, get childNodes() { return this.children; },
    };
}

function pauta(id, titulo) {
    return { id, titulo, vagas: 1, digitos: 1, opcoes: [{ id: id * 10 + 1, numero: 1, rotulo: 'Sim' }, { id: id * 10 + 2, numero: 2, rotulo: 'Não' }, { id: id * 10, numero: 0, rotulo: 'ABSTENÇÃO', abstencao: true }] };
}

function ambiente({ lista = true, estados = {}, resposta = () => ({ ok: true, json: async () => ({ ok: true, comprovante: 'BJV-X' }) }) } = {}) {
    const pautas = [pauta(1, 'Contas'), pauta(2, 'Obra'), pauta(3, 'Portão')];
    const dados = { assembleia: 'AGO Ipê', pautas, simulacao: pautas, csrf: 'x', urlVotar: '/pauta/__PAUTA__', textos: TEXTOS };
    const pecas = {};
    const raiz = elemento();
    const teclas = [...'1234567890'].map((n) => elemento('button', { 'data-u-tecla': n }));
    raiz.querySelector = (s) => (pecas[s] ??= elemento());
    raiz.querySelectorAll = (s) => (s === '[data-u-tecla]' ? teclas : []);
    const sequencia = elemento('button');
    const linhas = Object.fromEntries(pautas.map((p) => [p.id, elemento('button', { 'data-vc-pauta': String(p.id) })]));
    const simular = elemento('button');
    const conhecer = elemento('button');
    const envios = [];
    let recargas = 0;
    const document = {
        querySelector: (s) => {
            const caixa = s.match(/^\[data-vc-acomp="(\d+)"\]$/);
            if (caixa) { return elemento('div', { 'data-vc-acomp-estado': estados[caixa[1]] || 'aberta' }); }
            if (s === '[data-vc-liberadas]') { return lista ? elemento() : null; }
            return s === '[data-vc-cabine]' ? raiz : { getAttribute: () => JSON.stringify(dados) };
        },
        querySelectorAll: (s) => ({ '[data-vc-abrir-candidaturas]': [conhecer], '[data-vc-abrir-cabine]': [...Object.values(linhas), sequencia], '[data-vc-abrir-simulacao]': [simular] }[s] || []),
        createElement: (t) => elemento(t), createElementNS: (_, t) => elemento(t), createTextNode: (t) => ({ textContent: t }),
        body: elemento('body'), activeElement: null, addEventListener() {},
    };
    vm.runInContext(readFileSync(path.resolve(__dirname, '../../app/public/js/voto-cabine.js'), 'utf8'), vm.createContext({
        window: { matchMedia: () => ({ matches: true }), location: { reload() { recargas += 1; } } }, document, URLSearchParams,
        sessionStorage: { removeItem() {} }, setTimeout: (f) => setImmediate(f),
        fetch: async (url, o) => { envios.push({ url, opcoes: o.body.getAll('opcao[]'), nulos: o.body.getAll('numero_nulo[]') }); return resposta(url); },
    }));
    const todos = (no) => [no, ...(no.children || []).flatMap(todos)];
    const nos = () => todos(pecas['[data-u-tela]']);

    return {
        linhas, sequencia, simular, conhecer, envios, fala: () => pecas['[data-u-fala]'].textContent, focosNoConfirma: () => pecas['[data-u-confirma]'].focos, grade: () => pecas['.uGr'], teclado: () => pecas['.uDir'], recargas: () => recargas, raiz,
        texto: () => nos().map((e) => e.textContent || '').join(' '),
        fechaX: () => nos().find((e) => e.className === 'vB uX'),
        botao: (rotulo) => nos().find((e) => e.tag === 'button' && e.children.some((f) => f.textContent === rotulo)),
        confirma: () => pecas['[data-u-confirma]'].clicar(), branco: () => pecas['[data-u-branco]'].clicar(), corrige: () => pecas['[data-u-corrige]'].clicar(),
        tecla: (n) => teclas.find((t) => t.atributos['data-u-tecla'] === n).clicar(),
        assenta: async () => { for (let i = 0; i < 30; i++) { await new Promise((ok) => setImmediate(ok)); } },
    };
}

async function votar(a, tecla) {
    a.confirma();
    a.tecla(tecla);
    a.confirma();
    await a.assenta();
}

test('votar na 2ª antes da 1ª grava só a 2ª e oferece a 1ª como próxima', async () => {
    const a = ambiente();
    a.linhas[2].clicar();
    assert.match(a.texto(), /Obra/, 'a tela inicial diz qual pauta é');
    assert.equal(a.fala(), 'Obra');
    assert.doesNotMatch(a.texto(), /AGO Ipê/);
    await votar(a, '1');
    assert.deepEqual(a.envios, [{ url: '/pauta/2', opcoes: ['21'], nulos: [] }]);
    assert.match(a.texto(), /FIM/);
    assert.match(a.texto(), /Pendente: Contas/);
    assert.equal(a.fala(), 'Voto registrado. Fim. Pendente: Contas', 'o leitor de tela também sabe o que falta');
    assert.equal(a.botao('Próxima votação').className, 'vB vP');
    assert.equal(a.botao('Concluir').className, 'vB');
});

test('Próxima votação segue pelas que faltam, um envio por pauta, e some na última', async () => {
    const a = ambiente();
    a.linhas[3].clicar();
    await votar(a, '2');
    a.botao('Próxima votação').clicar();
    await votar(a, '1');
    assert.match(a.texto(), /Pendente: Obra/);
    a.botao('Próxima votação').clicar();
    a.confirma(); a.branco(); a.confirma();
    await a.assenta();
    assert.deepEqual(a.envios.map((e) => [e.url, e.opcoes[0]]), [['/pauta/3', '32'], ['/pauta/1', '11'], ['/pauta/2', '20']]);
    assert.equal(a.botao('Próxima votação'), undefined);
    assert.equal(a.botao('Concluir').className, 'vB vP');
    a.botao('Concluir').clicar();
    assert.equal(a.recargas(), 1, 'volta à lista atualizada');
});

test('voto nulo continua valendo na pauta aberta pela lista', async () => {
    const a = ambiente();
    a.linhas[2].clicar();
    await votar(a, '9');
    assert.deepEqual(a.envios, [{ url: '/pauta/2', opcoes: [], nulos: ['9'] }]);
});

test('pauta encerrada pela mesa com a urna aberta: mostra a recusa, não conta como votada e volta à lista', async () => {
    const a = ambiente({ resposta: () => ({ ok: false, json: async () => ({ ok: false, mensagem: 'A votação desta pauta não está aberta.' }) }) });
    a.linhas[2].clicar();
    await votar(a, '1');
    assert.match(a.texto(), /Voto não registrado/);
    assert.match(a.texto(), /A votação desta pauta não está aberta\./);
    assert.equal(a.botao('Próxima votação'), undefined);
    a.botao('Voltar').clicar();
    assert.equal(a.recargas(), 1);
});

test('voto em sequência continua: todas as pautas e gravação só no fim', async () => {
    const a = ambiente();
    a.sequencia.clicar();
    assert.match(a.texto(), /AGO Ipê/);
    a.confirma();
    a.tecla('1'); a.confirma();
    a.tecla('2'); a.confirma();
    assert.equal(a.envios.length, 0);
    a.tecla('1'); a.confirma();
    await a.assenta();
    assert.deepEqual(a.envios.map((e) => e.url), ['/pauta/1', '/pauta/2', '/pauta/3']);
    assert.equal(a.botao('Próxima votação'), undefined);
});

test('sequência com uma pauta encerrada pela mesa: as outras entram e a tela diz qual não entrou', async () => {
    const recusa = { ok: false, json: async () => ({ ok: false, mensagem: 'A votação desta pauta não está aberta.' }) };
    const a = ambiente({ resposta: (url) => (url === '/pauta/1' ? recusa : { ok: true, json: async () => ({ ok: true, comprovante: 'COD' + url }) }) });
    a.sequencia.clicar();
    a.confirma();
    for (const n of ['1', '2', '1']) { a.tecla(n); a.confirma(); }
    await a.assenta();
    assert.deepEqual(a.envios.map((e) => e.url), ['/pauta/1', '/pauta/2', '/pauta/3'], 'um envio por pauta, sem repetir');
    assert.match(a.texto(), /Voto não registrado\s+Contas: A votação desta pauta não está aberta\./);
    assert.match(a.texto(), /Obra COD\/pauta\/2/);
    assert.match(a.texto(), /Portão COD\/pauta\/3/);
    assert.doesNotMatch(a.texto(), /FIM|COD\/pauta\/1/);
    assert.equal(a.fala(), 'Voto não registrado. Contas: A votação desta pauta não está aberta.');
    a.botao('Voltar').clicar();
    assert.equal(a.recargas(), 1);
});

test('sem rede: a mensagem é a do sistema, não a do navegador', async () => {
    const a = ambiente({ resposta: () => { throw new TypeError('Failed to fetch'); } });
    a.linhas[2].clicar();
    await votar(a, '1');
    assert.match(a.texto(), /Sem resposta do servidor\./);
    assert.doesNotMatch(a.texto(), /Failed to fetch|Obra:/);
});

test('Voltar: aparece até a primeira escolha, volta à lista e não envia nada', async () => {
    const a = ambiente();
    a.linhas[2].clicar();
    assert.equal(a.botao('Voltar').className, 'vB uVoltar', 'na tela inicial');
    a.confirma();
    a.botao('Voltar').clicar();
    await a.assenta();
    assert.deepEqual([a.raiz.hidden, a.envios.length, a.recargas()], [true, 0, 0]);
    a.linhas[1].clicar();
    assert.match(a.texto(), /Contas/, 'abre a pauta certa, do começo');
    assert.ok(a.botao('Voltar'));
    await votar(a, '1');
    assert.deepEqual(a.envios.map((e) => e.url), ['/pauta/1']);
});

test('Voltar some de vez no primeiro número ou no BRANCO, mesmo depois de CORRIGE e na pauta seguinte da sequência', () => {
    for (const escolhe of [(a) => a.tecla('1'), (a) => a.branco()]) {
        const a = ambiente();
        a.sequencia.clicar();
        a.confirma();
        assert.ok(a.botao('Voltar'));
        escolhe(a);
        assert.equal(a.botao('Voltar'), undefined);
        a.corrige();
        assert.equal(a.botao('Voltar'), undefined);
        escolhe(a); a.confirma();
        assert.match(a.texto(), /Obra/);
        assert.equal(a.botao('Voltar'), undefined);
        assert.equal(a.envios.length, 0);
    }
});

test('Voltar depois de já ter votado em outra pauta atualiza a lista; sem lista ou na simulação, não existe', async () => {
    const a = ambiente();
    a.linhas[2].clicar();
    await votar(a, '1');
    a.botao('Próxima votação').clicar();
    a.botao('Voltar').clicar();
    assert.deepEqual([a.envios.length, a.recargas()], [1, 1]);
    const semLista = ambiente({ lista: false });
    semLista.sequencia.clicar();
    assert.equal(semLista.botao('Voltar'), undefined);
    const simula = ambiente();
    simula.simular.clicar();
    assert.equal(simula.botao('Voltar'), undefined);
});

test('simulação de toda a cédula não envia nada nem oferece próxima votação', async () => {
    const a = ambiente();
    a.simular.clicar();
    a.confirma();
    for (const n of ['1', '1', '1']) { a.tecla(n); a.confirma(); }
    await a.assenta();
    assert.equal(a.envios.length, 0);
    assert.equal(a.botao('Próxima votação'), undefined);
});

test('candidaturas: só as da pauta escolhida, sem teclado, e o X volta à urna', () => {
    const a = ambiente();
    a.linhas[2].clicar();
    assert.equal(a.teclado().hidden, false);
    a.botao('Conhecer candidaturas').clicar();
    assert.match(a.texto(), /Obra/);
    assert.doesNotMatch(a.texto(), /Contas|Portão/);
    assert.deepEqual([a.grade().classList.uGrSo, a.teclado().hidden], [true, true]);
    assert.equal(a.fechaX().atributos['aria-label'], 'Fechar e voltar à urna');
    assert.equal(a.fechaX().title, 'Fechar e voltar à urna');
    const focos = a.focosNoConfirma();
    a.fechaX().clicar();
    assert.equal(a.focosNoConfirma(), focos + 1, 'o foco volta ao teclado');
    assert.deepEqual([a.grade().classList.uGrSo, a.teclado().hidden, a.raiz.hidden], [false, false, false]);
});

test('candidaturas pelo botão da cédula mostram todas as pautas e o X fecha a cabine sem recarregar', () => {
    const a = ambiente();
    a.conhecer.clicar();
    assert.match(a.texto(), /Contas.*Obra.*Portão/);
    assert.equal(a.fechaX().title, 'Voltar', 'fora da urna, o X volta à página');
    a.fechaX().clicar();
    assert.equal(a.raiz.hidden, true);
    assert.equal(a.recargas(), 0);
    a.linhas[1].clicar();
    assert.equal(a.teclado().hidden, false, 'o teclado volta ao abrir para votar');
});

test('próxima votação pula a que a mesa encerrou ou suspendeu com a urna aberta', async () => {
    const estados = {};
    const a = ambiente({ estados });
    a.linhas[2].clicar();
    estados[1] = 'encerrada';
    await votar(a, '1');
    assert.match(a.texto(), /Pendente: Portão/);
    estados[3] = 'suspensa';
    const b = ambiente({ estados });
    b.linhas[2].clicar();
    await votar(b, '1');
    assert.equal(b.botao('Próxima votação'), undefined);
    assert.equal(b.fala(), 'Voto registrado. Fim.');
});
