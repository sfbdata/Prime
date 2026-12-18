/* WhatsApp, aba "Conexão e conformidade" (PR 1.2; desenho 22, linhas 541 a 569, C01 a C12). Marcação em
   templates/whatsapp/_aba_conexao_conteudo.html.twig.
   - Horário (C07 a C09) e mensagens automáticas (C10 a C12): como no desenho, cada mudança grava na hora, sem botão
     Salvar. A resposta do servidor atualiza o texto do expediente e a linha "Horário de atendimento" da tabela.
   - Prévia (C12): a boas-vindas com as chaves trocadas, ao digitar, com o contato de exemplo do desenho.
   - Foto (C05, A20): lida na Meta na hora (whatsapp_conexao_perfil); sem foto, as iniciais. Enviar/Trocar sobe direto
     à Meta.
   - Nome (C06, A5): o desenho pergunta com prompt(); o pedido vai à Meta e fica "em análise".
   - Desconectar (C03, A15): pede confirmação na janela do desenho antes de enviar; deu certo, a página recarrega.
   POST com o token `whatsapp_conexao` no cabeçalho X-CSRF-Token. Textos em whatsapp.conexao.js.* (BJ_T), lidos na hora
   de usar; tudo vai para a tela por textContent. O servidor confere tudo de novo. */
(() => {
    'use strict';

    const raiz = document.querySelector('[data-wa-conexao]');
    if (!raiz) {
        return;
    }

    const T = (chave, campos) => window.BJ_T.t('whatsapp.conexao.js.' + chave, campos);
    const $ = (seletor) => raiz.querySelector(seletor);
    const TOKEN = raiz.dataset.token || '';
    const EXEMPLO = { nome: 'Marcos Andrade', telefone: '+55 61 99812-3344' };
    const DIAS = { seg_sex: [1, 2, 3, 4, 5], seg_sab: [1, 2, 3, 4, 5, 6], todos: [1, 2, 3, 4, 5, 6, 7] };

    const dias = $('[data-cx-dias]');
    const inicio = $('[data-cx-inicio]');
    const fim = $('[data-cx-fim]');
    const bv = $('[data-cx-auto="boas_vindas"]');
    const aus = $('[data-cx-auto="ausencia"]');
    const janela = $('[data-cx-janela]');

    /* ---------------------------------------------------------- servidor ---- */
    const avisar = (qual, texto, erro) => {
        const el = $('[data-cx-msg="' + qual + '"]');
        if (!el) {
            return;
        }
        el.textContent = texto || '';
        el.classList.toggle('is-erro', !!erro);
        el.hidden = !texto;
    };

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

            return { ok: resposta.ok, dados, erro: dados.erro || T('falha') };
        } catch (e) {
            return { ok: false, dados: {}, erro: T('falha') };
        }
    };

    /* ----------------------------------------------------------- horário ---- */
    const nomeDosDias = () => {
        const opcao = dias.options ? dias.options[dias.selectedIndex] : null;

        return opcao ? opcao.textContent.trim() : dias.value;
    };

    const minutos = (hora) => {
        const p = String(hora || '00:00').split(':');

        return (Number(p[0]) || 0) * 60 + (Number(p[1]) || 0);
    };

    // "Agora" no fuso do escritório (o desenho usava o relógio do navegador): dia da semana 1 a 7 e minutos.
    const agoraNoEscritorio = () => {
        const partes = {};
        try {
            new Intl.DateTimeFormat('en-US', { timeZone: raiz.dataset.fuso || 'America/Sao_Paulo', weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
                .formatToParts(new Date()).forEach((p) => { partes[p.type] = p.value; });
        } catch (e) {
            const d = new Date();

            return { dia: d.getDay() || 7, mn: d.getHours() * 60 + d.getMinutes() };
        }
        const dia = { Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6, Sun: 7 }[partes.weekday] || 1;

        return { dia, mn: (Number(partes.hour) % 24) * 60 + (Number(partes.minute) || 0) };
    };

    const pintarHorario = () => {
        const campos = { dias: nomeDosDias(), inicio: inicio.value, fim: fim.value };
        const agora = agoraNoEscritorio();
        const aberto = (DIAS[dias.value] || DIAS.seg_sex).indexOf(agora.dia) >= 0 && agora.mn >= minutos(inicio.value) && agora.mn < minutos(fim.value);
        $('[data-cx-exp]').textContent = T(aberto ? 'horario_aberto' : 'horario_fechado', campos);
        const linha = $('[data-cx-linha="horario"] [data-cx-valor]');
        if (linha) {
            linha.textContent = T(aus.querySelector('[data-cx-ligada]').checked ? 'linha_horario_com_aviso' : 'linha_horario_sem_aviso', campos);
        }
    };

    // O que vale é o que o servidor gravou: a resposta repõe os campos (assim uma recusa não deixa a tela mentindo).
    const aplicarConfiguracao = (c) => {
        if (!c) {
            return;
        }
        dias.value = c.dias;
        inicio.value = c.inicio;
        fim.value = c.fim;
        bv.querySelector('[data-cx-ligada]').checked = !!c.boasVindasLigada;
        bv.querySelector('[data-cx-texto]').value = c.boasVindasTexto;
        aus.querySelector('[data-cx-ligada]').checked = !!c.ausenciaLigada;
        aus.querySelector('[data-cx-texto]').value = c.ausenciaTexto;
        pintarHorario();
        pintarPrevia();
    };

    let gravado = null; // a última configuração que o servidor confirmou
    const salvar = async (qual, url, corpo) => {
        avisar(qual, T('salvando'));
        const r = await pedir('POST', url, corpo);
        if (r.ok) {
            gravado = r.dados.configuracao || gravado;
            aplicarConfiguracao(gravado);
            avisar(qual, r.dados.mensagem || '');

            return;
        }
        avisar(qual, r.erro, true);
    };

    const salvarHorario = () => salvar('horario', raiz.dataset.urlHorario, { dias: dias.value, inicio: inicio.value, fim: fim.value });
    [dias, inicio, fim].forEach((c) => c.addEventListener('change', salvarHorario));

    /* ------------------------------------------------------ automáticas ---- */
    const salvarAutomaticas = () => salvar('automaticas', raiz.dataset.urlAutomaticas, {
        boasVindasLigada: !!bv.querySelector('[data-cx-ligada]').checked,
        boasVindasTexto: bv.querySelector('[data-cx-texto]').value,
        ausenciaLigada: !!aus.querySelector('[data-cx-ligada]').checked,
        ausenciaTexto: aus.querySelector('[data-cx-texto]').value,
    });
    [bv, aus].forEach((bloco) => {
        bloco.querySelector('[data-cx-ligada]').addEventListener('change', salvarAutomaticas);
        bloco.querySelector('[data-cx-texto]').addEventListener('change', salvarAutomaticas);
    });

    // Troca das chaves (C12): sem diferença de maiúsculas; chave desconhecida fica como está.
    const preencher = (texto) => {
        const lingua = (document.documentElement && document.documentElement.lang) || 'pt-BR';
        const agora = new Date();
        const usuario = raiz.dataset.usuario || '';
        const valores = {
            nome: EXEMPLO.nome,
            primeiro_nome: EXEMPLO.nome.split(/\s+/)[0],
            telefone: EXEMPLO.telefone,
            escritorio: raiz.dataset.escritorio || '',
            advogado: usuario,
            responsavel: usuario,
            pasta: T('previa_sem_pasta'),
            data: agora.toLocaleDateString(lingua),
            hora: agora.toLocaleTimeString(lingua, { hour: '2-digit', minute: '2-digit' }),
            horario: T('previa_horario', { inicio: inicio.value, fim: fim.value }),
        };

        return String(texto || '').replace(/\{\s*([a-zA-Z_]+)\s*\}/g, (todo, chave) => {
            const k = chave.toLowerCase();

            return Object.prototype.hasOwnProperty.call(valores, k) ? valores[k] : todo;
        });
    };
    function pintarPrevia() {
        $('[data-cx-previa]').textContent = preencher(bv.querySelector('[data-cx-texto]').value);
    }
    bv.querySelector('[data-cx-texto]').addEventListener('input', pintarPrevia);
    inicio.addEventListener('input', pintarPrevia);
    fim.addEventListener('input', pintarPrevia);

    /* -------------------------------------------------------------- foto ---- */
    const foto = $('[data-cx-foto]');
    const fotoImg = foto.querySelector('[data-cx-foto-img]');
    const fotoIni = foto.querySelector('[data-cx-foto-ini]');
    const fotoArquivo = foto.querySelector('[data-cx-foto-arquivo]');

    const mostrarFoto = (url) => {
        const tem = typeof url === 'string' && /^https:\/\//.test(url);
        if (tem) {
            fotoImg.src = url;
        }
        fotoImg.hidden = !tem;
        fotoIni.hidden = tem;
        foto.querySelector('[data-cx-foto-txt]').textContent = T(tem ? 'foto_trocar' : 'foto_enviar');
    };

    // A URL da Meta expira: lida a cada abertura, nunca guardada.
    const lerPerfil = async () => {
        const r = await pedir('GET', raiz.dataset.urlPerfil);
        mostrarFoto(r.ok ? r.dados.fotoUrl : null);
    };

    fotoArquivo.addEventListener('change', async () => {
        const arquivo = fotoArquivo.files && fotoArquivo.files[0];
        if (!arquivo) {
            return;
        }
        const corpo = new FormData();
        corpo.append('arquivo', arquivo);
        avisar('foto', T('foto_enviando'));
        const r = await pedir('POST', raiz.dataset.urlFoto, corpo);
        fotoArquivo.value = '';
        if (!r.ok) {
            avisar('foto', r.erro, true);

            return;
        }
        avisar('foto', r.dados.mensagem || '');
        await lerPerfil();
    });

    /* -------------------------------------------------------------- nome ---- */
    const pintarNome = (conexao) => {
        if (!conexao) {
            return;
        }
        $('[data-cx-nome-valor]').textContent = conexao.nomeExibido || T('nao_informado');
        const analise = $('[data-cx-nome-analise]');
        analise.textContent = conexao.nomeEmAnalise ? T('nome_em_analise', { nome: conexao.nomeEmAnalise }) : '';
        analise.hidden = !conexao.nomeEmAnalise;
    };

    $('[data-cx-nome-alterar]').addEventListener('click', async () => {
        const atual = $('[data-cx-nome-valor]').textContent.trim();
        const pedido = window.prompt(T('nome_pergunta'), atual === T('nao_informado') ? '' : atual);
        if (pedido === null || pedido.trim() === '' || pedido.trim() === atual) {
            return;
        }
        avisar('nome', T('salvando'));
        const r = await pedir('POST', raiz.dataset.urlNome, { nome: pedido.trim() });
        if (!r.ok) {
            avisar('nome', r.erro, true);

            return;
        }
        pintarNome(r.dados.conexao);
        avisar('nome', r.dados.mensagem || '');
    });

    /* -------------------------------------------------------- desconectar ---- */
    const botaoDesconectar = $('[data-cx-desconectar]');
    let ocupado = false;

    const fecharJanela = () => {
        if (ocupado || janela.hidden) {
            return;
        }
        janela.hidden = true;
        botaoDesconectar.focus();
    };

    botaoDesconectar.addEventListener('click', () => {
        janela.hidden = false;
        janela.querySelector('[role="dialog"]').focus();
    });
    janela.querySelector('[data-cx-janela-cancelar]').addEventListener('click', fecharJanela);
    // Clique no fundo escuro fecha, como no desenho (mdFechar); dentro da caixa, não.
    janela.addEventListener('click', (e) => {
        if (e.target === janela) {
            fecharJanela();
        }
    });
    janela.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            fecharJanela();
        }
    });
    janela.querySelector('[data-cx-janela-confirmar]').addEventListener('click', async () => {
        if (ocupado) {
            return;
        }
        ocupado = true;
        janela.querySelectorAll('button').forEach((b) => { b.disabled = true; });
        avisar('desconectar', T('desconectando'));
        const r = await pedir('POST', raiz.dataset.urlDesconectar, {});
        ocupado = false;
        janela.querySelectorAll('button').forEach((b) => { b.disabled = false; });
        if (r.ok) {
            window.location.reload();

            return;
        }
        fecharJanela();
        avisar('desconectar', r.erro, true);
    });

    /* ------------------------------------------------------------ início ---- */
    pintarPrevia();
    lerPerfil();
})();
