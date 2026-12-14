/* Relatório de contas do Master Med (desenho 21, `relatorio()`, L725-730): a página abre em outra aba e chama a
   impressão sozinha, 400 ms depois de carregar (como no desenho). Script externo, sem nada inline (CSP restrita da rota). */
(function () {
    'use strict';
    window.addEventListener('load', function () {
        window.setTimeout(function () { window.print(); }, 400);
    });
})();
