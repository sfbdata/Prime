/* Toast do Push Processual (desenho 11): faixa escura no rodapé por 3,2 s. Os flashes do servidor viram toast. */
(function () {
    'use strict';
    var temporizador = null;

    function toast(mensagem) {
        var antigo = document.querySelector('.pp-toast');
        if (antigo) { antigo.remove(); }
        var div = document.createElement('div');
        div.className = 'pp-toast';
        div.setAttribute('role', 'status');
        div.classList.add('bj-tem-x-popup');
        div.appendChild(document.createTextNode(mensagem));
        // Pedido M4: o X só tira o toast da tela (o mesmo que esperar os 3,2 s).
        var x = document.createElement('button');
        x.type = 'button';
        x.className = 'bj-x-popup bj-x-popup--canto bj-x-popup--escuro';
        x.setAttribute('aria-label', 'Fechar');
        x.textContent = '\u00d7';
        x.addEventListener('click', function () { window.clearTimeout(temporizador); div.remove(); });
        div.appendChild(x);
        document.body.appendChild(div);
        window.clearTimeout(temporizador);
        temporizador = window.setTimeout(function () { div.remove(); }, 3200);
    }

    window.ppToast = toast;

    document.addEventListener('DOMContentLoaded', function () {
        var flashes = document.querySelectorAll('.app-content-header .alert');
        if (flashes.length === 0) { return; }
        var texto = Array.prototype.map.call(flashes, function (f) {
            var copia = f.cloneNode(true);
            copia.querySelectorAll('button').forEach(function (b) { b.remove(); });
            f.hidden = true;
            return copia.textContent.trim();
        }).filter(Boolean).join(' ');
        if (texto) { toast(texto); }
    });
}());
