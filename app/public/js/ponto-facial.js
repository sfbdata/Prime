/**
 * Reconhecimento facial do Ponto (M19.1, PR 3; desenho 16 L129, L131, L270 a L338, L341 a L352 e L245 a L249; spec
 * docs/specs/facial-sem-fornecedor-m19-1.md, seções 2, 5 e 6). Três partes, todas por delegação ou pela ligação que a tela
 * do Ponto faz em `configurar()`:
 *
 * 1. O botão. Com a facial obrigatória, o botão principal ("Bater Ponto com facial: Tipo") começa a facial no toque da
 *    pessoa; com a opcional, é o "Registrar com reconhecimento facial". Só o toque de verdade (`isTrusted`) vira facial: os
 *    toques refeitos pela própria tela ("Tentar novamente", "Registrar assim mesmo") são a batida de sempre.
 * 2. A janela "Cadastro facial" (primeira vez) e a câmera em tela cheia (fase `face` de js/ponto-tela-cheia.js): o
 *    servidor sorteia o lado do giro (POST do desafio), a câmera abre (2.500 ms sem vídeo é "sem câmera"), os passos do
 *    desenho correm ("Posicione o rosto...", "Vire o rosto para a esquerda/direita", "Mantenha a posição") e 12 quadros
 *    JPEG de 320 px (o servidor aceita de 6 a 12) saem do canvas, SEM espelho (o vídeo na tela é espelhado; o quadro,
 *    não). Os quadros vão ao servidor, que confere a prova de vida e cria o cadastro; ele devolve o motivo da recusa
 *    quando for o caso. Quadro nenhum fica guardado aqui depois do envio.
 * 3. O que vem depois: cadastro feito, a batida segue pelo toque de sempre (método sistema neste PR; o PR 4 passa a
 *    conferir o rosto). O sucesso dela diz "Cadastro facial feito." e "Registrado no sistema", nunca "Identidade
 *    confirmada por facial" (decisão (c) da spec, seção 11): o cadastro não confere o rosto. Toda recusa que não é falha
 *    da captura (sem câmera, motor fora do ar, limite de tentativas, facial desligada, cadastro já feito, sem
 *    autorização, sessão ou token vencidos, sem rede) explica e oferece "Registrar pelo sistema". Com a facial desligada
 *    ou o cadastro já feito, a facial sai da tela e o botão principal volta a ser a batida de sempre (a obrigatória não
 *    fica presa).
 *    Depois de 3 falhas seguidas (conta do servidor) aparece também "Registrar sem facial", que deixa o evento "Facial
 *    não conferida" na trilha e bate pelo sistema.
 *
 * Nas Configurações: "Uso da facial", "Guardar foto..." e "Guardar fotos por" (quem gere) e "Excluir meu cadastro" (a
 * própria pessoa). Excluir pede confirmação (D4, como a remoção de sede e feriado): o botão só abre a janela
 * `#ponto-janela-excluir-facial` (moldura do js/ponto-abas.js) e quem apaga é o "Excluir" dela. O painel chega por
 * innerHTML, então tudo é por delegação.
 *
 * Os textos vêm do catálogo (`BJ_T`: `ponto_cartao.js.facial.*` e `ponto_config.js.facial.*`), nunca fixos aqui; o que vem do
 * servidor entra só por `textContent`. Exposto em `window.PontoFacial`: `configurar`, `ativo`, `principalComFacial`,
 * `atualizarBotoes` e `consumirToque` (a batida que a tela vai fazer em seguida veio da câmera).
 */
(function () {
    'use strict';

    if (window.PontoFacial) {
        return;
    }

    // Os tempos dos passos são os do desenho (L532 a L534), contados do começo da captura: o segundo passo em 1.200 ms, o
    // terceiro em 2.400, a borda verde em 3.400 e o fim em 3.820. Doze quadros, um a cada 300 ms (o servidor pede de 6 a 12).
    const PASSO_2_EM_MS = 1200;
    const PASSO_3_EM_MS = 2400;
    const BORDA_EM_MS = 3400;
    const FIM_EM_MS = 3820;
    const QUADROS = 12;
    const INTERVALO_DOS_QUADROS_MS = 300;
    const LARGURA_DO_QUADRO = 320;
    const QUALIDADE_DO_QUADRO = 0.7;
    // "2500 ms sem vídeo": a câmera já liberada que não entrega imagem (o pedido de permissão não conta).
    const VIDEO_PRAZO_MS = 2500;
    const ENVIO_PRAZO_MS = 25000;
    const GRAVAR_PRAZO_MS = 15000;

    let cfg = null;
    let dados = null;
    // A pessoa já tem o cadastro (ou recusou): a facial deixa de aparecer na tela, sem recarregar.
    let fora = false;
    let situacao = 'sem_cadastro';
    let emAndamento = false;
    let geracao = 0;
    let fluxo = { stream: null, timers: [] };
    let toqueFacial = false;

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
            urlCadastrar: no.getAttribute('data-url-cadastrar') || '',
            urlAutorizar: no.getAttribute('data-url-autorizar') || '',
            urlRecusar: no.getAttribute('data-url-recusar') || '',
            urlNaoConferida: no.getAttribute('data-url-nao-conferida') || '',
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
        if (situacao !== 'autorizado') {
            abrirJanela(origem);

            return;
        }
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
            iniciar(cfg.botao);
        }, true);
        document.addEventListener('click', function (evento) {
            const facial = evento.target.closest ? evento.target.closest('[data-bater-facial]') : null;
            if (facial) {
                iniciar(facial);
            }
        });
    }

    // A batida de sempre, sem passar pela câmera.
    function baterNormal() {
        toqueFacial = false;
        cfg.botao.click();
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
    }

    // Sem câmera (sem `getUserMedia`, permissão negada ou 2.500 ms sem vídeo): explica e oferece a batida normal. Nunca trava.
    function semCamera(motivo) {
        pararCamera();
        elemento('[data-tc-face-video]').hidden = true;
        elemento('[data-tc-face-varredura]').hidden = true;
        elemento('[data-tc-face-sem]').hidden = false;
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
            conduzir(minha, video, desafio.dados);
        }
    }

    // Os passos do desenho e os quadros: um a cada 300 ms, desenhados no canvas SEM espelhar, em JPEG.
    function conduzir(minha, video, desafio) {
        elemento('[data-tc-face-varredura]').hidden = false;
        const quadros = [];
        const passoDoGiro = t(desafio.lado === 'esquerda' ? 'passo_esquerda' : 'passo_direita');
        escrever('[data-tc-face-titulo]', t('passo_posicione'));
        agendar(function () { escrever('[data-tc-face-titulo]', passoDoGiro); }, PASSO_2_EM_MS);
        agendar(function () { escrever('[data-tc-face-titulo]', t('passo_mantenha')); }, PASSO_3_EM_MS);
        agendar(function () { elemento('[data-tc-face-oval]').classList.add('pe-tc-oval--pronta'); }, BORDA_EM_MS);
        for (let i = 0; i < QUADROS; i++) {
            agendar(function () {
                const quadro = capturar(video);
                if (quadro !== '') {
                    quadros.push(quadro);
                }
            }, i * INTERVALO_DOS_QUADROS_MS);
        }
        agendar(function () {
            if (minha === geracao) {
                enviar(desafio, quadros);
            }
        }, FIM_EM_MS);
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

    // O cadastro entrou: a facial sai da tela e a batida segue pelo toque de sempre, que a tela cheia já está validando.
    function cadastroFeito() {
        fora = true;
        situacao = 'autorizado';
        atualizarBotoes();
        toqueFacial = true;
        cfg.botao.click();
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
            botoes.push({ texto: t('registrar_pelo_sistema'), icone: 'bi-fingerprint', aoClicar: baterNormal });
        }
        tela().erro({ titulo: erro.titulo, detalhe: erro.detalhe, botoes: botoes, aoTentar: function () { iniciar(cfg.botao); } });
    }

    // P2: deixa o evento "Facial não conferida" na trilha e bate pelo sistema. A batida normal vale sempre: se o evento não
    // saiu, a batida segue mesmo assim.
    async function registrarSemFacial() {
        await postar(dados.urlNaoConferida, null);
        baterNormal();
    }

    function cancelarCamera() {
        geracao++;
        emAndamento = false;
        pararCamera();
        if (tela()) {
            tela().fechar();
        }
    }

    function registrarPeloSistema() {
        cancelarCamera();
        baterNormal();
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
    });
})();
