/* WhatsApp, aba "Envios" (PR 3.1; desenho 22, linhas 490 a 540, F105 a F115 e F113). Marcação em
   templates/whatsapp/_aba_envios_conteudo.html.twig; o servidor confere tudo de novo.
   - Modelo (F107): trocar pede a prévia ao servidor (F108) e atualiza os KPIs e o "Fora da lista" (F109, F110).
   - Campos das variáveis (fora do desenho, aprovado pelo coordenador): um campo por {{n}} do modelo, a prévia muda a
     cada tecla e Enviar em fila, Enviar teste e Agendar ficam travados enquanto faltar campo. {nome} vira o nome.
   - Enviar em fila (F114): confirm() do desenho (sem "com consentimento", B14) e a campanha nasce no servidor.
   - Fila (F115): o estado vem do servidor; enquanto envia, é consultado no ritmo da fila ("próxima em Ns").
     Pausar, Retomar e Cancelar são pedidos ao servidor. Recusa do servidor (403, 409, 422) para a consulta e aparece
     na nota; só a falha de rede tenta de novo.
   - Agendadas (F112): cada uma na barra da fila do desenho (F115), com "Campanha agendada para ..." e só o Cancelar,
     consultadas a cada minuto: a cancelada ou concluída sai; a que o servidor disparou vira a fila. Agendada não
     esconde nem trava botão nenhum (Enviar teste, Agendar e Enviar em fila só saem com a fila ativa, como no desenho).
   - Enviar teste (F111): o modelo vai ao número do escritório; o resultado aparece na nota, como no desenho.
   - Agendar envio (F112): o prompt() do desenho vira um campo de data e hora na própria caixa; o servidor agenda.
   - Importar (F113): a declaração libera "Escolher a planilha"; a planilha sobe e as contagens voltam na nota.
     A engrenagem (F34) entrega a planilha pelo evento `wa-ev:importar` na raiz, com a declaração já aceita.
   Como no desenho, o resultado das ações aparece na nota da importação (impTxt). Tudo entra por textContent.
   POST com o token `whatsapp_envios` no cabeçalho X-CSRF-Token. */
(() => {
    'use strict';

    const raiz = document.querySelector('[data-wa-envios]');
    if (!raiz) {
        return;
    }

    const $ = (seletor) => raiz.querySelector(seletor);
    const $$ = (seletor) => Array.from(raiz.querySelectorAll(seletor));
    const D = raiz.dataset;
    const TOKEN = D.token || '';
    const RITMO = Math.max(1, parseInt(D.ritmo, 10) || 3);
    const FALHA = 'Não foi possível falar com o servidor agora. Tente de novo.';
    const SEM_ELEGIVEL = 'Nenhum contato elegível neste público. Ajuste o público ou importe contatos.';
    const CANCELADA = 'Campanha cancelada. O que já saiu permanece registrado.';
    const ATIVAS = ['enviando', 'pausada'];
    const CONSULTA_DA_AGENDADA = 60;

    const lerJson = (texto) => {
        try {
            return JSON.parse(texto || 'null');
        } catch (e) {
            return null;
        }
    };

    const estado = {
        andamento: lerJson(D.andamento),
        agendadas: lerJson(D.agendadas) || [],
        relogioDasAgendadas: null,
        elegiveis: parseInt(($('[data-ev-kpi="elegiveis"] .waKpiV') || {}).textContent, 10) || 0,
        limite: D.limite === '' || D.limite === undefined ? null : parseInt(D.limite, 10),
        contato: D.contato || 'Cliente',
        resultado: '',
        relogio: null,
        ocupado: false,
    };

    /* ---------------------------------------------------------- servidor ---- */
    const pedir = async (metodo, url, corpo) => {
        const cabecalhos = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        const opcoes = { method: metodo, credentials: 'same-origin', headers: cabecalhos };
        if (metodo === 'POST') {
            cabecalhos['X-CSRF-Token'] = TOKEN;
            if (corpo instanceof FormData) {
                opcoes.body = corpo;
            } else {
                cabecalhos['Content-Type'] = 'application/json';
                opcoes.body = JSON.stringify(corpo || {});
            }
        }
        try {
            const resposta = await fetch(url, opcoes);
            let dados = {};
            try {
                dados = (await resposta.json()) || {};
            } catch (e) {
                dados = {};
            }

            return { ok: resposta.ok, status: resposta.status, dados, erro: resposta.ok ? '' : (dados.erro || FALHA) };
        } catch (e) {
            return { ok: false, status: 0, dados: {}, erro: FALHA };
        }
    };
    const comId = (modelo, id, acao) => modelo.replace('__ID__', encodeURIComponent(String(id))).replace('__ACAO__', acao || '');

    /* ------------------------------------------------------------ textos ---- */
    const numero = (n) => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    const textoDoLimite = (limite) => (limite === null ? 'Não informado' : (limite === -1 ? 'Ilimitado' : numero(limite)));
    const textoDoAviso = (elegiveis, limite) => {
        if (!elegiveis) {
            return SEM_ELEGIVEL;
        }
        const dentro = limite === null || limite === -1 ? '' : 'dentro do limite de ' + numero(limite) + ' em 24 horas, ';

        return 'Serão ' + elegiveis + ' destinatários únicos, ' + dentro + 'enviados em fila com intervalo. Tudo fica registrado com autor, modelo e horário.';
    };
    const textoDaAgendada = (a) => 'Campanha agendada para ' + dataLocal(a.agendadaPara) + ', com ' + a.total
        + ' destinatário(s). O servidor dispara no horário, respeitando o expediente e o limite de 24 horas.';
    const dataLocal = (valor) => {
        const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(valor || '');

        return m ? m[3] + '/' + m[2] + '/' + m[1] + ' ' + m[4] + ':' + m[5] : valor;
    };

    /* -------------------------------------------------------- nota (impTxt) ---- */
    const nota = $('[data-ev-imp-txt]');
    const decl = $('[data-ev-decl]');
    const pintarNota = (erro) => {
        if (!nota) {
            return;
        }
        nota.textContent = estado.resultado || (decl && decl.checked ? 'Pronto para importar.' : 'Marque a declaração para liberar a importação.');
        nota.classList.toggle('is-erro', !!erro && !!estado.resultado);
    };
    const resultado = (texto, erro) => {
        estado.resultado = texto || '';
        pintarNota(erro);
    };

    /* ---------------------------------------------------- modelo e prévia ---- */
    const seletorDoModelo = $('[data-ev-modelo]');
    const modeloAtual = () => {
        const v = seletorDoModelo ? seletorDoModelo.value : '';

        return v ? parseInt(v, 10) : null;
    };
    const nomeDoModelo = () => {
        if (!seletorDoModelo) {
            return '';
        }
        const opcao = seletorDoModelo.options[seletorDoModelo.selectedIndex];

        return opcao ? opcao.textContent.trim() : '';
    };

    /* ------------------------------------------------ campos das variáveis ---- */
    // O mesmo campo do vistaPreencher de js/whatsapp/modelos.js (PR 2.5b, #1233): label .waL "Campo N ({{N}})" ligado ao
    // input .waIn por id, até 1024 caracteres, "Por exemplo: ..." com o exemplo do modelo. Vira um só quando os dois
    // estiverem no master.
    const camposDaLista = $('[data-ev-campos-l]');
    const opcaoAtual = () => (seletorDoModelo ? seletorDoModelo.options[seletorDoModelo.selectedIndex] : null);
    const campos = () => $$('[data-ev-var]');
    const valores = () => campos().map((c) => c.value.trim());
    const faltaCampo = () => valores().some((v) => v === '');
    const travar = () => {
        const falta = faltaCampo();
        $('[data-ev-enviar]').disabled = !estado.elegiveis || !modeloAtual() || falta;
        $('[data-ev-teste]').disabled = !modeloAtual() || falta;
        $('[data-ev-quando-ok]').disabled = falta;
    };
    // Como o servidor monta a prévia: {nome} vira o nome do primeiro contato e o campo vazio deixa o {{n}} à vista.
    const atualizarCampos = () => {
        const opcao = opcaoAtual();
        if (opcao && campos().length) {
            const v = valores().map((x) => x.split('{nome}').join(estado.contato));
            $('[data-ev-previa]').textContent = (opcao.getAttribute('data-texto') || '')
                .replace(/\{\{(\d+)\}\}/g, (achado, n) => v[parseInt(n, 10) - 1] || achado);
        }
        travar();
    };
    const montarCampos = () => {
        const opcao = opcaoAtual();
        const quantos = opcao ? parseInt(opcao.getAttribute('data-variaveis'), 10) || 0 : 0;
        const exemplos = (opcao && lerJson(opcao.getAttribute('data-exemplos'))) || [];
        camposDaLista.textContent = '';
        for (let i = 1; i <= quantos; i++) {
            const caixa = document.createElement('div');
            caixa.className = 'wa-ev-campo';
            const rotulo = document.createElement('label');
            rotulo.className = 'waL';
            rotulo.textContent = 'Campo ' + i + ' ({{' + i + '}})';
            const campo = document.createElement('input');
            campo.className = 'waIn';
            campo.type = 'text';
            campo.maxLength = 1024;
            campo.id = 'wa-ev-var-' + i;
            campo.setAttribute('data-ev-var', '');
            rotulo.setAttribute('for', campo.id);
            campo.placeholder = exemplos[i - 1] ? 'Por exemplo: ' + exemplos[i - 1] : '';
            campo.addEventListener('input', atualizarCampos);
            caixa.append(rotulo, campo);
            camposDaLista.appendChild(caixa);
        }
        $('[data-ev-campos]').hidden = quantos === 0;
        atualizarCampos();
    };

    const pintarPrevia = (p) => {
        estado.elegiveis = p.elegiveis || 0;
        estado.limite = p.limite === undefined ? estado.limite : p.limite;
        estado.contato = p.contato_da_previa || 'Cliente';
        $('[data-ev-kpi="elegiveis"] .waKpiV').textContent = String(estado.elegiveis);
        $('[data-ev-kpi="fora"] .waKpiV').textContent = String(p.fora || 0);
        $('[data-ev-kpi="limite"] .waKpiV').textContent = textoDoLimite(estado.limite);
        $('[data-ev-previa]').textContent = p.previa || '';
        $('[data-ev-aviso]').textContent = textoDoAviso(estado.elegiveis, estado.limite);
        atualizarCampos();
        const cabecalho = $('[data-ev-imp-h]');
        $$('[data-ev-fora]').forEach((linha) => linha.remove());
        (p.fora_por_motivo || []).forEach((f) => {
            const linha = document.createElement('div');
            linha.className = 'waLin wa-ev-fora';
            linha.setAttribute('data-ev-fora', '');
            const icone = document.createElement('i');
            icone.className = 'bi bi-slash-circle';
            const rotulo = document.createElement('span');
            rotulo.className = 'wa-ev-fora-r';
            rotulo.textContent = f.rotulo;
            const quantos = document.createElement('span');
            quantos.className = 'wa-ev-fora-n';
            quantos.textContent = f.quantos + ' contato(s)';
            linha.append(icone, rotulo, quantos);
            raiz.insertBefore(linha, cabecalho);
        });
    };

    const carregarPrevia = async () => {
        const modelo = modeloAtual();
        const r = await pedir('GET', D.urlPrevia + (modelo ? '?modelo=' + encodeURIComponent(String(modelo)) : ''));
        if (!r.ok) {
            resultado(r.erro, true);

            return;
        }
        pintarPrevia(r.dados);
    };

    if (seletorDoModelo) {
        seletorDoModelo.addEventListener('change', () => {
            const opcao = seletorDoModelo.options[seletorDoModelo.selectedIndex];
            const categoria = opcao ? opcao.getAttribute('data-categoria') : '';
            $('[data-ev-categoria]').textContent = categoria ? 'Categoria ' + categoria + '.' : '';
            montarCampos();

            return carregarPrevia();
        });
    }

    /* --------------------------------------------------------------- fila ---- */
    const ativa = () => !!estado.andamento && ATIVAS.indexOf(estado.andamento.situacao) >= 0;

    const pintarFila = () => {
        const tem = ativa();
        $('[data-ev-fila]').hidden = !tem;
        $$('[data-ev-sem-fila]').forEach((b) => { b.hidden = tem; });
        $('[data-ev-enviar]').hidden = tem;
        if (tem) {
            $('[data-ev-quando]').hidden = true;
        }
        if (!tem) {
            return;
        }
        const a = estado.andamento;
        const pausada = a.situacao === 'pausada';
        $('[data-ev-fila-txt]').textContent = pausada
            ? 'Pausado em ' + a.feitos + ' de ' + a.total
            : 'Enviando ' + Math.min(a.feitos + 1, a.total) + ' de ' + a.total + ' · próxima em ' + RITMO + 's';
        $('[data-ev-barra]').style.width = (a.total ? Math.round(a.feitos / a.total * 100) : 0) + '%';
        $('[data-ev-pausar-ic]').className = 'bi ' + (pausada ? 'bi-play-fill' : 'bi-pause-fill');
        $('[data-ev-pausar-txt]').textContent = pausada ? 'Retomar' : 'Pausar';
    };

    // Consulta o servidor no ritmo da fila enquanto envia. Recusa do servidor (sem acesso, desconectado, envio não
    // encontrado) para e vai para a nota; só a falha de rede tenta de novo.
    const acompanhar = () => {
        clearTimeout(estado.relogio);
        if (!ativa() || estado.andamento.situacao !== 'enviando') {
            return;
        }
        estado.relogio = setTimeout(async () => {
            if (document.hidden) {
                acompanhar();

                return;
            }
            const r = await pedir('GET', comId(D.urlCampanha, estado.andamento.id));
            if (r.ok && r.dados.andamento) {
                receber(r.dados.andamento);
            } else if (r.status === 0) {
                acompanhar();
            } else {
                resultado(r.erro, true);
            }
        }, RITMO * 1000);
    };

    /* ----------------------------------------------------------- agendadas ---- */
    // Uma linha por agendada, com a barra da fila do desenho (sem a barra de progresso) e só o Cancelar vermelho.
    const pintarAgendadas = () => {
        $$('[data-ev-agendada]').forEach((linha) => linha.remove());
        const depois = $('[data-ev-final]');
        estado.agendadas.forEach((g) => {
            const linha = document.createElement('div');
            linha.className = 'waLin wa-ev-fila wa-ev-agendada';
            linha.setAttribute('data-ev-agendada', String(g.id));
            const topo = document.createElement('div');
            topo.className = 'wa-ev-fila-topo';
            const texto = document.createElement('b');
            texto.className = 'wa-ev-fila-txt';
            texto.textContent = textoDaAgendada(g);
            const espaco = document.createElement('span');
            espaco.className = 'wa-ev-fila-esp';
            const cancelar = document.createElement('button');
            cancelar.type = 'button';
            cancelar.className = 'waB2 wa-ev-cancelar';
            cancelar.setAttribute('data-ev-cancelar-agendada', '');
            const icone = document.createElement('i');
            icone.className = 'bi bi-x-circle';
            cancelar.append(icone, 'Cancelar');
            cancelar.addEventListener('click', () => cancelarAgendada(g.id));
            topo.append(texto, espaco, cancelar);
            linha.append(topo);
            raiz.insertBefore(linha, depois);
        });
    };

    // O que o servidor diz de uma agendada: segue agendada, saiu (cancelada ou concluída) ou disparou (vira a fila).
    const receberAgendada = (g) => {
        if (g.situacao === 'agendada') {
            estado.agendadas = estado.agendadas.map((x) => (x.id === g.id ? g : x));
        } else {
            estado.agendadas = estado.agendadas.filter((x) => x.id !== g.id);
            if (ATIVAS.indexOf(g.situacao) >= 0 && !ativa()) {
                receber(g);
            }
        }
        pintarAgendadas();
    };

    const cancelarAgendada = async (id) => {
        if (estado.ocupado) {
            return;
        }
        estado.ocupado = true;
        const r = await pedir('POST', comId(D.urlControlar, id, 'cancelar'), {});
        estado.ocupado = false;
        if (!r.ok) {
            resultado(r.erro, true);

            return;
        }
        resultado(CANCELADA);
        receberAgendada(r.dados.andamento);
    };

    // A cada minuto, cada agendada é conferida no servidor. Recusa do servidor para e vai para a nota; só a falha de
    // rede tenta de novo.
    const acompanharAgendadas = () => {
        clearTimeout(estado.relogioDasAgendadas);
        if (!estado.agendadas.length) {
            return;
        }
        estado.relogioDasAgendadas = setTimeout(async () => {
            if (document.hidden) {
                acompanharAgendadas();

                return;
            }
            for (const g of estado.agendadas.slice()) {
                const r = await pedir('GET', comId(D.urlCampanha, g.id));
                if (r.ok && r.dados.andamento) {
                    receberAgendada(r.dados.andamento);
                } else if (r.status !== 0) {
                    resultado(r.erro, true);

                    return;
                }
            }
            acompanharAgendadas();
        }, CONSULTA_DA_AGENDADA * 1000);
    };

    // O andamento que o servidor devolveu: a barra, ou o texto do fim (concluída ou cancelada).
    const receber = (a) => {
        estado.andamento = a;
        if (a.situacao === 'concluida') {
            resultado((a.modelo || 'Campanha') + ' concluída: ' + a.enviadas + ' mensagens enviadas em fila.');
            carregarPrevia();
        } else if (a.situacao === 'cancelada') {
            resultado(CANCELADA);
            carregarPrevia();
        }
        pintarFila();
        acompanhar();
    };

    const controlar = async (acao) => {
        if (!ativa() || estado.ocupado) {
            return;
        }
        estado.ocupado = true;
        const r = await pedir('POST', comId(D.urlControlar, estado.andamento.id, acao), {});
        estado.ocupado = false;
        if (!r.ok) {
            resultado(r.erro, true);

            return;
        }
        receber(r.dados.andamento);
    };
    $('[data-ev-pausar]').addEventListener('click', () => controlar(estado.andamento && estado.andamento.situacao === 'pausada' ? 'retomar' : 'pausar'));
    $('[data-ev-cancelar]').addEventListener('click', () => controlar('cancelar'));

    /* ------------------------------------------------------ enviar em fila ---- */
    const criar = async (agendadaPara) => {
        const corpo = { modelo: modeloAtual(), valores: valores() };
        if (agendadaPara) {
            corpo.agendadaPara = agendadaPara;
        }
        estado.ocupado = true;
        const r = await pedir('POST', D.urlCriar, corpo);
        estado.ocupado = false;

        return r;
    };

    $('[data-ev-enviar]').addEventListener('click', async () => {
        if (!estado.elegiveis || !modeloAtual() || faltaCampo() || estado.ocupado) {
            return;
        }
        const pergunta = 'Enviar o modelo ' + nomeDoModelo() + ' para ' + estado.elegiveis + ' contato(s)?\n\n'
            + 'Cada mensagem entregue é cobrada pela Meta e conta no limite de destinatários únicos em 24 horas.';
        if (!window.confirm(pergunta)) {
            return;
        }
        const r = await criar(null);
        if (!r.ok) {
            resultado(r.erro, true);

            return;
        }
        resultado('');
        receber(r.dados.andamento);
    });

    /* --------------------------------------------------------- enviar teste ---- */
    $('[data-ev-teste]').addEventListener('click', async () => {
        if (!modeloAtual() || faltaCampo() || estado.ocupado) {
            return;
        }
        estado.ocupado = true;
        const nome = nomeDoModelo();
        const r = await pedir('POST', D.urlTeste, { modelo: modeloAtual(), valores: valores() });
        estado.ocupado = false;
        resultado(r.ok ? 'Teste do modelo ' + nome + ' enviado para o número do escritório.' : r.erro, !r.ok);
    });

    /* ------------------------------------------------------- agendar envio ---- */
    const quando = $('[data-ev-quando]');
    const quandoValor = $('[data-ev-quando-valor]');
    const amanha = () => {
        const d = new Date(Date.now() + 864e5);
        const dois = (n) => String(n).padStart(2, '0');

        return d.getFullYear() + '-' + dois(d.getMonth() + 1) + '-' + dois(d.getDate()) + 'T09:30';
    };
    $('[data-ev-agendar]').addEventListener('click', () => {
        if (!estado.elegiveis || !modeloAtual()) {
            return;
        }
        if (quando.hidden) {
            quandoValor.value = quandoValor.value || amanha();
        }
        quando.hidden = !quando.hidden;
        if (!quando.hidden) {
            quandoValor.focus();
        }
    });
    $('[data-ev-quando-nao]').addEventListener('click', () => { quando.hidden = true; });
    $('[data-ev-quando-ok]').addEventListener('click', async () => {
        const valor = quandoValor.value;
        const data = valor ? new Date(valor) : null;
        if (faltaCampo()) {
            return;
        }
        if (!data || Number.isNaN(data.getTime()) || estado.ocupado) {
            resultado('Escolha uma data e hora válidas para agendar.', true);

            return;
        }
        const r = await criar(data.toISOString());
        if (!r.ok) {
            resultado(r.erro, true);

            return;
        }
        quando.hidden = true;
        resultado('');
        estado.agendadas = estado.agendadas.concat([r.dados.andamento])
            .sort((x, y) => Date.parse(x.agendadaPara) - Date.parse(y.agendadaPara) || x.id - y.id);
        pintarAgendadas();
        acompanharAgendadas();
    });

    /* ------------------------------------------------------------ importar ---- */
    const arquivo = $('[data-ev-arquivo]');
    const escolher = $('[data-ev-escolher]');
    const liberar = () => {
        const sim = !!decl.checked;
        arquivo.disabled = !sim;
        escolher.classList.toggle('is-liberado', sim);
        pintarNota(false);
    };
    decl.addEventListener('change', liberar);
    const importarArquivo = async (f) => {
        if (!f || !decl.checked) {
            return;
        }
        const corpo = new FormData();
        corpo.append('planilha', f);
        corpo.append('declaracao', '1');
        const r = await pedir('POST', D.urlImportar, corpo);
        arquivo.value = '';
        if (!r.ok) {
            resultado(r.erro, true);

            return;
        }
        const x = r.dados.resultado || {};
        resultado((x.importados || 0) + ' importado(s) · ' + (x.jaExistiam || 0) + ' já existiam · ' + (x.totalDeInvalidos || 0) + ' inválido(s).');
        carregarPrevia();
    };
    arquivo.addEventListener('change', () => importarArquivo(arquivo.files && arquivo.files[0]));
    // "Importar contatos" da engrenagem (F34): quem aceitou a declaração no confirm() já escolheu a planilha; como no
    // desenho (impDecl: true, aba 'env', importarArquivo), a declaração fica marcada e o resultado sai na nota.
    raiz.addEventListener('wa-ev:importar', (ev) => {
        decl.checked = true;
        liberar();
        importarArquivo(ev.detail && ev.detail.arquivo);
    });
    $('[data-ev-modelo-planilha]').addEventListener('click', () => {
        window.location.href = D.urlModeloPlanilha;
    });

    liberar();
    montarCampos();
    pintarFila();
    acompanhar();
    pintarAgendadas();
    acompanharAgendadas();
})();
