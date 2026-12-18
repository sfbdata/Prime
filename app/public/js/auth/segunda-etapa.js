/*
 * Janela do código na entrada (desenho "10 - Login - VS 11.12.26", BJ2FA.pedir; spec docs/specs/duas-etapas.md).
 *
 * O servidor só manda a janela (#lg2f) enquanto a senha conferida espera o código. Aqui ficam o contador, a troca
 * para o código de recuperação e o envio sem recarregar. Quem confere é sempre o servidor.
 *
 * Forma e-mail (spec entrada-google-apple-codigo-por-email, `data-forma="email"`): sem o contador de trinta segundos;
 * no lugar dele, a espera até poder pedir outro código e o botão "Reenviar código".
 */
(() => {
    'use strict';

    const janela = document.getElementById('lg2f');
    if (!janela) {
        return;
    }

    const $ = (id) => document.getElementById(id);
    const T = window.BJ_T.t;
    const PASSO = 30;
    // Recusas em que a pendência acabou no servidor: a janela fecha e o aviso vai para o cartão de login.
    const ENCERRADA = ['expirada', 'tentativas', 'recusada', 'google'];

    const form = $('lg2fForm');
    const codigo = $('lg2fCodigo');
    const recuperacao = $('lg2fRecuperacao');
    const erro = $('lg2fErro');
    const relogio = $('lg2fRelogio');
    const troca = $('lg2fTroca');
    const entrar = $('lg2fEntrar');
    const reenviar = $('lg2fReenviar');
    const token = form.querySelector('[name="_token"]').value;
    const porEmail = janela.dataset.forma === 'email';

    let porRecuperacao = false;
    let ocupado = false;

    const campo = () => (porRecuperacao ? recuperacao : codigo);
    const focar = () => setTimeout(() => campo().focus(), 40);
    // `noCampo`: só o código recusado pinta o campo; falha de rede ou do servidor não é culpa do que foi digitado.
    const mostrarErro = (texto, noCampo = false) => {
        erro.classList.remove('bj2f__erro--aviso');
        erro.textContent = texto;
        erro.hidden = texto === '';
        [codigo, recuperacao].forEach((c) => c.removeAttribute('aria-invalid'));
        if (noCampo) {
            campo().setAttribute('aria-invalid', 'true');
        }
    };
    const avisarNoCartao = (texto) => {
        const aviso = $('lgErro');
        aviso.textContent = texto;
        aviso.hidden = texto === '';
    };

    /* ------------------------------------------------------- contador ------ */
    // Na forma e-mail o servidor diz quantos segundos faltam para o reenvio; o relógio do aparelho só conta a partir daí.
    let reenvioLivreEm = Date.now() + (Number(janela.dataset.reenvioFalta) || 0) * 1000;
    let podeReenviar = janela.dataset.podeReenviar !== '0';
    const pintarReenvio = () => {
        if (!podeReenviar) {
            relogio.textContent = T('entrada.js.duas_etapas.sem_reenvio');
            reenviar.hidden = true;

            return;
        }
        const segundos = Math.ceil((reenvioLivreEm - Date.now()) / 1000);
        relogio.textContent = segundos > 0 ? T('entrada.js.duas_etapas.reenviar_em', { segundos }) : '';
        reenviar.hidden = false;
        reenviar.disabled = segundos > 0 || ocupado;
    };
    const pintarRelogio = () => {
        if (porEmail) {
            pintarReenvio();

            return;
        }
        const segundos = PASSO - (Math.floor(Date.now() / 1000) % PASSO);
        relogio.textContent = segundos === 1 ? T('entrada.js.duas_etapas.troca_em_um') : T('entrada.js.duas_etapas.troca_em', { segundos });
    };
    pintarRelogio();
    const tique = setInterval(pintarRelogio, 1000);

    const fechar = (aviso) => {
        clearInterval(tique);
        janela.remove();
        avisarNoCartao(aviso);
        // O próximo passo é a senha; sem isto o foco cairia no começo da página.
        $('lgSenha').focus();
    };

    /* ------------------------------------------- código ou recuperação ----- */
    const pintarModo = () => {
        janela.querySelectorAll('[data-2f-modo]').forEach((el) => {
            el.hidden = el.getAttribute('data-2f-modo') !== (porRecuperacao ? 'recuperacao' : 'codigo');
        });
        troca.textContent = porRecuperacao
            ? T(porEmail ? 'entrada.js.duas_etapas.voltar_ao_codigo_email' : 'entrada.js.duas_etapas.voltar_ao_codigo')
            : T('entrada.js.duas_etapas.usar_recuperacao');
        mostrarErro('');
        codigo.value = '';
        recuperacao.value = '';
        focar();
    };
    troca.addEventListener('click', () => {
        // Trocar no meio da conferência apagaria o campo e a recusa apareceria no modo errado.
        if (ocupado) {
            return;
        }
        porRecuperacao = !porRecuperacao;
        pintarModo();
    });
    codigo.addEventListener('input', () => { codigo.value = codigo.value.replace(/\D/g, '').slice(0, 6); });

    /* ---------------------------------------------------------- envio ------ */
    const postar = async (url, campos) => {
        try {
            const resposta = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': token },
                body: new URLSearchParams(campos),
            });

            return (await resposta.json()) || {};
        } catch (e) {
            return {};
        }
    };
    // Token vencido: repetir daqui falharia sempre. O envio comum volta ao /login com o aviso e a página nova.
    const renovar = (formulario) => HTMLFormElement.prototype.submit.call(formulario);
    const ocupar = (sim) => {
        ocupado = sim;
        entrar.disabled = sim;
    };

    form.addEventListener('submit', async (e) => {
        // Os botões de desistir são do outro formulário (#lg2fCancelar); aqui só chega o Entrar e o Enter.
        e.preventDefault();
        if (ocupado) {
            return;
        }
        ocupar(true);
        const dados = await postar(form.action, porRecuperacao ? { recuperacao: recuperacao.value } : { codigo: codigo.value });
        if (dados.ok && dados.destino) {
            // Como na entrada só com a senha: o cartão sai e a página do véu entra.
            clearInterval(tique);
            janela.remove();
            $('lgCartao').classList.add('lg-sai');
            setTimeout(() => { window.location.assign(dados.destino); }, 350);

            return;
        }
        if (dados.erro === 'token') {
            renovar(form);

            return;
        }
        ocupar(false);
        const mensagem = dados.mensagem || T('entrada.js.erro_generico');
        if (ENCERRADA.includes(dados.erro)) {
            fechar(mensagem);

            return;
        }
        const recusado = dados.erro === 'codigo' || dados.erro === 'recuperacao';
        if (recusado) {
            campo().value = '';
        }
        mostrarErro(mensagem, recusado);
        focar();
    });

    /* --------------------------------------------------------- reenviar ----- */
    // Pedido de outro código por e-mail: o novo anula o anterior. A recusa (espere, limite, falha) não fecha a janela.
    if (reenviar) {
        reenviar.addEventListener('click', async (e) => {
            e.preventDefault();
            if (ocupado || reenviar.disabled) {
                return;
            }
            ocupar(true);
            reenviar.disabled = true;
            const dados = await postar(janela.dataset.reenviar, {});
            if (dados.erro === 'token') {
                renovar($('lg2fReenviarForm'));

                return;
            }
            ocupar(false);
            if (ENCERRADA.includes(dados.erro)) {
                fechar(dados.mensagem || T('entrada.js.erro_generico'));

                return;
            }
            if (dados.ok) {
                reenvioLivreEm = Date.now() + (Number(dados.reenvioFalta) || 0) * 1000;
                podeReenviar = dados.podeReenviar !== false;
                codigo.value = '';
                mostrarErro('');
                erro.textContent = dados.mensagem || '';
                erro.hidden = !dados.mensagem;
                erro.classList.add('bj2f__erro--aviso');
            } else {
                if (dados.erro === 'espere') {
                    reenvioLivreEm = Date.now() + (Number(dados.reenvioFalta) || 0) * 1000;
                }
                if (dados.erro === 'limite') {
                    podeReenviar = false;
                }
                mostrarErro(dados.mensagem || T('entrada.js.erro_generico'));
            }
            pintarReenvio();
            focar();
        });
    }

    /* -------------------------------------------------------- desistir ----- */
    // `calado`: clicar fora fecha sem aviso, como no desenho.
    const cancelar = async (calado = false) => {
        if (ocupado) {
            return;
        }
        ocupar(true);
        const dados = await postar(janela.dataset.cancelar, {});
        if (dados.ok) {
            fechar(calado ? '' : dados.mensagem || '');

            return;
        }
        if (dados.erro === 'token') {
            renovar($('lg2fCancelar'));

            return;
        }
        ocupar(false);
        mostrarErro(dados.mensagem || T('entrada.js.erro_generico'));
    };
    janela.querySelectorAll('[data-2f-cancelar]').forEach((b) => b.addEventListener('click', (e) => {
        e.preventDefault();
        cancelar();
    }));
    janela.addEventListener('mousedown', (e) => {
        if (e.target === janela) {
            cancelar(true);
        }
    });
    // Na captura: o Esc é da janela de cima, não das que o entrada.js fecha.
    document.addEventListener('keydown', (e) => {
        if (!janela.isConnected) {
            return;
        }
        if (e.key === 'Escape') {
            e.preventDefault();
            e.stopImmediatePropagation();
            cancelar();

            return;
        }
        if (e.key !== 'Tab') {
            return;
        }
        // O foco não sai da janela para o cartão de login, que está atrás.
        const alvos = [...janela.querySelectorAll('button, input:not([type="hidden"])')].filter((el) => !el.disabled && el.offsetParent !== null);
        const ponta = e.shiftKey ? alvos[0] : alvos[alvos.length - 1];
        if (document.activeElement === ponta || !janela.contains(document.activeElement)) {
            e.preventDefault();
            alvos[e.shiftKey ? alvos.length - 1 : 0].focus();
        }
    }, true);

    // Voltar do navegador devolve a página do cache, com a janela de uma pendência que já acabou: pergunta ao servidor.
    window.addEventListener('pageshow', (e) => { if (e.persisted) { window.location.reload(); } });

    focar();
})();
