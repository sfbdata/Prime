/* BlueJus Voto: etapa 1 do assistente (desenho 18 de 16/12). Escolher a categoria troca o rótulo e o exemplo da entidade, o
   exemplo da pauta e o aviso; "Personalizar" abre as outras categorias; o Voto simples troca os rótulos, o trilho e esconde
   "Outras pautas"; escolher um rascunho na lista "Assembleia" esconde o nome; as linhas de pauta entram e saem; a prévia
   acompanha o que se digita; e o campo da vez fica laranja até o "Continuar" liberar. Os textos vêm dos data-* da página e
   o servidor confere tudo de novo. Sem JavaScript o formulário grava do mesmo jeito. */
(function () {
    'use strict';

    var form = document.querySelector('form[data-voto-etapa-1]');
    if (!form) {
        return;
    }

    function um(seletor) {
        return form.querySelector(seletor);
    }
    function todos(seletor) {
        return Array.prototype.slice.call(form.querySelectorAll(seletor));
    }

    var entidade = um('[name="entidade"]');
    var nome = um('[name="titulo"]');
    var primeira = um('[data-voto-primeira-pauta]');
    var rascunho = um('[data-voto-rascunho]');
    var linhas = um('[data-voto-outras-linhas]');
    var modelo = um('[data-voto-outra-pauta-modelo]');
    var personalizar = um('[data-voto-personalizar]');
    var tipos = um('[data-voto-personalizar-tipos]');
    var continuar = um('[data-voto-continuar]');
    var exemplos = modelo ? JSON.parse(modelo.getAttribute('data-exemplos')) : [];
    var entidadeDigitada = null;

    function escolhida() {
        return um('[name="cenario"]:checked');
    }
    function simples() {
        var radio = escolhida();
        return !!radio && radio.hasAttribute('data-simples');
    }
    function opcaoDoRascunho() {
        return rascunho && rascunho.value !== '' ? rascunho.options[rascunho.selectedIndex] : null;
    }
    function vazio(campo) {
        return !campo || campo.value.trim() === '';
    }
    function outras() {
        return linhas ? Array.prototype.slice.call(linhas.querySelectorAll('[data-voto-outra-pauta]')) : [];
    }

    /* O campo da vez: entidade, nome da assembleia (se for nova) e a 1ª pauta. Os três prontos liberam o "Continuar". */
    function guiar() {
        var daVez = [entidade, opcaoDoRascunho() ? null : nome, primeira].filter(function (campo) {
            return campo && vazio(campo);
        })[0] || null;
        [entidade, nome, primeira].forEach(function (campo) {
            if (campo) {
                campo.closest('.vL').classList.toggle('vGuia', campo === daVez);
            }
        });
        if (continuar) {
            continuar.classList.toggle('vNext', daVez === null);
        }
    }

    function mostrar() {
        var opcao = opcaoDoRascunho();
        var titulo = opcao ? opcao.textContent.trim() : nome.value.trim();
        var campoNome = um('[data-voto-aparece-nome]');
        var campoPauta = um('[data-voto-aparece-pauta]');
        campoNome.textContent = titulo || campoNome.getAttribute('data-vazio');
        campoPauta.textContent = primeira.value.trim() || campoPauta.getAttribute('data-vazio');

        var extras = outras();
        var comNome = um('[data-voto-outras-pautas]').hidden ? 0 : extras.filter(function (linha) {
            return !vazio(linha.querySelector('.vF'));
        }).length;
        var mais = um('[data-voto-aparece-mais]');
        mais.textContent = comNome === 0 ? '' : (comNome === 1 ? mais.getAttribute('data-uma') : mais.getAttribute('data-varias').replace('{n}', String(comNome)));
        var resumo = um('[data-voto-resumo-pautas]');
        resumo.textContent = extras.length === 0 ? resumo.getAttribute('data-uma') : resumo.getAttribute('data-varias').replace('{n}', String(extras.length + 1));
        extras.forEach(function (linha, i) {
            linha.querySelector('[data-voto-ordem]').textContent = (i + 2) + 'ª';
            linha.querySelector('.vF').placeholder = exemplos[i % exemplos.length] || '';
        });
        guiar();
    }

    function trocarCategoria() {
        var radio = escolhida();
        if (!radio) {
            return;
        }
        var dePersonalizar = !!tipos && tipos.contains(radio);
        todos('[data-voto-cenarios] label.vCat').forEach(function (botao) {
            botao.classList.toggle('vCatOn', botao.contains(radio));
        });
        if (personalizar) {
            personalizar.classList.toggle('vCatOn', dePersonalizar);
            personalizar.setAttribute('aria-expanded', dePersonalizar ? 'true' : 'false');
            tipos.hidden = !dePersonalizar;
        }
        um('[data-voto-cenario-entidade]').textContent = radio.getAttribute('data-entidade');
        um('[data-voto-cenario-ajuda]').textContent = radio.getAttribute('data-ajuda');
        entidade.placeholder = radio.getAttribute('data-entidade-exemplo');
        primeira.placeholder = radio.getAttribute('data-pauta-exemplo');

        var eSimples = simples();
        todos('[data-voto-troca]').forEach(function (texto) {
            texto.textContent = texto.getAttribute(eSimples ? 'data-simples' : 'data-comum');
        });
        todos('[data-voto-troca-exemplo]').forEach(function (campo) {
            campo.placeholder = campo.getAttribute(eSimples ? 'data-simples' : 'data-comum');
        });
        todos('[data-voto-trilho]').forEach(function (trilho) {
            trilho.hidden = (trilho.getAttribute('data-voto-trilho') === 'simples') !== eSimples;
        });
        /* Pauta que já está gravada continua à vista mesmo no Voto simples: nada some sem a pessoa remover. */
        um('[data-voto-outras-pautas]').hidden = eSimples && !outras().some(function (linha) {
            return linha.querySelector('.vF').name !== 'pauta_nova[]';
        });
        mostrar();
    }

    function trocarRascunho() {
        var opcao = opcaoDoRascunho();
        var campo = um('[data-voto-nome]');
        campo.hidden = !!opcao;
        nome.required = !opcao;
        um('[data-voto-rascunho-dica]').hidden = !opcao;
        entidade.readOnly = !!opcao;
        entidade.required = !opcao;
        if (opcao) {
            if (entidadeDigitada === null) {
                entidadeDigitada = entidade.value;
            }
            entidade.value = opcao.getAttribute('data-entidade');
            var radio = um('[name="cenario"][value="' + opcao.getAttribute('data-cenario') + '"]');
            if (radio) {
                radio.checked = true;
            }
        } else if (entidadeDigitada !== null) {
            entidade.value = entidadeDigitada;
            entidadeDigitada = null;
        }
        trocarCategoria();
    }

    form.addEventListener('change', function (evento) {
        if (evento.target === rascunho) {
            trocarRascunho();
        } else if (evento.target.name === 'cenario') {
            /* O rascunho tem a própria categoria: escolher outra volta para "Nova assembleia". */
            if (opcaoDoRascunho()) {
                rascunho.value = '';
                trocarRascunho();
            } else {
                trocarCategoria();
            }
        }
    });
    form.addEventListener('input', mostrar);

    if (personalizar) {
        personalizar.addEventListener('click', function () {
            if (tipos.contains(escolhida())) {
                return;
            }
            var livre = um('[name="cenario"][value="livre"]');
            livre.checked = true;
            livre.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }

    form.addEventListener('click', function (evento) {
        var remover = evento.target.closest('[data-voto-remover-pauta]');
        if (remover) {
            var id = remover.getAttribute('data-voto-remover-pauta');
            if (id) {
                var campo = document.createElement('input');
                campo.type = 'hidden';
                campo.name = 'pauta_remover[]';
                campo.value = id;
                linhas.after(campo);
            }
            remover.closest('[data-voto-outra-pauta]').remove();
            form.dispatchEvent(new Event('change', { bubbles: true }));
            mostrar();
            um('[data-voto-adicionar-pauta]').focus();
        } else if (evento.target.closest('[data-voto-adicionar-pauta]')) {
            linhas.appendChild(modelo.content.firstElementChild.cloneNode(true));
            mostrar();
            linhas.lastElementChild.querySelector('.vF').focus();
        }
    });

    /* Seguir com um campo em branco: a frase do desenho aparece no campo. "Salvar e sair" (formnovalidate) grava como está. */
    form.addEventListener('click', function (evento) {
        if (!evento.target.closest('button[name="depois"]')) {
            return;
        }
        todos('[data-voto-falta]').forEach(function (campo) {
            var conta = !campo.closest('[hidden]') && !campo.readOnly;
            campo.setCustomValidity(conta && vazio(campo) ? campo.getAttribute('data-voto-falta') : '');
        });
    });
    form.addEventListener('input', function (evento) {
        if (evento.target.hasAttribute('data-voto-falta')) {
            evento.target.setCustomValidity('');
        }
    });

    /* Campo recusado pelo navegador dentro de "Mais opções" fechado: abre para a pessoa ver qual é. */
    form.addEventListener('invalid', function (evento) {
        var recolhido = evento.target.closest('details');
        if (recolhido) {
            recolhido.open = true;
        }
    }, true);

    if (rascunho && opcaoDoRascunho()) {
        trocarRascunho();
    } else {
        trocarCategoria();
    }
}());
