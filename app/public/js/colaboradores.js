/* Tela "Colaboradores" (desenho 20 - Colaboradores - VS 30.11.26, pedido M8.1): busca por nome, e-mail ou código
   (sem acento e sem caixa), filtro por perfil, ordenação pelos títulos (padrão: código crescente), linhas zebradas
   só entre as visíveis, a seção "Desligados" que abre e fecha, e a linha inteira que leva à edição (clique ou Enter). */
(function () {
    'use strict';

    function iniciar() {
        var raiz = document.querySelector('[data-colab]');
        if (!raiz) {
            return;
        }
        var busca = raiz.querySelector('[data-busca]');
        var perfil = raiz.querySelector('[data-perfil]');
        var ativos = raiz.querySelector('[data-ativos]');
        var desligados = raiz.querySelector('[data-desligados]');
        var vazioAtivos = raiz.querySelector('[data-vazio-ativos]');
        var vazioDesligados = raiz.querySelector('[data-vazio-desligados]');
        var botaoDes = raiz.querySelector('[data-des]');
        var corpoDes = raiz.querySelector('[data-des-corpo]');
        var tituloDes = raiz.querySelector('[data-des-titulo]');
        var dicaDes = raiz.querySelector('[data-des-dica]');
        var titulos = raiz.querySelectorAll('.th > button[data-ord]');
        var ordem = {campo: 'cod', direcao: 'asc'};

        function normalizar(texto) {
            return String(texto || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
        }

        function passa(linha, termo, perfilEscolhido) {
            var alvo = normalizar(linha.dataset.nome + ' ' + linha.dataset.email + ' ' + linha.dataset.cod);
            return (!termo || alvo.indexOf(termo) !== -1) && (!perfilEscolhido || linha.dataset.perfil === perfilEscolhido);
        }

        function ordenar(lista) {
            var linhas = Array.prototype.slice.call(lista.children);
            linhas.sort(function (a, b) {
                var x = a.dataset[ordem.campo] || '';
                var y = b.dataset[ordem.campo] || '';
                var r = ordem.campo === 'data'
                    ? (x < y ? -1 : (x > y ? 1 : 0))
                    : x.localeCompare(y, 'pt-BR', {numeric: true, sensitivity: 'base'});
                return ordem.direcao === 'asc' ? r : -r;
            });
            linhas.forEach(function (linha) { lista.appendChild(linha); });
        }

        function filtrar(lista, vazio) {
            var termo = normalizar(busca.value.trim());
            var perfilEscolhido = perfil.value;
            var visiveis = 0;
            Array.prototype.forEach.call(lista.children, function (linha) {
                var mostra = passa(linha, termo, perfilEscolhido);
                linha.hidden = !mostra;
                linha.classList.toggle('par', mostra && visiveis % 2 === 1);
                if (mostra) {
                    visiveis++;
                }
            });
            vazio.hidden = visiveis > 0;
            return visiveis;
        }

        function atualizar() {
            filtrar(ativos, vazioAtivos);
            var n = filtrar(desligados, vazioDesligados);
            tituloDes.textContent = raiz.dataset.txtDesligados.replace('{n}', String(n));
        }

        function aplicarOrdem() {
            titulos.forEach(function (t) {
                t.classList.toggle('asc', t.dataset.ord === ordem.campo && ordem.direcao === 'asc');
                t.classList.toggle('desc', t.dataset.ord === ordem.campo && ordem.direcao === 'desc');
            });
            ordenar(ativos);
            atualizar();
        }

        titulos.forEach(function (t) {
            t.addEventListener('click', function () {
                ordem = {
                    campo: t.dataset.ord,
                    direcao: ordem.campo === t.dataset.ord && ordem.direcao === 'asc' ? 'desc' : 'asc',
                };
                aplicarOrdem();
                ordenar(desligados);
                atualizar();
            });
        });

        busca.addEventListener('input', atualizar);
        perfil.addEventListener('change', atualizar);

        botaoDes.addEventListener('click', function () {
            var abrir = botaoDes.getAttribute('aria-expanded') !== 'true';
            botaoDes.setAttribute('aria-expanded', abrir ? 'true' : 'false');
            corpoDes.hidden = !abrir;
            var seta = botaoDes.querySelector('i');
            seta.className = 'bi bi-chevron-' + (abrir ? 'down' : 'right');
            dicaDes.textContent = abrir ? raiz.dataset.txtOcultar : raiz.dataset.txtVer;
        });

        ativos.addEventListener('click', function (e) {
            if (e.target.closest('a, button')) {
                return;
            }
            var linha = e.target.closest('.tr[data-href]');
            if (linha) {
                window.location.href = linha.dataset.href;
            }
        });
        ativos.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && e.target.classList && e.target.classList.contains('tr') && e.target.dataset.href) {
                window.location.href = e.target.dataset.href;
            }
        });

        /* Os desligados ficam na ordem do servidor (saída mais recente primeiro) até alguém escolher uma coluna. */
        aplicarOrdem();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', iniciar);
    } else {
        iniciar();
    }
}());
