/* WhatsApp, cadastro do número na Meta pelo Embedded Signup (PR 1.2; spec whatsapp-api-oficial-1812, B1 e §2.1).
   Marcação em templates/whatsapp/_cadastro_meta.html.twig; o botão F13 é da tela do PR 1.1.
   1. Ao carregar a página (o script é defer): GET whatsapp_conexao_cadastro ({appId, configId, versao}), o SDK da Meta
      (connect.facebook.net) e FB.init sem xfbml. Falha de rede ou do SDK tenta de novo no foco ou no mouseover do
      botão; 503 é o servidor sem configuração e não tenta de novo.
   2. Clique em "Li e aceito. Conectar WhatsApp.": FB.login é chamado no próprio clique (síncrono, senão o navegador
      barra a janela da Meta) e, junto, o aceite vai por POST (data-url-aceite, Accept: application/json) com o
      formulário da tela. Se o SDK ainda não está pronto, só um aviso: nada abre e o aceite não vai.
   3. A janela da Meta avisa por postMessage (origem *.facebook.com, type WA_EMBEDDED_SIGNUP): FINISH traz waba_id e
      phone_number_id; CANCEL e ERROR viram aviso. FB.login devolve o código de uso único.
   4. Com o código e os dois ids, espera o aceite terminar. Aceite recusado: aviso, sem PIN e sem conclusão. Aceite
      gravado: a janela do PIN pede os 6 dígitos; POST whatsapp_conexao_concluir com os quatro campos e o token
      `whatsapp_conexao` no X-CSRF-Token. Deu certo: a página recarrega já conectada.
   O PIN só existe no campo da janela e no corpo desse POST: nunca no console, no armazenamento ou no endereço. Ao fechar
   a janela, o campo é limpo. Textos em whatsapp.conexao.js.* (BJ_T), na tela por textContent. */
(() => {
    'use strict';

    const raiz = document.querySelector('[data-whatsapp-cadastro-meta]');
    const botao = document.querySelector('[data-whatsapp-cadastro]');
    if (!raiz || !botao) {
        return;
    }

    const SDK = 'https://connect.facebook.net/pt_BR/sdk.js';
    const ESPERA_DOS_IDS = 5000;
    const T = (chave, campos) => window.BJ_T.t('whatsapp.conexao.js.' + chave, campos);
    const formulario = botao.form || (botao.closest ? botao.closest('form') : null);
    const elAviso = raiz.querySelector('[data-cm-aviso]');
    const janela = raiz.querySelector('[data-cm-janela]');
    const campoPin = raiz.querySelector('[data-cm-pin]');
    const elErro = raiz.querySelector('[data-cm-erro]');
    const concluir = raiz.querySelector('[data-cm-concluir]');

    let carregando = null; // a promessa do SDK
    let preparando = null; // a promessa da preparação (configuração + SDK + FB.init)
    let pronto = null; // o FB já iniciado
    let config = null; // {appId, configId, versao}
    let erroDaPreparacao = ''; // texto do servidor quando ele recusou a configuração (503)
    let ocupado = false;
    let sessao = null; // {code, waba, numero, aceite, encerrada} da janela da Meta em curso

    const avisar = (texto, erro) => {
        elAviso.textContent = texto || '';
        elAviso.classList.toggle('is-erro', !!erro);
        elAviso.hidden = !texto;
    };

    const liberar = () => {
        ocupado = false;
        botao.disabled = false;
    };

    const parar = (texto) => {
        if (sessao) {
            sessao.encerrada = true;
        }
        avisar(texto, true);
        liberar();
    };

    const lerJson = async (resposta) => {
        try {
            return (await resposta.json()) || {};
        } catch (e) {
            return {};
        }
    };

    const carregarSdk = () => {
        if (window.FB) {
            return Promise.resolve(window.FB);
        }
        if (!carregando) {
            carregando = new Promise((resolver, recusar) => {
                const s = document.createElement('script');
                s.src = SDK;
                s.async = true;
                s.crossOrigin = 'anonymous';
                s.onload = () => (window.FB ? resolver(window.FB) : recusar(new Error('sdk')));
                s.onerror = () => {
                    carregando = null;
                    recusar(new Error('sdk'));
                };
                document.body.appendChild(s);
            });
        }

        return carregando;
    };

    const origemDaMeta = (origem) => {
        try {
            const url = new URL(origem);

            return url.protocol === 'https:' && (url.hostname === 'facebook.com' || url.hostname.endsWith('.facebook.com'));
        } catch (e) {
            return false;
        }
    };

    /* ------------------------------------------------------- janela do PIN ---- */
    const mostrarErro = (texto) => {
        elErro.textContent = texto || '';
        elErro.hidden = !texto;
    };

    const abrirJanela = () => {
        campoPin.value = '';
        mostrarErro('');
        janela.hidden = false;
        campoPin.focus();
    };

    const fecharJanela = () => {
        janela.hidden = true;
        campoPin.value = '';
        mostrarErro('');
    };

    const talvezPedirPin = async () => {
        const desta = sessao;
        if (!desta || desta.encerrada || desta.esperandoAceite || !desta.code || !desta.waba || !desta.numero || !janela.hidden) {
            return;
        }
        // O aceite saiu junto com a janela da Meta: o PIN só é pedido depois que ele foi gravado.
        desta.esperandoAceite = true;
        const aceite = await desta.aceite;
        desta.esperandoAceite = false;
        if (sessao !== desta || desta.encerrada) {
            return;
        }
        if (!aceite.ok) {
            parar(aceite.erro || T('falha'));

            return;
        }
        avisar('');
        abrirJanela();
    };

    const enviarPin = async () => {
        if (!sessao || concluir.disabled) {
            return;
        }
        if (!/^\d{6}$/.test(campoPin.value)) {
            mostrarErro(T('cadastro_pin_invalido'));
            campoPin.focus();

            return;
        }
        concluir.disabled = true;
        mostrarErro(T('cadastro_concluindo'));
        let resposta = null;
        try {
            resposta = await fetch(raiz.dataset.urlConcluir, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': raiz.dataset.token || '' },
                body: JSON.stringify({ code: sessao.code, waba_id: sessao.waba, phone_number_id: sessao.numero, pin: campoPin.value }),
            });
        } catch (e) {
            resposta = null;
        }
        concluir.disabled = false;
        if (resposta && resposta.ok) {
            campoPin.value = '';
            window.location.reload();

            return;
        }
        const dados = resposta ? await lerJson(resposta) : {};
        // O código da Meta é de uso único: fora o PIN recusado (422), recomeça pelo botão.
        if (resposta && resposta.status === 422) {
            campoPin.value = '';
            mostrarErro(dados.erro || T('cadastro_pin_invalido'));
            campoPin.focus();

            return;
        }
        fecharJanela();
        parar(dados.erro || T('falha'));
    };

    concluir.addEventListener('click', enviarPin);
    raiz.querySelector('[data-cm-cancelar]').addEventListener('click', () => {
        fecharJanela();
        parar(T('cadastro_cancelado'));
    });
    // O campo fica dentro do formulário do aceite: Enter não pode enviar o aceite de novo.
    campoPin.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            enviarPin();
        }
        if (e.key === 'Escape') {
            e.preventDefault();
            fecharJanela();
            parar(T('cadastro_cancelado'));
        }
    });

    /* ------------------------------------------------- janela da Meta (SDK) ---- */
    window.addEventListener('message', (e) => {
        if (!sessao || sessao.encerrada || !origemDaMeta(e.origin)) {
            return;
        }
        let dados = e.data;
        if (typeof dados === 'string') {
            try {
                dados = JSON.parse(dados);
            } catch (x) {
                return;
            }
        }
        if (!dados || dados.type !== 'WA_EMBEDDED_SIGNUP') {
            return;
        }
        if (dados.event === 'FINISH') {
            sessao.waba = dados.data && dados.data.waba_id ? String(dados.data.waba_id) : '';
            sessao.numero = dados.data && dados.data.phone_number_id ? String(dados.data.phone_number_id) : '';
            talvezPedirPin();
        } else if (dados.event === 'CANCEL') {
            parar(T('cadastro_cancelado'));
        } else if (dados.event === 'ERROR') {
            parar(T('cadastro_erro_meta'));
        }
    });

    const aoVoltarDaMeta = (resposta) => {
        if (!sessao || sessao.encerrada) {
            return;
        }
        const code = resposta && resposta.authResponse ? resposta.authResponse.code : '';
        if (!code) {
            parar(T('cadastro_cancelado'));

            return;
        }
        sessao.code = String(code);
        talvezPedirPin();
        // O aviso FINISH costuma chegar antes; se não chegar, a pessoa recomeça pelo botão.
        const desta = sessao;
        setTimeout(() => {
            if (sessao === desta && !desta.encerrada && (!desta.waba || !desta.numero)) {
                parar(T('cadastro_sem_numero'));
            }
        }, ESPERA_DOS_IDS);
    };

    /* ------------------------------------------ preparação, antes do clique ---- */
    const preparar = () => {
        if (pronto || preparando || erroDaPreparacao) {
            return preparando;
        }
        preparando = (async () => {
            try {
                const resposta = await fetch(raiz.dataset.urlCadastro, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                const dados = await lerJson(resposta);
                if (!resposta.ok) {
                    // O servidor respondeu (503 sem configuração): o mesmo aviso no clique, sem tentar de novo.
                    erroDaPreparacao = dados.erro || T('falha');

                    return;
                }
                config = dados;
                const FB = await carregarSdk();
                FB.init({ appId: config.appId, autoLogAppEvents: true, xfbml: false, version: config.versao });
                pronto = FB;
            } catch (x) {
                // Rede ou SDK: tenta de novo no próximo foco, mouseover ou clique.
            } finally {
                preparando = null;
            }
        })();

        return preparando;
    };

    preparar();
    botao.addEventListener('focus', preparar);
    botao.addEventListener('mouseover', preparar);

    const enviarAceite = () => fetch(botao.dataset.urlAceite, {
        method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: new FormData(formulario),
    }).then(
        async (r) => (r.ok ? { ok: true } : { ok: false, erro: (await lerJson(r)).erro || '' }),
        () => ({ ok: false, erro: '' }),
    );

    // Síncrono de propósito: FB.login precisa sair dentro do clique, senão o navegador barra a janela da Meta.
    botao.addEventListener('click', (e) => {
        e.preventDefault();
        if (ocupado || botao.disabled) {
            return;
        }
        if (!pronto) {
            avisar(erroDaPreparacao || T('cadastro_carregando'), true);
            preparar();

            return;
        }
        ocupado = true;
        botao.disabled = true;
        sessao = { code: '', waba: '', numero: '', aceite: enviarAceite(), esperandoAceite: false, encerrada: false };
        avisar(T('cadastro_preparando'));
        try {
            // O SDK recusa função async como callback do login.
            pronto.login(function (resposta) { aoVoltarDaMeta(resposta); }, {
                config_id: config.configId,
                response_type: 'code',
                override_default_response_type: true,
                extras: { setup: {}, sessionInfoVersion: '3' },
            });
        } catch (x) {
            parar(T('cadastro_sdk_falhou'));
        }
    });
})();
