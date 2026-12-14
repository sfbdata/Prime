/*
 * Verificação em duas etapas nas Configurações (spec docs/specs/duas-etapas.md, desenho bj-config.js `dfUi`/`dfAcao` e
 * bj-2fa.js `ativar`, `pedir`, `mostrarCodigos`). Marcação em templates/menu_usuario/_duas_etapas.html.twig (cartão) e
 * _duas_etapas_janelas.html.twig (janelas).
 *
 * A chave e os códigos nascem no servidor e só passam por aqui: ao fechar a janela, saem da página. Nada vai para o
 * armazenamento do navegador.
 */
(() => {
    'use strict';

    const cartao = document.querySelector('[data-df-cartao]');
    if (!cartao) {
        return;
    }

    const $ = (id) => document.getElementById(id);
    const T = (chave, campos) => window.BJ_T.t('menu.usuario.configuracoes.duas_etapas.js.' + chave, campos);
    const PASSO = 30;

    const ativar = $('dfAtivar');
    const confirmar = $('dfConfirmar');
    const novos = $('dfNovos');

    let aberta = null;      // a janela aberta
    let ocupado = false;    // esperando o servidor: nada fecha nem envia
    let origem = null;      // quem abriu, para devolver o foco
    let ativacao = null;    // {chave, endereco, nomeDaConta} da ativação em curso
    let vez = 0;            // muda ao abrir e ao fechar: resposta de uma janela que já fechou é ignorada
    let textoDosCodigos = '';

    /* ---------------------------------------------------------- cartão ----- */
    const avisar = (texto) => {
        const msg = cartao.querySelector('[data-df-msg]');
        msg.textContent = texto;
        msg.hidden = texto === '';
    };
    const pintarCartao = (ativa) => {
        cartao.dataset.estado = ativa ? 'ativa' : 'desativada';
        cartao.querySelectorAll('[data-df-mostra]').forEach((el) => { el.hidden = el.getAttribute('data-df-mostra') !== cartao.dataset.estado; });
    };
    const pintarRestantes = (quantos) => {
        const b = cartao.querySelector('[data-df-restam]');
        b.textContent = String(quantos);
        b.classList.toggle('bjcf-df-poucos', quantos <= 2);
    };
    const pintarEstado = ({ ativa, ativadaEm, restantes }) => {
        cartao.querySelector('[data-df-quando]').textContent = ativa ? T('ativada_em', { data: window.BJFormato.data(ativadaEm) }) : '';
        pintarRestantes(restantes);
        pintarCartao(ativa);
    };

    /* --------------------------------------------------------- servidor ---- */
    const postar = async (url, corpo) => {
        const token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
        try {
            const resposta = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': token },
                body: JSON.stringify(corpo),
            });
            const dados = (await resposta.json()) || {};
            // Fora de ordem (mudou em outra aba, ou a resposta anterior se perdeu): o cartão mostra o que vale no servidor.
            if (dados.estado) {
                pintarEstado(dados.estado);
            }

            return { ok: resposta.ok, recusado: resposta.status === 422, dados, erro: dados.erro || T('falha') };
        } catch (e) {
            return { ok: false, recusado: false, dados: {}, erro: T('falha') };
        }
    };
    const ocupar = (sim) => {
        ocupado = sim;
        aberta.querySelectorAll('[type="submit"]').forEach((b) => { b.disabled = sim; });
    };

    /* ---------------------------------------------------------- janelas ---- */
    const mostrarErro = (erro, texto, campo = null) => {
        erro.textContent = texto;
        erro.hidden = texto === '';
        erro.parentElement.querySelectorAll('.bj2f__entrada').forEach((c) => c.removeAttribute('aria-invalid'));
        if (campo) {
            campo.setAttribute('aria-invalid', 'true');
        }
    };
    const abrir = (janela) => {
        aberta = janela;
        vez++;
        janela.hidden = false;
        janela.querySelector('[role="dialog"]').focus();
    };
    const fechar = () => {
        if (!aberta || ocupado) {
            return;
        }
        aberta.hidden = true;
        aberta = null;
        vez++;
        clearInterval(tique);
        // Nada do segredo fica na página depois de fechar.
        ativacao = null;
        textoDosCodigos = '';
        [$('dfConta'), $('dfCodigoManual'), $('dfCodigo'), $('df2fCodigo'), $('df2fRecuperacao')].forEach((c) => { c.value = ''; });
        document.querySelectorAll('[data-df-codigos]').forEach((l) => l.replaceChildren());
        // O botão que abriu pode ter sumido (Ativar vira Desativar): o foco vai para o que ficou no lugar.
        const volta = [origem, ...cartao.querySelectorAll('[data-df]')].find((b) => b && !b.closest('[hidden]'));
        if (volta) {
            volta.focus();
        }
    };
    const mostrarCodigos = (janela, codigos) => {
        janela.querySelector('[data-df-codigos]').replaceChildren(...codigos.map((c) => {
            const linha = document.createElement('span');
            linha.textContent = c;

            return linha;
        }));
        textoDosCodigos = [
            T('arquivo_titulo', { conta: cartao.dataset.email }), T('arquivo_quando', { quando: window.BJFormato.dataHora(new Date()) }),
            '', ...codigos, '', T('arquivo_aviso'),
        ].join('\n');
    };

    /* --------------------------------------------------------- ativação ---- */
    const passo = (n) => {
        ativar.querySelectorAll('[data-df-passo]').forEach((el) => { el.hidden = el.getAttribute('data-df-passo') !== String(n); });
        ativar.querySelectorAll('[data-df-erro]').forEach((erro) => mostrarErro(erro, ''));
        if (n === 2) {
            $('dfCodigo').value = '';
            setTimeout(() => $('dfCodigo').focus(), 40);
        } else {
            ativar.querySelector('[role="dialog"]').focus();
        }
    };
    const abrirAtivacao = async () => {
        abrir(ativar);
        passo(1);
        const minha = vez;
        const continuar = ativar.querySelector('[data-df-passo="1"] [type="submit"]');
        continuar.disabled = true;
        const r = await postar(cartao.dataset.urlAtivacao, {});
        if (minha !== vez) {
            return;
        }
        if (!r.ok || !r.dados.chave) {
            mostrarErro(ativar.querySelector('[data-df-passo="1"] [data-df-erro]'), r.erro);

            return;
        }
        ativacao = r.dados;
        $('dfConta').value = ativacao.nomeDaConta;
        // Na tela, em blocos de quatro, como no desenho; a cópia leva a chave corrida.
        $('dfCodigoManual').value = ativacao.chave.replace(/(.{4})(?=.)/g, '$1 ');
        continuar.disabled = false;
        continuar.focus();
    };
    ativar.querySelector('[data-df-passo="1"]').addEventListener('submit', (e) => {
        e.preventDefault();
        if (ativacao) {
            passo(2);
        }
    });
    ativar.querySelector('[data-df-voltar]').addEventListener('click', () => { if (!ocupado) { passo(1); } });
    ativar.querySelector('[data-df-passo="2"]').addEventListener('submit', async (e) => {
        e.preventDefault();
        if (ocupado) {
            return;
        }
        ocupar(true);
        const r = await postar(cartao.dataset.urlConfirmar, { codigo: $('dfCodigo').value });
        ocupar(false);
        if (!r.ok || !Array.isArray(r.dados.codigosDeRecuperacao)) {
            if (r.recusado) {
                $('dfCodigo').value = '';
            }
            mostrarErro($('dfCodigoErro'), r.erro, r.recusado ? $('dfCodigo') : null);
            $('dfCodigo').focus();

            return;
        }
        mostrarCodigos(ativar, r.dados.codigosDeRecuperacao);
        passo(3);
        pintarEstado({ ativa: true, ativadaEm: new Date(), restantes: r.dados.codigosDeRecuperacao.length });
        avisar(T('ativada'));
    });

    /* ------------------------------- o código que confirma a mudança ------ */
    let porRecuperacao = false;
    let acao = '';
    let tique = null;
    const campo = () => (porRecuperacao ? $('df2fRecuperacao') : $('df2fCodigo'));
    const pintarRelogio = () => {
        const segundos = PASSO - (Math.floor(Date.now() / 1000) % PASSO);
        $('df2fRelogio').textContent = segundos === 1
            ? window.BJ_T.t('entrada.js.duas_etapas.troca_em_um')
            : window.BJ_T.t('entrada.js.duas_etapas.troca_em', { segundos });
    };
    const pintarModo = () => {
        confirmar.querySelectorAll('[data-2f-modo]').forEach((el) => { el.hidden = el.getAttribute('data-2f-modo') !== (porRecuperacao ? 'recuperacao' : 'codigo'); });
        $('df2fTroca').textContent = window.BJ_T.t(porRecuperacao ? 'entrada.js.duas_etapas.voltar_ao_codigo' : 'entrada.js.duas_etapas.usar_recuperacao');
        mostrarErro($('df2fErro'), '');
        $('df2fCodigo').value = '';
        $('df2fRecuperacao').value = '';
        setTimeout(() => campo().focus(), 40);
    };
    const abrirConfirmacao = (qual) => {
        acao = qual;
        porRecuperacao = false;
        $('dfConfirmarTitulo').textContent = confirmar.dataset[qual + 'Titulo'];
        confirmar.querySelector('.bj2f__sub').textContent = confirmar.dataset[qual + 'Sub'];
        abrir(confirmar);
        pintarModo();
        pintarRelogio();
        tique = setInterval(pintarRelogio, 1000);
    };
    $('df2fTroca').addEventListener('click', () => {
        // Trocar no meio da conferência apagaria o campo e a recusa apareceria no modo errado.
        if (ocupado) {
            return;
        }
        porRecuperacao = !porRecuperacao;
        pintarModo();
    });
    confirmar.querySelector('form').addEventListener('submit', async (e) => {
        e.preventDefault();
        if (ocupado) {
            return;
        }
        ocupar(true);
        const r = await postar(
            acao === 'desativar' ? cartao.dataset.urlDesativar : cartao.dataset.urlCodigos,
            porRecuperacao ? { recuperacao: campo().value } : { codigo: campo().value },
        );
        ocupar(false);
        if (!r.ok || !r.dados.ok) {
            if (r.recusado) {
                campo().value = '';
            }
            mostrarErro($('df2fErro'), r.erro, r.recusado ? campo() : null);
            campo().focus();

            return;
        }
        if (acao === 'desativar') {
            pintarCartao(false);
            fechar();
            avisar(T('desativada'));

            return;
        }
        fechar();
        pintarRestantes(r.dados.codigosDeRecuperacao.length);
        abrir(novos);
        mostrarCodigos(novos, r.dados.codigosDeRecuperacao);
        avisar(T('novos'));
    });
    [$('dfCodigo'), $('df2fCodigo')].forEach((c) => c.addEventListener('input', () => { c.value = c.value.replace(/\D/g, '').slice(0, 6); }));

    /* --------------------------------------------------- copiar e baixar --- */
    // Sem a área de transferência (HTTP fora do localhost, ou permissão negada): copia por um campo temporário.
    const copiarPorCampo = (texto) => {
        const campoTemporario = document.createElement('textarea');
        campoTemporario.value = texto;
        campoTemporario.setAttribute('readonly', '');
        campoTemporario.style.position = 'fixed';
        campoTemporario.style.opacity = '0';
        document.body.appendChild(campoTemporario);
        campoTemporario.select();
        let copiou = false;
        try { copiou = document.execCommand('copy'); } catch (e) { copiou = false; }
        campoTemporario.remove();

        return copiou;
    };
    const copiarTexto = async (texto) => {
        try {
            await navigator.clipboard.writeText(texto);

            return true;
        } catch (e) {
            return copiarPorCampo(texto);
        }
    };
    const copiar = async (botao) => {
        const qual = botao.getAttribute('data-df-copiar');
        const texto = qual === 'codigos' ? textoDosCodigos : (ativacao || {})[qual];
        if (!texto || botao.dataset.copiado) {
            return;
        }
        const copiou = await copiarTexto(texto);
        botao.focus();
        if (!copiou || botao.dataset.copiado) {
            return;
        }
        const antes = [...botao.childNodes];
        const marca = document.createElement('i');
        marca.className = 'bi bi-check2';
        botao.dataset.copiado = '1';
        botao.replaceChildren(marca, T(qual === 'codigos' ? 'copiados' : 'copiado'));
        setTimeout(() => { botao.replaceChildren(...antes); delete botao.dataset.copiado; }, 1600);
    };
    const baixar = () => {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([textoDosCodigos], { type: 'text/plain;charset=utf-8' }));
        link.download = 'codigos-de-recuperacao-bluejus.txt';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 2000);
    };

    /* ----------------------------------------------------------- cliques --- */
    cartao.querySelectorAll('[data-df]').forEach((b) => b.addEventListener('click', () => {
        origem = b;
        avisar('');
        if (b.dataset.df === 'ativar') {
            abrirAtivacao();
        } else {
            abrirConfirmacao(b.dataset.df);
        }
    }));
    [ativar, confirmar, novos].forEach((janela) => {
        janela.addEventListener('mousedown', (e) => { if (e.target === janela) { fechar(); } });
        janela.querySelectorAll('[data-df-fechar]').forEach((b) => b.addEventListener('click', fechar));
        janela.querySelectorAll('[data-df-copiar]').forEach((b) => b.addEventListener('click', () => copiar(b)));
        janela.querySelectorAll('[data-df-baixar]').forEach((b) => b.addEventListener('click', baixar));
    });
    // Na captura: o Esc é da janela de cima, não do modal Configurações, que também o escuta.
    document.addEventListener('keydown', (e) => {
        if (!aberta) {
            return;
        }
        if (e.key === 'Escape') {
            e.preventDefault();
            e.stopImmediatePropagation();
            // Como no desenho: os códigos novos não somem com uma tecla; saem pelo Concluir, pelo X ou clicando fora.
            if (aberta !== novos) {
                fechar();
            }

            return;
        }
        if (e.key !== 'Tab') {
            return;
        }
        const alvos = [...aberta.querySelectorAll('button, input')].filter((el) => !el.disabled && el.offsetParent !== null);
        const ponta = e.shiftKey ? alvos[0] : alvos[alvos.length - 1];
        const fora = !aberta.contains(document.activeElement) || document.activeElement.getAttribute('role') === 'dialog';
        if (document.activeElement === ponta || (fora && e.shiftKey) || !aberta.contains(document.activeElement)) {
            e.preventDefault();
            alvos[e.shiftKey ? alvos.length - 1 : 0].focus();
        }
    }, true);
})();
