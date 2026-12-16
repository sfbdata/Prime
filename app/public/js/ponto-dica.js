/**
 * Dica do ícone sozinho da Folha de Ponto (`.pe-dica`: a rede do escritório, "Em andamento" e o "*" do ajuste; folha
 * limpa, 16/12/2026), na /ponto e na ficha do gestor, inclusive a de quem saiu da equipe: as duas carregam este arquivo
 * pelo ponto/_folha_table.html.twig.
 *
 * É a dica do Bootstrap, criada no primeiro uso: aparece ao passar o mouse, no foco do teclado e no toque; some ao sair,
 * ao tocar fora e com Esc. O toque pede dois cuidados do iPhone: ele só gera o clique em elemento com `cursor: pointer`
 * (regra `hover: none` do ponto-eletronico.css), e não tira o foco ao tocar fora. Por isso o clique dá o foco, e o toque
 * fora fecha a dica aqui. Sem o Bootstrap, fica o `title` do navegador.
 *
 * Tudo por delegação no documento: depois da batida a /ponto troca o cartão da folha. A dica aberta de um ícone que saiu
 * da tela também fecha, no toque ou no movimento seguinte.
 */
(function () {
    'use strict';

    if (window.PontoDica) {
        return;
    }

    let aberta = null;

    function iconeDe(evento) {
        return evento.target instanceof Element ? evento.target.closest('.pe-dica') : null;
    }

    function dicaDe(icone) {
        return window.bootstrap && window.bootstrap.Tooltip ? window.bootstrap.Tooltip.getInstance(icone) : null;
    }

    function preparar(evento) {
        if (aberta && !document.contains(aberta)) {
            fechar();
        }
        const icone = iconeDe(evento);
        if (!icone || !window.bootstrap || !window.bootstrap.Tooltip || dicaDe(icone)) {
            return;
        }
        new window.bootstrap.Tooltip(icone, { trigger: 'hover focus', placement: 'top', container: 'body' }).show();
    }

    function fechar() {
        const dica = aberta ? dicaDe(aberta) : null;
        aberta = null;
        if (dica) {
            dica.hide();
        }
    }

    document.addEventListener('mouseover', preparar);
    document.addEventListener('focusin', preparar);

    document.addEventListener('show.bs.tooltip', function (evento) {
        const icone = iconeDe(evento);
        if (icone) {
            aberta = icone;
        }
    });

    document.addEventListener('click', function (evento) {
        const icone = iconeDe(evento);
        if (icone) {
            icone.focus();
        }
    });

    document.addEventListener('touchstart', function (evento) {
        if (aberta && iconeDe(evento) !== aberta) {
            // Sem o foco, o próximo toque no mesmo ícone abre a dica de novo.
            aberta.blur();
            fechar();
        }
    }, { passive: true });

    document.addEventListener('keydown', function (evento) {
        if (evento.key === 'Escape') {
            fechar();
        }
    });

    window.PontoDica = { fechar: fechar };
})();
