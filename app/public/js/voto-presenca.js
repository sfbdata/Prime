/* BlueJus Voto: presença pela cédula (spec voto-presenca-1612, 6.3). O primeiro gesto da pessoa na página manda um POST
   com a presença da unidade. Só age se o servidor pôs data-vc-presenca-url na linha: assembleia em andamento, unidade
   apta e ainda não presente. Abrir a página não conta (o antivírus do e-mail também abre), nem mouse passando, foco ou o
   scroll que o navegador faz sozinho. Nunca atrasa nem impede o voto: ninguém espera a resposta. */
(function () {
    'use strict';

    var TENTATIVAS = 5;
    var GESTOS = ['pointerdown', 'click', 'keydown', 'wheel', 'touchmove'];
    var linha = document.querySelector('[data-vc-presenca-url]');
    if (!linha || !window.fetch) { return; }
    var feitas = 0;
    var enviando = false;

    function parar() {
        GESTOS.forEach(function (g) { document.removeEventListener(g, gesto, true); });
    }

    function pronta(dados) {
        if (!dados || dados.registrada !== true) { return false; }
        linha.textContent = linha.getAttribute('data-vc-presenca-texto').replace('{hora}', dados.em);
        parar();

        return true;
    }

    function gesto(evento) {
        if (!evento.isTrusted || enviando) { return; }
        enviando = true;
        feitas += 1;
        if (feitas >= TENTATIVAS) { parar(); }
        var corpo = new URLSearchParams();
        corpo.set('_token', linha.getAttribute('data-vc-presenca-csrf'));
        // keepalive: o gesto pode ser o próprio clique que envia o voto e troca de página.
        fetch(linha.getAttribute('data-vc-presenca-url'), {
            method: 'POST', body: corpo, credentials: 'same-origin', keepalive: true, headers: { Accept: 'application/json' }
        }).then(function (r) { return r.ok ? r.json() : null; }).then(pronta).catch(function () { return false; }).then(function () { enviando = false; });
    }

    GESTOS.forEach(function (g) { document.addEventListener(g, gesto, { capture: true, passive: true }); });
})();
