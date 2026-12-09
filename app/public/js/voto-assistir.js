/* BlueJus Voto: "Assistir ao vivo" (desenho 18, vivoHtml/vivoAbrir). Botão Projetar (modo projeção + tela cheia) e
   atualização dos números pelo JSON voto_assembleia_assistir_dados a cada 5 s, sem recarregar (a tela cheia continua).
   Se a consulta falhar, mantém o último estado e tenta de novo. Sem JS a página renderizada no servidor continua completa. */
(function () {
    'use strict';

    var raiz = document.querySelector('[data-assistir]');
    var botao = document.getElementById('proj');

    function sincronizar() {
        var ativo = document.body.classList.contains('pj');
        if (botao) { botao.textContent = botao.getAttribute(ativo ? 'data-sair' : 'data-projetar'); }
    }

    if (botao) {
        botao.addEventListener('click', function () {
            var ativo = document.body.classList.toggle('pj');
            sincronizar();
            try {
                if (ativo) { if (document.documentElement.requestFullscreen) { document.documentElement.requestFullscreen(); } }
                else if (document.fullscreenElement) { document.exitFullscreen(); }
            } catch (e) { /* o navegador pode negar */ }
        });
        /* Esc do navegador sai da tela cheia: desfaz a projeção para o botão não ficar dessincronizado. */
        document.addEventListener('fullscreenchange', function () {
            if (!document.fullscreenElement && document.body.classList.contains('pj')) {
                document.body.classList.remove('pj');
                sincronizar();
            }
        });
    }

    if (!raiz) { return; }
    var url = raiz.getAttribute('data-dados');
    var modeloCron = raiz.getAttribute('data-modelo-cron') || '';

    function el(nome) { return raiz.querySelector('[data-assistir-' + nome + ']'); }
    function texto(nome, valor) { var e = el(nome); if (e) { e.textContent = valor; } }

    function formatar(segundos) {
        var m = Math.floor(segundos / 60), s = segundos % 60;
        return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
    }

    function pintarCron(c) {
        var s = c.getAttribute('data-segundos');
        if (s !== null) { c.textContent = modeloCron.replace('{tempo}', formatar(Math.max(0, parseInt(s, 10)))); }
    }

    function aplicar(d) {
        texto('chip', d.chip);
        var chip = el('chip');
        if (chip && d.chipCor) { chip.style.background = d.chipCor; }
        texto('votantes', d.votantes);
        texto('aptos', d.aptos);
        texto('percentual', d.percentual);
        var barra = el('barra');
        if (barra) { barra.style.width = d.largura + '%'; }
        var marca = el('marca');
        if (marca) {
            marca.hidden = d.quorumMarca === null;
            marca.style.left = (d.quorumMarca === null ? 0 : d.quorumMarca) + '%';
        }
        var q = el('quorum');
        if (q) { q.hidden = d.quorumTexto === null; q.textContent = d.quorumTexto || ''; q.classList.toggle('ok', !!d.quorumOk); }
        texto('atualizado', d.atualizado);

        var cron = el('cron');
        if (d.cronometro === null) {
            if (cron) { cron.remove(); }
        } else {
            if (!cron) {
                cron = document.createElement('p');
                cron.className = 'voto-assistir-cron';
                cron.setAttribute('data-assistir-cron', '');
                raiz.insertBefore(cron, raiz.querySelector('small'));
            }
            if (d.cronometro.segundos === null) { cron.removeAttribute('data-segundos'); }
            else { cron.setAttribute('data-segundos', d.cronometro.segundos); }
            cron.textContent = d.cronometro.texto;
        }

        var lista = el('nominal');
        if (!d.nominal || d.nominal.length === 0) {
            if (lista) { lista.remove(); }
        } else {
            if (!lista) {
                lista = document.createElement('div');
                lista.className = 'nominal';
                lista.setAttribute('data-assistir-nominal', '');
                raiz.insertBefore(lista, raiz.querySelector('small'));
            }
            while (lista.firstChild) { lista.removeChild(lista.firstChild); }
            d.nominal.forEach(function (l) {
                var linha = document.createElement('div');
                linha.appendChild(document.createElement('span')).textContent = l.nome;
                linha.appendChild(document.createElement('b')).textContent = l.voto;
                lista.appendChild(linha);
            });
        }

        var res = el('res');
        if (d.resultado === null) {
            if (res) { res.remove(); }
        } else {
            if (!res) {
                res = document.createElement('div');
                res.className = 'res';
                res.setAttribute('data-assistir-res', '');
                res.appendChild(document.createElement('span')).textContent = raiz.getAttribute('data-rotulo-resultado') || '';
                res.appendChild(document.createElement('b'));
                raiz.insertBefore(res, raiz.querySelector('.g'));
            }
            res.querySelector('b').textContent = d.resultado;
        }
    }

    var emVoo = false;

    function consultar() {
        if (emVoo) { return; }
        emVoo = true;
        fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.json(); })
            .then(aplicar)
            .catch(function () { /* resposta ruim ou rede fora: mantém o último estado; tenta de novo no próximo ciclo */ })
            .then(function () { emVoo = false; });
    }

    /* Cronômetro corre no navegador a cada segundo; o servidor corrige a cada 5 s. */
    setInterval(function () {
        var c = el('cron');
        if (c && c.getAttribute('data-segundos') !== null) {
            c.setAttribute('data-segundos', Math.max(0, parseInt(c.getAttribute('data-segundos'), 10) - 1));
            pintarCron(c);
        }
    }, 1000);
    setInterval(function () { if (!document.hidden) { consultar(); } }, 5000);
}());
