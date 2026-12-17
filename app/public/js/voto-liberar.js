/* BlueJus Voto: a janela "Liberar pautas" (desenho 18 de 16/12, _janela_liberar_pautas). "Todas" e "Nenhuma" marcam em
   conjunto; a linha "{m} de {n} marcada(s)" e o botão acompanham; sem nenhuma marcada, o envio para aqui com o aviso
   vermelho (o servidor recusa também). Carregar ANTES de voto-telao.js, que envia o formulário. */
(function () {
    'use strict';

    function caixas(form) { return Array.prototype.slice.call(form.querySelectorAll('[data-voto-pauta-marcada]')); }

    function contar(form) {
        var m = caixas(form).filter(function (c) { return c.checked; }).length;
        var linha = form.querySelector('[data-voto-marcadas]');
        var rotulo = form.querySelector('[data-voto-liberar-rotulo]');
        if (linha) { linha.textContent = linha.getAttribute('data-modelo').replace('{m}', m); }
        if (rotulo) { rotulo.textContent = m > 1 ? rotulo.getAttribute('data-varias').replace('{m}', m) : rotulo.getAttribute('data-uma'); }
        return m;
    }

    function avisar(texto) {
        var lugar = document.querySelector('[data-voto-toasts]');
        if (!lugar) { return; }
        var toast = document.createElement('div');
        toast.className = 'voto-toast voto-toast-erro';
        toast.setAttribute('role', 'status');
        toast.textContent = texto;
        lugar.replaceChildren(toast);
        setTimeout(function () { toast.remove(); }, 3600);
    }

    document.addEventListener('click', function (ev) {
        var botao = ev.target.closest('[data-voto-marcar]');
        if (!botao) { return; }
        var form = botao.closest('form');
        caixas(form).forEach(function (c) { c.checked = botao.getAttribute('data-voto-marcar') === 'todas'; });
        contar(form);
    });

    document.addEventListener('change', function (ev) {
        if (ev.target.matches && ev.target.matches('[data-voto-pauta-marcada]')) { contar(ev.target.closest('form')); }
    });

    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (!(form instanceof HTMLFormElement) || !form.matches('[data-mesa="liberar"]')) { return; }
        if (caixas(form).length > 0 && contar(form) === 0) {
            ev.preventDefault();
            ev.stopImmediatePropagation();
            avisar(form.getAttribute('data-t-vazio'));
        }
    });
}());
