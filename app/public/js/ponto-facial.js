/**
 * Reconhecimento facial do Ponto (M19.1, PR 3; desenho 16 L129, L131, L270 a L338, L341 a L352 e L245 a L249; spec
 * docs/specs/facial-sem-fornecedor-m19-1.md, seções 2, 5 e 6). Três partes, todas por delegação ou pela ligação que a tela
 * do Ponto faz em `configurar()`:
 *
 * 1. O botão. Com a facial obrigatória, o botão principal ("Bater Ponto com facial: Tipo") começa a facial no toque da
 *    pessoa; com a opcional, é o "Registrar com reconhecimento facial". Só o toque de verdade (`isTrusted`) vira facial: os
 *    toques refeitos pela própria tela ("Tentar novamente", "Registrar assim mesmo") são a batida de sempre.
 * 2. A janela "Cadastro facial" (primeira vez) e a câmera em tela cheia (fase `face` de js/ponto-tela-cheia.js): o
 *    servidor sorteia o lado do giro (POST do desafio), a câmera abre (2.500 ms sem vídeo é "sem câmera"), os passos
 *    correm ("Posicione o rosto...", "Vire o rosto devagar para a esquerda/direita", "Volte a olhar para a câmera") e cada
 *    um espera a pessoa conseguir: o servidor diz a pose de cada quadro, a seta e a borda ficam verdes quando o movimento
 *    está certo e o vídeo se ajusta ao rosto. Sem essa consulta, os passos correm por tempo, com a contagem. Os 12 quadros
 *    JPEG de 320 px (o servidor aceita de 6 a 12) saem do canvas, SEM espelho (o vídeo na tela é espelhado; o quadro,
 *    não). Os quadros vão ao servidor, que confere a prova de vida e cria o cadastro; ele devolve o motivo da recusa
 *    quando for o caso. Quadro nenhum fica guardado aqui depois do envio.
 * 3. O que vem depois, conforme o modo da tela (`data-modo`). `cadastrar` (sem template): cadastro feito, a batida segue
 *    pelo toque de sempre, com o método sistema. O sucesso dela diz "Cadastro facial feito." e "Registrado no sistema",
 *    nunca "Identidade confirmada por facial" (decisão (c) da spec, seção 11): o cadastro não confere o rosto.
 *    `conferir` (com template, PR 4): antes da câmera, a prévia do alerta (`GET /ponto/batida/previa`, decisão (b)): com
 *    alerta, a janela "Antes de registrar" abre primeiro e o "Registrar assim mesmo" segue para a câmera, com a
 *    confirmação. Os quadros e o desafio vão no próprio `POST /ponto/batida` (`facial: {desafio, quadros}`), que confere
 *    o rosto e grava com o método facial; o toque os lê antes de qualquer espera (`consumirConferencia`) e os apaga
 *    depois do envio. A recusa da conferência volta pela tela (`recusaDaBatida`), com os mesmos botões da captura; a
 *    `sem_cadastro` troca o modo para cadastrar. Motor fora do ar: a batida entra pelo sistema e a tela diz isso.
 *    Toda recusa que não é falha
 *    da captura (sem câmera, motor fora do ar, limite de tentativas, facial desligada, cadastro já feito, sem
 *    autorização, sessão ou token vencidos, sem rede) explica e oferece "Registrar pelo sistema". Com a facial desligada
 *    ou o cadastro já feito, a facial sai da tela e o botão principal volta a ser a batida de sempre (a obrigatória não
 *    fica presa).
 *    Depois de 3 falhas seguidas (conta do servidor) aparece também "Registrar sem facial": confere no servidor
 *    (`POST /ponto/facial/nao-conferida`, que nada grava) e bate pelo sistema com `semFacial: {motivo: 'falhas'}`; o
 *    evento "Facial não conferida" entra no COMMIT da batida, ligado a ela. Com a facial obrigatória e o template, o
 *    "Registrar pelo sistema" manda `semFacial` (`sem_camera` ou `recusa`, lido pelo toque em `consumirSemFacial`); a
 *    batida que o servidor recusa por falta da facial (`facialObrigatoria`) oferece a facial de novo (`pedirFacial`).
 *
 * Nas Configurações: "Uso da facial", "Guardar foto..." e "Guardar fotos por" (quem gere) e "Excluir meu cadastro" (a
 * própria pessoa). Excluir pede confirmação (D4, como a remoção de sede e feriado): o botão só abre a janela
 * `#ponto-janela-excluir-facial` (moldura do js/ponto-abas.js) e quem apaga é o "Excluir" dela. O painel chega por
 * innerHTML, então tudo é por delegação.
 *
 * Os textos vêm do catálogo (`BJ_T`: `ponto_cartao.js.facial.*` e `ponto_config.js.facial.*`), nunca fixos aqui; o que vem do
 * servidor entra só por `textContent`. Exposto em `window.PontoFacial`: `configurar`, `ativo`, `principalComFacial`,
 * `atualizarBotoes`, `consumirToque` (a batida que a tela vai fazer em seguida veio da câmera), `consumirConferencia`,
 * `consumirSemFacial`, `recusaDaBatida`, `pedirFacial` e `conferirConfirmandoAlerta`.
 */
(function () {
    'use strict';

    if (window.PontoFacial) {
        return;
    }

    // Os tempos do desenho (3,8 s ao todo, 1,2 s para ler e virar) não davam para a pessoa comum: pedido do Samuel em
    // 03/12/2026. Cada passo tem tempo de leitura, e os quadros só saem depois dele, quando a pessoa já fez o que foi pedido.
    // Contados do começo da captura. Os 12 quadros são divididos entre os passos (o servidor pede de 6 a 12).
    const PASSO_2_EM_MS = 3000;
    const PASSO_3_EM_MS = 8000;
    const FIM_EM_MS = 12000;
    const QUADROS = 12;
    // De frente no começo e no fim: 3 quadros em cada (o servidor pede 2). O resto, até os 6, é do giro (o servidor pede 2).
    const QUADROS_DE_FRENTE = 3;
    // A janela de captura de cada passo: [primeiro quadro, último quadro].
    const JANELA_DA_FRENTE_MS = [1800, 2800];
    const JANELA_DO_GIRO_MS = [5000, 7800];
    const JANELA_DA_VOLTA_MS = [10700, 11700];
    // O Master ajusta quantos quadros a câmera captura (Configurações globais, até os 12): o número vem com o desafio.
    const QUADROS_MINIMOS_DO_MASTER = 10;
    // A captura guiada: um quadro por consulta da pose, e cada passo espera a pessoa. O teto cabe na validade do desafio
    // (120 s) com a volta para a captura por tempo e o envio.
    const GUIA_INTERVALO_MS = 400;
    const GUIA_OCUPADO_MS = 300;
    const GUIA_PRAZO_MS = 75000;
    // Ocupado ou sem rede: a guia insiste por este tempo, desde a última resposta boa, antes de passar à captura por tempo.
    const GUIA_SEM_RESPOSTA_MS = 15000;
    const POSE_PRAZO_MS = 3000;
    // O enquadramento: a altura do rosto na oval e o quanto o vídeo pode aproximar.
    const ROSTO_NA_OVAL = 0.55;
    const APROXIMACAO_MAXIMA = 2.2;
    const LARGURA_DO_QUADRO = 320;
    const QUALIDADE_DO_QUADRO = 0.7;
    // "2500 ms sem vídeo": a câmera já liberada que não entrega imagem (o pedido de permissão não conta).
    const VIDEO_PRAZO_MS = 2500;
    const ENVIO_PRAZO_MS = 25000;
    const GRAVAR_PRAZO_MS = 15000;
    // A prévia do alerta antes da câmera é só uma ajuda: sem resposta em 5 s, a câmera abre (o servidor confere na batida).
    const PREVIA_PRAZO_MS = 5000;

    let cfg = null;
    let dados = null;
    // A pessoa já tem o cadastro (ou recusou): a facial deixa de aparecer na tela, sem recarregar.
    let fora = false;
    let situacao = 'sem_cadastro';
    let emAndamento = false;
    let geracao = 0;
    let fluxo = { stream: null, timers: [] };
    let toqueFacial = false;
    // PR 4: o que a próxima batida leva da facial, lido pelo toque antes de qualquer espera e apagado em seguida.
    let conferencia = null;
    let semFacialPendente = null;
    let confirmarAlertaNaFacial = false;
    // PR 4: o trabalho externo (E12) do toque que pediu a facial (`{tipo, motivo}`), ou null. A volta pela câmera e pelo
    // "Registrar pelo sistema" sai externa de novo; sem isso, a cerca reabriria a janela do trabalho externo sem fim. Sai
    // no próximo toque de verdade da pessoa (`ligarBotoes`) e é renovado a cada toque (`lembrarToque`).
    let externoDaFacial = null;
    // O toque que voltou para a facial já levava o alerta confirmado: o "Tentar novamente" da obrigatória vai direto à
    // câmera com a confirmação, sem a prévia (que mostraria o mesmo alerta de novo).
    let alertaConfirmadoNoToque = false;

    function t(chave, parametros) {
        return BJ_T.t('ponto_cartao.js.facial.' + chave, parametros);
    }

    function tela() {
        return window.PontoTelaCheia || null;
    }

    function dadosDaTela() {
        const no = document.getElementById('ponto-facial-dados');
        if (!no) {
            return null;
        }

        return {
            urlDesafio: no.getAttribute('data-url-desafio') || '',
            urlPose: no.getAttribute('data-url-pose') || '',
            urlCadastrar: no.getAttribute('data-url-cadastrar') || '',
            urlAutorizar: no.getAttribute('data-url-autorizar') || '',
            urlRecusar: no.getAttribute('data-url-recusar') || '',
            urlNaoConferida: no.getAttribute('data-url-nao-conferida') || '',
            urlPrevia: no.getAttribute('data-url-previa') || '',
            modo: no.getAttribute('data-modo') === 'conferir' ? 'conferir' : 'cadastrar',
            obrigatoria: no.getAttribute('data-obrigatoria') === '1',
            situacao: no.getAttribute('data-situacao') || 'sem_cadastro',
        };
    }

    async function postar(url, corpo, prazoMs) {
        const aborto = new AbortController();
        const prazo = setTimeout(function () { aborto.abort(); }, prazoMs || GRAVAR_PRAZO_MS);
        try {
            const resposta = await fetch(url, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                body: corpo === null ? null : JSON.stringify(corpo),
                signal: aborto.signal,
            });
            let json = null;
            try {
                json = await resposta.json();
            } catch (e) {
                json = null;
            }

            return { ok: resposta.ok && json !== null, status: resposta.status, dados: json || {}, rede: false };
        } catch (erro) {
            return { ok: false, status: 0, dados: {}, rede: true };
        } finally {
            clearTimeout(prazo);
        }
    }

    function textoDoErro(resposta) {
        return typeof resposta.dados.erro === 'string' && resposta.dados.erro !== '' ? resposta.dados.erro : BJ_T.t('ponto_cartao.js.comum.sem_resposta');
    }

    // ── O botão ──────────────────────────────────────────────────────────────────────────────────────────

    // A facial aparece na tela: valendo para a pessoa neste carregamento e sem ela já ter cadastro ou recusa agora.
    function ativo() {
        return dados !== null && !fora;
    }

    function principalComFacial() {
        return ativo() && dados.obrigatoria;
    }

    function atualizarBotoes() {
        const botao = document.getElementById('btn-bater-facial');
        if (!botao || cfg === null) {
            return;
        }
        botao.hidden = !ativo() || cfg.concluida();
        botao.disabled = cfg.botao.disabled;
    }

    function consumirToque() {
        const veio = toqueFacial;
        toqueFacial = false;

        return veio;
    }

    function iniciar(origem) {
        if (!ativo() || emAndamento || cfg.botao.disabled) {
            return;
        }
        if (!cfg.tipo()) {
            cfg.avisoSemTipo();

            return;
        }
        confirmarAlertaNaFacial = false;
        if (situacao !== 'autorizado') {
            abrirJanela(origem);

            return;
        }
        // Fora do raio, no modo conferir: a janela do trabalho externo vem ANTES da prévia e da câmera, como no toque de
        // sempre (a cerca da tela). Sem isso, a câmera abria, a cerca descartava os quadros, a batida externa voltava com
        // o alerta e a 422 da obrigatória, e a câmera abria de novo. Com o externo já escolhido (o "Tentar novamente"
        // desta mesma batida), não pergunta de novo. Cancelar a janela não abre a câmera.
        if (dados.modo === 'conferir' && externoDaFacial === null && typeof cfg.externoAntesDaCamera === 'function'
            && cfg.externoAntesDaCamera(continuarComExterno)) {
            return;
        }
        if (dados.modo === 'conferir') {
            previaEDepoisACamera();

            return;
        }
        abrirCamera();
    }

    // O "Registrar" da janela do trabalho externo aberta antes da câmera: o tipo e o motivo ficam com a facial, e a
    // batida segue pela prévia (o alerta, uma vez) e pela câmera (uma vez); ela sai externa, com o rosto e a confirmação.
    function continuarComExterno(externo) {
        if (!ativo() || emAndamento || cfg.botao.disabled || !externo || typeof externo !== 'object') {
            return;
        }
        lembrarToque(externo, false);
        previaEDepoisACamera();
    }

    // PR 4, decisão (b): o alerta da batida (intervalo, interjornada, 7º dia) antes da câmera, para a pessoa não fazer o
    // giro à toa. Só leitura; sem resposta, a câmera abre e o servidor decide na batida.
    async function previaEDepoisACamera() {
        emAndamento = true;
        const minha = ++geracao;
        const previa = await pedirPrevia(cfg.tipo());
        if (minha !== geracao) {
            return;
        }
        emAndamento = false;
        if (previa !== null && typeof previa.alerta === 'string' && previa.alerta !== '' && typeof cfg.alertaAntesDaCamera === 'function'
            && cfg.alertaAntesDaCamera(previa, conferirConfirmandoAlerta)) {
            return;
        }
        abrirCamera();
    }

    async function pedirPrevia(tipo) {
        if (!dados.urlPrevia) {
            return null;
        }
        const aborto = new AbortController();
        const prazo = setTimeout(function () { aborto.abort(); }, PREVIA_PRAZO_MS);
        try {
            const resposta = await fetch(dados.urlPrevia + '?tipo=' + encodeURIComponent(tipo), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: aborto.signal,
            });

            return resposta.ok ? await resposta.json() : null;
        } catch (erro) {
            return null;
        } finally {
            clearTimeout(prazo);
        }
    }

    // "Registrar assim mesmo" do alerta que veio antes da câmera (ou na resposta de uma batida com a facial): a câmera
    // abre de novo e a batida vai com a confirmação.
    function conferirConfirmandoAlerta() {
        if (!ativo() || emAndamento || situacao !== 'autorizado') {
            return;
        }
        confirmarAlertaNaFacial = true;
        abrirCamera();
    }

    function ligarBotoes() {
        // Antes do toque da própria tela (captura): só o toque de verdade da pessoa vira facial.
        cfg.botao.addEventListener('click', function (evento) {
            if (!evento.isTrusted || !principalComFacial()) {
                return;
            }
            evento.stopImmediatePropagation();
            evento.preventDefault();
            externoDaFacial = null;
            alertaConfirmadoNoToque = false;
            iniciar(cfg.botao);
        }, true);
        document.addEventListener('click', function (evento) {
            const facial = evento.target.closest ? evento.target.closest('[data-bater-facial]') : null;
            if (facial) {
                externoDaFacial = null;
                alertaConfirmadoNoToque = false;
                iniciar(facial);
            }
        });
    }

    // PR 4: o trabalho externo do toque que acabou de sair (null no toque comum) e se ele levava o alerta confirmado, lidos
    // pelo toque antes de qualquer espera.
    function lembrarToque(externo, alertaConfirmado) {
        externoDaFacial = externo && typeof externo === 'object' ? { tipo: externo.tipo, motivo: externo.motivo } : null;
        alertaConfirmadoNoToque = alertaConfirmado === true;
    }

    // O toque que a facial pede: externo de novo quando a facial veio de um toque de trabalho externo (E12), com o mesmo
    // tipo e motivo; senão, o botão de sempre.
    function bater() {
        if (externoDaFacial !== null && typeof cfg.baterExterno === 'function') {
            cfg.baterExterno(externoDaFacial);

            return;
        }
        cfg.botao.click();
    }

    // A batida de sempre, sem passar pela câmera.
    function baterNormal() {
        toqueFacial = false;
        bater();
    }

    // A batida pelo sistema com o motivo da facial que ficou de fora (PR 4): o "Registrar sem facial" (`falhas`) sempre;
    // `sem_camera` e `recusa` só com a facial obrigatória e o template (sem eles, a batida de sempre já passa). O alerta
    // já confirmado nesta captura (a prévia ou a resposta da batida) vale também aqui: sem ele, o servidor perguntaria
    // de novo.
    function baterPeloSistema(motivo) {
        if (motivo === 'falhas' || (ativo() && dados.obrigatoria && dados.modo === 'conferir' && situacao === 'autorizado')) {
            semFacialPendente = { motivo: motivo, confirmarAlerta: confirmarAlertaNaFacial };
        }
        baterNormal();
        semFacialPendente = null;
    }

    // ── A janela "Cadastro facial" ───────────────────────────────────────────────────────────────────────

    function janela() {
        return document.getElementById('ponto-janela-facial');
    }

    function abrirJanela(origem) {
        const fundo = window.PontoAbas ? window.PontoAbas.abrirJanela('ponto-janela-facial', origem) : null;
        if (!fundo) {
            baterNormal();

            return;
        }
        const caixa = fundo.querySelector('[data-facial-aceite]');
        if (caixa) {
            caixa.checked = false;
        }
    }

    function ocuparJanela(fundo, ocupada) {
        if (ocupada) {
            fundo.dataset.ocupada = '1';
        } else {
            delete fundo.dataset.ocupada;
        }
        fundo.querySelectorAll('button').forEach(function (botao) {
            botao.disabled = ocupada;
        });
    }

    async function continuar() {
        const fundo = janela();
        const caixa = fundo.querySelector('[data-facial-aceite]');
        if (!caixa.checked) {
            window.PontoAbas.mostrarErro(fundo, t('erro_marcar'));

            return;
        }
        ocuparJanela(fundo, true);
        const resposta = await postar(dados.urlAutorizar, null);
        ocuparJanela(fundo, false);
        if (!resposta.ok) {
            window.PontoAbas.mostrarErro(fundo, textoDoErro(resposta));

            return;
        }
        situacao = 'autorizado';
        window.PontoAbas.fecharJanela();
        abrirCamera();
    }

    async function naoAutorizo() {
        const fundo = janela();
        ocuparJanela(fundo, true);
        const resposta = await postar(dados.urlRecusar, null);
        ocuparJanela(fundo, false);
        if (!resposta.ok) {
            window.PontoAbas.mostrarErro(fundo, textoDoErro(resposta));

            return;
        }
        // Recusou: a facial some para ela e a batida segue pelo sistema, sem penalidade.
        fora = true;
        situacao = 'recusado';
        window.PontoAbas.fecharJanela();
        atualizarBotoes();
        cfg.atualizarRotulo();
        baterNormal();
    }

    // ── A câmera ─────────────────────────────────────────────────────────────────────────────────────────

    function elemento(seletor) {
        return document.querySelector('#ponto-tela-cheia ' + seletor);
    }

    function escrever(seletor, texto) {
        const no = elemento(seletor);
        if (no) {
            no.textContent = String(texto || '');
        }
    }

    function pararCamera() {
        fluxo.timers.forEach(function (prazo) { clearTimeout(prazo); });
        if (fluxo.stream) {
            fluxo.stream.getTracks().forEach(function (faixa) { faixa.stop(); });
        }
        fluxo = { stream: null, timers: [] };
        const video = elemento('[data-tc-face-video]');
        if (video) {
            video.srcObject = null;
        }
    }

    function agendar(fn, emMs) {
        fluxo.timers.push(setTimeout(fn, emMs));
    }

    // A fase `face` como o desenho a abre: passo 1, borda neutra, vídeo e varredura (sem câmera, a oval vazia e o aviso).
    function prepararFase() {
        escrever('[data-tc-face-titulo]', t('passo_posicione'));
        escrever('[data-tc-face-apoio]', t('apoio'));
        elemento('[data-tc-face-oval]').classList.remove('pe-tc-oval--pronta');
        elemento('[data-tc-face-video]').hidden = true;
        elemento('[data-tc-face-varredura]').hidden = true;
        elemento('[data-tc-face-sem]').hidden = true;
        elemento('[data-tc-face-sistema]').hidden = true;
        elemento('[data-tc-face-seta]').hidden = true;
        elemento('[data-tc-face-contagem]').hidden = true;
        enquadrar(elemento('[data-tc-face-video]'), null);
    }

    // Sem câmera (sem `getUserMedia`, permissão negada ou 2.500 ms sem vídeo): explica e oferece a batida normal. Nunca trava.
    function semCamera(motivo) {
        pararCamera();
        elemento('[data-tc-face-video]').hidden = true;
        elemento('[data-tc-face-varredura]').hidden = true;
        elemento('[data-tc-face-sem]').hidden = false;
        elemento('[data-tc-face-seta]').hidden = true;
        elemento('[data-tc-face-contagem]').hidden = true;
        escrever('[data-tc-face-titulo]', t('sem_camera_titulo'));
        escrever('[data-tc-face-apoio]', t(motivo === 'negada' ? 'sem_camera_negada' : 'sem_camera_texto'));
        const sistema = elemento('[data-tc-face-sistema]');
        sistema.hidden = false;
        sistema.focus();
    }

    async function pedirCamera() {
        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
            return { erro: 'indisponivel' };
        }
        try {
            const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: 640 }, audio: false });

            return { stream: stream };
        } catch (erro) {
            const negada = erro && (erro.name === 'NotAllowedError' || erro.name === 'SecurityError' || erro.name === 'PermissionDeniedError');

            return { erro: negada ? 'negada' : 'indisponivel' };
        }
    }

    // Liga o vídeo e espera a primeira imagem, no máximo VIDEO_PRAZO_MS.
    function ligarVideo(video, stream) {
        return new Promise(function (resolver) {
            let pronto = false;
            const terminar = function (valor) {
                if (!pronto) {
                    pronto = true;
                    resolver(valor);
                }
            };
            const prazo = setTimeout(function () { terminar(false); }, VIDEO_PRAZO_MS);
            video.addEventListener('loadeddata', function () {
                clearTimeout(prazo);
                terminar(true);
            }, { once: true });
            video.srcObject = stream;
            const tocando = video.play();
            if (tocando && typeof tocando.catch === 'function') {
                tocando.catch(function () { /* o `autoplay` cuida; sem imagem, vale o prazo */ });
            }
        });
    }

    async function abrirCamera() {
        const telaCheia = tela();
        if (!telaCheia || !telaCheia.camera()) {
            baterNormal();

            return;
        }
        emAndamento = true;
        const minha = ++geracao;
        prepararFase();
        const resultados = await Promise.all([pedirCamera(), postar(dados.urlDesafio, null)]);
        if (minha !== geracao) {
            if (resultados[0].stream) {
                resultados[0].stream.getTracks().forEach(function (faixa) { faixa.stop(); });
            }

            return;
        }
        const camera = resultados[0];
        const desafio = resultados[1];
        if (!camera.stream) {
            semCamera(camera.erro);

            return;
        }
        fluxo.stream = camera.stream;
        if (!desafio.ok || typeof desafio.dados.id !== 'string' || !['esquerda', 'direita'].includes(desafio.dados.lado)) {
            pararCamera();
            // Sem desafio não há captura: toda recusa daqui (desligada, sessão ou token vencidos, sem rede) é do sistema.
            sairSeNaoVale(desafio);
            erroDaCaptura({ titulo: textoDoErro(desafio), detalhe: '', batidaNormal: true });

            return;
        }
        const video = elemento('[data-tc-face-video]');
        video.hidden = false;
        if (!await ligarVideo(video, camera.stream)) {
            if (minha === geracao) {
                semCamera('indisponivel');
            }

            return;
        }
        if (minha === geracao) {
            guiar(minha, video, desafio.dados);
        }
    }

    // Quantos quadros capturar: o do desafio, se está na faixa; senão, os 12 de sempre.
    function quadrosDoDesafio(desafio) {
        const pedido = desafio.quadros;

        return Number.isInteger(pedido) && pedido >= QUADROS_MINIMOS_DO_MASTER && pedido <= QUADROS ? pedido : QUADROS;
    }

    // Os instantes dos quadros: 3 de frente, os do giro e 3 de frente, espalhados por igual na janela de cada passo. Com menos
    // de 12 (ajuste do Master), quem perde quadro é o giro, que ainda fica com 4.
    function instantesDosQuadros(total) {
        const naJanela = function (janela, quantidade) {
            return Array.from({ length: quantidade }, function (_, i) {
                return Math.round(janela[0] + i * (janela[1] - janela[0]) / (quantidade - 1));
            });
        };

        return naJanela(JANELA_DA_FRENTE_MS, QUADROS_DE_FRENTE)
            .concat(naJanela(JANELA_DO_GIRO_MS, total - 2 * QUADROS_DE_FRENTE), naJanela(JANELA_DA_VOLTA_MS, QUADROS_DE_FRENTE));
    }

    // Um passo da câmera: a instrução, a seta do giro sobre o vídeo (que é espelhado: a esquerda da pessoa é a da tela), a
    // contagem dos segundos que faltam e, na troca, o aviso sonoro (quem virou o rosto pode não estar lendo a tela).
    function mostrarPasso(texto, lado, inicioMs, fimMs) {
        agendar(function () {
            escrever('[data-tc-face-titulo]', texto);
            const seta = elemento('[data-tc-face-seta]');
            seta.hidden = lado === '';
            seta.className = 'pe-tc-seta' + (lado === '' ? '' : ' pe-tc-seta--' + lado);
            elemento('[data-tc-face-contagem]').hidden = false;
            if (inicioMs > 0 && window.PontoSons) {
                window.PontoSons.passo();
            }
        }, inicioMs);
        for (let falta = Math.ceil((fimMs - inicioMs) / 1000); falta > 0; falta--) {
            agendar(function () { escrever('[data-tc-face-contagem]', String(falta)); }, Math.max(inicioMs, fimMs - falta * 1000));
        }
    }

    // Os três passos por tempo e os quadros, desenhados no canvas SEM espelhar, em JPEG. Vale quando o servidor não diz a pose.
    function conduzir(minha, video, desafio) {
        elemento('[data-tc-face-varredura]').hidden = false;
        elemento('[data-tc-face-oval]').classList.remove('pe-tc-oval--pronta');
        const quadros = [];
        mostrarPasso(t('passo_posicione'), '', 0, PASSO_2_EM_MS);
        mostrarPasso(t(desafio.lado === 'esquerda' ? 'passo_esquerda' : 'passo_direita'), desafio.lado, PASSO_2_EM_MS, PASSO_3_EM_MS);
        mostrarPasso(t('passo_volte'), '', PASSO_3_EM_MS, FIM_EM_MS);
        const instantes = instantesDosQuadros(quadrosDoDesafio(desafio));
        instantes.forEach(function (emMs) {
            agendar(function () {
                const quadro = capturar(video);
                if (quadro !== '') {
                    quadros.push(quadro);
                }
            }, emMs);
        });
        // A borda verde do desenho: o último quadro já saiu.
        agendar(function () { elemento('[data-tc-face-oval]').classList.add('pe-tc-oval--pronta'); }, instantes[instantes.length - 1]);
        agendar(function () {
            if (minha === geracao) {
                enviar(desafio, quadros);
            }
        }, FIM_EM_MS);
    }

    // Os passos da captura guiada: a pose que o servidor tem de ver e quantos quadros dela.
    function passosDaGuia(desafio) {
        return [
            { texto: t('passo_posicione'), lado: '', pose: 'frente', quantos: QUADROS_DE_FRENTE },
            {
                texto: t(desafio.lado === 'esquerda' ? 'passo_esquerda' : 'passo_direita'),
                lado: desafio.lado,
                pose: 'virado',
                quantos: quadrosDoDesafio(desafio) - 2 * QUADROS_DE_FRENTE,
            },
            { texto: t('passo_volte'), lado: '', pose: 'frente', quantos: QUADROS_DE_FRENTE },
        ];
    }

    // O que dizer para a pose que o servidor viu: o movimento certo, a correção ou a própria instrução do passo.
    function orientacao(pose, passo) {
        if (pose === passo.pose) {
            return t('guia_certo');
        }
        if (pose === 'sem_rosto') {
            return t('guia_sem_rosto');
        }
        if (pose === 'mais_de_um_rosto') {
            return t('guia_mais_de_um');
        }
        if (pose === 'rosto_pequeno') {
            return t('guia_perto');
        }
        if (passo.lado === '') {
            return t('passo_volte');
        }
        if (pose === 'transicao') {
            return t('guia_mais');
        }

        return pose === 'oposto' ? t('guia_outro_lado') : passo.texto;
    }

    // A instrução, a seta do giro e as cores: verde quando o movimento está certo.
    function mostrarGuia(texto, lado, certo) {
        if (elemento('[data-tc-face-titulo]').textContent !== texto) {
            escrever('[data-tc-face-titulo]', texto);
        }
        const seta = elemento('[data-tc-face-seta]');
        seta.hidden = lado === '';
        seta.className = 'pe-tc-seta' + (lado === '' ? '' : ' pe-tc-seta--' + lado) + (certo ? ' pe-tc-seta--certa' : '');
        elemento('[data-tc-face-oval]').classList.toggle('pe-tc-oval--pronta', certo);
    }

    // Aproxima e centraliza o vídeo para o rosto preencher a oval. `rosto` é o centro e o tamanho da caixa em fração da imagem
    // sem espelho; nulo volta ao vídeo inteiro. Só a tela muda: o quadro enviado continua sendo a imagem toda.
    function enquadrar(video, rosto) {
        const largura = video.clientWidth;
        const altura = video.clientHeight;
        if (!rosto || !(rosto.altura > 0) || !largura || !altura || !video.videoWidth || !video.videoHeight) {
            video.style.objectPosition = '';
            ['--pe-tc-x', '--pe-tc-y', '--pe-tc-zoom'].forEach(function (nome) { video.style.removeProperty(nome); });

            return;
        }
        const entre = function (valor, minimo, maximo) { return Math.min(maximo, Math.max(minimo, valor)); };
        // A imagem cobre a oval (`object-fit: cover`): o que sobra de um lado é andado pelo `object-position`.
        const escala = Math.max(largura / video.videoWidth, altura / video.videoHeight);
        const eixo = function (centro, imagem, caixa) {
            const sobra = imagem - caixa;
            const posicao = sobra > 1 ? entre((centro * imagem - caixa / 2) / sobra, 0, 1) : 0.5;

            return { posicao: posicao, desvio: centro * imagem - sobra * posicao - caixa / 2 };
        };
        const x = eixo(rosto.x, video.videoWidth * escala, largura);
        const y = eixo(rosto.y, video.videoHeight * escala, altura);
        const zoom = Math.round(entre(ROSTO_NA_OVAL * altura / (rosto.altura * video.videoHeight * escala), 1, APROXIMACAO_MAXIMA) * 100) / 100;
        const folga = (zoom - 1) / 2;
        video.style.objectPosition = (x.posicao * 100).toFixed(1) + '% ' + (y.posicao * 100).toFixed(1) + '%';
        video.style.setProperty('--pe-tc-x', entre(-zoom * x.desvio, -folga * largura, folga * largura).toFixed(1) + 'px');
        video.style.setProperty('--pe-tc-y', entre(-zoom * y.desvio, -folga * altura, folga * altura).toFixed(1) + 'px');
        video.style.setProperty('--pe-tc-zoom', zoom.toFixed(2));
    }

    function esperar(ms) {
        return new Promise(function (resolver) { setTimeout(resolver, ms); });
    }

    // A captura guiada: cada passo espera a pessoa. Só entram os quadros que o servidor viu na pose certa, na ordem dos passos.
    // Servidor sem a consulta (ou fora do ar): a captura por tempo, do começo. Ocupado (503 sem motivo), sem rede ou
    // uma falha depois de já ter funcionado: insiste um pouco, sem perder os quadros certos.
    async function guiar(minha, video, desafio) {
        if (dados.urlPose === '') {
            conduzir(minha, video, desafio);

            return;
        }
        elemento('[data-tc-face-varredura]').hidden = false;
        const quadros = [];
        const limite = Date.now() + GUIA_PRAZO_MS;
        let funcionou = false;
        let ultimaBoa = Date.now();
        for (const passo of passosDaGuia(desafio)) {
            mostrarGuia(passo.texto, passo.lado, false);
            if (quadros.length > 0 && window.PontoSons) {
                window.PontoSons.passo();
            }
            let faltam = passo.quantos;
            while (faltam > 0) {
                if (Date.now() > limite) {
                    prazoDaGuia();

                    return;
                }
                const proxima = esperar(GUIA_INTERVALO_MS);
                const quadro = capturar(video);
                const resposta = quadro === '' ? null : await postar(dados.urlPose, { desafio: desafio.id, quadro: quadro }, POSE_PRAZO_MS);
                if (minha !== geracao) {
                    return;
                }
                if (resposta !== null && resposta.ok && typeof resposta.dados.pose === 'string') {
                    funcionou = true;
                    ultimaBoa = Date.now();
                    const certo = resposta.dados.pose === passo.pose;
                    if (certo) {
                        quadros.push(quadro);
                        faltam--;
                    }
                    if (passo.lado === '' && resposta.dados.rosto) {
                        enquadrar(video, resposta.dados.rosto);
                    }
                    mostrarGuia(orientacao(resposta.dados.pose, passo), passo.lado, certo);
                } else if (resposta !== null && resposta.dados.motivo === 'desafio') {
                    prazoDaGuia();

                    return;
                } else {
                    const passageira = resposta === null || resposta.rede || (resposta.status === 503 && (funcionou || !resposta.dados.motivo));
                    if (!passageira || Date.now() - ultimaBoa > GUIA_SEM_RESPOSTA_MS) {
                        conduzir(minha, video, desafio);

                        return;
                    }
                    // O sorteio espalha as pessoas que esperam a vez ao mesmo tempo.
                    await esperar(GUIA_OCUPADO_MS * (1 + Math.random()));
                }
                await proxima;
                if (minha !== geracao) {
                    return;
                }
            }
        }
        enviar(desafio, quadros);
    }

    // O tempo da captura guiada acabou: explica e oferece tentar de novo ou a batida pelo sistema. Nunca trava.
    function prazoDaGuia() {
        pararCamera();
        erroDaCaptura({ titulo: t('guia_prazo'), detalhe: t('guia_prazo_detalhe'), batidaNormal: true });
    }

    function capturar(video) {
        if (!video.videoWidth || !video.videoHeight) {
            return '';
        }
        const tela2d = document.createElement('canvas');
        tela2d.width = LARGURA_DO_QUADRO;
        tela2d.height = Math.round(LARGURA_DO_QUADRO * video.videoHeight / video.videoWidth);
        tela2d.getContext('2d').drawImage(video, 0, 0, tela2d.width, tela2d.height);
        const url = tela2d.toDataURL('image/jpeg', QUALIDADE_DO_QUADRO);

        return url.indexOf(',') > 0 ? url.slice(url.indexOf(',') + 1) : '';
    }

    async function enviar(desafio, quadros) {
        pararCamera();
        const telaCheia = tela();
        if (dados.modo === 'conferir') {
            // PR 4: a validação da batida com a facial (com a etapa "Identidade confirmada"); quem confere é a batida.
            telaCheia.validar(Object.assign({ facial: true }, cfg.validacao()));
            conferirNaBatida(desafio, quadros);

            return;
        }
        // A validação da câmera é a mesma tela da batida normal. Esta passagem só cadastra o rosto (decisão (c) da spec):
        // sem a etapa "Identidade confirmada" (desenho L794), e o sucesso diz "Cadastro facial feito.".
        telaCheia.validar(Object.assign({ facial: true, cadastro: t('cadastro_feito') }, cfg.validacao()));
        if (quadros.length < 6) {
            emAndamento = false;
            erroDaCaptura({ titulo: t('erro_imagem'), detalhe: '', batidaNormal: true });

            return;
        }
        const resposta = await postar(dados.urlCadastrar, { desafio: desafio.id, quadros: quadros }, ENVIO_PRAZO_MS);
        emAndamento = false;
        quadros.length = 0;
        if (resposta.ok && resposta.dados.ok === true) {
            cadastroFeito();

            return;
        }
        // Falha da captura (o rosto ou a prova de vida recusados, o desafio vencido): "Tentar novamente", e as falhas
        // seguidas decidem o "Registrar sem facial". Qualquer outra recusa (403, 429, 503, desligada, cadastro já feito,
        // sem autorização, sem rede) oferece o registro pelo sistema.
        const daCaptura = resposta.status === 422 && (resposta.dados.ok === false || resposta.dados.motivo === 'desafio');
        sairSeNaoVale(resposta);
        erroDaCaptura({
            titulo: textoDoErro(resposta),
            detalhe: typeof resposta.dados.detalhe === 'string' ? resposta.dados.detalhe : '',
            batidaNormal: !daCaptura || resposta.dados.batidaNormal === true,
            semFacial: resposta.dados.semFacial === true,
        });
    }

    // A facial desligada no escritório ou o cadastro já feito (em outra aba, por exemplo): a facial sai da tela e o botão
    // principal volta à batida de sempre, para a obrigatória não ficar presa numa facial que o servidor não aceita.
    function sairSeNaoVale(resposta) {
        const motivo = resposta.dados.motivo;
        if (motivo !== 'desligada' && motivo !== 'ja_cadastrado') {
            return;
        }
        fora = true;
        atualizarBotoes();
        cfg.atualizarRotulo();
    }

    // O cadastro entrou: a batida segue pelo toque de sempre (externa de novo, se veio do trabalho externo), que a tela
    // cheia já está validando. Na facial obrigatória, o servidor deixa esta batida passar como "Registro no sistema" (a
    // marca do cadastro recém-feito, decisão (c)) e a facial fica na tela no modo conferir, para as próximas batidas desta
    // página; na opcional, ela sai da tela, como antes.
    function cadastroFeito() {
        situacao = 'autorizado';
        if (dados.obrigatoria) {
            dados.modo = 'conferir';
        } else {
            fora = true;
        }
        atualizarBotoes();
        toqueFacial = true;
        bater();
    }

    // PR 4: os quadros e o desafio vão na própria batida, pelo toque de sempre, que os lê antes de qualquer espera. O que o
    // toque não leu (ele parou antes, com a tela dele) não fica guardado. Com o botão travado (outro envio no meio, o dia
    // completo), o toque nem roda: a validação fecha.
    function conferirNaBatida(desafio, quadros) {
        emAndamento = false;
        const minimo = quadros.length >= 6;
        const quadrosDoEnvio = quadros.slice();
        quadros.length = 0;
        if (!minimo) {
            erroDaCaptura({ titulo: t('erro_imagem'), detalhe: '', batidaNormal: true });

            return;
        }
        if (cfg.botao.disabled) {
            confirmarAlertaNaFacial = false;
            tela().fechar();

            return;
        }
        // A confirmação do alerta fica até o próximo `iniciar`: se a conferência for recusada, o "Registrar sem facial" e o
        // "Registrar pelo sistema" desta captura a levam também.
        conferencia = { facial: { desafio: desafio.id, quadros: quadrosDoEnvio }, confirmarAlerta: confirmarAlertaNaFacial };
        toqueFacial = true;
        bater();
        toqueFacial = false;
        conferencia = null;
    }

    function consumirConferencia() {
        const lida = conferencia;
        conferencia = null;

        return lida;
    }

    // `{motivo, confirmarAlerta}`: o corpo leva só o `motivo` em `semFacial`; a confirmação vai no `confirmarAlerta` dele.
    function consumirSemFacial() {
        const lido = semFacialPendente;
        semFacialPendente = null;

        return lido === null ? null : { motivo: lido.motivo, confirmarAlerta: lido.confirmarAlerta === true };
    }

    // A recusa da conferência na batida (`facial` da resposta 422/429): a mesma tela vermelha da captura. A `sem_cadastro`
    // (o template sumiu) troca o modo para o cadastro; desligada tira a facial da tela.
    function recusaDaBatida(mensagem, facial) {
        if (!ativo() || !tela() || !facial || typeof facial !== 'object') {
            return false;
        }
        if (facial.motivo === 'sem_cadastro') {
            dados.modo = 'cadastrar';
        }
        sairSeNaoVale({ dados: facial });
        erroDaCaptura({
            titulo: String(mensagem || ''),
            detalhe: typeof facial.detalhe === 'string' ? facial.detalhe : '',
            batidaNormal: facial.batidaNormal === true,
            semFacial: facial.semFacial === true,
        });

        return true;
    }

    // A batida sem a facial que o escritório exige (`facialObrigatoria`): a tela vermelha, e o "Tentar novamente" abre a
    // facial. A saída sem câmera continua na própria câmera ("Registrar pelo sistema").
    function pedirFacial(mensagem) {
        if (!ativo() || !tela()) {
            return false;
        }
        tela().erro({ titulo: String(mensagem || ''), detalhe: '', botoes: [], aoTentar: tentarAFacialDeNovo });

        return true;
    }

    // O "Tentar novamente" da obrigatória: com o alerta já confirmado no toque que voltou, a câmera abre direto com a
    // confirmação; senão, o começo de sempre (com a prévia).
    function tentarAFacialDeNovo() {
        if (alertaConfirmadoNoToque && !cfg.botao.disabled && cfg.tipo()) {
            conferirConfirmandoAlerta();

            return;
        }
        iniciar(cfg.botao);
    }

    // O erro na tela vermelha do desenho. "Tentar novamente" refaz a captura; "Registrar sem facial" (depois das falhas
    // seguidas) e "Registrar pelo sistema" (toda recusa que não é falha da captura, e a captura sem imagem) batem pelo
    // sistema.
    function erroDaCaptura(erro) {
        emAndamento = false;
        const botoes = [];
        if (erro.semFacial) {
            botoes.push({ texto: t('registrar_sem_facial'), icone: 'bi-fingerprint', aoClicar: registrarSemFacial });
        } else if (erro.batidaNormal) {
            botoes.push({ texto: t('registrar_pelo_sistema'), icone: 'bi-fingerprint', aoClicar: function () { baterPeloSistema('recusa'); } });
        }
        tela().erro({ titulo: erro.titulo, detalhe: erro.detalhe, botoes: botoes, aoTentar: function () { iniciar(cfg.botao); } });
    }

    // P2: confere no servidor se o "Registrar sem facial" vale (nada grava) e bate pelo sistema com o motivo `falhas`; o
    // evento "Facial não conferida" entra com a batida, ligado a ela. Sem rede na conferência, a batida segue e o servidor
    // confere de novo; a recusa (sem as falhas) volta para a tela com o "Registrar pelo sistema".
    async function registrarSemFacial() {
        const resposta = await postar(dados.urlNaoConferida, null);
        if (!resposta.ok && !resposta.rede) {
            erroDaCaptura({ titulo: textoDoErro(resposta), detalhe: '', batidaNormal: true });

            return;
        }
        baterPeloSistema('falhas');
    }

    function cancelarCamera() {
        geracao++;
        emAndamento = false;
        pararCamera();
        if (tela()) {
            tela().fechar();
        }
    }

    // O "Registrar pelo sistema" da câmera, que só aparece sem câmera.
    function registrarPeloSistema() {
        cancelarCamera();
        baterPeloSistema('sem_camera');
    }

    // ── As Configurações ─────────────────────────────────────────────────────────────────────────────────

    function mostrarErroDaConfiguracao(texto) {
        document.querySelectorAll('[data-config-facial-erro]').forEach(function (linha) {
            linha.textContent = texto;
            linha.hidden = texto === '';
        });
    }

    function corpoDaOpcao(campo) {
        const nome = campo.getAttribute('data-facial-opcao');
        if (nome === 'obrigatoria') {
            return { obrigatoria: campo.value === 'obrigatoria' };
        }
        if (nome === 'foto') {
            return { foto: campo.checked };
        }

        return { fotoMeses: Number(campo.value) };
    }

    function desfazerOpcao(campo) {
        if (campo.type === 'checkbox') {
            campo.checked = campo.getAttribute('data-gravado') === '1';
        } else {
            campo.value = campo.getAttribute('data-gravado') || campo.value;
        }
    }

    function guardarOpcao(campo) {
        campo.setAttribute('data-gravado', campo.type === 'checkbox' ? (campo.checked ? '1' : '0') : campo.value);
    }

    function travarOpcoes(caixa) {
        caixa.querySelectorAll('[data-facial-opcao]').forEach(function (campo) {
            campo.disabled = true;
        });
    }

    async function gravarOpcao(campo) {
        const caixa = campo.closest('[data-config-facial]');
        mostrarErroDaConfiguracao('');
        campo.setAttribute('aria-busy', 'true');
        const resposta = await postar(caixa.getAttribute('data-url'), corpoDaOpcao(campo));
        campo.removeAttribute('aria-busy');
        if (resposta.ok) {
            guardarOpcao(campo);

            return;
        }
        desfazerOpcao(campo);
        mostrarErroDaConfiguracao(resposta.rede ? BJ_T.t('ponto_config.js.facial.erro') : textoDoErro(resposta));
        if (resposta.dados.global === false) {
            travarOpcoes(caixa);
        }
    }

    // D4: o "Excluir meu cadastro" só abre a janela de confirmação; não chama o servidor.
    function pedirExclusao(botao) {
        mostrarErroDaConfiguracao('');
        if (window.PontoAbas) {
            window.PontoAbas.abrirJanela('ponto-janela-excluir-facial', botao);
        }
    }

    // O "Excluir" da janela apaga. Sem a janela aberta (ou com o envio em curso), não faz nada.
    async function confirmarExclusao(botao) {
        const fundo = botao.closest('#ponto-janela-excluir-facial');
        if (!fundo || fundo.hidden || fundo.dataset.ocupada === '1') {
            return;
        }
        window.PontoAbas.mostrarErro(fundo, '');
        ocuparJanela(fundo, true);
        const resposta = await postar(botao.getAttribute('data-url'), null);
        ocuparJanela(fundo, false);
        if (!resposta.ok) {
            window.PontoAbas.mostrarErro(fundo, resposta.rede ? BJ_T.t('ponto_config.js.facial.erro') : textoDoErro(resposta));

            return;
        }
        window.PontoAbas.fecharJanela();
        document.querySelectorAll('[data-facial-situacao]').forEach(function (linha) {
            linha.textContent = BJ_T.t('ponto_config.js.facial.sem_cadastro');
        });
        if (dados !== null) {
            // Sem cadastro, a pergunta volta: a facial reaparece no cartão desta página.
            fora = false;
            situacao = 'sem_cadastro';
            atualizarBotoes();
            if (cfg) {
                cfg.atualizarRotulo();
            }
        }
        if (window.PontoAvisoFlutuante) {
            window.PontoAvisoFlutuante.mostrar(BJ_T.t('ponto_config.js.facial.excluido'), 'ok');
        }
    }

    // ── Os eventos da página ─────────────────────────────────────────────────────────────────────────────

    document.addEventListener('change', function (evento) {
        const campo = evento.target.closest ? evento.target.closest('[data-facial-opcao]') : null;
        if (campo) {
            gravarOpcao(campo);
        }
    });

    document.addEventListener('click', function (evento) {
        const alvo = evento.target.closest ? evento.target : null;
        if (!alvo) {
            return;
        }
        if (alvo.closest('[data-facial-continuar]')) {
            continuar();
        } else if (alvo.closest('[data-facial-recusar]')) {
            naoAutorizo();
        } else if (alvo.closest('[data-tc-face-cancelar]')) {
            cancelarCamera();
        } else if (alvo.closest('[data-tc-face-sistema]')) {
            registrarPeloSistema();
        } else if (alvo.closest('[data-facial-excluir]')) {
            pedirExclusao(alvo.closest('[data-facial-excluir]'));
        } else if (alvo.closest('[data-facial-excluir-confirmar]')) {
            confirmarExclusao(alvo.closest('[data-facial-excluir-confirmar]'));
        }
    });

    // A ligação com a tela do Ponto: o botão, o tipo escolhido, os textos da validação e o rótulo do botão.
    function configurar(opcoes) {
        cfg = opcoes;
        dados = dadosDaTela();
        if (dados === null) {
            return;
        }
        situacao = dados.situacao;
        ligarBotoes();
        atualizarBotoes();
    }

    window.PontoFacial = Object.freeze({
        configurar,
        ativo,
        principalComFacial,
        atualizarBotoes,
        consumirToque,
        consumirConferencia,
        consumirSemFacial,
        recusaDaBatida,
        pedirFacial,
        conferirConfirmandoAlerta,
        lembrarToque,
    });
})();
