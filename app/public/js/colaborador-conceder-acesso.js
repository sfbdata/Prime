/* "Conceder acesso a uma pasta" na aba Acessos da edição do colaborador (spec editar-colaborador-desenho-20 §7, D5).
   Digitar busca as pastas (número, cliente ou ação) e mostra a lista; escolher uma preenche o id escondido e libera
   o botão Conceder. Digitar de novo desfaz a escolha. Esc fecha a lista. O servidor confere tudo de novo no POST. */
(function () {
    'use strict';

    var form = document.querySelector('form[data-conceder]');
    if (!form) { return; }

    var busca = form.querySelector('[data-conceder-busca]');
    var lista = form.querySelector('[data-conceder-lista]');
    var campoId = form.querySelector('[data-conceder-id]');
    var botao = form.querySelector('[data-conceder-botao]');
    var espera = null;
    var pedido = 0;

    function fechar() {
        lista.hidden = true;
        busca.setAttribute('aria-expanded', 'false');
    }

    function escolher(pasta) {
        campoId.value = String(pasta.id);
        busca.value = pasta.texto;
        botao.disabled = false;
        fechar();
    }

    function desenhar(pastas) {
        lista.textContent = '';
        if (pastas.length === 0) {
            var vazio = document.createElement('li');
            vazio.className = 'conceder-vazio';
            vazio.textContent = form.dataset.txtNenhuma;
            lista.appendChild(vazio);
        }
        pastas.forEach(function (pasta) {
            var item = document.createElement('li');
            var opcao = document.createElement('button');
            opcao.type = 'button';
            opcao.setAttribute('role', 'option');
            opcao.textContent = pasta.texto;
            opcao.addEventListener('click', function () { escolher(pasta); });
            item.appendChild(opcao);
            lista.appendChild(item);
        });
        lista.hidden = false;
        busca.setAttribute('aria-expanded', 'true');
    }

    function buscar() {
        var meu = ++pedido;
        var url = form.dataset.urlBusca + '?q=' + encodeURIComponent(busca.value.trim());
        fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : { results: [] }; })
            .then(function (d) { if (meu === pedido) { desenhar(d.results || []); } })
            .catch(function () { if (meu === pedido) { desenhar([]); } });
    }

    busca.addEventListener('input', function () {
        campoId.value = '';
        botao.disabled = true;
        clearTimeout(espera);
        espera = setTimeout(buscar, 250);
    });
    busca.addEventListener('focus', function () {
        if (campoId.value === '' && lista.hidden) { buscar(); }
    });
    busca.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { fechar(); }
        if (e.key === 'Enter' && campoId.value === '') { e.preventDefault(); }
    });
    document.addEventListener('click', function (e) {
        if (!form.contains(e.target)) { fechar(); }
    });
}());
