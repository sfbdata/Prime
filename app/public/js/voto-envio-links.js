/* BlueJus Voto: andamento do "Enviar links por e-mail" a todas as unidades. O servidor só enfileira; esta faixa pergunta
   a uma rota de leitura (só números) a cada 5 segundos (e para quando acaba ou quando o envio parou) e se atualiza sozinha, sem recarregar a página, até terminar.
   Textos vêm do servidor, em data-t-*, com {enviados}, {total} e {falhas} para trocar aqui. Sem JS, a página mostra o
   "Faltam N" de sempre. */
(function () {
    'use strict';

    var INTERVALO = 5000;

    function preencher(texto, dados) {
        return texto.replace(/\{(enviados|total|falhas|restantes)\}/g, function (_, chave) { return String(dados[chave]); });
    }

    function iniciar(faixa) {
        var texto = faixa.querySelector('[data-voto-envio-texto]');
        var barra = faixa.querySelector('[data-voto-envio-barra]');
        var faltam = document.querySelector('[data-voto-envio-faltam]');
        var atualizar = faixa.querySelector('[data-voto-envio-atualizar]');
        var acompanhar = faixa.getAttribute('data-acompanhar') === '1';
        var mostrando = false;

        function mostrar(d) {
            var chave = d.parado ? 'data-t-parado' : (!d.concluido ? 'data-t-enviando' : (d.falhas > 0 ? 'data-t-concluido-falhas' : 'data-t-concluido'));
            texto.textContent = preencher(faixa.getAttribute(chave) || '', d);
            barra.style.width = (d.total > 0 ? Math.min(100, Math.round(((d.enviados + d.falhas) / d.total) * 100)) : 0) + '%';
            faixa.classList.toggle('voto-envio-com-falha', d.parado || (d.concluido && d.falhas > 0));
            /* A situação de cada unidade é a de quando a página abriu: no fim (ou parado), oferece recarregar. */
            if (atualizar) { atualizar.hidden = !d.concluido && !d.parado; }
            faixa.hidden = false;
            mostrando = true;
            if (faltam && faltam.getAttribute('data-t-faltam')) {
                faltam.textContent = faltam.getAttribute('data-t-faltam').replace('{n}', String(d.faltam));
            }
        }

        function consultar() {
            if (document.hidden) { return agendar(); }
            fetch(faixa.getAttribute('data-url'), { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { if (!r.ok) { throw new Error('falhou'); } return r.json(); })
                .then(function (d) {
                    if (d.existe && (!d.concluido || acompanhar || mostrando)) { mostrar(d); }
                    if (d.existe && !d.concluido && !d.parado) { agendar(); }
                })
                .catch(agendar);
        }

        function agendar() { window.setTimeout(consultar, INTERVALO); }

        consultar();
    }

    document.addEventListener('DOMContentLoaded', function () {
        var faixa = document.querySelector('[data-voto-envio]');
        if (faixa) { iniciar(faixa); }
    });
})();
