/* Janela que pede o cadastro da OAB no Push Processual (decisão A38): entra 2 s depois de abrir a tela e nunca por
   cima de outra janela (modal do Bootstrap, alerta do ponto, pop-up do espaço, janela do gênero): espera ela fechar.
   "Agora não", o X, o Esc e o clique fora fecham até o dia seguinte; "Cadastrar agora" também marca o dia e segue
   para o cadastro das OABs. A marca fica no localStorage, por pessoa e escritório (data-eu). Não bloqueia o uso. */
(function () {
    'use strict';

    const janela = document.querySelector('[data-janela-oab]');
    if (!janela) {
        return;
    }
    const chave = 'bj-oab-monitorada:' + janela.dataset.eu;
    const hoje = new Date().toLocaleDateString('sv-SE');
    const OUTRAS = '.modal.show, #modalAlertaPonto.show, .es-ov:not([hidden]), [data-janela-genero]:not([hidden])';

    function vistaHoje() {
        try { return localStorage.getItem(chave) === hoje; } catch (e) { return false; /* sem storage: mostra */ }
    }
    function marcarHoje() {
        try { localStorage.setItem(chave, hoje); } catch (e) { /* sem storage: só fecha */ }
    }
    if (vistaHoje()) {
        return;
    }

    function mostrar() {
        if (document.querySelector(OUTRAS)) {
            setTimeout(mostrar, 1500);

            return;
        }
        antes = document.activeElement;
        janela.hidden = false;
        // aria-modal: o foco entra na janela (no "Cadastrar agora") e volta para onde estava ao fechar.
        const principal = janela.querySelector('[data-jo-cadastrar]');
        if (principal) {
            principal.focus();
        }
    }
    let antes = null;
    setTimeout(mostrar, 2000);

    function fechar() {
        marcarHoje();
        janela.hidden = true;
        if (antes && antes.focus && antes.isConnected) {
            antes.focus();
        }
    }

    janela.addEventListener('click', (e) => {
        if (e.target === janela || (e.target.closest && e.target.closest('[data-jo-fechar]'))) {
            fechar();

            return;
        }
        if (e.target.closest && e.target.closest('[data-jo-cadastrar]')) {
            marcarHoje();
        }
    });

    document.addEventListener('keydown', (e) => {
        // Com outra janela aberta por cima (abriu depois desta), o Esc é dela.
        if (e.key === 'Escape' && !janela.hidden && !document.querySelector(OUTRAS)) {
            fechar();
        }
    });
})();
