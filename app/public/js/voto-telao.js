/* BlueJus Voto: Telão (modo assembleia, desenho 18). Troca a pauta sem recarregar (para não sair da tela cheia),
   atualiza os números pelo JSON voto_assembleia_telao_dados a cada 5 s, conta o cronômetro no navegador, mostra a
   confirmação de "Encerrar votação" e alterna a tela cheia. Se a situação de uma pauta mudou (aberta ou encerrada
   por outra pessoa, ou pelo prazo, ou suspensa, retomada ou cancelada), busca o HTML do telão e troca o conteúdo no lugar (sem navegar, a tela cheia continua). */
(function () {
    'use strict';

    var raiz = document.querySelector('[data-telao]');
    if (!raiz) { return; }
    var urlDados = raiz.getAttribute('data-dados');
    var selecionada = null;

    function paineis() { return Array.prototype.slice.call(raiz.querySelectorAll('[data-telao-pauta]')); }

    function painelDe(id) { return raiz.querySelector('[data-telao-pauta="' + id + '"]'); }

    function atual() {
        var visivel = paineis().filter(function (p) { return !p.hidden; })[0];
        return visivel ? visivel.getAttribute('data-telao-pauta') : null;
    }

    function selecionar(id) {
        var alvo = painelDe(id);
        if (!alvo) { return; }
        paineis().forEach(function (p) { p.hidden = p !== alvo; });
        Array.prototype.forEach.call(raiz.querySelectorAll('.vAoI'), function (item) {
            item.classList.toggle('vAoOn', item.getAttribute('data-telao-ir') === String(id));
        });
        Array.prototype.forEach.call(raiz.querySelectorAll('[data-telao-pergunta]'), function (p) { p.hidden = true; });
        Array.prototype.forEach.call(raiz.querySelectorAll('[data-telao-pedir-encerrar]'), function (b) { b.hidden = false; });
        selecionada = String(id);
        if (window.history && history.replaceState) {
            var url = new URL(window.location.href);
            url.searchParams.set('pauta', id);
            history.replaceState(null, '', url.toString());
        }
    }

    function formatar(segundos) {
        var m = Math.floor(segundos / 60), s = segundos % 60;
        return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
    }

    function pintarCronometros() {
        Array.prototype.forEach.call(raiz.querySelectorAll('[data-telao-cron][data-segundos]'), function (c) {
            var restante = parseInt(c.getAttribute('data-segundos'), 10);
            c.textContent = c.getAttribute('data-modelo').replace('{tempo}', formatar(Math.max(0, restante)));
        });
    }

    function contar() {
        var zerou = false;
        Array.prototype.forEach.call(raiz.querySelectorAll('[data-telao-cron][data-segundos]'), function (c) {
            var restante = Math.max(0, parseInt(c.getAttribute('data-segundos'), 10) - 1);
            c.setAttribute('data-segundos', restante);
            zerou = zerou || restante === 0;
        });
        pintarCronometros();
        var hora = raiz.querySelector('[data-telao-hora]');
        if (hora) { hora.textContent = new Date().toLocaleTimeString('pt-BR'); }
        if (zerou) { consultar(); }
        else if (!document.hidden && Date.now() - ultimaConsulta >= 5000) { consultar(); }
    }

    var pendente = false;
    var ultimaConsulta = 0;
    var temporizador = null;

    function janelaAberta() { return !!raiz.querySelector('[data-voto-janela-raiz]:not([hidden])'); }

    /* Troca o conteúdo do telão pelo do HTML recebido, no mesmo documento (a tela cheia continua). */
    function trocar(html, urlFinal) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var novaRaiz = doc.querySelector('[data-telao]');
        if (!novaRaiz) { return false; }
        raiz.innerHTML = novaRaiz.innerHTML;
        var toasts = document.querySelector('[data-voto-toasts]');
        var novos = doc.querySelector('[data-voto-toasts]');
        if (toasts && novos) {
            toasts.innerHTML = novos.innerHTML;
            apagarToasts();
        }
        if (urlFinal && window.history && history.replaceState) { history.replaceState(null, '', urlFinal); }
        selecionada = atual();
        pintarCronometros();
        return true;
    }

    function apagarToasts() {
        var caixa = document.querySelector('[data-voto-toasts]');
        if (!caixa) { return; }
        /* O aviso vermelho diz qual pauta falhou e por quê: fica mais tempo na tela. */
        Array.prototype.forEach.call(caixa.querySelectorAll('.voto-toast'), function (t) {
            setTimeout(function () { t.remove(); }, t.classList.contains('voto-toast-erro') ? 10000 : 3600);
        });
    }

    function urlDoTelao() {
        var url = new URL(window.location.href);
        url.searchParams.set('pauta', atual() || '');
        return url.toString();
    }

    /* Mudou a situação de uma pauta: busca o HTML do telão e troca no lugar, sem navegar. */
    function atualizarTela() {
        if (pendente) { return; }
        pendente = true;
        fetch(urlDoTelao(), { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.ok ? r.text().then(function (t) { return { texto: t, url: r.url }; }) : null; })
            .then(function (r) { if (r && !janelaAberta()) { trocar(r.texto, r.url); } })
            .catch(function () { /* tenta de novo no próximo intervalo */ })
            .then(function () { pendente = false; });
    }

    function aplicar(dados) {
        var mudou = false;
        (dados.pautas || []).forEach(function (d) {
            var painel = painelDe(d.id);
            if (!painel) { return; }
            if (painel.getAttribute('data-situacao') !== d.situacao || painel.getAttribute('data-ciclo') !== d.ciclo) { mudou = true; return; }
            painel.querySelector('[data-telao-votantes]').textContent = d.votantes;
            painel.querySelector('[data-telao-aptos]').textContent = d.aptos;
            painel.querySelector('[data-telao-percentual]').textContent = d.percentual;
            painel.querySelector('[data-telao-barra]').style.width = d.largura + '%';
            var marca = painel.querySelector('[data-telao-marca]');
            marca.hidden = d.quorumMarca === null;
            if (d.quorumMarca !== null) { marca.style.left = d.quorumMarca + '%'; }
            painel.querySelector('[data-telao-quorum]').textContent = d.quorumTexto;
            var cron = painel.querySelector('[data-telao-cron][data-segundos]');
            if (cron && d.segundos !== null) { cron.setAttribute('data-segundos', d.segundos); }
        });
        pintarCronometros();
        if (mudou) { atualizarTela(); }
    }

    /* Nunca com outra consulta pendente; sem consulta com a aba escondida; no máximo uma a cada 5 s. */
    function consultar() {
        if (pendente || document.hidden) { return; }
        var agora = Date.now();
        if (agora - ultimaConsulta < 4800) { return; }
        ultimaConsulta = agora;
        pendente = true;
        fetch(urlDados, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (dados) { pendente = false; if (dados) { aplicar(dados); } })
            .catch(function () { pendente = false; /* sem rede: tenta no próximo intervalo */ });
    }

    function iniciarRelogio() {
        if (temporizador === null) { temporizador = setInterval(contar, 1000); }
    }

    /* Aba escondida: relógio e consultas param; ao voltar, consulta já e retoma. */
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            if (temporizador !== null) { clearInterval(temporizador); temporizador = null; }
            return;
        }
        iniciarRelogio();
        ultimaConsulta = 0;
        consultar();
    });

    /* Suspender (janela) e Retomar votação: o POST volta ao painel da Gestão eleitoral (rota do ciclo), então o telão
       lê o aviso (toast) dessa resposta e busca o HTML do telão para trocar no lugar, sem navegar. Se a busca do
       telão falhar depois de o POST ter dado certo, recarrega a página (nunca repete o POST). */
    function enviarCiclo(form) {
        var gravou = false;
        return fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) {
                if (!r.ok) { return null; }
                gravou = true;
                return r.text();
            })
            .then(function (painel) {
                if (painel === null) { return null; }
                var avisos = new DOMParser().parseFromString(painel, 'text/html').querySelector('[data-voto-toasts]');
                return fetch(urlDoTelao(), { credentials: 'same-origin', cache: 'no-store' })
                    .then(function (r) { return r.ok ? r.text().then(function (t) { return { texto: t, url: r.url, avisos: avisos ? avisos.innerHTML : '' }; }) : null; });
            })
            .then(function (r) {
                if (!r || !trocar(r.texto, r.url)) { throw new Error('telao'); }
                var caixa = document.querySelector('[data-voto-toasts]');
                if (caixa && r.avisos) { caixa.innerHTML = r.avisos; apagarToasts(); }
            })
            .catch(function () {
                if (gravou) { window.location.reload(); } else { HTMLFormElement.prototype.submit.call(form); }
            });
    }

    /* Abrir (janela) e encerrar (confirmação) por fetch: o redirect devolve o HTML do telão, trocado no lugar. Sem
       JS, ou se algo falhar, o POST normal continua valendo. */
    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (!(form instanceof HTMLFormElement) || !raiz.contains(form) || !form.matches('[data-telao-encerrar], [data-telao-encerrar-todas], [data-mesa="abrir"], [data-mesa="liberar"], [data-telao-ciclo]')) { return; }
        ev.preventDefault();
        var emFoco = form.querySelector('[data-telao-em-foco]');
        if (emFoco) { emFoco.value = atual() || ''; }
        if (pendente) { return; }
        pendente = true;
        if (form.matches('[data-telao-ciclo]')) {
            enviarCiclo(form).then(function () { pendente = false; });
            return;
        }
        fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.ok ? r.text().then(function (t) { return { texto: t, url: r.url }; }) : null; })
            .then(function (r) {
                if (!r || !trocar(r.texto, r.url)) { HTMLFormElement.prototype.submit.call(form); }
            })
            .catch(function () { HTMLFormElement.prototype.submit.call(form); })
            .then(function () { pendente = false; });
    });

    /* "Encerrar as N pautas abertas": a confirmação aparece abaixo da barra e recebe o foco; Cancelar (ou Esc) volta. */
    function confirmarTodas(mostrar) {
        var ask = raiz.querySelector('[data-telao-encerrar-todas]');
        if (!ask || ask.hidden !== mostrar) { return; }
        ask.hidden = !mostrar;
        var painel = painelDe(atual());
        var foco = mostrar ? ask.querySelector('[data-telao-todas-cancelar]') : painel && painel.querySelector('[data-telao-pedir-todas]');
        if (foco) { foco.focus(); }
    }

    /* Na captura: roda antes do Esc de voto-janela.js, que fecha a janela. Um Esc fecha uma coisa só. */
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && !janelaAberta()) { confirmarTodas(false); }
    }, true);

    raiz.addEventListener('click', function (ev) {
        var todas = ev.target.closest('[data-telao-pedir-todas]');
        if (todas) { confirmarTodas(true); return; }
        if (ev.target.closest('[data-telao-todas-cancelar]')) { confirmarTodas(false); return; }
        var ir = ev.target.closest('[data-telao-ir]');
        if (ir) {
            ev.preventDefault();
            selecionar(ir.getAttribute('data-telao-ir'));
            return;
        }
        var pedir = ev.target.closest('[data-telao-pedir-encerrar]');
        if (pedir) {
            var form = pedir.closest('form');
            pedir.hidden = true;
            form.querySelector('[data-telao-pergunta]').hidden = false;
            return;
        }
        if (ev.target.closest('[data-telao-continuar]')) {
            var f = ev.target.closest('form');
            f.querySelector('[data-telao-pergunta]').hidden = true;
            f.querySelector('[data-telao-pedir-encerrar]').hidden = false;
            return;
        }
        if (ev.target.closest('[data-telao-tela-cheia]')) {
            try {
                if (document.fullscreenElement) { document.exitFullscreen(); }
                else if (raiz.requestFullscreen) { raiz.requestFullscreen(); }
            } catch (e) { /* o navegador pode negar */ }
        }
    });

    apagarToasts();
    selecionada = atual();
    pintarCronometros();
    iniciarRelogio();
}());
