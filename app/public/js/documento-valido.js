/* Dígito verificador de CPF e CNPJ no navegador (aviso rápido; o servidor é a garantia, ver DigitoVerificador.php).
 *
 * Expõe window.BJDocumento = { cpfValido, cnpjValido, documentoValido, mensagem }. O CNPJ aceita também o formato
 * alfanumérico (12 primeiras posições com letras ou números; valor de cada caractere = código ASCII menos 48).
 *
 * Campo com data-documento="cpf" | "cnpj" | "cpf-cnpj" ganha o aviso sozinho ao sair do campo e ao enviar o
 * formulário: .is-invalid no campo e uma .invalid-feedback logo depois (o estilo de erro dos formulários Bootstrap
 * do sistema). Campo vazio não avisa (o "obrigatório" é regra de cada tela). Campo que já veio da tela com um
 * número antigo e não foi mexido (data-documento-inicial) também não avisa. */
(function () {
    'use strict';

    function limpo(v) { return String(v || '').replace(/[^0-9A-Za-z]/g, '').toUpperCase(); }

    function cpfValido(v) {
        var d = limpo(v);
        if (!/^\d{11}$/.test(d) || /^(\d)\1{10}$/.test(d)) { return false; }
        for (var n = 9; n <= 10; n++) {
            var s = 0;
            for (var i = 0; i < n; i++) { s += +d[i] * (n + 1 - i); }
            if ((s * 10) % 11 % 10 !== +d[n]) { return false; }
        }
        return true;
    }

    function cnpjValido(v) {
        var d = limpo(v);
        if (!/^[0-9A-Z]{12}\d{2}$/.test(d) || /^(\d)\1{13}$/.test(d)) { return false; }
        for (var n = 12; n <= 13; n++) {
            var s = 0, p = n - 7;
            for (var i = 0; i < n; i++) {
                s += (d.charCodeAt(i) - 48) * p--;
                if (p < 2) { p = 9; }
            }
            var dv = s % 11 < 2 ? 0 : 11 - (s % 11);
            if (dv !== +d[n]) { return false; }
        }
        return true;
    }

    /* tipo: 'cpf', 'cnpj' ou 'cpf-cnpj' (11 posições é CPF, 14 é CNPJ; outro tamanho é inválido). */
    function documentoValido(v, tipo) {
        var d = limpo(v);
        if (tipo === 'cpf') { return cpfValido(d); }
        if (tipo === 'cnpj') { return cnpjValido(d); }
        return d.length === 11 ? cpfValido(d) : cnpjValido(d);
    }

    function mensagem(tipo) {
        if (tipo === 'cpf') { return 'CPF inválido. Confira os números.'; }
        if (tipo === 'cnpj') { return 'CNPJ inválido. Confira os números.'; }
        return 'CPF ou CNPJ inválido. Confira os números.';
    }

    window.BJDocumento = { cpfValido: cpfValido, cnpjValido: cnpjValido, documentoValido: documentoValido, mensagem: mensagem };

    function aviso(campo) {
        var proximo = campo.nextElementSibling;
        return proximo && proximo.classList.contains('js-documento-aviso') ? proximo : null;
    }

    function conferir(campo) {
        var tipo = campo.getAttribute('data-documento') || 'cpf-cnpj';
        var valor = campo.value.trim();
        var inicial = campo.getAttribute('data-documento-inicial');
        var ruim = valor !== '' && limpo(valor) !== limpo(inicial) && !documentoValido(valor, tipo);
        var caixa = aviso(campo);
        campo.classList.toggle('is-invalid', ruim);
        if (ruim && !caixa) {
            caixa = document.createElement('div');
            caixa.className = 'invalid-feedback d-block js-documento-aviso';
            campo.insertAdjacentElement('afterend', caixa);
        }
        if (caixa) {
            if (ruim) { caixa.textContent = mensagem(tipo); } else { caixa.remove(); }
        }

        return !ruim;
    }

    document.addEventListener('focusout', function (e) {
        if (e.target instanceof HTMLInputElement && e.target.hasAttribute('data-documento')) { conferir(e.target); }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target, primeiro = null;
        if (!(form instanceof HTMLFormElement)) { return; }
        form.querySelectorAll('input[data-documento]').forEach(function (campo) {
            if (!conferir(campo) && !primeiro) { primeiro = campo; }
        });
        if (primeiro) { e.preventDefault(); primeiro.focus(); }
    }, true);
}());
