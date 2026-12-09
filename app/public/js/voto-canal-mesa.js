/* BlueJus Voto: "Canal com a mesa" (desenho 18 de 09/12/26).
   - Botão e item de menu "Falar com a mesa" da linha do Acompanhar ([data-voto-falar-mesa="<pauta>"]): escolhe a votação
     no cartão, leva o foco à mensagem e avisa "Escreva a mensagem no canal com a mesa, abaixo." (toast azul do desenho).
   - Enviar, Responder e Encaminhar ficam desabilitados com o campo vazio, como no desenho ([data-voto-canal-exige]). */
(function () {
    'use strict';

    var TEMPO_DO_TOAST = 3600;

    function avisar(texto) {
        var caixa = document.querySelector('[data-voto-toasts]');
        if (!caixa || !texto) {
            return;
        }
        var toast = document.createElement('div');
        toast.className = 'voto-toast voto-toast-info';
        toast.setAttribute('role', 'status');
        toast.textContent = texto;
        caixa.appendChild(toast);
        window.setTimeout(function () {
            if (toast.parentNode) {
                toast.parentNode.removeChild(toast);
            }
        }, TEMPO_DO_TOAST);
    }

    function conferir(form) {
        var botao = form.querySelector('[data-voto-canal-exige]');
        if (!botao) {
            return;
        }
        var campos = botao.getAttribute('data-voto-canal-exige').split(',');
        var cheio = campos.every(function (nome) {
            var campo = form.elements[nome];
            return campo && campo.value.trim() !== '';
        });
        botao.disabled = !cheio;
    }

    document.addEventListener('input', function (ev) {
        var form = ev.target.closest && ev.target.closest('form[data-voto-canal-form]');
        if (form) {
            conferir(form);
        }
    });
    document.addEventListener('change', function (ev) {
        var form = ev.target.closest && ev.target.closest('form[data-voto-canal-form]');
        if (form) {
            conferir(form);
        }
    });

    document.addEventListener('click', function (ev) {
        var gatilho = ev.target.closest && ev.target.closest('[data-voto-falar-mesa]');
        if (!gatilho) {
            return;
        }
        var cartao = document.getElementById('canal-da-mesa');
        if (!cartao) {
            return;
        }
        var form = cartao.querySelector('form[data-voto-canal-enviar]');
        var votacao = form ? form.elements.pauta : null;
        if (votacao) {
            votacao.value = gatilho.getAttribute('data-voto-falar-mesa');
        }
        if (form) {
            conferir(form);
        }
        cartao.scrollIntoView({ behavior: 'smooth', block: 'start' });
        var mensagem = form ? form.elements.texto : null;
        if (mensagem) {
            mensagem.focus({ preventScroll: true });
        }
        avisar(cartao.getAttribute('data-voto-canal-aviso'));
    });

    document.addEventListener('DOMContentLoaded', function () {
        Array.prototype.forEach.call(document.querySelectorAll('form[data-voto-canal-form]'), conferir);
    });
}());
