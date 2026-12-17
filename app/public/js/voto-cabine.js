/*
 * Cabine de votação (urna virtual) da cédula da assembleia (/votar/{token}). Vanilla, sem dependência.
 * Desenho 18 (docs/design/redesign-08-11-26/18 - Voto - VS 08.11.26.dc.html, L257-280 e o JS de L331-345:
 * entrar, digito, branco, corrige, confirma, grava, piscaLeds, somT). Contrato e desvios: docs/specs/voto-cabine.md.
 *
 * - Cada pauta aberta e ainda não votada pela unidade é um "cargo" da cabine: o eleitor digita o número da opção;
 *   BRANCO é a ABSTENÇÃO (o desenho chama assim quando a votação é de pauta); CONFIRMA passa à próxima pauta.
 * - Ao confirmar a última, os votos seguem um a um para o mesmo POST da cédula (`/votar/{token}/pauta/{id}`, CSRF
 *   da página), pedindo JSON. Nada é gravado antes disso; em "Simular votação" nada é enviado.
 * - Com várias pautas abertas, o Votar de cada linha da lista (data-vc-pauta) abre a cabine só naquela pauta: o voto é
 *   gravado em separado e o FIM oferece a "Próxima votação" entre as que faltam.
 * - Todo texto vem do servidor (atributo data-vc-cabine-dados) e entra por textContent: nada escreve HTML de fora.
 */
(function () {
    'use strict';

    if (window.__vcCabine === true) {
        return; // o guarda da cédula carregou o arquivo de novo e a cabine já tinha subido
    }
    var raiz = document.querySelector('[data-vc-cabine]');
    var dadosEl = document.querySelector('[data-vc-cabine-dados]');
    if (!raiz || !dadosEl) {
        return;
    }

    // Avisa o guarda da cédula que a cabine subiu: some a reserva e a próxima falha volta a ser tratada.
    window.__vcCabine = true;
    document.querySelectorAll('[data-vc-reserva]').forEach(function (e) { e.hidden = true; });
    document.querySelectorAll('[data-vc-acoes]').forEach(function (e) { e.hidden = false; });
    try { sessionStorage.removeItem('vc_recarregou'); } catch (e) { /* sem armazenamento: o guarda só mostra a reserva */ }

    var D;
    try {
        D = JSON.parse(dadosEl.getAttribute('data-vc-cabine-dados') || '{}');
    } catch (e) {
        return;
    }
    var T = D.textos || {};
    // Aba Votar da equipe (sem token): `simulacao` traz as pautas de todas as votações; o botão do cartão (data-vc-pauta)
    // abre o treino só daquela pauta. Sem data-vc-pauta (a cédula), vale a lista inteira, como sempre.
    // Na lista das pautas abertas, o mesmo atributo separa a pauta a votar (D.pautas) e as candidaturas dela.
    D.todas = D.simulacao || [];
    D.votaveis = D.pautas || [];
    var votadas = {}; // pautas com o voto já gravado desde que a página abriu
    var umaPauta = false; // a cabine foi aberta para uma pauta só
    function soDaPautaId(id) {
        function filtrar(lista) {
            return id ? lista.filter(function (p) { return String(p.id) === id; }) : lista;
        }
        umaPauta = !!id;
        D.simulacao = filtrar(D.todas);
        D.pautas = filtrar(D.votaveis);
    }
    function soDaPauta(botao) {
        soDaPautaId(botao ? botao.getAttribute('data-vc-pauta') : null);
    }
    /* A caixa "Acompanhar" da pauta (js/voto-acompanhar.js) se atualiza mesmo com a cabine aberta: diz se a mesa já a fechou. */
    function segueAberta(p) {
        var caixa = document.querySelector('[data-vc-acomp="' + p.id + '"]');
        return !caixa || caixa.getAttribute('data-vc-acomp-estado') === 'aberta';
    }
    /* A próxima pauta aberta que falta votar, na ordem da assembleia; null se não falta nenhuma. */
    function proximaPendente() {
        return D.votaveis.filter(function (p) { return !votadas[p.id] && segueAberta(p); })[0] || null;
    }
    var tela = raiz.querySelector('[data-u-tela]');
    var grade = raiz.querySelector('.uGr');
    var teclado = raiz.querySelector('.uDir');
    var faixa = raiz.querySelector('[data-u-faixa]');
    var faixaAberto = raiz.querySelector('[data-u-faixa-aberto]');
    var faixaTreino = raiz.querySelector('[data-u-faixa-treino]');
    var fala = raiz.querySelector('[data-u-fala]');
    var botaoSom = raiz.querySelector('[data-u-som]');
    var leds = Array.prototype.slice.call(raiz.querySelectorAll('.uFen i'));
    var botoes = {
        branco: raiz.querySelector('[data-u-branco]'),
        corrige: raiz.querySelector('[data-u-corrige]'),
        confirma: raiz.querySelector('[data-u-confirma]')
    };

    var som = true;
    var ctxAudio = null;
    var ultimoFoco = null;
    var c = null; // estado da cabine aberta; null = fechada

    function texto(chave, trocas) {
        var t = T[chave] || '';
        Object.keys(trocas || {}).forEach(function (k) {
            t = t.split('{' + k + '}').join(trocas[k]);
        });
        return t;
    }

    function el(tag, classe, conteudo) {
        var e = document.createElement(tag);
        if (classe) {
            e.className = classe;
        }
        if (conteudo !== undefined && conteudo !== null) {
            e.textContent = conteudo;
        }
        return e;
    }

    function icone(nome) {
        var i = el('i', 'bi ' + nome);
        i.setAttribute('aria-hidden', 'true');
        return i;
    }

    function botao(rotulo, nomeIcone, classe, aoClicar) {
        var b = el('button', 'vB' + (classe ? ' ' + classe : ''));
        b.type = 'button';
        if (nomeIcone) {
            b.appendChild(icone(nomeIcone));
        }
        b.appendChild(document.createTextNode(rotulo));
        b.addEventListener('click', aoClicar);
        return b;
    }

    function reduzMovimento() {
        try {
            return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
        } catch (e) {
            return false;
        }
    }

    /* ---- Som (somT do desenho): sequência de [frequência, duração] em ondas senoidais ---- */
    function tocar(sequencia, ganho) {
        if (!som) {
            return;
        }
        try {
            ctxAudio = ctxAudio || new (window.AudioContext || window.webkitAudioContext)();
            var ac = ctxAudio;
            if (ac.state === 'suspended') {
                ac.resume();
            }
            var t = ac.currentTime + 0.01;
            sequencia.forEach(function (par) {
                var o = ac.createOscillator();
                var a = ac.createGain();
                o.type = 'sine';
                o.frequency.value = par[0];
                a.gain.setValueAtTime(0.0001, t);
                a.gain.exponentialRampToValueAtTime(ganho || 0.07, t + 0.012);
                a.gain.exponentialRampToValueAtTime(0.0001, t + par[1]);
                o.connect(a);
                a.connect(ac.destination);
                o.start(t);
                o.stop(t + par[1] + 0.03);
                t += par[1] * 0.72;
            });
        } catch (e) {
            // sem áudio neste aparelho: a cabine segue muda
        }
    }

    var SOM_OK = [[392, 0.09], [494, 0.13]];
    var SOM_RECUSA = [[196, 0.13]];

    /* ---- LEDs da fenda (piscaLeds): acendem em ordem sorteada; sem movimento reduzido ---- */
    function piscaLeds() {
        if (reduzMovimento()) {
            return;
        }
        var L = leds.slice();
        for (var i = L.length - 1; i > 0; i--) {
            var j = Math.floor(Math.random() * (i + 1));
            var x = L[i];
            L[i] = L[j];
            L[j] = x;
        }
        L.forEach(function (led, k) {
            setTimeout(function () { led.classList.add('uLed'); }, k * 105);
            setTimeout(function () { led.classList.remove('uLed'); }, k * 105 + 240);
        });
    }

    function marcaTecla(chave) {
        var t = raiz.querySelector('[data-u-tecla="' + chave + '"]');
        if (!t) {
            return;
        }
        t.classList.add('uPr');
        setTimeout(function () { t.classList.remove('uPr'); }, 110);
    }

    /* ---- Dados do cargo atual ---- */
    function pautas() {
        return c.sim ? D.simulacao : D.pautas;
    }

    function pautaAtual() {
        return pautas()[c.i];
    }

    function vagasDa(p) {
        return p.vagas > 1 ? p.vagas : 1;
    }

    /* Número da opção com zeros à esquerda, pelos dígitos da pauta (a coluna é inteira). */
    function numeroDe(p, o) {
        var t = String(o.numero);
        while (t.length < digitosDa(p)) {
            t = '0' + t;
        }
        return t;
    }

    function digitosDa(p) {
        if (p.digitos > 0) {
            return p.digitos;
        }
        var n = 1;
        p.opcoes.forEach(function (o) {
            if (!o.abstencao) {
                n = Math.max(n, String(o.numero).length);
            }
        });
        return n;
    }

    function opcaoPorNumero(p, numero) {
        for (var k = 0; k < p.opcoes.length; k++) {
            if (!p.opcoes[k].abstencao && numeroDe(p, p.opcoes[k]) === numero) {
                return p.opcoes[k];
            }
        }
        return null;
    }

    function opcaoAbstencao(p) {
        for (var k = 0; k < p.opcoes.length; k++) {
            if (p.opcoes[k].abstencao) {
                return p.opcoes[k];
            }
        }
        return null;
    }

    /* O número entra na comparação porque na simulação da equipe (aba Votar e "Ver na urna") todas as opções têm id 0. */
    function jaEscolhida(o) {
        return c.escolhas.some(function (e) { return o.nulo ? e.nulo && e.numero === o.numero : !e.nulo && e.id === o.id && e.numero === o.numero; });
    }

    function podeTeclar() {
        return !!c && c.fase === 'urna' && !c.ver;
    }

    function iniciais(nome) {
        return nome.split(/\s+/).map(function (p) { return p.charAt(0); }).slice(-2).join('').toUpperCase();
    }

    /* ---- Desenho da tela (visor) por fase ---- */
    /* Cartões clicáveis da pauta (foto ou iniciais, número e nome): o clique preenche o número como se fosse digitado. */
    function cartaoDaOpcao(p, o) {
        var b = el('button', 'uOpcao');
        b.type = 'button';
        b.setAttribute('data-numero', numeroDe(p, o));
        b.setAttribute('aria-label', texto('cartao_aria', {numero: numeroDe(p, o), nome: o.rotulo}));
        var avatar = el('span', 'vAv', o.foto ? null : iniciais(o.rotulo));
        if (o.foto) {
            var foto = el('img');
            foto.alt = '';
            foto.src = o.foto;
            avatar.appendChild(foto);
        }
        b.appendChild(avatar);
        var tx = el('span', 'uOpcaoTx');
        tx.appendChild(el('b', 'uOpcaoNum', numeroDe(p, o)));
        tx.appendChild(el('span', 'uOpcaoNome', o.rotulo));
        b.appendChild(tx);
        if (jaEscolhida(o)) {
            b.disabled = true;
            b.classList.add('uOpcaoEscolhida');
            b.setAttribute('aria-disabled', 'true');
        }
        b.addEventListener('click', function () { escolheCartao(p, o); });
        return b;
    }

    function cartoesDaPauta(p) {
        var grade = el('div', 'uOpcoes');
        p.opcoes.filter(function (o) { return !o.abstencao; }).forEach(function (o) {
            grade.appendChild(cartaoDaOpcao(p, o));
        });
        return grade;
    }

    function escolheCartao(p, o) {
        if (!podeTeclar() || c.branco || jaEscolhida(o)) {
            return;
        }
        tocar([[440, 0.06]], 0.05);
        c.tocou = true;
        definir({dig: numeroDe(p, o)});
        /* O redesenho destrói o cartão focado: o foco vai para o Confirma, destino previsível. */
        var confirmar = raiz.querySelector('[data-u-confirma]');
        if (confirmar) {
            confirmar.focus();
        }
    }

    function centro() {
        var d = el('div', 'uFade uCentro');
        return d;
    }

    /* "Voltar" à lista das pautas abertas, para quem abriu a pauta errada (aprovado pelo Samuel em 17/12). Só no celular (CSS) e só
       antes da primeira escolha: depois de um número, um cartão ou o BRANCO ele não volta mais, nem com CORRIGE. Como a sequência só
       anda com uma escolha, ele nunca descarta voto confirmado. Abrir a urna não fala com o servidor; sair também não. */
    function juntaVoltar(d) {
        if (!c.sim && !c.tocou && document.querySelector('[data-vc-liberadas]')) {
            d.appendChild(botao(texto('voltar'), '', 'uVoltar', fechar));
        }
    }

    function telaInicio() {
        var d = centro();
        var logo = el('img', 'uLogo');
        logo.src = D.logo;
        logo.alt = 'BlueJus';
        d.appendChild(logo);
        d.appendChild(el('b', 'uInicioNome', umaPauta && !c.sim ? pautaAtual().titulo : D.assembleia));
        var ap = el('div', 'uInicioDica');
        var partes = texto('inicio_aperte', {confirma: '\u0000'}).split('\u0000');
        ap.appendChild(document.createTextNode(partes[0]));
        ap.appendChild(el('b', 'uVerde', texto('confirma')));
        ap.appendChild(document.createTextNode(partes[1] || ''));
        d.appendChild(ap);
        d.appendChild(botao(texto('conhecer'), 'bi-person-lines-fill', '', function () { definir({ver: true}); }));
        juntaVoltar(d);
        return d;
    }

    function fotoDaUrna(achou) {
        var quadro = el('div', 'uFoto');
        if (achou && achou.foto) {
            var img = el('img', 'uFade');
            img.alt = texto('foto_alt', {nome: achou.rotulo});
            img.src = achou.foto;
            quadro.appendChild(img);
            return quadro;
        }
        var ns = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('class', 'uSilhueta');
        svg.setAttribute('viewBox', '0 0 60 80');
        svg.setAttribute('aria-hidden', 'true');
        var cabeca = document.createElementNS(ns, 'circle');
        cabeca.setAttribute('cx', '30');
        cabeca.setAttribute('cy', '27');
        cabeca.setAttribute('r', '14');
        cabeca.setAttribute('fill', '#b4bec4');
        var ombros = document.createElementNS(ns, 'path');
        ombros.setAttribute('d', 'M3 80c0-17 12-28 27-28s27 11 27 28z');
        ombros.setAttribute('fill', '#b4bec4');
        svg.appendChild(cabeca);
        svg.appendChild(ombros);
        quadro.appendChild(svg);
        return quadro;
    }

    /* Dica de como votar e "Conhecer candidaturas"; na pauta sem cartões (deliberação), a lista das opções vem antes. */
    function dicaDaPauta(p) {
        var dica = el('div', 'uRod uRodDica');
        var s = el('span', 'uRodTx');
        s.appendChild(document.createTextNode(vagasDa(p) > 1 ? texto('dica_varios', {n: String(vagasDa(p))}) : texto(p.eleicao ? 'dica_branco' : 'dica')));
        dica.appendChild(s);
        dica.appendChild(botao(texto('conhecer'), 'bi-person-lines-fill', '', function () { definir({ver: true}); }));
        juntaVoltar(dica);
        if (!p.eleicao) {
            s.insertBefore(el('b', 'uOpcT', p.opcoes.filter(function (o) { return !o.abstencao; }).map(function (o) {
                return numeroDe(p, o) + ' = ' + o.rotulo;
            }).join('     ')), s.firstChild);
            // separa a lista de opções da frase da dica (sem isso as duas ficam coladas)
            s.insertBefore(document.createElement('br'), s.childNodes[1]);
        }
        return dica;
    }

    function telaVotando() {
        var p = pautaAtual();
        var dig = digitosDa(p);
        var achou = (!c.branco && c.dig.length === dig) ? opcaoPorNumero(p, c.dig) : null;
        var completo = c.dig.length === dig;
        var invalido = !c.branco && completo && !achou;
        var repetido = !c.branco && completo && jaEscolhida(achou || {nulo: true, numero: c.dig});
        var wrap = el('div', 'uVotando');
        var linha = el('div', 'uFade uLinha');
        var col = el('div', 'uCol');
        col.appendChild(el('div', 'uSeuVoto', texto('seu_voto_para')));
        col.appendChild(el('div', 'uCargo', p.titulo));
        if (vagasDa(p) > 1) {
            col.appendChild(el('div', 'uEscolhaDe', texto('escolha_de', {k: String(c.escolhas.length + 1), n: String(vagasDa(p))})));
            c.escolhas.forEach(function (o) {
                col.appendChild(el('div', 'uEscolhido', numeroDe(p, o) + ' · ' + o.rotulo));
            });
        }
        if (!c.branco) {
            var nums = el('div', 'uNums');
            nums.appendChild(el('span', 'uNumRot', texto('numero')));
            for (var k = 0; k < dig; k++) {
                nums.appendChild(el('span', 'uNum' + (k === c.dig.length ? ' uCur' : ''), c.dig.charAt(k)));
            }
            col.appendChild(nums);
        }
        if (c.branco) {
            col.appendChild(el('div', 'uFade uGrande', texto(p.eleicao ? 'voto_em_branco' : 'abstencao')));
        } else if (repetido) {
            var rep = el('div', 'uFade');
            rep.appendChild(el('div', 'uGrande', texto(achou ? 'nome_repetido' : 'numero_repetido')));
            rep.appendChild(el('div', 'uInvalidoDica', texto('numero_invalido_dica')));
            col.appendChild(rep);
        } else if (invalido) {
            var n = el('div', 'uFade');
            n.appendChild(el('div', 'uNumeroErrado', texto('numero_invalido')));
            n.appendChild(el('div', 'uGrande', texto('voto_nulo')));
            col.appendChild(n);
        } else if (achou) {
            var a = el('div', 'uFade uAchou');
            a.appendChild(el('b', 'uAchouNome', achou.rotulo));
            /* Descrição abaixo do nome e, na chapa, os 4 primeiros cargos (desenho 18, L308). */
            if (achou.descricao) {
                a.appendChild(el('div', 'uAchouDesc', achou.descricao));
            }
            if (achou.composicao) {
                a.appendChild(el('div', 'uAchouChapa', achou.composicao.split('\n').slice(0, 4).join('\n')));
            }
            col.appendChild(a);
        }
        linha.appendChild(col);
        /* Foto 3x4 (.uFoto, desenho 18 L309): aparece na eleição de pessoas enquanto digita, menos no branco e no número
           errado; com foto a imagem faz o fade, sem foto fica a silhueta. */
        if (p.eleicao && !c.branco && !invalido) {
            linha.appendChild(fotoDaUrna(achou));
        }
        wrap.appendChild(linha);
        var pronto = (completo && !repetido) || c.branco;
        /* Várias vagas, com vaga sobrando e nada digitado: os cartões continuam na tela para a próxima escolha, e o rodapé
           CONFIRMA/CORRIGE vem abaixo da dica (CONFIRMA sem número termina; CORRIGE desfaz o último nome). */
        var entreEscolhas = !pronto && c.escolhas.length > 0 && !c.dig;
        if (!pronto) {
            if (p.eleicao) {
                wrap.appendChild(cartoesDaPauta(p));
            }
            wrap.appendChild(dicaDaPauta(p));
        }
        if (pronto || entreEscolhas) {
            var rod = el('div', 'uRod uFade' + (entreEscolhas ? ' uRodSegue' : ''));
            rod.appendChild(document.createTextNode(texto('rodape_titulo')));
            rod.appendChild(document.createElement('br'));
            rod.appendChild(el('b', 'uVerde', texto('rodape_confirma').split(' ')[0]));
            rod.appendChild(document.createTextNode(' ' + texto('rodape_confirma').split(' ').slice(1).join(' ')));
            rod.appendChild(document.createElement('br'));
            rod.appendChild(el('b', 'uLaranja', texto('rodape_corrige').split(' ')[0]));
            rod.appendChild(document.createTextNode(' ' + texto('rodape_corrige').split(' ').slice(1).join(' ')));
            wrap.appendChild(rod);
        }
        return wrap;
    }

    function telaGrava() {
        var d = el('div', 'uFim');
        d.appendChild(el('div', 'uFimTitulo', c.sim ? texto('grava_titulo_simulacao') : texto('grava_titulo')));
        var prog = el('div', 'uProg');
        prog.appendChild(document.createElement('div'));
        d.appendChild(prog);
        d.appendChild(el('div', 'uFimSub', c.sim ? texto('grava_subtitulo_simulacao') : texto('grava_subtitulo')));
        return d;
    }

    /* Os comprovantes do que foi gravado, no FIM e também quando só parte da sequência entrou. */
    function juntaComprovantes(d) {
        if (c.sim || c.comprovantes.length === 0) {
            return;
        }
        var cp = el('div', 'uComp');
        cp.appendChild(el('div', 'uCompRot', texto('comprovante_titulo')));
        c.comprovantes.forEach(function (x) {
            var l = el('div', 'uCompLinha');
            l.appendChild(el('span', 'uCompPauta', x.pauta));
            l.appendChild(el('b', 'uCompCodigo', x.codigo));
            cp.appendChild(l);
        });
        d.appendChild(cp);
        var cb = el('div', 'uFimAcoes');
        cb.appendChild(botao(texto('comprovante_imagem'), 'bi-image', '', baixarImagem));
        d.appendChild(cb);
    }

    function telaFim() {
        var d = el('div', 'uFim');
        var ns = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('class', 'uAnel');
        svg.setAttribute('viewBox', '0 0 110 110');
        svg.setAttribute('aria-hidden', 'true');
        var circulo = document.createElementNS(ns, 'circle');
        circulo.setAttribute('cx', '55');
        circulo.setAttribute('cy', '55');
        circulo.setAttribute('r', '48');
        var caminho = document.createElementNS(ns, 'path');
        caminho.setAttribute('d', 'M34 57l15 15 28-31');
        svg.appendChild(circulo);
        svg.appendChild(caminho);
        d.appendChild(svg);
        d.appendChild(el('div', 'uFimGrande', texto('fim')));
        d.appendChild(el('div', 'uFimT', c.sim ? texto('fim_simulacao') : texto('fim_voto')));
        juntaComprovantes(d);
        var acoes = el('div', 'uFimAcoes');
        if (c.sim) {
            acoes.appendChild(botao(texto('simular_de_novo'), 'bi-arrow-repeat', '', function () { abrir(true); }));
        }
        var proxima = c.sim ? null : proximaPendente();
        if (proxima) {
            acoes.appendChild(botao(texto('proxima'), 'bi-arrow-right', 'vP', function () {
                soDaPautaId(String(proxima.id));
                abrir(false);
            }));
        }
        acoes.appendChild(botao(texto('concluir'), '', proxima ? '' : 'vP', fechar));
        d.appendChild(acoes);
        if (proxima) {
            d.appendChild(el('div', 'uPendente', texto('pendente', {nome: proxima.titulo})));
        }
        return d;
    }

    /* ---- Comprovante em imagem (PNG gerado no aparelho; nada sobe para o servidor) ---- */
    function baixarImagem() {
        window.VotoComprovante.baixar({
            lista: c.comprovantes,
            assembleia: D.assembleia,
            titulo: texto('imagem_titulo'),
            rodape: texto('imagem_rodape'),
            arquivo: texto('imagem_arquivo')
        });
    }

    function telaErro() {
        var d = el('div', 'uFim');
        var i = icone('bi-exclamation-octagon');
        i.className += ' uErroIc';
        d.appendChild(i);
        d.appendChild(el('div', 'uErroT', texto('erro_titulo')));
        var motivos = el('div', 'uErroTx');
        c.erros.forEach(function (m) { motivos.appendChild(el('div', '', m)); });
        d.appendChild(motivos);
        juntaComprovantes(d);
        d.appendChild(botao(texto('voltar'), '', '', fechar));
        return d;
    }

    function telaCandidaturas() {
        var d = el('div', 'uFim uVer');
        var topo = el('div', 'uVerTopo');
        topo.appendChild(el('b', 'uVerTit', texto('candidaturas')));
        var x = botao('', 'bi-x-lg', 'uX', function () {
            if (c.soVer) {
                fechar();
                return;
            }
            definir({ver: false});
            botoes.confirma.focus();
        });
        // Aberta pelo botão da cédula, fora da urna, o X volta à página.
        x.title = texto(c.soVer ? 'voltar' : 'fechar_candidaturas');
        x.setAttribute('aria-label', x.title);
        topo.appendChild(x);
        d.appendChild(topo);
        D.simulacao.forEach(function (p) {
            var g = el('div', 'uVerGrupo');
            g.appendChild(el('b', 'uVerNome', p.titulo));
            p.opcoes.forEach(function (o) {
                var card = el('div', 'uCard');
                var avatar = el('span', 'vAv', o.foto ? null : iniciais(o.rotulo));
                if (o.foto) {
                    var foto = el('img');
                    foto.alt = o.rotulo;
                    foto.src = o.foto;
                    avatar.appendChild(foto);
                }
                card.appendChild(avatar);
                var tx = el('div', 'uCardTx');
                tx.appendChild(el('b', 'uCardNome', o.abstencao ? o.rotulo : numeroDe(p, o) + ' · ' + o.rotulo));
                card.appendChild(tx);
                g.appendChild(card);
            });
            d.appendChild(g);
        });
        return d;
    }

    function falaAtual() {
        if (!c) {
            return '';
        }
        if (c.fase === 'fim') {
            var falta = c.sim ? null : proximaPendente();
            return c.sim ? texto('fala_fim_simulacao') : texto('fala_fim') + (falta ? ' ' + texto('pendente', {nome: falta.titulo}) : '');
        }
        if (c.fase === 'erro') {
            return texto('erro_titulo') + '. ' + c.erros.join(' ');
        }
        if (c.fase === 'inicio' && umaPauta && !c.sim) {
            return pautaAtual().titulo;
        }
        if (c.fase !== 'urna') {
            return '';
        }
        var p = pautaAtual();
        var dig = digitosDa(p);
        if (c.branco) {
            return texto(p.eleicao ? 'fala_branco' : 'fala_abstencao');
        }
        if (c.dig.length === dig) {
            var o = opcaoPorNumero(p, c.dig);
            if (jaEscolhida(o || {nulo: true, numero: c.dig})) {
                return texto(o ? 'nome_repetido' : 'numero_repetido');
            }
            return o ? texto('fala_opcao', {opcao: o.rotulo}) : texto('fala_invalido');
        }
        return texto('fala_digite', {pauta: p.titulo});
    }

    function desenhar() {
        if (!c) {
            return;
        }
        while (tela.firstChild) {
            tela.removeChild(tela.firstChild);
        }
        // Só olhando as candidaturas, o teclado sai e a tela ocupa a largura toda (desenho 18, uGrSo).
        grade.classList.toggle('uGrSo', !!c.ver);
        teclado.hidden = !!c.ver;
        if (c.ver) {
            tela.appendChild(telaCandidaturas());
            var fechaCandidaturas = tela.querySelector('.uX');
            if (fechaCandidaturas) {
                fechaCandidaturas.focus(); // o teclado saiu da tela: o foco não pode ficar nele
            }
        } else if (c.fase === 'inicio') {
            tela.appendChild(telaInicio());
        } else if (c.fase === 'urna') {
            tela.appendChild(telaVotando());
        } else if (c.fase === 'grava') {
            tela.appendChild(telaGrava());
        } else if (c.fase === 'fim') {
            tela.appendChild(telaFim());
        } else if (c.fase === 'erro') {
            tela.appendChild(telaErro());
        }
        faixa.hidden = !c.sim || !!c.soVer;
        // Votação de simulação do evento (desenho 18, uSimula): faixa própria no voto de verdade, nunca junto da simulação da cabine.
        faixaTreino.hidden = !D.treino || !!c.sim || !!c.soVer;
        // Voto aberto: o eleitor é avisado antes de votar e durante o voto (nunca na simulação nem só olhando candidaturas).
        var atual = c.sim || c.soVer || c.ver ? null : pautaAtual();
        faixaAberto.hidden = !(atual && atual.aberto && (c.fase === 'inicio' || c.fase === 'urna'));
        fala.textContent = falaAtual();
    }

    function definir(mudancas) {
        Object.keys(mudancas).forEach(function (k) { c[k] = mudancas[k]; });
        desenhar();
    }

    /* ---- Teclas (digito, branco, corrige, confirma do desenho) ---- */
    function digito(d) {
        if (!podeTeclar()) {
            return;
        }
        marcaTecla(d);
        var p = pautaAtual();
        if (c.branco || c.dig.length >= digitosDa(p)) {
            return;
        }
        tocar([[440, 0.06]], 0.05);
        definir({dig: c.dig + d, tocou: true});
    }

    function branco() {
        if (!podeTeclar()) {
            return;
        }
        marcaTecla('b');
        if (c.dig || c.escolhas.length > 0 || !opcaoAbstencao(pautaAtual())) {
            tocar(SOM_RECUSA, 0.05);
            return;
        }
        tocar([[440, 0.06]], 0.05);
        definir({branco: true, tocou: true});
    }

    function corrige() {
        if (!podeTeclar()) {
            return;
        }
        marcaTecla('c');
        tocar([[294, 0.09]], 0.06);
        // Com número digitado ou abstenção, limpa só isso; sem nada digitado, desfaz o último nome escolhido.
        var restantes = (c.dig || c.branco) ? c.escolhas : c.escolhas.slice(0, -1);
        definir({dig: '', branco: false, escolhas: restantes});
    }

    function confirma() {
        if (c && c.fase === 'inicio' && !c.ver) {
            piscaLeds();
            marcaTecla('o');
            tocar(SOM_OK);
            definir({fase: 'urna'});
            return;
        }
        if (!podeTeclar()) {
            return;
        }
        marcaTecla('o');
        var p = pautaAtual();
        // Várias vagas: sem número digitado, CONFIRMA fecha a pauta com os nomes já escolhidos (se houver algum).
        if (!c.branco && !c.dig && c.escolhas.length > 0) {
            avancar(p, c.escolhas);
            return;
        }
        var escolhida = c.branco ? opcaoAbstencao(p) : opcaoPorNumero(p, c.dig);
        if (!c.branco && c.dig.length === digitosDa(p) && !escolhida) {
            escolhida = {nulo: true, numero: c.dig, rotulo: texto('voto_nulo')};
        }
        // Número incompleto e escolha repetida não avançam; número inexistente completo vale como nulo.
        if (!escolhida || (!c.branco && jaEscolhida(escolhida))) {
            tocar(SOM_RECUSA, 0.05);
            return;
        }
        piscaLeds();
        var escolhas = c.branco ? [escolhida] : c.escolhas.concat([escolhida]);
        if (!c.branco && escolhas.length < vagasDa(p)) {
            tocar(SOM_OK);
            definir({escolhas: escolhas, dig: ''});
            return;
        }
        avancar(p, escolhas);
    }

    /* Fecha a pauta com as opções escolhidas e vai à próxima, ou grava se era a última. */
    function avancar(p, escolhas) {
        var votos = c.votos.concat([{pauta: p.id, opcoes: escolhas.filter(function (o) { return !o.nulo; }).map(function (o) { return o.id; }), nulos: escolhas.filter(function (o) { return o.nulo; }).map(function (o) { return o.numero; })}]);
        if (c.i + 1 < pautas().length) {
            tocar(SOM_OK);
            definir({votos: votos, i: c.i + 1, dig: '', branco: false, escolhas: []});
            return;
        }
        definir({votos: votos, fase: 'grava'});
        gravar(votos);
    }

    function esperar(ms) {
        return new Promise(function (ok) { setTimeout(ok, ms); });
    }

    function tituloDaPauta(id) {
        for (var k = 0; k < D.pautas.length; k++) {
            if (D.pautas[k].id === id) {
                return D.pautas[k].titulo;
            }
        }
        return '';
    }

    function enviarUm(voto) {
        var corpo = new URLSearchParams();
        corpo.set('_token', D.csrf);
        voto.opcoes.forEach(function (id) { corpo.append('opcao[]', String(id)); });
        (voto.nulos || []).forEach(function (numero) { corpo.append('numero_nulo[]', numero); });
        return fetch(D.urlVotar.replace('__PAUTA__', String(voto.pauta)), {
            method: 'POST',
            body: corpo,
            credentials: 'same-origin',
            headers: {'Accept': 'application/json'}
        }).catch(function () {
            throw new Error(texto('erro_rede'));
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
                if (!r.ok || !j.ok) {
                    throw new Error(j.mensagem || texto('erro_generico'));
                }
                return j.comprovante || '';
            });
        });
    }

    /* Um voto por vez. A recusa de uma pauta (a mesa a encerrou, por exemplo) não impede as outras: todas são enviadas e,
       no fim, a tela diz qual não entrou e por quê. */
    function gravar(votos) {
        var sessao = c;
        var erros = [];
        var inicio = Date.now();
        var trabalho = Promise.resolve();
        if (!sessao.sim) {
            votos.forEach(function (v) {
                trabalho = trabalho.then(function () {
                    return enviarUm(v).then(function (codigo) {
                        votadas[v.pauta] = true;
                        if (codigo) {
                            sessao.comprovantes.push({pauta: tituloDaPauta(v.pauta), codigo: codigo});
                        }
                    }).catch(function (erro) {
                        erros.push((votos.length > 1 ? tituloDaPauta(v.pauta) + ': ' : '') + erro.message);
                    });
                });
            });
        }
        trabalho.then(function () {
            return esperar(Math.max(0, 1100 - (Date.now() - inicio)));
        }).then(function () {
            if (c !== sessao) {
                return;
            }
            if (erros.length > 0) {
                definir({fase: 'erro', erros: erros, votos: []});
                tocar([[196, 0.22]], 0.07);
                return;
            }
            definir({fase: 'fim', votos: []});
            tocar([[392, 0.2], [494, 0.2], [587, 0.34]], 0.08);
        });
    }

    /* ---- Abrir e fechar ---- */
    function abrir(simulacao, soVer) {
        if ((!simulacao && D.pautas.length === 0) || D.simulacao.length === 0) {
            return;
        }
        if (!c) {
            ultimoFoco = document.activeElement;
        }
        c = {fase: 'inicio', sim: !!simulacao, soVer: !!soVer, i: 0, dig: '', branco: false, escolhas: [], votos: [], ver: !!soVer, tocou: false, erros: [], comprovantes: []};
        raiz.hidden = false;
        document.body.classList.add('uAberta');
        desenhar();
        botoes.confirma.focus();
    }

    function fechar() {
        // Quem sai da "Próxima votação" pelo Voltar já votou em outra pauta: a lista também precisa se atualizar.
        var gravou = !!c && !c.sim && (c.fase === 'fim' || c.fase === 'erro' || Object.keys(votadas).length > 0);
        c = null;
        raiz.hidden = true;
        document.body.classList.remove('uAberta');
        if (gravou) {
            window.location.reload();
            return;
        }
        if (ultimoFoco && ultimoFoco.focus) {
            ultimoFoco.focus();
        }
    }

    /* ---- Ligações ---- */
    raiz.querySelectorAll('[data-u-tecla]').forEach(function (t) {
        var chave = t.getAttribute('data-u-tecla');
        if (/^[0-9]$/.test(chave)) {
            t.addEventListener('click', function () { digito(chave); });
        }
    });
    botoes.branco.addEventListener('click', branco);
    botoes.corrige.addEventListener('click', corrige);
    botoes.confirma.addEventListener('click', confirma);

    function atualizaSom() {
        var i = botaoSom.querySelector('i');
        i.className = 'bi ' + (som ? 'bi-volume-up' : 'bi-volume-mute');
        botaoSom.setAttribute('aria-label', som ? texto('som_desligar') : texto('som_ligar'));
    }
    botaoSom.addEventListener('click', function () {
        som = !som;
        atualizaSom();
    });
    atualizaSom();

    document.addEventListener('keydown', function (evento) {
        if (!c || evento.ctrlKey || evento.metaKey || evento.altKey) {
            return;
        }
        var naBotao = evento.target && evento.target.tagName === 'BUTTON';
        if (/^[0-9]$/.test(evento.key)) {
            evento.preventDefault();
            digito(evento.key);
        } else if (evento.key === 'b' || evento.key === 'B') {
            evento.preventDefault();
            branco();
        } else if (evento.key === 'Backspace' || evento.key === 'Delete') {
            evento.preventDefault();
            corrige();
        } else if (evento.key === 'Enter' && (!naBotao || evento.target.hasAttribute('data-u-tecla'))) {
            evento.preventDefault();
            confirma();
        }
    });

    document.querySelectorAll('[data-vc-abrir-cabine]').forEach(function (b) {
        b.addEventListener('click', function () { soDaPauta(b); abrir(false); });
    });
    document.querySelectorAll('[data-vc-abrir-simulacao]').forEach(function (b) {
        b.addEventListener('click', function () { soDaPauta(b); abrir(true); });
    });
    document.querySelectorAll('[data-vc-abrir-candidaturas]').forEach(function (b) {
        b.addEventListener('click', function () {
            soDaPauta(b);
            abrir(true, true);
        });
    });
})();
