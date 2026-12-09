// @ts-check
// Simulação com agentes: eleição do Conselho Deliberativo no Voto (pedidos-farlei-0912, frente M1.3).
//
// Só no dev (http://localhost:8080). Grava de verdade no banco do dev: cria uma assembleia marcada "simulação", com 10
// associados de e-mail @example.com (nunca e-mail real), e no fim usa "Reiniciar simulação", que apaga os votos e
// devolve a assembleia a rascunho, pronta para o ensaio com os colaboradores.
//
// O roteiro: a mesa cria a assembleia, importa a planilha XLSX, cria a eleição (3 vagas, 5 candidaturas, voto
// secreto), publica e abre a pauta; 10 eleitores votam cada um no seu navegador pelo link pessoal `/votar/{token}`
// (7 escolhem nomes, 1 vota em branco, 1 anula, 1 não vota); a mesa encerra pelo telão e tira a apuração, o
// comprovante, a ata e as minutas em DOCX e PDF.
//
// Nada aqui corrige o sistema: o que der errado entra no diário (`relatorio.json` e `relatorio.md` na pasta de saída).
const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { montarXlsx } = require('./planilha-xlsx');

const SAIDA = process.env.SIMULACAO_SAIDA || path.join(__dirname, '../test-results/simulacao-voto');
const PRINTS = path.join(SAIDA, 'prints');
const SALA_VIRTUAL = 'https://meet.google.com/abc-defg-hij';
const TITULO = `Simulação com agentes: Conselho Deliberativo (${new Date().toLocaleString('pt-BR', { timeZone: 'America/Sao_Paulo' })})`;
const VAGAS = 3;

const CANDIDATURAS = [
    { numero: '11', nome: 'Alice Exemplo' },
    { numero: '22', nome: 'Bruno Modelo' },
    { numero: '33', nome: 'Carla Amostra' },
    { numero: '44', nome: 'Diego Teste' },
    { numero: '55', nome: 'Elisa Ensaio' },
];

/** O que cada eleitor faz na urna. `escolhas`: números na ordem; 'branco'; 'nulo'; ou `null` (não vota). */
const ELEITORES = [
    { id: 'A-01', nome: 'Associado Um', voto: ['11', '22', '33'] },
    { id: 'A-02', nome: 'Associado Dois', voto: ['11', '22', '44'] },
    { id: 'A-03', nome: 'Associado Três', voto: ['11', '33'] },
    { id: 'A-04', nome: 'Associado Quatro', voto: ['22', '33', '55'] },
    { id: 'A-05', nome: 'Associado Cinco', voto: ['11'] },
    { id: 'A-06', nome: 'Associado Seis', voto: ['22', '11', '33'] },
    { id: 'A-07', nome: 'Associado Sete', voto: ['44', '11', '22'] },
    { id: 'A-08', nome: 'Associado Oito', voto: 'branco' },
    { id: 'A-09', nome: 'Associado Nove', voto: 'nulo' },
    { id: 'A-10', nome: 'Associado Dez', voto: null },
].map((e, i) => ({ ...e, email: `associado${String(i + 1).padStart(2, '0')}@example.com` }));

/** Contagem esperada por candidatura, tirada do roteiro acima. */
const ESPERADO = CANDIDATURAS.map((c) => ({
    ...c,
    votos: ELEITORES.filter((e) => Array.isArray(e.voto) && e.voto.includes(c.numero)).length,
}));

const diario = { titulo: TITULO, inicio: new Date().toISOString(), passos: [], atritos: [], dados: {} };
let numeroDoPrint = 0;

async function print(pagina, nome) {
    numeroDoPrint += 1;
    const arquivo = `${String(numeroDoPrint).padStart(2, '0')}-${nome}.png`;
    await pagina.screenshot({ path: path.join(PRINTS, arquivo), fullPage: true }).catch(() => {});
    return arquivo;
}

/** Executa um passo e anota o resultado. O passo crítico interrompe o roteiro; o outro só fica anotado. */
async function passo(nome, pagina, fn, { critico = false } = {}) {
    const registro = { nome, ok: true, erro: null, prints: [], notas: [] };
    diario.passos.push(registro);
    const anotar = (texto) => registro.notas.push(texto);
    const fotografar = async (rotulo, p = pagina) => { registro.prints.push(await print(p, rotulo)); };
    try {
        await test.step(nome, async () => { await fn({ anotar, fotografar }); });
    } catch (erro) {
        registro.ok = false;
        registro.erro = String(erro && erro.message ? erro.message : erro).split('\n').slice(0, 6).join(' | ');
        if (pagina) registro.prints.push(await print(pagina, `FALHA-${nome.replace(/[^a-z0-9]+/gi, '-').toLowerCase().slice(0, 40)}`));
        if (critico) throw erro;
    }
    return registro.ok;
}

function atrito(texto) {
    diario.atritos.push(texto);
}

function gravarRelatorio() {
    diario.fim = new Date().toISOString();
    fs.writeFileSync(path.join(SAIDA, 'relatorio.json'), JSON.stringify(diario, null, 2));
    const linhas = [`# ${diario.titulo}`, '', `Início: ${diario.inicio}. Fim: ${diario.fim}.`, '', '## Passos', ''];
    for (const p of diario.passos) {
        linhas.push(`- ${p.ok ? 'OK' : 'FALHOU'}: ${p.nome}${p.erro ? `. Erro: ${p.erro}` : ''}`);
        for (const nota of p.notas) linhas.push(`  - ${nota}`);
        if (p.prints.length) linhas.push(`  - Prints: ${p.prints.join(', ')}`);
    }
    linhas.push('', '## Atritos na tela', '');
    for (const a of diario.atritos) linhas.push(`- ${a}`);
    linhas.push('', '## Dados', '', '```json', JSON.stringify(diario.dados, null, 2), '```', '');
    fs.writeFileSync(path.join(SAIDA, 'relatorio.md'), linhas.join('\n'));
}

/** Espera o aviso (toast) do Voto com o texto e devolve se apareceu. */
async function aviso(pagina, texto, tempo = 8000) {
    try {
        await pagina.locator('[data-voto-toasts] .voto-toast', { hasText: texto }).first().waitFor({ state: 'visible', timeout: tempo });
        return true;
    } catch (e) {
        return false;
    }
}

/** O voto de um eleitor na urna eletrônica da cédula, no navegador dele. */
async function votarNaUrna(pagina, eleitor) {
    const tecla = (d) => pagina.locator(`[data-vc-cabine] [data-u-tecla="${d}"]:visible`).first();
    const confirma = pagina.locator('[data-vc-cabine] [data-u-confirma]:visible').first();
    const fim = pagina.locator('[data-vc-cabine] .uFim').first();

    await pagina.locator('[data-vc-abrir-cabine]:visible').first().click();
    await confirma.waitFor({ state: 'visible', timeout: 10000 });
    await confirma.click(); // "Aperte CONFIRMA para iniciar"

    if (eleitor.voto === 'branco') {
        await pagina.locator('[data-vc-cabine] [data-u-branco]:visible').first().click();
        await confirma.click();
    } else {
        const numeros = eleitor.voto === 'nulo' ? ['99'] : eleitor.voto;
        for (const numero of numeros) {
            for (const digito of numero) await tecla(digito).click();
            await pagina.waitForTimeout(250);
            await confirma.click();
            await pagina.waitForTimeout(350);
            if (await fim.isVisible().catch(() => false)) break;
        }
    }
    // Com menos nomes que vagas (ou conforme a urna pedir), um CONFIRMA a mais fecha a cédula.
    for (let i = 0; i < 3 && !(await fim.isVisible().catch(() => false)); i += 1) {
        await pagina.waitForTimeout(600);
        if (await fim.isVisible().catch(() => false)) break;
        await confirma.click().catch(() => {});
    }
    await fim.waitFor({ state: 'visible', timeout: 15000 });
    const texto = (await fim.innerText()).replace(/\s+/g, ' ');
    const codigo = (await pagina.locator('[data-vc-cabine] .uCompCodigo').first().innerText().catch(() => '')).trim();
    return { texto, codigo };
}

// Cada página falha rápido (20 s por ação) e dispensa o aviso de cookies, que cobre o rodapé e seguraria o clique.
const TEMPO_DA_ACAO = 20000;
async function preparar(pagina) {
    pagina.setDefaultTimeout(TEMPO_DA_ACAO);
    pagina.setDefaultNavigationTimeout(30000);
    const aviso = pagina.getByRole('region', { name: 'Cookies e privacidade' });
    await pagina.addLocatorHandler(aviso, async () => {
        await aviso.getByRole('button', { name: 'Recusar' }).click();
    });
}

test('eleição do Conselho Deliberativo: mesa, 10 eleitores, apuração e ata', async ({ page, browser, baseURL }) => {
    await preparar(page);
    fs.mkdirSync(PRINTS, { recursive: true });
    let id = '';
    let pautaId = '';
    /** @type {Array<{eleitor: any, caminho: string}>} */
    let links = [];
    let caminhoDoPortal = '';
    /** @type {Array<{eleitor: string, codigo: string}>} */
    const comprovantes = [];
    const errosDeConsole = [];
    page.on('pageerror', (e) => errosDeConsole.push(`mesa: ${e.message}`));
    page.on('response', (r) => { if (r.status() >= 500) errosDeConsole.push(`mesa: HTTP ${r.status()} em ${r.request().method()} ${new URL(r.url()).pathname}`); });

    try {
        await passo('1. A mesa abre o Voto (chave liberada pelo Master)', page, async ({ anotar, fotografar }) => {
            const resposta = await page.goto('/voto?aba=ges');
            expect(resposta && resposta.status(), 'O painel do Voto abre').toBe(200);
            await expect(page.getByRole('link', { name: 'Nova assembleia' }).first()).toBeVisible();
            anotar('Usuário e2e (Master) no escritório 1 do dev, que já tem o Voto liberado.');
            await fotografar('painel-do-voto');
        }, { critico: true });

        await passo('2. Criar a assembleia de simulação (Associação, rótulo "Associado", Sala virtual)', page, async ({ anotar, fotografar }) => {
            await page.getByRole('link', { name: 'Nova assembleia' }).first().click();
            await page.waitForURL(/\/voto\/assembleias\/nova/);
            await page.locator('input[name=cenario][value=associacao]').check({ force: true });
            await page.locator('input[name=simulacao]').check({ force: true });
            await page.locator('input[name=entidade]').fill('Associação de Exemplo (simulação)');
            await page.locator('input[name=titulo]').fill(TITULO);
            await page.locator('input[name=rotulo_unidade]').fill('Associado');
            await page.locator('input[name=link_sala_virtual]').fill(SALA_VIRTUAL);
            const peso = page.locator('select[name=peso]');
            if (await peso.count()) {
                await peso.selectOption('unidade');
                anotar(`Peso do voto: ${(await peso.locator('option:checked').innerText()).trim()}.`);
            }
            await fotografar('assembleia-passo-1');
            await page.locator('button[name=depois][value=passo-2]:visible').last().click();
            await page.waitForURL(/\/voto\/assembleias\/\d+\//, { timeout: 20000 });
            id = (page.url().match(/\/voto\/assembleias\/(\d+)\//) || [])[1] || '';
            expect(id, 'A assembleia foi criada e a tela seguinte abriu').not.toBe('');
            diario.dados.assembleia = id;
            anotar(`Assembleia ${id} criada. Tela seguinte: ${new URL(page.url()).pathname}.`);
        }, { critico: true });

        await passo('3. Importar a planilha XLSX com os 10 associados', page, async ({ anotar, fotografar }) => {
            const planilha = path.join(SAIDA, 'associados.xlsx');
            fs.writeFileSync(planilha, montarXlsx('Unidades', [
                ['Unidade', 'Categoria', 'Situação', 'Fração', 'Responsável', 'E-mail', 'Telefone', 'Ocorrência', 'CPF'],
                ...ELEITORES.map((e) => [e.id, 'Titular', 'Apto', '', e.nome, e.email, '', '', '']),
            ]));
            await page.goto(`/voto/assembleias/${id}/unidades`);
            await expect(page.locator('body')).toContainText('Associado');
            await page.locator('details', { hasText: 'Opção avançada' }).first().locator('summary').first().click();
            await page.locator('input[type=file][name=arquivo]').setInputFiles(planilha);
            await fotografar('lista-antes-de-importar');
            await page.getByRole('button', { name: 'Importar lista' }).click();
            await page.waitForLoadState('networkidle');
            const corpo = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
            const resumo = (corpo.match(/\d+ aptos e \d+ não aptos importados\./) || corpo.match(/\d+ registros importados[^.]*\.[^.]*\.[^.]*\./) || [''])[0];
            anotar(`Aviso da importação: "${resumo || 'não achei o aviso'}".`);
            for (const e of ELEITORES) await expect(page.locator('body'), `${e.nome} aparece na lista`).toContainText(e.nome);
            expect(resumo, 'Importou 10 aptos').toContain('10');
            await fotografar('lista-importada');
        }, { critico: true });

        await passo(`4. Criar a eleição: ${VAGAS} vagas, ${CANDIDATURAS.length} candidaturas, voto secreto`, page, async ({ anotar, fotografar }) => {
            await page.goto(`/voto/assembleias/${id}/pautas`);
            const atalho = page.locator('button[name=atalho]:visible', { hasText: /Conselho deliberativo/i }).first();
            expect(await atalho.count(), 'Existe o atalho "Conselho deliberativo"').toBeGreaterThan(0);
            await atalho.click();
            await page.waitForLoadState('networkidle');
            const caixa = page.locator('form.voto-pauta-caixa[id^="pauta-"]:not(#pauta-nova):visible').first();
            await caixa.waitFor({ state: 'visible', timeout: 15000 });
            pautaId = ((await caixa.getAttribute('id')) || '').replace('pauta-', '');
            diario.dados.pauta = pautaId;
            anotar(`O atalho criou a pauta ${pautaId} com o título "${await caixa.locator('input[name=titulo]').inputValue()}", tipo ${await caixa.locator('select[name=tipo]').inputValue()}, ${await caixa.locator('input[name=vagas]').inputValue()} vaga(s).`);

            await caixa.locator('select[name=tipo]').selectOption('eleicao_cargo');
            await caixa.locator('input[name=vagas]').fill(String(VAGAS));
            const sigilo = caixa.locator('select[name=sigilo_voto]');
            await sigilo.selectOption('secreto');
            const horario = caixa.locator('select[name=modo_horario]');
            if (await horario.count()) await horario.selectOption('mesa').catch(() => {});

            const linhas = caixa.locator('[data-voto-opcao]');
            for (let i = 0; i < CANDIDATURAS.length; i += 1) {
                if ((await linhas.count()) <= i) await caixa.locator('[data-voto-opcao-nova]:visible').first().click();
                const linha = linhas.nth(i);
                await linha.locator('input[name="opcao_numero[]"]').fill(CANDIDATURAS[i].numero);
                await linha.locator('input[name="opcao_rotulo[]"]').fill(CANDIDATURAS[i].nome);
            }
            const sobrando = (await linhas.count()) - CANDIDATURAS.length;
            if (sobrando > 0) anotar(`Ficaram ${sobrando} linha(s) de candidatura além das 5 preenchidas.`);
            await fotografar('pauta-preenchida');
            await caixa.locator('.voto-pauta-salvar button:visible').first().click();
            const salvou = await aviso(page, 'Pauta salva');
            if (!salvou) {
                const erro = (await caixa.locator('[data-voto-erro]').first().innerText().catch(() => '')).trim();
                anotar(`Não vi o aviso "Pauta salva.". Erro na tela: "${erro}".`);
            }
            await page.reload();
            const depois = page.locator(`#pauta-${pautaId}`);
            await expect(depois.locator('input[name=vagas]'), 'As 3 vagas ficaram gravadas').toHaveValue(String(VAGAS));
            await expect(depois.locator('select[name=sigilo_voto]')).toHaveValue('secreto');
            for (const c of CANDIDATURAS) await expect(depois.locator(`input[name="opcao_rotulo[]"][value="${c.nome}"]`), `${c.nome} gravada`).toHaveCount(1);
            anotar(`Regra gravada: critério ${await depois.locator('select[name=criterio]').inputValue().catch(() => '?')}, base ${await depois.locator('select[name=base]').inputValue().catch(() => '?')}, quórum ${await depois.locator('input[name=quorum_primeira]').inputValue().catch(() => '?')}%.`);
            await fotografar('pauta-salva');
        }, { critico: true });

        await passo('5. Conferir e publicar a votação', page, async ({ anotar, fotografar }) => {
            await page.goto(`/voto/assembleias/${id}/publicar`);
            const pendencias = await page.locator('[data-voto-pendencia]').allInnerTexts();
            if (pendencias.length) anotar(`Pendências na conferência: ${pendencias.map((t) => t.replace(/\s+/g, ' ').trim()).join(' / ')}`);
            await fotografar('conferencia-antes-de-publicar');
            await page.getByRole('button', { name: 'Publicar votação' }).click();
            await page.waitForURL(/publicada=1|\/pautas/, { timeout: 20000 });
            anotar(`Aviso "Votação publicada": ${(await aviso(page, 'Votação publicada', 4000)) ? 'apareceu' : 'não vi'}.`);
            await fotografar('publicada');
        }, { critico: true });

        await passo('6. Pegar o link pessoal de cada associado e o endereço do portal', page, async ({ anotar, fotografar }) => {
            await page.goto(`/voto/assembleias/${id}/unidades`);
            const cartoes = page.locator('.voto-unidade');
            const total = await cartoes.count();
            for (let i = 0; i < total; i += 1) {
                const cartao = cartoes.nth(i);
                const busca = (await cartao.getAttribute('data-voto-unidade-busca')) || (await cartao.innerText());
                const url = await cartao.locator('[data-voto-copiar^="http"]').first().getAttribute('data-voto-copiar').catch(() => null);
                const eleitor = ELEITORES.find((e) => busca.includes(e.id) || busca.toLowerCase().includes(e.nome.toLowerCase()));
                if (eleitor && url) {
                    const endereco = new URL(url);
                    if (!links.length && endereco.origin !== new URL(baseURL || 'http://localhost:8080').origin) {
                        atrito(`O link pessoal copiado na lista aponta para ${endereco.origin}, não para o endereço em uso (${baseURL}). No dev o script usa só o caminho.`);
                    }
                    links.push({ eleitor, caminho: endereco.pathname });
                }
            }
            expect(links.length, 'Um link para cada um dos 10 associados').toBe(ELEITORES.length);
            anotar(`${links.length} links pessoais lidos na lista (formato /votar/{token}).`);
            await fotografar('lista-com-links');

            await page.goto(`/voto/assembleias/${id}/divulgacao`).catch(() => {});
            const portal = await page.locator('[data-voto-copiar*="/voto/v/"]').first().getAttribute('data-voto-copiar').catch(() => null);
            if (portal) {
                caminhoDoPortal = new URL(portal).pathname;
                anotar('Endereço do portal lido na tela de divulgação.');
                await fotografar('divulgacao');
            } else {
                anotar('Não achei o endereço do portal na tela de divulgação.');
            }
        }, { critico: true });

        await passo('7. Antes de abrir: o eleitor vê a cédula esperando a mesa e o botão da Sala virtual', page, async ({ anotar, fotografar }) => {
            const contexto = await browser.newContext({ storageState: { cookies: [], origins: [] }, locale: 'pt-BR' });
            const aba = await contexto.newPage();
            await preparar(aba);
            try {
                const resposta = await aba.goto(links[0].caminho);
                expect(resposta && resposta.status(), 'A cédula abre sem login').toBe(200);
                const sala = aba.locator(`a[href="${SALA_VIRTUAL}"]`).first();
                anotar(`Botão da Sala virtual na cédula: ${(await sala.count()) ? `"${(await sala.innerText()).trim()}"` : 'não achei'}.`);
                anotar(`Botão "Votar" antes da abertura: ${(await aba.locator('[data-vc-abrir-cabine]').first().isDisabled().catch(() => true)) ? 'desligado' : 'ligado'}.`);
                await fotografar('cedula-esperando-a-mesa', aba);
                expect(await sala.count(), 'A cédula mostra o link da Sala virtual').toBeGreaterThan(0);
            } finally {
                await contexto.close();
            }
        });

        await passo('8. A mesa abre a votação da pauta (sem prazo)', page, async ({ anotar, fotografar }) => {
            await page.goto(`/voto/assembleias/${id}/pautas`);
            await page.locator(`[data-voto-janela="#janela-abrir-${pautaId}"]:visible`).first().click();
            const janela = page.locator(`#janela-abrir-${pautaId}`);
            await janela.waitFor({ state: 'visible', timeout: 8000 });
            const duracao = janela.locator('select[name=duracao]');
            if (await duracao.count()) await duracao.selectOption('sem');
            await fotografar('janela-abrir-votacao');
            await janela.getByRole('button', { name: 'Abrir votação' }).click();
            anotar(`Aviso "Votação aberta": ${(await aviso(page, 'Votação aberta')) ? 'apareceu' : 'não vi'}.`);
            await page.waitForLoadState('networkidle');
            await expect(page.locator(`#pauta-${pautaId}[data-situacao]`).first()).toBeVisible();
            anotar(`Situação da pauta depois de abrir: ${await page.locator(`#pauta-${pautaId}`).first().getAttribute('data-situacao')}.`);
            await fotografar('pauta-aberta');
        }, { critico: true });

        await passo('9. Dez eleitores, cada um no seu navegador, ao mesmo tempo', page, async ({ anotar, fotografar }) => {
            const resultados = await Promise.all(links.map(async ({ eleitor, caminho }, indice) => {
                const contexto = await browser.newContext({ storageState: { cookies: [], origins: [] }, locale: 'pt-BR', viewport: indice % 2 ? { width: 390, height: 844 } : { width: 1280, height: 800 } });
                const aba = await contexto.newPage();
                await preparar(aba);
                const erros = [];
                aba.on('pageerror', (e) => erros.push(e.message));
                aba.on('response', (r) => { if (r.status() >= 500) erros.push(`HTTP ${r.status()} em ${new URL(r.url()).pathname.replace(/[0-9a-f]{40}/, '{token}')}`); });
                const saida = { eleitor: eleitor.id, plano: eleitor.voto, ok: true, erro: '', fim: '', codigo: '', erros };
                try {
                    await aba.goto(caminho);
                    if (eleitor.voto === null) {
                        // Abre a cédula, olha as candidaturas e sai sem votar.
                        await aba.locator('[data-vc-abrir-candidaturas]:visible').first().click().catch(() => {});
                        await aba.waitForTimeout(500);
                        if (indice === links.length - 1) await print(aba, `eleitor-${eleitor.id}-so-olhou`);
                        return saida;
                    }
                    const { texto, codigo } = await votarNaUrna(aba, eleitor);
                    saida.fim = texto.slice(0, 160);
                    saida.codigo = codigo;
                    if (indice < 2 || eleitor.voto === 'branco' || eleitor.voto === 'nulo') await print(aba, `eleitor-${eleitor.id}-fim-da-urna`);
                    await aba.reload();
                    saida.jaVotou = await aba.locator('[data-vc-votou]').first().isVisible().catch(() => false);
                    if (indice === 0) await print(aba, `eleitor-${eleitor.id}-depois-de-votar`);
                } catch (erro) {
                    saida.ok = false;
                    saida.erro = String(erro.message || erro).split('\n')[0];
                    await print(aba, `FALHA-eleitor-${eleitor.id}`);
                } finally {
                    await contexto.close();
                }
                return saida;
            }));
            diario.dados.eleitores = resultados;
            for (const r of resultados) {
                if (r.codigo) comprovantes.push({ eleitor: r.eleitor, codigo: r.codigo });
                if (r.erros.length) errosDeConsole.push(...r.erros.map((e) => `eleitor ${r.eleitor}: ${e}`));
            }
            const votaram = resultados.filter((r) => r.plano !== null);
            anotar(`${votaram.filter((r) => r.ok).length} de ${votaram.length} votos registrados; ${comprovantes.length} comprovantes recebidos; ${resultados.filter((r) => r.jaVotou).length} cédulas mostraram "Você já votou nesta pauta." ao recarregar.`);
            for (const r of resultados.filter((x) => !x.ok)) anotar(`Eleitor ${r.eleitor} falhou: ${r.erro}`);
            await fotografar('mesa-durante-a-votacao');
            expect(votaram.every((r) => r.ok), 'Os 9 eleitores que votam conseguiram votar').toBe(true);
        }, { critico: true });

        await passo('10. Segundo voto do mesmo eleitor é recusado', page, async ({ anotar, fotografar }) => {
            const contexto = await browser.newContext({ storageState: { cookies: [], origins: [] }, locale: 'pt-BR' });
            const aba = await contexto.newPage();
            await preparar(aba);
            try {
                await aba.goto(links[0].caminho);
                const votar = aba.locator('[data-vc-abrir-cabine]').first();
                const desligado = await votar.isDisabled().catch(() => true);
                anotar(`Para quem já votou, o botão "Votar" fica ${desligado ? 'desligado' : 'LIGADO'} e a pauta mostra: "${(await aba.locator('[data-vc-votou]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim()}".`);
                await fotografar('cedula-de-quem-ja-votou', aba);
                expect(desligado, 'Quem já votou não vota de novo').toBe(true);
            } finally {
                await contexto.close();
            }
        });

        await passo('11. Telão durante a votação e encerramento pela mesa', page, async ({ anotar, fotografar }) => {
            await page.goto(`/voto/assembleias/${id}/telao?pauta=${pautaId}`);
            await page.locator('[data-telao]').first().waitFor({ state: 'visible', timeout: 15000 });
            await page.waitForTimeout(2500);
            const numero = async (s) => (await page.locator(s).first().innerText().catch(() => '?')).replace(/\s+/g, ' ').trim();
            anotar(`Telão com a pauta aberta: votantes ${await numero('[data-telao-votantes]')}, aptos ${await numero('[data-telao-aptos]')}, participação ${await numero('[data-telao-percentual]')}, quórum ${await numero('[data-telao-quorum]')}.`);
            await fotografar('telao-votacao-aberta');
            await page.locator('[data-telao-pedir-encerrar]:visible').first().click();
            await fotografar('telao-pergunta-de-encerramento');
            await page.getByRole('button', { name: 'Confirmar encerramento' }).first().click();
            await page.waitForLoadState('networkidle');
            await page.waitForTimeout(2500);
            await fotografar('telao-encerrada');
            const apuracao = page.getByText('Ir para a apuração').first();
            if (await apuracao.count()) {
                await apuracao.click().catch(() => {});
                await page.waitForTimeout(2500);
            }
            const resultado = (await page.locator('.vAoRes').first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim();
            anotar(`Resultado no telão: "${resultado.slice(0, 400) || 'não achei o bloco do resultado'}".`);
            await fotografar('telao-apuracao');
        }, { critico: true });

        await passo('12. Apuração na gestão: eleitos, brancos, nulos e quem não votou', page, async ({ anotar, fotografar }) => {
            await page.goto(`/voto/assembleias/${id}/pautas`);
            const linha = page.locator(`#pauta-${pautaId}`).first();
            anotar(`Situação da pauta: ${await linha.getAttribute('data-situacao')}.`);
            const decisao = (await linha.locator('.voto-decisao').first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim();
            anotar(`Decisão mostrada na pauta: "${decisao.slice(0, 400) || 'não achei'}".`);
            await fotografar('pauta-encerrada');

            await page.goto('/voto?aba=tra');
            const bloco = page.locator(`#assembleia-${id}`).first();
            const texto = (await bloco.innerText().catch(() => '')).replace(/\s+/g, ' ').trim();
            diario.dados.resultadoNaTela = texto.slice(0, 1200);
            diario.dados.esperado = ESPERADO;
            await bloco.scrollIntoViewIfNeeded().catch(() => {});
            await fotografar('aba-resultados');
            const eleitosEsperados = [...ESPERADO].sort((a, b) => b.votos - a.votos).slice(0, VAGAS);
            anotar(`Esperado pelo roteiro: ${ESPERADO.map((c) => `${c.nome} ${c.votos}`).join(', ')}; 1 branco, 1 nulo, 9 de 10 votaram. Eleitos esperados: ${eleitosEsperados.map((c) => c.nome).join(', ')}.`);
            for (const c of eleitosEsperados) expect.soft(texto + decisao, `${c.nome} aparece no resultado`).toContain(c.nome);
        });

        await passo('13. Conferir um comprovante no portal público', page, async ({ anotar, fotografar }) => {
            expect(comprovantes.length, 'Há comprovante para conferir').toBeGreaterThan(0);
            expect(caminhoDoPortal, 'Há endereço do portal').not.toBe('');
            const contexto = await browser.newContext({ storageState: { cookies: [], origins: [] }, locale: 'pt-BR' });
            const aba = await contexto.newPage();
            await preparar(aba);
            try {
                await aba.goto(caminhoDoPortal);
                await fotografar('portal-entrada', aba);
                const form = aba.locator('[data-vp-comprovante]').first();
                await form.locator('input[name=comprovante]').fill(comprovantes[0].codigo);
                await form.getByRole('button', { name: 'Conferir' }).click();
                await aba.waitForTimeout(2000);
                const ok = (await aba.locator('[data-vp-comprovante-ok]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim();
                const erro = (await aba.locator('[data-vp-comprovante-erro]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim();
                anotar(`Comprovante de ${comprovantes[0].eleitor}: resposta "${ok || erro || 'nenhuma'}".`);
                await fotografar('portal-comprovante-conferido', aba);
                await form.locator('input[name=comprovante]').fill('BJV-0000-0000-0000');
                await form.getByRole('button', { name: 'Conferir' }).click();
                await aba.waitForTimeout(2000);
                anotar(`Comprovante inventado: resposta "${(await aba.locator('[data-vp-comprovante-erro]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim() || 'nenhuma'}".`);
                await fotografar('portal-comprovante-inventado', aba);
                expect(ok, 'O comprovante verdadeiro é reconhecido').not.toBe('');
            } finally {
                await contexto.close();
            }
        });

        await passo('14. Ata em HTML e minutas em DOCX e PDF', page, async ({ anotar, fotografar }) => {
            const ata = await page.goto(`/voto/assembleias/${id}/ata`);
            anotar(`Ata em HTML: HTTP ${ata ? ata.status() : '?'}.`);
            const textoDaAta = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
            anotar(`A ata cita a Sala virtual: ${textoDaAta.includes('meet.google.com') ? 'sim' : 'não'}. Cita os eleitos: ${[...ESPERADO].sort((a, b) => b.votos - a.votos).slice(0, VAGAS).every((c) => textoDaAta.includes(c.nome)) ? 'sim' : 'não'}.`);
            await fotografar('ata-html');

            await page.goto('/voto?aba=ges');
            const cartao = page.locator(`#assembleia-${id}`).first();
            await cartao.scrollIntoViewIfNeeded().catch(() => {});
            const form = cartao.locator('[data-voto-minuta]:visible').first();
            for (const [rotulo, botao, extensao] of [['DOCX', 'Minuta de ata', 'docx'], ['PDF', 'Minuta em PDF', 'pdf']]) {
                try {
                    const espera = page.waitForEvent('download', { timeout: 45000 });
                    // O nome acessível traz o glifo do ícone na frente (" Minuta de ata"): sem exact. A barra fixa do topo cobre o botão
                    // quando ele fica na beira da tela: centraliza antes de clicar.
                    const alvo = form.getByRole('button', { name: botao }).first();
                    await alvo.evaluate((b) => b.scrollIntoView({ block: 'center' }));
                    await alvo.click();
                    const baixado = await espera;
                    const destino = path.join(SAIDA, `minuta-da-ata.${extensao}`);
                    await baixado.saveAs(destino);
                    const cabecalho = fs.readFileSync(destino).subarray(0, 4);
                    const valido = extensao === 'pdf' ? cabecalho.toString('latin1') === '%PDF' : cabecalho[0] === 0x50 && cabecalho[1] === 0x4b;
                    anotar(`Minuta em ${rotulo}: "${baixado.suggestedFilename()}", ${fs.statSync(destino).size} bytes, ${valido ? 'arquivo válido' : 'ARQUIVO COM FORMATO ERRADO'}.`);
                    expect.soft(valido, `A minuta em ${rotulo} é um arquivo ${extensao} de verdade`).toBe(true);
                } catch (erro) {
                    anotar(`Minuta em ${rotulo}: FALHOU (${String(erro.message || erro).split('\n')[0]}).`);
                    expect.soft(false, `Baixar a minuta em ${rotulo}`).toBe(true);
                }
            }
            await fotografar('cartao-com-minutas');

            for (const arquivo of ['resumo.png', 'resumo.pdf']) {
                const r = await page.request.get(`/voto/assembleias/${id}/relatorio/${arquivo}`);
                const corpo = await r.body().catch(() => Buffer.alloc(0));
                if (r.ok()) fs.writeFileSync(path.join(SAIDA, `relatorio-${arquivo}`), corpo);
                anotar(`Relatório consolidado ${arquivo}: HTTP ${r.status()}, ${corpo.length} bytes.`);
            }
        });

        await passo('15. Reiniciar a simulação (deixa pronta para os colaboradores)', page, async ({ anotar, fotografar }) => {
            await page.goto('/voto?aba=ges');
            const cartao = page.locator(`#assembleia-${id}`).first();
            await cartao.scrollIntoViewIfNeeded().catch(() => {});
            const menu = cartao.locator('[data-voto-menu-botao]:visible').first();
            await menu.evaluate((b) => b.scrollIntoView({ block: 'center' }));
            await menu.click();
            await fotografar('menu-mais-opcoes');
            // O menu "Mais opções" é role=menu, com itens role=menuitem.
            await cartao.getByRole('menuitem', { name: 'Reiniciar simulação' }).first().click();
            anotar(`Aviso "Simulação reiniciada": ${(await aviso(page, 'Simulação reiniciada')) ? 'apareceu' : 'não vi'}.`);
            // A página do Voto consulta o servidor de tempos em tempos: 'networkidle' nunca chega.
            await page.waitForLoadState('load');
            await fotografar('depois-de-reiniciar');

            const contexto = await browser.newContext({ storageState: { cookies: [], origins: [] }, locale: 'pt-BR' });
            const aba = await contexto.newPage();
            await preparar(aba);
            try {
                const antiga = await aba.goto(links[0].caminho);
                anotar(`Link pessoal antigo depois de reiniciar: HTTP ${antiga ? antiga.status() : '?'} (o esperado é não valer mais).`);
                await fotografar('link-antigo-depois-de-reiniciar', aba);
            } finally {
                await contexto.close();
            }
            await page.goto(`/voto/assembleias/${id}/unidades`);
            const corpo = await page.locator('body').innerText();
            anotar(`Depois de reiniciar, a lista segue com ${ELEITORES.filter((e) => corpo.includes(e.nome)).length} de 10 associados.`);
            await page.goto(`/voto/assembleias/${id}/pautas`);
            anotar(`Depois de reiniciar, a pauta segue com ${await page.locator(`#pauta-${pautaId} input[name="opcao_rotulo[]"]`).count()} candidaturas e ${await page.locator(`#pauta-${pautaId} input[name=vagas]`).inputValue().catch(() => '?')} vagas.`);
            await fotografar('pautas-depois-de-reiniciar');
        });
    } finally {
        diario.dados.errosDeSistema = [...new Set(errosDeConsole)];
        diario.dados.comprovantes = comprovantes.length;
        gravarRelatorio();
    }

    const falhas = diario.passos.filter((p) => !p.ok);
    expect(falhas.map((p) => `${p.nome}: ${p.erro}`), 'Passos que falharam (detalhe no relatorio.md)').toEqual([]);
});
