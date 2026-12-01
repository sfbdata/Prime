/**
 * Barra da Folha de Ponto (E16 do desenho 16; docs/specs/ponto-desenho-0811.md, P22, P33, P87 a P89; decisões 2, 10,
 * 11, 12, 15 e 19), na /ponto e na ficha do gestor: as duas carregam este arquivo pelo ponto/_folha_table.html.twig.
 *
 * - "Baixar PDF" (`baixarPdf`, L717 a L730): o aviso azul "Gerando a folha em PDF...", o PDF pedido ao servidor (cada
 *   pedido é uma emissão nova, com código próprio: decisão 2) e salvo com o nome que a resposta dá; depois, o aviso
 *   verde com o código lido do cabeçalho `X-Codigo-Folha` (sem o segredo não há código) ou o vermelho na falha.
 * - "Ver PDF" (P89, fica; decisão 12): a janela do desenho com o PDF (`inline=1`) num quadro. O "Baixar" de dentro
 *   salva o MESMO arquivo, sem nova emissão (decisão 2), fecha a janela e avisa como o "Baixar PDF". Fechar a janela
 *   com o pedido em curso cancela o pedido, sem aviso de erro.
 * - Uma emissão por vez: "Baixar PDF" e "Ver PDF" dividem a mesma trava (`comecarEmissao`). Enquanto um gera, o outro
 *   não faz outro pedido, que seria outro código que ninguém recebeu.
 * - "Baixar XLSX" (P88, fica): a resposta vem como anexo, então ir até ela baixa sem sair da tela.
 * - "Assinar folha" (P33, só na /ponto): abre a janela do aceite na moldura das janelas do Ponto (`window.PontoAbas`,
 *   js/ponto-abas.js: Esc, foco preso, linha de erro que some ao editar) em "Concordo" e com a ressalva vazia (L816).
 *   "Discordo" sem texto não envia: "Descreva a ressalva." na linha de erro (L809). O resto é o envio normal.
 * - Assinatura reforçada (M16.1; desenho de 01/12, L291 a L303 e L850 a L860): quando a janela traz a caixa (a regra
 *   pede selfie e localização), a câmera frontal (`facingMode: 'user'`, 640) num vídeo espelhado, a foto em JPEG .72 e
 *   a localização com alta precisão (12 s) nos campos ocultos. Sem as duas: "Para assinar, tire a selfie e registre a
 *   localização." (L840) e não envia. A câmera para ao tirar a foto, ao enviar e ao fechar a janela.
 *
 * O aviso flutuante é o da E8 (`window.PontoAvisoFlutuante`, js/ponto-aviso-flutuante.js, L266 e L468; decisão 15):
 * some em 3,4 s, um por vez, o mesmo da /ponto e da ficha (que carregam o arquivo). Tudo por delegação no
 * documento: depois da batida a /ponto troca o cartão da folha, e os botões novos continuam funcionando.
 */
(function () {
    'use strict';

    if (window.PontoFolha) {
        return;
    }

    // O PDF em imagem é desenhado na hora, no servidor; sem resposta até aqui, a falha aparece.
    const PRAZO_PDF_MS = 30000;
    // Lidos na hora do uso (idioma da tela): funções, nunca constantes avaliadas no carregamento.
    const gerando = function () { return BJ_T.t('ponto_folha.js.gerando'); };
    const baixada = function () { return BJ_T.t('ponto_folha.js.baixada'); };
    const falhou = function () { return BJ_T.t('ponto_folha.js.falhou'); };
    const limite = function () { return BJ_T.t('ponto_folha.js.limite'); };
    // Fica em português: é do aceite da folha com ressalva, documento legal (sempre em pt_BR).
    const SEM_RESSALVA = 'Descreva a ressalva.';
    // Assinatura reforçada (M16.1; desenho de 01/12, L840 e L856 a L860), também do aceite, em português.
    const SEM_SELFIE = 'Para assinar, tire a selfie e registre a localização.';
    const CAMERA_FALHOU = 'Não foi possível abrir a câmera. Libere o acesso à câmera no navegador ou use um aparelho com câmera.';
    const SEM_GPS = 'Este aparelho não informa localização.';
    const LENDO_GPS = 'Lendo a localização...';
    const GPS_FALHOU = 'Não foi possível ler a localização. Libere o acesso à localização no navegador.';
    // A foto da selfie: 320 px de largura em JPEG .72 (L857). O servidor recusa lado menor que 240 px
    // (RegravacaoDaSelfie): numa câmera 16:9, a largura cresce só o bastante para a altura chegar a 240.
    const SELFIE_LARGURA = 320;
    const SELFIE_LADO_MINIMO = 240;
    const NOME_PADRAO = 'folha_ponto.pdf';
    const FOCAVEIS = 'button:not([disabled]), iframe, [href]';

    // A câmera aberta da assinatura reforçada (o MediaStream), parada ao tirar a foto, ao fechar ou ao enviar a janela.
    let camera = null;
    // A emissão em curso (o AbortController do pedido), do "Baixar PDF" ou do "Ver PDF": é a trava única dos dois.
    let emissao = null;
    // Janela "Ver PDF": o pedido em curso dela (fechar o cancela; resposta de outro pedido é descartada), quem a
    // abriu, o PDF recebido e o endereço dele no quadro.
    const ver = { aborto: null, origem: null, pdf: null, endereco: '' };

    // Tons do aviso da E8: `gerando` azul (L718), `ok` verde (L727, o padrão) e `erro` vermelho (L728). Toda tela que
    // inclui o ponto/_folha_table.html.twig carrega também o js/ponto-aviso-flutuante.js (a /ponto e a ficha do gestor,
    // com teste); sem ele não há aviso.
    function avisar(texto, tom) {
        if (window.PontoAvisoFlutuante) {
            window.PontoAvisoFlutuante.mostrar(texto, tom || 'ok');
        }
    }

    function textoDaBaixa(codigo) {
        return codigo ? BJ_T.t('ponto_folha.js.baixada_codigo', { codigo: codigo }) : baixada();
    }

    function nomeDoArquivo(resposta) {
        const disposicao = resposta.headers.get('Content-Disposition') || '';
        const utf8 = disposicao.match(/filename\*=UTF-8''([^;]+)/i);
        if (utf8) {
            return decodeURIComponent(utf8[1]);
        }
        const simples = disposicao.match(/filename="?([^";]+)"?/i);

        return simples ? simples[1] : NOME_PADRAO;
    }

    function salvar(blob, nome) {
        const endereco = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = endereco;
        link.download = nome;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(function () { URL.revokeObjectURL(endereco); }, 1000);
    }

    // Pega a trava da emissão: o AbortController do pedido, ou null quando outro pedido de PDF ainda está em curso.
    function comecarEmissao() {
        if (emissao) {
            return null;
        }
        emissao = new AbortController();

        return emissao;
    }

    // Solta a trava só se ela ainda for deste pedido (fechar o "Ver PDF" já a soltou, e outro pode tê-la pego).
    function terminarEmissao(aborto) {
        if (emissao === aborto) {
            emissao = null;
        }
    }

    // O PDF da rota: `{ blob, nome, codigo }`, `{ erro }` com a frase do aviso, ou `{ cancelado: true }` quando quem
    // pediu cancelou (fechou o "Ver PDF"). Resposta que não é PDF (a sessão que caiu e voltou na tela de entrar, por
    // exemplo) é falha, e não um arquivo salvo com o nome errado.
    async function pedirPdf(url, aborto) {
        let venceu = false;
        const prazo = setTimeout(function () { venceu = true; aborto.abort(); }, PRAZO_PDF_MS);
        try {
            const resposta = await fetch(url, { credentials: 'same-origin', signal: aborto.signal });
            if (resposta.status === 429) {
                return { erro: limite() };
            }
            if (!resposta.ok || !(resposta.headers.get('Content-Type') || '').includes('application/pdf')) {
                return { erro: falhou() };
            }
            const blob = await resposta.blob();

            return { blob: blob, nome: nomeDoArquivo(resposta), codigo: (resposta.headers.get('X-Codigo-Folha') || '').trim() };
        } catch (erro) {
            return aborto.signal.aborted && !venceu ? { cancelado: true } : { erro: falhou() };
        } finally {
            clearTimeout(prazo);
        }
    }

    // ---- Baixar PDF (L717 a L730) ----

    async function baixarPdf(botao) {
        const aborto = comecarEmissao();
        if (!aborto) {
            return;
        }
        avisar(gerando(), 'gerando');
        const pdf = await pedirPdf(botao.dataset.folhaPdf, aborto);
        terminarEmissao(aborto);
        if (pdf.cancelado) {
            return;
        }
        if (pdf.erro) {
            avisar(pdf.erro, 'erro');
            return;
        }
        salvar(pdf.blob, pdf.nome);
        avisar(textoDaBaixa(pdf.codigo));
    }

    // ---- Ver PDF (P89, decisão 12) ----

    function janelaVer() {
        return document.getElementById('ponto-janela-ver-pdf');
    }

    function erroDaJanela(fundo, texto) {
        const linha = fundo.querySelector('[data-folha-ver-erro]');
        linha.textContent = texto;
        linha.hidden = texto === '';
    }

    function soltarArquivo() {
        if (ver.endereco) {
            URL.revokeObjectURL(ver.endereco);
        }
        ver.endereco = '';
        ver.pdf = null;
    }

    function aguardando(fundo) {
        const corpo = fundo.querySelector('[data-folha-ver-corpo]');
        const texto = document.createElement('div');
        texto.className = 'pe-janela-texto';
        texto.textContent = gerando();
        corpo.classList.remove('pe-folha-ver-quadro');
        corpo.replaceChildren(texto);
        erroDaJanela(fundo, '');
        fundo.querySelector('[data-folha-ver-baixar]').disabled = true;
    }

    function mostrarPdf(fundo, pdf) {
        const corpo = fundo.querySelector('[data-folha-ver-corpo]');
        const quadro = document.createElement('iframe');
        ver.pdf = pdf;
        ver.endereco = URL.createObjectURL(pdf.blob);
        quadro.src = ver.endereco;
        quadro.title = fundo.querySelector('.pe-janela-titulo').textContent;
        corpo.classList.add('pe-folha-ver-quadro');
        corpo.replaceChildren(quadro);
        fundo.querySelector('[data-folha-ver-baixar]').disabled = false;
    }

    async function abrirVer(botao) {
        const fundo = janelaVer();
        if (!fundo) {
            return;
        }
        const aborto = comecarEmissao();
        if (!aborto) {
            return;
        }
        soltarArquivo();
        ver.aborto = aborto;
        ver.origem = botao;
        aguardando(fundo);
        fundo.hidden = false;
        fundo.querySelector('.pe-janela-fechar').focus();

        const pdf = await pedirPdf(botao.dataset.folhaVer, aborto);
        terminarEmissao(aborto);
        if (pdf.cancelado || aborto !== ver.aborto || fundo.hidden) {
            return;
        }
        ver.aborto = null;
        if (pdf.erro) {
            fundo.querySelector('[data-folha-ver-corpo]').replaceChildren();
            erroDaJanela(fundo, pdf.erro);
            return;
        }
        mostrarPdf(fundo, pdf);
    }

    // Esc, o "x" e "Fechar" fecham; clicar fora não fecha (o desenho não fecha). Com o pedido em curso, fechar o
    // cancela (o navegador para de esperar; o servidor pode já ter gravado a emissão) e solta a trava, e o
    // cancelamento não vira aviso de erro.
    function fecharVer() {
        const fundo = janelaVer();
        if (!fundo || fundo.hidden) {
            return;
        }
        if (ver.aborto) {
            ver.aborto.abort();
            terminarEmissao(ver.aborto);
            ver.aborto = null;
        }
        fundo.hidden = true;
        fundo.querySelector('[data-folha-ver-corpo]').replaceChildren();
        soltarArquivo();
        if (ver.origem && document.contains(ver.origem)) {
            ver.origem.focus();
        }
        ver.origem = null;
    }

    // O mesmo arquivo do quadro, sem nova emissão (decisão 2).
    function baixarDaJanela() {
        const pdf = ver.pdf;
        if (!pdf) {
            return;
        }
        salvar(pdf.blob, pdf.nome);
        fecharVer();
        avisar(textoDaBaixa(pdf.codigo));
    }

    // O foco não sai da janela aberta com Tab (aria-modal).
    function prenderFoco(evento, fundo) {
        const focaveis = Array.from(fundo.querySelectorAll(FOCAVEIS));
        if (focaveis.length === 0) {
            return;
        }
        const primeiro = focaveis[0];
        const ultimo = focaveis[focaveis.length - 1];
        if (evento.shiftKey && document.activeElement === primeiro) {
            evento.preventDefault();
            ultimo.focus();
        } else if (!evento.shiftKey && document.activeElement === ultimo) {
            evento.preventDefault();
            primeiro.focus();
        }
    }

    // ---- Assinar folha (P33, L290 e L809) ----

    function abrirAceite(botao) {
        const moldura = window.PontoAbas;
        const fundo = moldura ? moldura.abrirJanela('ponto-janela-aceite', botao) : null;
        if (!fundo) {
            return;
        }
        const form = fundo.querySelector('form');
        delete fundo.dataset.ocupada;
        form.querySelector('[data-janela-enviar]').disabled = false;
        form.querySelector('[data-aceite-situacao]').value = 'concordo';
        form.querySelector('[data-aceite-ressalva]').value = '';
        reiniciarForte(fundo);
        form.querySelector('[data-aceite-situacao]').focus();
    }

    function conferirAceite(evento, form) {
        const fundo = form.closest('.pe-janela-fundo');
        const ressalva = form.querySelector('[data-aceite-ressalva]');
        if (form.querySelector('[data-aceite-situacao]').value === 'ressalva' && ressalva.value.trim() === '') {
            evento.preventDefault();
            window.PontoAbas.mostrarErro(fundo, SEM_RESSALVA);
            ressalva.focus();
            return;
        }
        const forte = form.querySelector('[data-aceite-forte]');
        if (forte && (forte.querySelector('[data-aceite-selfie]').value === '' || forte.querySelector('[data-aceite-localizacao]').value === '')) {
            evento.preventDefault();
            window.PontoAbas.mostrarErro(fundo, SEM_SELFIE);
            return;
        }
        pararCamera();
        form.querySelector('[data-janela-enviar]').disabled = true;
        fundo.dataset.ocupada = '1';
    }

    // ---- Assinatura reforçada: selfie e localização (M16.1, L291 a L303 e L850 a L860) ----

    function partesDoForte(el) {
        const forte = el.closest('[data-aceite-forte]') || el.querySelector('[data-aceite-forte]');
        if (!forte) {
            return null;
        }
        const peca = function (nome) { return forte.querySelector('[data-aceite-' + nome + ']'); };

        return {
            forte: forte, selfie: peca('selfie'), local: peca('localizacao'), video: peca('video'), foto: peca('foto'),
            semFoto: peca('sem-foto'), tirar: peca('tirar'), abrir: peca('abrir'), outra: peca('outra'),
            geoRotulo: peca('geo-rotulo'), geoTexto: peca('geo-texto'), msg: peca('msg'),
        };
    }

    function mensagemDoForte(p, texto) {
        p.msg.textContent = texto;
        p.msg.hidden = texto === '';
    }

    // Os três estados da moldura (L295 a L299): sem selfie ("Abrir a câmera"), câmera aberta ("Tirar a foto") e com
    // selfie ("Tirar outra").
    function estadoDaCamera(p, estado) {
        p.video.hidden = estado !== 'aberta';
        p.tirar.hidden = estado !== 'aberta';
        p.foto.hidden = estado !== 'com-selfie';
        p.outra.hidden = estado !== 'com-selfie';
        p.semFoto.hidden = estado !== 'sem-selfie';
        p.abrir.hidden = estado !== 'sem-selfie';
    }

    function pararCamera() {
        if (camera) {
            camera.getTracks().forEach(function (trilha) { trilha.stop(); });
            camera = null;
        }
    }

    // A janela abre sem selfie e sem localização (`abrirAss`, L847), e a câmera para quando ela fecha.
    function reiniciarForte(fundo) {
        pararCamera();
        const p = partesDoForte(fundo);
        if (!p) {
            return;
        }
        p.selfie.value = '';
        p.local.value = '';
        p.foto.removeAttribute('src');
        p.video.srcObject = null;
        estadoDaCamera(p, 'sem-selfie');
        p.geoRotulo.textContent = 'Registrar localização';
        p.geoTexto.textContent = 'Localização ainda não registrada.';
        p.geoTexto.classList.remove('pe-ass-forte-geo--ok');
        mensagemDoForte(p, '');
        if (!fundo.dataset.vigiaCamera) {
            fundo.dataset.vigiaCamera = '1';
            new MutationObserver(function () { if (fundo.hidden) { pararCamera(); } }).observe(fundo, { attributes: true, attributeFilter: ['hidden'] });
        }
    }

    function abrirCamera(botao) {
        const p = partesDoForte(botao);
        mensagemDoForte(p, '');
        pararCamera();
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            mensagemDoForte(p, CAMERA_FALHOU);
            return;
        }
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: 640 }, audio: false }).then(function (fluxo) {
            // A permissão pode chegar depois de a janela fechar: a câmera não fica ligada sem ninguém vendo.
            const fundo = p.forte.closest('.pe-janela-fundo');
            // Dois cliques em "Abrir a câmera" pedem dois fluxos: o que chega com outro já aberto é desligado.
            if ((fundo && fundo.hidden) || camera) {
                fluxo.getTracks().forEach(function (trilha) { trilha.stop(); });
                return;
            }
            camera = fluxo;
            p.selfie.value = '';
            p.video.srcObject = fluxo;
            estadoDaCamera(p, 'aberta');
            p.video.play().catch(function () {});
        }).catch(function () {
            pararCamera();
            estadoDaCamera(p, p.selfie.value ? 'com-selfie' : 'sem-selfie');
            mensagemDoForte(p, CAMERA_FALHOU);
        });
    }

    // A foto sai do vídeo sem o espelho (o espelho é só da tela, como no desenho), em JPEG .72.
    function tirarFoto(botao) {
        const p = partesDoForte(botao);
        const v = p.video;
        if (!v.videoWidth) {
            return;
        }
        const largura = Math.max(SELFIE_LARGURA, Math.ceil(SELFIE_LADO_MINIMO * v.videoWidth / v.videoHeight));
        const tela = document.createElement('canvas');
        tela.width = largura;
        tela.height = Math.round(largura * v.videoHeight / v.videoWidth);
        tela.getContext('2d').drawImage(v, 0, 0, tela.width, tela.height);
        const endereco = tela.toDataURL('image/jpeg', 0.72);
        pararCamera();
        v.srcObject = null;
        p.selfie.value = endereco;
        p.foto.src = endereco;
        estadoDaCamera(p, 'com-selfie');
        window.PontoAbas.mostrarErro(p.forte.closest('.pe-janela-fundo'), '');
    }

    function registrarLocalizacao(botao) {
        const p = partesDoForte(botao);
        if (!navigator.geolocation) {
            mensagemDoForte(p, SEM_GPS);
            return;
        }
        mensagemDoForte(p, LENDO_GPS);
        navigator.geolocation.getCurrentPosition(function (posicao) {
            const c = posicao.coords;
            p.local.value = JSON.stringify({ latitude: c.latitude, longitude: c.longitude, precisao: c.accuracy, em: new Date().toISOString() });
            p.geoTexto.textContent = 'Localização registrada: ' + c.latitude.toFixed(5) + ', ' + c.longitude.toFixed(5) + ' (precisão de ' + Math.round(c.accuracy) + ' m)';
            p.geoTexto.classList.add('pe-ass-forte-geo--ok');
            p.geoRotulo.textContent = 'Atualizar localização';
            mensagemDoForte(p, '');
            window.PontoAbas.mostrarErro(p.forte.closest('.pe-janela-fundo'), '');
        }, function () {
            mensagemDoForte(p, GPS_FALHOU);
        }, { enableHighAccuracy: true, timeout: 12000 });
    }

    // ---- Delegação ----

    const ACOES_DO_CLIQUE = [
        ['[data-folha-pdf]', baixarPdf],
        ['[data-folha-ver]', abrirVer],
        ['[data-folha-ver-fechar]', fecharVer],
        ['[data-folha-ver-baixar]', baixarDaJanela],
        ['[data-folha-baixar]', function (el) { window.location.href = el.dataset.folhaBaixar; }],
        ['[data-folha-assinar]', abrirAceite],
        ['[data-aceite-abrir]', abrirCamera],
        ['[data-aceite-outra]', abrirCamera],
        ['[data-aceite-tirar]', tirarFoto],
        ['[data-aceite-geo]', registrarLocalizacao],
    ];

    document.addEventListener('click', function (evento) {
        for (const [seletor, acao] of ACOES_DO_CLIQUE) {
            const el = evento.target.closest(seletor);
            if (el) {
                acao(el);
                return;
            }
        }
    });

    document.addEventListener('keydown', function (evento) {
        const fundo = janelaVer();
        if (!fundo || fundo.hidden) {
            return;
        }
        if (evento.key === 'Escape') {
            fecharVer();
        } else if (evento.key === 'Tab') {
            prenderFoco(evento, fundo);
        }
    });

    document.addEventListener('submit', function (evento) {
        if (evento.target.matches('[data-janela-form="aceite"]')) {
            conferirAceite(evento, evento.target);
        }
    });

    window.PontoFolha = { avisar: avisar };
})();
