/* Contribua C3: checkout "Pagamento seguro" e modal "Pagamento por cartão · só Master" do desenho 08
   (coPagar, coFechar, gwLinks, gwPed). O cartão nunca vai ao BlueJus: no modo formulário o campo seguro do
   gateway é montado pelo módulo dele (contribua-<gateway>.js, contrato com a sessão 4b:
   montar(elemento, {chavePublica, valorCentavos, nome, email}), tokenizar(), concluirAcao(segredo),
   desmontar()) e só o token sobe; no modo hospedado o pagador digita o cartão na página do gateway. */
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
    const MODULOS = { stripe: 'ContribuaStripe', mercado_pago: 'ContribuaMercadoPago', pagarme: 'ContribuaPagarme' };
    let plano = null;
    /* VS 03.11.26: quantas vezes o maior pacote foi dobrado (+ e −), sem limite de vezes */
    let mul = 1;
    let processando = false;
    let montado = null;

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
        $('[data-co-botao-texto]', modal).textContent = ligado ? 'Processando com segurança…' : 'Assinar por ' + precoAtual() + '/mês';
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
        botaoProcessando(false);
        modal.hidden = false;
        montarCampoSeguro();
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

    function documento() {
        return campoDocumento ? soDigitos(campoDocumento.value) : '';
    }

    function pagar() {
        if (campoDocumento && ![11, 14].includes(documento().length)) {
            erro('Informe o CPF ou CNPJ do titular.');
            return;
        }
        erro('');
        botaoProcessando(true);
        enviar(modal.dataset.urlIniciar, { plano: plano.codigo, documento: documento(), multiplicador: mul })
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
    mascarar('[data-cartao-documento]', (v) => soDigitos(v).slice(0, 14));

    $$('[data-pedir-plano]').forEach((b) => b.addEventListener('click', () => {
        if (!b.disabled && raiz.dataset.cartaoLiberado === '1') {
            abrir(b);
        }
    }));
    $$('[data-fechar-checkout]', modal).forEach((b) => b.addEventListener('click', fechar));
    $('[data-co-pagar]', modal).addEventListener('click', pagar);
    $('[data-co-mais]', modal).addEventListener('click', () => multiplicar(mul * 2));
    $('[data-co-menos]', modal).addEventListener('click', () => multiplicar(mul / 2));

    /* Chave "Ampliação de GB automática": grava na hora, por escritório; se o servidor recusar, volta como estava */
    const chave = $('[data-co-auto]', modal);
    let gravandoChave = false;
    chave.addEventListener('click', () => {
        if (gravandoChave) {
            return;
        }
        gravandoChave = true;
        const ligar = chave.getAttribute('aria-checked') !== 'true';
        chave.setAttribute('aria-checked', ligar ? 'true' : 'false');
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
