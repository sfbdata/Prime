/*
 * Verificação em duas etapas nas Configurações (spec docs/specs/duas-etapas.md, desenho bj-config.js `dfUi`/`dfAcao` e
 * bj-2fa.js `ativar`, `pedir`, `mostrarCodigos`). Marcação em templates/menu_usuario/_duas_etapas.html.twig (cartão) e
 * _duas_etapas_janelas.html.twig (janelas).
 *
 * A chave e os códigos nascem no servidor e só passam por aqui: ao fechar a janela, saem da página. Nada vai para o
 * armazenamento do navegador.
 *
 * Forma e-mail (spec entrada-google-apple-codigo-por-email): a ativação começa pela escolha da forma (o Master não a
 * vê: só aplicativo). No e-mail, o servidor manda o código e a janela mostra a espera até poder pedir outro; a
 * confirmação de desativar e de gerar códigos também pede o código do e-mail.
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
    let reenvio = null;     // {livreEm, relogio, botao, finalidade} do código por e-mail da janela aberta
    const ehMaster = cartao.dataset.master === '1';
    const porEmail = () => cartao.dataset.forma === 'email';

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
    const pintarForma = (forma) => {
        cartao.dataset.forma = forma === 'email' ? 'email' : 'aplicativo';
        cartao.querySelector('[data-df-forma-nome]').textContent = cartao.dataset.estado === 'ativa' ? T(cartao.dataset.forma === 'email' ? 'forma_email' : 'forma_aplicativo') : '';
        const sufixo = cartao.querySelector('[data-df-sufixo]');
        if (sufixo) {
            sufixo.textContent = sufixo.getAttribute('data-' + cartao.dataset.forma) || '';
        }
        novos.querySelectorAll('[data-df-forma]').forEach((el) => { el.hidden = el.getAttribute('data-df-forma') !== cartao.dataset.forma; });
    };
    const pintarEstado = ({ ativa, ativadaEm, restantes, forma }) => {
        cartao.querySelector('[data-df-quando]').textContent = ativa ? T('ativada_em', { data: window.BJFormato.data(ativadaEm) }) : '';
        pintarRestantes(restantes);
        pintarCartao(ativa);
        pintarForma(forma || cartao.dataset.forma);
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

            return { ok: resposta.ok, recusado: resposta.status === 422, status: resposta.status, dados, erro: dados.erro || T('falha') };
        } catch (e) {
            return { ok: false, recusado: false, status: 0, dados: {}, erro: T('falha') };
        }
    };
    const ocupar = (sim) => {
        ocupado = sim;
        aberta.querySelectorAll('[type="submit"]').forEach((b) => { b.disabled = sim; });
    };

    /* ---------------------------------------------------------- janelas ---- */
    const mostrarErro = (erro, texto, campo = null) => {
        erro.classList.remove('bj2f__erro--aviso');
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
        reenvio = null;
        // Nada do segredo fica na página depois de fechar.
        ativacao = null;
        textoDosCodigos = '';
        [$('dfConta'), $('dfCodigoManual'), $('dfCodigo'), $('dfEmailCodigo'), $('df2fCodigo'), $('df2fRecuperacao')].forEach((c) => { c.value = ''; });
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
        if (n === 2 || n === 'email') {
            const c = n === 2 ? $('dfCodigo') : $('dfEmailCodigo');
            c.value = '';
            setTimeout(() => c.focus(), 40);
        } else {
            ativar.querySelector('[role="dialog"]').focus();
        }
    };
    /* ------------------------------------------------- código por e-mail --- */
    const pintarReenvio = () => {
        if (!reenvio) {
            return;
        }
        const segundos = Math.ceil((reenvio.livreEm - Date.now()) / 1000);
        reenvio.relogio.textContent = segundos > 0 ? window.BJ_T.t('entrada.js.duas_etapas.reenviar_em', { segundos }) : '';
        reenvio.botao.disabled = segundos > 0 || ocupado;
    };
    // Pede o código ao servidor (o novo anula o anterior). A recusa aparece no `erro` da janela, que continua aberta.
    const enviarCodigo = async (finalidade, relogio, botao, erro) => {
        const minha = vez;
        reenvio = { livreEm: Date.now() + 60000, relogio, botao, finalidade };
        botao.disabled = true;
        const r = await postar(cartao.dataset.urlEmailEnviar, { finalidade });
        if (minha !== vez || !reenvio) {
            return false;
        }
        reenvio.livreEm = Date.now() + (Number(r.dados.reenvioFalta) || 0) * 1000;
        pintarReenvio();
        if (!r.ok) {
            mostrarErro(erro, r.erro);

            return false;
        }
        aberta.querySelectorAll('[data-df-destino], [data-2f-destino]').forEach((b) => { b.textContent = r.dados.destino || ''; });

        return true;
    };
    const reenviar = async (botao, erro, campoDoCodigo) => {
        if (ocupado || !reenvio || botao.disabled) {
            return;
        }
        if (await enviarCodigo(reenvio.finalidade, reenvio.relogio, botao, erro)) {
            campoDoCodigo.value = '';
            mostrarErro(erro, '');
            avisar('');
            erro.textContent = T('reenviado');
            erro.hidden = false;
            erro.classList.add('bj2f__erro--aviso');
        }
        campoDoCodigo.focus();
    };

    /* --------------------------------------------------------- ativação ---- */
    const abrirAtivacao = () => {
        abrir(ativar);
        if (ehMaster) {
            passo(1);
            carregarChave();

            return;
        }
        ativar.querySelectorAll('[name="dfForma"]').forEach((r) => { r.checked = r.value === 'aplicativo'; });
        passo(0);
    };
    const carregarChave = async () => {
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
    ativar.querySelector('[data-df-passo="0"]').addEventListener('submit', (e) => {
        e.preventDefault();
        if (ocupado) {
            return;
        }
        if ([...ativar.querySelectorAll('[name="dfForma"]')].some((r) => r.checked && r.value === 'email')) {
            passo('email');
            enviarCodigo('ativacao', $('dfEmailRelogio'), $('dfEmailReenviar'), $('dfEmailErro'));
            clearInterval(tique);
            tique = setInterval(pintarReenvio, 1000);

            return;
        }
        passo(1);
        carregarChave();
    });
    ativar.querySelector('[data-df-voltar-escolha]').addEventListener('click', () => {
        if (!ocupado) {
            vez++;
            reenvio = null;
            clearInterval(tique);
            passo(0);
        }
    });
    $('dfEmailReenviar').addEventListener('click', () => reenviar($('dfEmailReenviar'), $('dfEmailErro'), $('dfEmailCodigo')));
    ativar.querySelector('[data-df-passo="email"]').addEventListener('submit', async (e) => {
        e.preventDefault();
        if (ocupado) {
            return;
        }
        ocupar(true);
        const r = await postar(cartao.dataset.urlEmailConfirmar, { codigo: $('dfEmailCodigo').value });
        ocupar(false);
        if (!r.ok || !Array.isArray(r.dados.codigosDeRecuperacao)) {
            if (r.recusado) {
                $('dfEmailCodigo').value = '';
            }
            mostrarErro($('dfEmailErro'), r.erro, r.recusado ? $('dfEmailCodigo') : null);
            pintarReenvio();
            $('dfEmailCodigo').focus();

            return;
        }
        concluirAtivacao(r.dados.codigosDeRecuperacao, 'email');
    });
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
        concluirAtivacao(r.dados.codigosDeRecuperacao, 'aplicativo');
    });
    const concluirAtivacao = (codigos, forma) => {
        clearInterval(tique);
        reenvio = null;
        mostrarCodigos(ativar, codigos);
        ativar.querySelectorAll('[data-df-forma]').forEach((el) => { el.hidden = el.getAttribute('data-df-forma') !== forma; });
        passo(3);
        pintarEstado({ ativa: true, ativadaEm: new Date(), restantes: codigos.length, forma });
        avisar(T(forma === 'email' ? 'ativada_email' : 'ativada'));
    };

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
        $('df2fTroca').textContent = window.BJ_T.t(porRecuperacao
            ? (porEmail() ? 'entrada.js.duas_etapas.voltar_ao_codigo_email' : 'entrada.js.duas_etapas.voltar_ao_codigo')
            : 'entrada.js.duas_etapas.usar_recuperacao');
        mostrarErro($('df2fErro'), '');
        $('df2fCodigo').value = '';
        $('df2fRecuperacao').value = '';
        setTimeout(() => campo().focus(), 40);
    };
    const abrirConfirmacao = (qual) => {
        acao = qual;
        porRecuperacao = false;
        const email = porEmail();
        $('dfConfirmarTitulo').textContent = confirmar.dataset[qual + 'Titulo'];
        confirmar.querySelector('.bj2f__sub').textContent = confirmar.dataset[qual + (email ? 'SubEmail' : 'Sub')];
        confirmar.querySelectorAll('[data-2f-forma]').forEach((el) => { el.hidden = el.getAttribute('data-2f-forma') !== (email ? 'email' : 'aplicativo'); });
        abrir(confirmar);
        pintarModo();
        if (email) {
            // Na forma e-mail, abrir a janela já manda o código; o relógio passa a contar a espera do reenvio.
            $('df2fRelogio').textContent = '';
            enviarCodigo('confirmacao', $('df2fRelogio'), $('df2fReenviar'), $('df2fErro'));
            tique = setInterval(pintarReenvio, 1000);

            return;
        }
        pintarRelogio();
        tique = setInterval(pintarRelogio, 1000);
    };
    $('df2fReenviar').addEventListener('click', () => reenviar($('df2fReenviar'), $('df2fErro'), $('df2fCodigo')));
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
            pintarForma('aplicativo');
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
    [$('dfCodigo'), $('dfEmailCodigo'), $('df2fCodigo')].forEach((c) => c.addEventListener('input', () => { c.value = c.value.replace(/\D/g, '').slice(0, 6); }));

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
