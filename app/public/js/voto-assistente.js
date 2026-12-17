/* BlueJus Voto: assistente de 5 etapas, as que são um formulário (1 e 2), os campos da etapa 2 (Regras e prazo) e abertura da urna do passo Cargos. Mostra "Alterações ainda não salvas" na
   faixa do assistente (desenho 18, L254) assim que um campo muda e avisa o navegador antes de sair da página com
   alteração (beforeunload, como o editor do desenho). Enviar o formulário (qualquer botão do trilho ou do rodapé) grava
   e libera a saída. Sem JavaScript o formulário funciona do mesmo jeito. O passo Cargos tem o próprio controle
   (voto-assembleia.js, que grava as pautas ao sair). */
(function () {
    'use strict';

    /* "Ver na urna" (passo Cargos): a página recarrega com as pautas já gravadas e abre o treino da cabine (voto-cabine.js,
       carregado antes deste arquivo). O botão escondido é o mesmo "Simular votação" da aba Votar: nenhum voto é registrado. */
    var urna = document.querySelector('[data-voto-abrir-urna]');
    if (urna) {
        urna.click();
    }

    /* Etapa 3: o exemplo do nome muda entre cargo e pauta, junto com o tipo. */
    document.addEventListener('change', function (evento) {
        var tipo = evento.target.name === 'tipo' ? evento.target : null;
        var titulo = tipo && tipo.form ? tipo.form.querySelector('[name="titulo"][data-voto-ph-pauta]') : null;
        if (titulo) {
            titulo.placeholder = titulo.getAttribute(tipo.value === 'eleicao_cargo' ? 'data-voto-ph-pessoa' : 'data-voto-ph-pauta');
        }
    });

    var form = document.querySelector('form[data-voto-assistente-form]');
    if (!form) {
        return;
    }

    /* Etapa 2: "Programados no horário" mostra início e encerramento (vazios, começam em amanhã das 8h às 18h, como no
       desenho); "Conduzidos pela mesa" mostra a frase; o aviso aparece no voto aberto. */
    var modo = form.querySelector('[data-voto-regras-modo]');
    var sigilo = form.querySelector('[data-voto-regras-sigilo]');
    function amanha(hora) {
        var dia = new Date();
        dia.setDate(dia.getDate() + 1);
        function dois(n) {
            return (n < 10 ? '0' : '') + n;
        }

        return dia.getFullYear() + '-' + dois(dia.getMonth() + 1) + '-' + dois(dia.getDate()) + 'T' + dois(hora) + ':00';
    }
    if (modo) {
        modo.addEventListener('change', function () {
            var inicio = form.querySelector('[name="abre_em"]');
            var fim = form.querySelector('[name="encerra_em"]');
            form.querySelector('[data-voto-regras-horario]').hidden = modo.value !== 'horario';
            form.querySelector('[data-voto-regras-mesa]').hidden = modo.value !== 'mesa';
            if (modo.value === 'horario' && inicio.value === '' && fim.value === '') {
                inicio.value = amanha(8);
                fim.value = amanha(18);
            }
        });
    }
    /* Seguir para a frente com horário trocado ou vencido: a frase do desenho aparece no campo. Voltar e "Salvar e sair"
       não passam por aqui; a regra que vale continua no servidor. */
    if (modo) {
        form.addEventListener('click', function (evento) {
            var botao = evento.target.closest('button[name="depois"]');
            if (!botao) {
                return;
            }
            var inicio = form.querySelector('[name="abre_em"]');
            var fim = form.querySelector('[name="encerra_em"]');
            var confere = modo.value === 'horario' && ['passo-3', 'passo-4', 'passo-5'].indexOf(botao.value) >= 0;
            /* Rascunho antigo com horário que já passou e que ninguém mexeu segue livre, como no servidor. */
            var mudou = inicio.value !== inicio.defaultValue || fim.value !== fim.defaultValue;
            var recusa = '';
            if (confere && (!inicio.value || !fim.value || new Date(fim.value) <= new Date(inicio.value))) {
                recusa = inicio.getAttribute('data-voto-confira');
            } else if (confere && mudou && new Date(inicio.value) <= new Date()) {
                recusa = inicio.getAttribute('data-voto-futuro');
            }
            inicio.setCustomValidity(recusa);
        });
        form.addEventListener('input', function () {
            form.querySelector('[name="abre_em"]').setCustomValidity('');
        });
    }
    if (sigilo) {
        sigilo.addEventListener('change', function () {
            form.querySelector('[data-voto-regras-sigilo-aviso]').hidden = sigilo.value === '' || sigilo.value === 'secreto';
        });
    }

    var faixa = document.querySelector('[data-voto-sujo]');
    var sujo = false;
    var enviando = false;

    function marcar() {
        sujo = true;
        if (faixa) {
            faixa.hidden = false;
        }
    }

    form.addEventListener('input', marcar);
    form.addEventListener('change', marcar);
    form.addEventListener('submit', function () {
        enviando = true;
    });

    window.addEventListener('beforeunload', function (evento) {
        if (!sujo || enviando) {
            return;
        }
        evento.preventDefault();
        evento.returnValue = '';
    });

    /* Voltar pelo histórico com a página guardada (bfcache): a tela volta a aceitar o envio. */
    window.addEventListener('pageshow', function () {
        enviando = false;
    });
}());
