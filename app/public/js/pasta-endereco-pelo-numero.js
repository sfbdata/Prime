/* Barra de endereço com o NÚMERO da pasta (pedido M2, 17/12/2026).
   A tela abriu por /pasta/{id} (link de e-mail, notificação, favorito, histórico antigos). Quando o número da pasta
   é único e a pasta está viva no escritório, o servidor entrega em data-endereco o caminho /pasta/numero/{número}
   e este arquivo só troca o endereço mostrado, sem recarregar e sem nova entrada no histórico. Query (?aba=, ?meta=,
   ?pex=) e âncora (#tarefas) ficam como estão. F5, nova aba e Voltar seguem valendo: os dois caminhos abrem a mesma
   pasta, com as mesmas permissões. */
(function () {
    'use strict';
    var marca = document.currentScript;
    if (!marca || !window.history || typeof window.history.replaceState !== 'function') { return; }
    var destino = marca.getAttribute('data-endereco') || '';
    // Só caminho do próprio sistema: nunca troca para outro lugar.
    if (destino.charAt(0) !== '/' || destino.charAt(1) === '/') { return; }
    if (window.location.pathname === destino) { return; }
    try {
        window.history.replaceState(window.history.state, '', destino + window.location.search + window.location.hash);
    } catch (e) { /* o navegador recusou: o endereço antigo continua valendo */ }
})();
