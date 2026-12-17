/* X do aviso de manutenção (pedido M4 do dono, 17/12): só esconde o aviso, e só nesta aba (sessionStorage). A chave é
   o próprio texto do aviso: quando o Master escreve outro, ele volta a aparecer. Carrega logo depois do aviso, sem defer,
   para esconder antes de o aviso ser pintado. */
(function () {
    'use strict';
    var aviso = document.querySelector('[data-aviso-manutencao]');
    if (!aviso) { return; }
    var CHAVE = 'bj_aviso_manutencao_fechado';
    var texto = (aviso.querySelector('.ae-texto') || aviso).textContent.replace(/\s+/g, ' ').trim();

    function lido() {
        try { return window.sessionStorage.getItem(CHAVE); } catch (e) { return null; }
    }

    if (lido() === texto) { aviso.hidden = true; return; }

    var botao = aviso.querySelector('[data-fechar-aviso-manutencao]');
    if (botao) {
        botao.addEventListener('click', function () {
            try { window.sessionStorage.setItem(CHAVE, texto); } catch (e) { /* sem sessionStorage: fecha só desta vez */ }
            aviso.hidden = true;
        });
    }
}());
