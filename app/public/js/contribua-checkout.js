/* Contribua C3: checkout "Pagamento seguro" e modal "Pagamento por cartão · só Master" do desenho 08
   (coPagar, coFechar, gwLinks, gwPed). O cartão nunca vai ao BlueJus: no modo formulário o campo seguro do
   gateway é montado pelo módulo dele (contribua-<gateway>.js, contrato com a sessão 4b:
   montar(elemento, {chavePublica, valorCentavos, nome, email}), tokenizar(), concluirAcao(segredo),
   desmontar()) e só o token sobe; no modo hospedado o pagador digita o cartão na página do gateway.
   Pix recorrente (data-pix="1"; desenho 08 v136: coMeios, coPixIni, coPixAg, coPixOk, coPixVoltar): rádio "Forma de
   pagamento", passo 1 com o CPF/CNPJ do pagador e passo 2 com o QR que o servidor devolve (desvio aprovado do desenho,
   que só "enviava o pedido"). */
(function () {
    'use strict';

    const raiz = document.querySelector('[data-contribua]');
    const modal = document.querySelector('[data-checkout]');
    if (!raiz || !modal) {
        return;
    }

    const $ = (sel, base) => (base || document).querySelector(sel);
    const $$ = (sel, base) => Array.from((base || document).querySelectorAll(sel));
    const soDigitos = (t) => String(t || '').replace(/\D/g, '');
    /* O CNPJ novo tem letras. O campo as mantém (nada some ao digitar); o pagamento ainda não as aceita, e o servidor também recusa. */
    const soAlfanumerico = (t) => String(t || '').replace(/[^0-9A-Za-z]/g, '').toUpperCase();
    const temLetras = (t) => /[A-Za-z]/.test(String(t || ''));
    const MSG_CNPJ_COM_LETRAS = 'O pagamento ainda não aceita CNPJ com letras. Use o CPF do responsável pelo escritório.';
    const MODULOS = { stripe: 'ContribuaStripe', mercado_pago: 'ContribuaMercadoPago', pagarme: 'ContribuaPagarme' };
    let plano = null;
    /* VS 03.11.26: quantas vezes o maior pacote foi dobrado (+ e −), sem limite de vezes */
    let mul = 1;
    let processando = false;
    let montado = null;
    /* Pix recorrente: o meio escolhido ('cartao' ao abrir), o passo (1 documento, 2 QR) e a "sessão" que cancela a espera do QR */
    const pixLiberado = modal.dataset.pix === '1';
    let meio = 'cartao';
    let passoDoPix = 1;
    let pedidoDoPix = null;
    let sessaoDoPix = 0;
    let codigoPix = '';
    let relogioDaContagem = null;

    const modulo = () => window[MODULOS[modal.dataset.gateway]] || null;

    function enviar(url, campos) {
        const corpo = new FormData();
        corpo.append('_token', raiz.dataset.csrf);
        Object.entries(campos || {}).forEach(([k, v]) => {
            if (v && typeof v === 'object') {
                Object.entries(v).forEach(([kk, vv]) => corpo.append(k + '[' + kk + ']', vv));
            } else {
                corpo.append(k, v);
            }
        });

        return fetch(url, { method: 'POST', body: corpo, headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } })
            .then((r) => r.json().catch(() => ({ ok: false, erro: 'Não foi possível concluir. Tente de novo.' })));
    }

    function erro(texto) {
        const caixa = $('[data-co-erro]', modal);
        $('span', caixa).textContent = texto || '';
        caixa.hidden = !texto;
    }

    function botaoProcessando(ligado) {
        processando = ligado;
        const botao = $('[data-co-pagar]', modal);
        botao.disabled = ligado;
        botao.style.opacity = ligado ? '.7' : '1';
        $('[data-co-botao-texto]', modal).textContent = ligado ? 'Processando com segurança…' : (meio === 'pix' ? 'Autorizar Pix de ' : 'Assinar por ') + precoAtual() + '/mês';
    }

    const pix = () => pixLiberado && meio === 'pix';

    /* O que cada meio mostra (coCartao, coPix, coPixIni, coPixAg, coBtnVis, coRodape do desenho) */
    function aplicarMeio() {
        $$('[data-co-meio]', modal).forEach((b) => b.setAttribute('aria-checked', b.dataset.coMeio === meio ? 'true' : 'false'));
        $$('[data-co-so]', modal).forEach((el) => { el.hidden = el.dataset.coSo !== meio; });
        $$('[data-co-pix-ini]', modal).forEach((el) => { el.hidden = !pix() || passoDoPix !== 1; });
        $$('[data-co-pix-ag]', modal).forEach((el) => { el.hidden = !pix() || passoDoPix !== 2; });
        $('[data-co-pagar]', modal).hidden = pix() && passoDoPix === 2;
        const letras = $('[data-co-letras-meio]', modal);
        if (letras) {
            letras.textContent = pix() ? 'por Pix' : 'no cartão';
        }
        botaoProcessando(false);
    }

    function escolherMeio(novo) {
        if (processando || novo === meio) {
            return;
        }
        meio = novo;
        passoDoPix = 1;
        sessaoDoPix += 1;
        erro('');
        aplicarMeio();
    }

    const reais = (centavos) => 'R$ ' + (centavos / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const gbAtual = () => plano.gb * mul;
    const precoAtual = () => (mul === 1 ? plano.preco : reais(plano.centavos * mul));

    /* Resumo do checkout com o multiplicador (coAdd, coGb, coDeW, coMulTxt, coMenosOp, coAutoTxt do desenho) */
    function desenhar() {
        $('[data-co-add]', modal).textContent = String(gbAtual() - plano.hoje);
        $('[data-co-de]', modal).textContent = String(plano.hoje);
        $('[data-co-gb]', modal).textContent = gbAtual() + ' GB';
        $$('[data-co-preco]', modal).forEach((el) => { el.textContent = precoAtual(); });
        const largura = Math.round(plano.hoje / gbAtual() * 100) + '%';
        $('[data-co-largura]', modal).style.width = largura;
        $('[data-co-largura-novo]', modal).style.left = largura;
        $('[data-co-mais]', modal).hidden = !plano.maior;
        $('[data-co-dobrar]', modal).hidden = !plano.maior;
        $('[data-co-menos]', modal).classList.toggle('co-menos--ativo', mul > 1);
        const vezes = $('[data-co-mul]', modal);
        vezes.hidden = mul === 1;
        vezes.textContent = '×' + mul;
        $('[data-co-auto-txt]', modal).title = 'Ao passar de ' + gbAtual() + ' GB, o espaço dobra para ' + gbAtual() * 2 + ' GB e o valor para '
            + reais(plano.centavos * mul * 2) + '/mês; ao passar de ' + gbAtual() * 2 + ' GB, dobra de novo, e assim por diante.';
    }

    function multiplicar(novo) {
        if (processando || !plano || !plano.maior || novo < 1 || novo === mul) {
            return;
        }
        mul = novo;
        desenhar();
        botaoProcessando(false);
        /* O campo seguro do gateway foi montado com o valor antigo: remonta com o novo */
        if (montado) {
            montado.desmontar();
            montado = null;
            montarCampoSeguro();
        }
    }

    function abrir(botao) {
        plano = { codigo: botao.dataset.pedirPlano, nome: botao.dataset.planoNome, gb: +botao.dataset.planoGb, hoje: +botao.dataset.planoHoje, preco: botao.dataset.planoPreco, centavos: +botao.dataset.planoCentavos, maior: botao.dataset.planoMaior === '1' };
        mul = 1;
        desenhar();
        mostrarSucesso(false);
        erro('');
        meio = 'cartao';
        passoDoPix = 1;
        sessaoDoPix += 1;
        aplicarMeio();
        chaveLigadaAoAbrir();
        modal.hidden = false;
        montarCampoSeguro();
    }

    /* Toda abertura para comprar começa com a chave LIGADA (o clique vale só para esta compra). Quem já assina não compra
       aqui: a chave dele segue gravando na hora do clique e mostra o valor gravado. */
    function chaveLigadaAoAbrir() {
        if (!modal.dataset.assinaturaViva) {
            $('[data-co-auto]', modal).setAttribute('aria-checked', 'true');
        }
    }

    /* A escolha da chave no momento de assinar (vai junto no pedido; o servidor grava só se o pedido nascer) */
    function ampliacao() {
        return $('[data-co-auto]', modal).getAttribute('aria-checked') === 'true' ? '1' : '0';
    }

    /* O campo do cartão é do gateway (iframe/SDK oficial): montado ao abrir, desmontado ao fechar */
    function montarCampoSeguro() {
        const elemento = $('[data-co-elemento]', modal);
        if (!elemento) {
            return;
        }
        const m = modulo();
        if (!m || !modal.dataset.chavePublica) {
            erro('O pagamento por cartão deste gateway ainda não está disponível.');
            $('[data-co-pagar]', modal).disabled = true;
            return;
        }
        montado = m;
        Promise.resolve(m.montar(elemento, { chavePublica: modal.dataset.chavePublica, valorCentavos: plano.centavos * mul, nome: modal.dataset.pagadorNome, email: modal.dataset.pagadorEmail }))
            .catch((e) => erro(e.message || 'Não foi possível abrir o formulário do cartão.'));
    }

    function mostrarSucesso(ligado) {
        $('[data-co-ok]', modal).hidden = !ligado;
        $('[data-co-form]', modal).hidden = ligado;
    }

    function fechar() {
        if (processando) {
            return;
        }
        modal.hidden = true;
        sessaoDoPix += 1;
        if (montado) {
            montado.desmontar();
            montado = null;
        }
        if (raiz.dataset.retorno === '1') {
            raiz.dataset.retorno = '0';
            history.replaceState(null, '', location.pathname + '#espaco');
        }
    }

    /* O campo do CPF/CNPJ só existe no modo formulário; na página hospedada o gateway pede o documento */
    const campoDocumento = $('[data-cartao-documento]', modal);
    const campoPix = $('[data-pix-documento]', modal);

    function documento() {
        return campoDocumento ? soAlfanumerico(campoDocumento.value) : '';
    }

    /* Dígito verificador (documento-valido.js); sem o arquivo, só o tamanho vale e o servidor confere. */
    function documentoOk(digitos) {
        return [11, 14].includes(digitos.length) && (!window.BJDocumento || window.BJDocumento.documentoValido(digitos, 'cpf-cnpj'));
    }
    const MSG_DOCUMENTO_INVALIDO = 'CPF ou CNPJ inválido. Confira os números.';
    /* Aviso ao sair do campo, no mesmo lugar do erro da janela. */
    [campoDocumento, campoPix].forEach((campo) => {
        if (campo) {
            campo.addEventListener('blur', () => {
                const d = soDigitos(campo.value);
                if (temLetras(campo.value)) {
                    erro(MSG_CNPJ_COM_LETRAS);
                } else if ([11, 14].includes(d.length) && !documentoOk(d)) {
                    erro(MSG_DOCUMENTO_INVALIDO);
                }
            });
        }
    });

    /* Pix, passo 1 → servidor (forma=pix) → passo 2 com o QR. A mensagem do servidor (Pix indisponível, gateway fora) vai ao erro. */
    function pagarPorPix() {
        if (temLetras(campoPix.value)) {
            erro(MSG_CNPJ_COM_LETRAS);
            return;
        }
        if (![11, 14].includes(soDigitos(campoPix.value).length)) {
            erro('Informe o CPF ou CNPJ do pagador.');
            return;
        }
        if (!documentoOk(soDigitos(campoPix.value))) {
            erro(MSG_DOCUMENTO_INVALIDO);
            return;
        }
        erro('');
        botaoProcessando(true);
        enviar(modal.dataset.urlIniciar, { plano: plano.codigo, documento: soDigitos(campoPix.value), multiplicador: mul, forma: 'pix', ampliacao: ampliacao() })
            .then((d) => {
                if (!d.ok) {
                    throw new Error(d.erro);
                }
                botaoProcessando(false);
                pedidoDoPix = d.id;
                passoDoPix = 2;
                sessaoDoPix += 1;
                aplicarMeio();
                if (typeof d.segundosRestantes === 'number') {
                    iniciarContagem(d.segundosRestantes, sessaoDoPix);
                }
                if (d.segundosRestantes !== 0) {
                    mostrarQr(d.qr, sessaoDoPix);
                }
            })
            .catch((e) => {
                botaoProcessando(false);
                erro(e.message || 'Não foi possível concluir. Tente de novo.');
            });
    }

    /* Sem QR na resposta (o gateway ainda não gerou a cobrança): pede de novo pela rota GET, 3 vezes, de 2 em 2 segundos */
    function mostrarQr(qr, sessao) {
        const imagem = $('[data-co-pix-qr]', modal);
        const espera = $('[data-co-pix-espera]', modal);
        const copiar = $('[data-co-pix-copiar]', modal);
        $('[data-co-pix-copiar-txt]', modal).textContent = 'Copiar código Pix';
        if (qr && qr.imagem) {
            codigoPix = qr.copiaECola || '';
            imagem.src = 'data:image/png;base64,' + qr.imagem;
            imagem.hidden = false;
            espera.hidden = true;
            copiar.hidden = codigoPix === '';
            return;
        }
        codigoPix = '';
        imagem.hidden = true;
        copiar.hidden = true;
        espera.hidden = false;
        let tentativa = 0;
        const pedir = () => {
            if (sessao !== sessaoDoPix) {
                return;
            }
            if (tentativa >= 3) {
                espera.hidden = true;
                erro('Não foi possível gerar o QR agora. Tente de novo em instantes.');
                return;
            }
            tentativa += 1;
            setTimeout(() => {
                if (sessao !== sessaoDoPix) {
                    return;
                }
                fetch(modal.dataset.urlPix.replace(/\/0\/pix$/, '/' + pedidoDoPix + '/pix'), { headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }, credentials: 'same-origin' })
                    .then((r) => r.json().catch(() => ({ ok: false })))
                    .then((d) => (d.ok && d.qr && d.qr.imagem ? mostrarQr(d.qr, sessao) : pedir()), () => pedir());
            }, 2000);
        };
        pedir();
    }

    /* Tempo limite do Pix (60 minutos, decididos no servidor): a tela só mostra a contagem a partir dos segundos que o servidor
       mandou, no relógio do navegador (performance.now), nunca na hora do computador. O leitor de tela não lê a cada segundo:
       o relógio é role="timer" aria-live="off" e só dois avisos (5 minutos e 1 minuto) vão à região "polite". */
    function pararContagem() {
        if (relogioDaContagem !== null) {
            clearInterval(relogioDaContagem);
            relogioDaContagem = null;
        }
    }

    function formatarTempo(segundos) {
        return String(Math.floor(segundos / 60)).padStart(2, '0') + ':' + String(segundos % 60).padStart(2, '0');
    }

    function iniciarContagem(segundos, sessao) {
        pararContagem();
        mostrarFim('', false);
        const caixa = $('[data-co-pix-tempo-caixa]', modal);
        const relogio = $('[data-co-pix-tempo]', modal);
        const aviso = $('[data-co-pix-aviso]', modal);
        const fim = performance.now() + segundos * 1000;
        const avisados = { cinco: segundos <= 300, um: segundos <= 60 };
        const tique = () => {
            if (sessao !== sessaoDoPix) {
                pararContagem();
                return;
            }
            const resta = Math.max(0, Math.ceil((fim - performance.now()) / 1000));
            relogio.textContent = formatarTempo(resta);
            relogio.classList.toggle('co-pix-tempo-fim', resta <= 300);
            if (resta <= 300 && !avisados.cinco) {
                avisados.cinco = true;
                aviso.textContent = 'Faltam 5 minutos para o tempo limite do pagamento.';
            }
            if (resta <= 60 && !avisados.um) {
                avisados.um = true;
                aviso.textContent = 'Falta 1 minuto para o tempo limite do pagamento.';
            }
            if (resta === 0) {
                pararContagem();
                encerrarPixVencido(sessao, 0);
            }
        };
        aviso.textContent = '';
        caixa.hidden = false;
        tique();
        if (relogioDaContagem === null && sessao === sessaoDoPix && segundos > 0) {
            relogioDaContagem = setInterval(tique, 1000);
        }
    }

    /* Texto do fim do prazo; com `novo`, o QR e o "Já autorizei" saem (já não valem) e aparece "Gerar outro QR" */
    function mostrarFim(texto, novo) {
        $('[data-co-pix-fim-txt]', modal).textContent = texto;
        $('[data-co-pix-fim]', modal).hidden = texto === '';
        $('[data-co-pix-novo]', modal).hidden = !novo;
        $('[data-co-pix-ok]', modal).hidden = novo;
        if (novo) {
            $('[data-co-pix-tempo-caixa]', modal).hidden = true;
            $('[data-co-pix-qr]', modal).hidden = true;
            $('[data-co-pix-espera]', modal).hidden = true;
            $('[data-co-pix-copiar]', modal).hidden = true;
            codigoPix = '';
        }
    }

    /* O tempo zerou: o servidor confere o prazo e o gateway. "Nada foi cobrado" só aparece quando ele confirmou; sem resposta clara,
       nada é afirmado e a pergunta se repete (de 10 em 10 segundos, até 8 vezes). */
    function encerrarPixVencido(sessao, tentativa) {
        mostrarFim('Conferindo o pagamento com o banco…', false);
        const url = modal.dataset.urlPixEncerrar.replace(/\/0\/pix\/encerrar$/, '/' + pedidoDoPix + '/pix/encerrar');
        const repetir = () => {
            if (sessao !== sessaoDoPix) {
                return;
            }
            if (tentativa >= 8) {
                mostrarFim('Não conseguimos confirmar agora. Se você pagou, o espaço é liberado assim que o banco avisar.', false);
                return;
            }
            setTimeout(() => { if (sessao === sessaoDoPix) { encerrarPixVencido(sessao, tentativa + 1); } }, 10000);
        };
        enviar(url, {})
            .then((d) => {
                if (sessao !== sessaoDoPix) {
                    return;
                }
                if (d.ok && d.estado === 'encerrado') {
                    mostrarFim('O tempo para pagar acabou. Nada foi cobrado.', true);
                    $('[data-co-pix-aviso]', modal).textContent = 'O tempo para pagar acabou. Nada foi cobrado.';
                } else if (d.ok && (d.estado === 'pago' || d.estado === 'autorizado')) {
                    jaAutorizei();
                } else if (d.ok && d.estado === 'no_prazo' && typeof d.segundosRestantes === 'number') {
                    iniciarContagem(d.segundosRestantes, sessao);
                } else {
                    repetir();
                }
            })
            .catch(() => repetir());
    }

    /* "Gerar outro QR": volta ao passo 1 (o CPF/CNPJ segue preenchido) e pede um QR novo; o servidor encerra o vencido e cria outro */
    function gerarOutroQr() {
        pararContagem();
        passoDoPix = 1;
        sessaoDoPix += 1;
        mostrarFim('', false);
        aplicarMeio();
        pagarPorPix();
    }

    function copiarCodigoPix() {
        if (!codigoPix) {
            return;
        }
        const pronto = () => { $('[data-co-pix-copiar-txt]', modal).textContent = 'Código copiado'; };
        const alternativa = () => {
            const area = document.createElement('textarea');
            area.value = codigoPix;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            try { document.execCommand('copy'); pronto(); } catch (e) { /* sem como copiar: o QR segue valendo */ }
            document.body.removeChild(area);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(codigoPix).then(pronto, alternativa);
        } else {
            alternativa();
        }
    }

    /* "Já autorizei no banco" leva ao mesmo "Pagamento enviado" do cartão; a confirmação chega do gateway */
    function jaAutorizei() {
        const proxima = new Date();
        proxima.setMonth(proxima.getMonth() + 1);
        sessaoDoPix += 1;
        $('[data-co-ok-gb]', modal).textContent = gbAtual() + ' GB';
        $('[data-co-ok-proxima]', modal).textContent = proxima.toLocaleDateString('pt-BR');
        mostrarSucesso(true);
    }

    function pagar() {
        if (pix()) {
            pagarPorPix();
            return;
        }
        if (campoDocumento && temLetras(campoDocumento.value)) {
            erro(MSG_CNPJ_COM_LETRAS);
            return;
        }
        if (campoDocumento && ![11, 14].includes(documento().length)) {
            erro('Informe o CPF ou CNPJ do titular.');
            return;
        }
        if (campoDocumento && !documentoOk(documento())) {
            erro(MSG_DOCUMENTO_INVALIDO);
            return;
        }
        erro('');
        botaoProcessando(true);
        enviar(modal.dataset.urlIniciar, { plano: plano.codigo, documento: documento(), multiplicador: mul, ampliacao: ampliacao() })
            .then((d) => {
                if (!d.ok) {
                    throw new Error(d.erro);
                }
                if (d.modo === 'redirecionar') {
                    processando = false;
                    location.href = d.url;
                    return null;
                }

                return tokenizarEAssinar(d);
            })
            .catch((e) => {
                botaoProcessando(false);
                erro(e.message || 'Não foi possível concluir. Tente de novo.');
            });
    }

    /* Token do campo seguro → assinatura no servidor → 3-D Secure no navegador, se o banco pedir */
    function tokenizarEAssinar(inicio) {
        if (!montado) {
            throw new Error('O pagamento por cartão deste gateway ainda não está disponível.');
        }

        return Promise.resolve(montado.tokenizar())
            .then((token) => enviar(modal.dataset.urlToken.replace(/\/0\/token$/, '/' + inicio.pedido + '/token'), { token: token, documento: documento() }))
            .then((d) => {
                if (!d.ok) {
                    throw new Error(d.erro);
                }

                return d.acaoNoNavegador ? Promise.resolve(montado.concluirAcao(d.acaoNoNavegador)).then(() => d) : d;
            })
            .then((d) => {
                botaoProcessando(false);
                if (window.BJMetricas) { window.BJMetricas.conv('Assinatura de espaço'); }
                $('[data-co-ok-gb]', modal).textContent = gbAtual() + ' GB';
                $('[data-co-ok-proxima]', modal).textContent = d.proxima;
                mostrarSucesso(true);
            });
    }

    /* Máscaras do desenho (msk): número em blocos de 4, validade MM/AA, CVV e documento só dígitos */
    function mascarar(sel, fn) {
        const campo = $(sel, modal);
        if (campo) {
            campo.addEventListener('input', () => { campo.value = fn(campo.value); erro(''); });
        }
    }
    mascarar('[data-cartao-documento]', (v) => soAlfanumerico(v).slice(0, 14));
    mascarar('[data-pix-documento]', (v) => soAlfanumerico(v).slice(0, 14));

    $$('[data-pedir-plano]').forEach((b) => b.addEventListener('click', () => {
        if (!b.disabled && raiz.dataset.cartaoLiberado === '1') {
            abrir(b);
        }
    }));
    $$('[data-fechar-checkout]', modal).forEach((b) => b.addEventListener('click', fechar));
    $('[data-co-pagar]', modal).addEventListener('click', pagar);
    $$('[data-co-meio]', modal).forEach((b) => b.addEventListener('click', () => escolherMeio(b.dataset.coMeio)));
    if (pixLiberado) {
        $('[data-co-pix-copiar]', modal).addEventListener('click', copiarCodigoPix);
        $('[data-co-pix-ok]', modal).addEventListener('click', jaAutorizei);
        $('[data-co-pix-novo]', modal).addEventListener('click', gerarOutroQr);
        $('[data-co-pix-voltar]', modal).addEventListener('click', () => {
            passoDoPix = 1;
            sessaoDoPix += 1;
            erro('');
            aplicarMeio();
        });
    }
    $('[data-co-mais]', modal).addEventListener('click', () => multiplicar(mul * 2));
    $('[data-co-menos]', modal).addEventListener('click', () => multiplicar(mul / 2));

    /* Chave "Ampliação de GB automática": quem já assina grava na hora, por escritório (se o servidor recusar, volta como estava); quem está comprando só vale ao assinar */
    const chave = $('[data-co-auto]', modal);
    let gravandoChave = false;
    chave.addEventListener('click', () => {
        if (gravandoChave) {
            return;
        }
        const ligar = chave.getAttribute('aria-checked') !== 'true';
        chave.setAttribute('aria-checked', ligar ? 'true' : 'false');
        if (!modal.dataset.assinaturaViva) {
            return; /* comprando: vale só nesta compra, vai com o pedido */
        }
        gravandoChave = true;
        enviar(modal.dataset.urlAmpliacao, { ligada: ligar ? '1' : '0' })
            .then((d) => {
                if (!d.ok) {
                    throw new Error(d.erro);
                }
                chave.setAttribute('aria-checked', d.ligada ? 'true' : 'false');
            })
            .catch((e) => {
                chave.setAttribute('aria-checked', ligar ? 'false' : 'true');
                erro(e.message || 'Não foi possível salvar. Tente de novo.');
            })
            .finally(() => { gravandoChave = false; });
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !modal.hidden) {
            fechar();
        }
    });

    /* Voltou do gateway (?assinatura=ok): abre direto no "Pagamento enviado", com o resumo da esquerda do
       pacote pago (o servidor manda o pacote, o GB, o multiplicador e o valor). O "HOJE" vem do botão do
       pacote, como ao abrir pelo clique; sem o botão, o espaço que a assinatura dá. Já pago: sem + e −. */
    if (raiz.dataset.retorno === '1') {
        const d = modal.dataset;
        if (d.retornoPlano) {
            const botao = $$('[data-pedir-plano]').find((b) => b.dataset.pedirPlano === d.retornoPlano);
            mul = +d.retornoMul || 1;
            plano = { codigo: d.retornoPlano, gb: +d.retornoGb, hoje: botao ? +botao.dataset.planoHoje : +d.retornoGb * mul, preco: d.retornoPreco, centavos: +d.retornoCentavos, maior: false };
            desenhar();
        } else {
            plano = { preco: '' };
        }
        mostrarSucesso(true);
        modal.hidden = false;
        /* Atualizar a página de retorno não conta de novo: a marca fica no estado do histórico, sem gravar nada. O
           metricas.js (fim do base) carrega depois deste arquivo: espera a página montar. */
        const contarRetorno = () => {
            if (window.BJMetricas && !(history.state && history.state.bjConv)) {
                window.BJMetricas.conv('Assinatura de espaço');
                history.replaceState(Object.assign({}, history.state, { bjConv: 1 }), '');
            }
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', contarRetorno);
        } else {
            contarRetorno();
        }
    }

    /* O modal "Pagamento por cartão · só Master" foi para o painel do Master (js/master/contribua-no-master.js, L2-M5). */
})();
