/* =============================================================================
   pasta-clientes-busca.js — busca inline do cartão Clientes (trilho da aba Dados)
   Desenho aprovado: docs/design/claude-design-2026-10-05 (1)/
   ("02 - EXPEDIENTES 1.2.3.dc.html", cartão L.1357-1372, regra L.3304).

   1. O "+" do cabeçalho abre/fecha o campo "Nome ou CPF do cliente" no próprio
      cartão (Esc fecha; Enter escolhe o primeiro resultado).
   2. Cada resultado: nome, documento (MASCARADO pelo servidor — só vem inteiro
      quando o termo é o documento inteiro) e o selo Completo / Incompleto /
      Já vinculado. Clicar vincula pelo `pasta_cliente_vincular` (mesmo token do
      modal); "Já vinculado" só fecha.
   3. Nada encontrado: "Cliente ainda não cadastrado." + "Cadastrar cliente", que
      abre o modal #modalAdicionarCliente (Bootstrap, data-bs-toggle) já com o
      CPF/CNPJ ou o nome digitado nos campos do cadastro.

   Depois de vincular, a linha do cliente vem PRONTA do servidor (`html` da
   resposta, pelo mesmo _cliente_linha.html.twig da página — com o ícone de
   cadastro) e entra sem recarregar: o evento `pasta:cliente-vinculado` a
   entrega ao JS de clientes do show.html.twig, que a põe no lugar certo e
   acerta a estrela e a Média por CPF. Se ninguém confirmar (sem `html`, sem o
   show), a página recarrega — o vínculo já foi gravado. Erro do servidor:
   mensagem no painel e nada é inserido.
   ============================================================================= */
(function () {
    'use strict';

    var painel = document.getElementById('psVincCliente');
    if (!painel) { return; }

    var botaoAbrir = document.querySelector('.js-ps-vinc-abrir[aria-controls="psVincCliente"]');
    var input      = painel.querySelector('.ps-vinc-input');
    var lista      = painel.querySelector('.ps-vinc-resultados');
    var vazio      = painel.querySelector('.ps-vinc-vazio');
    var erro       = painel.querySelector('.ps-vinc-erro');
    var cadastrar  = painel.querySelector('.js-ps-vinc-cadastrar');

    var urlBusca    = painel.getAttribute('data-busca-url') || '';
    var urlVincular = painel.getAttribute('data-vincular-url') || '';
    var token       = painel.getAttribute('data-vincular-token') || '';

    var timer      = null;
    var sequencia  = 0;
    var resultados = [];
    var vinculando = false;

    // `texto` é a chave do catálogo, traduzida no uso.
    var SELO = {
        completo:     { texto: 'pasta_cabecalho.js.busca.selo_completo',     classe: 'ps-vinc-selo--completo' },
        incompleto:   { texto: 'pasta_cabecalho.js.busca.selo_incompleto',   classe: 'ps-vinc-selo--incompleto' },
        ja_vinculado: { texto: 'pasta_cabecalho.js.busca.selo_ja_vinculado', classe: 'ps-vinc-selo--vinculado' }
    };

    function soDigitos(v) { return String(v || '').replace(/\D/g, ''); }

    function mostrarErro(texto) {
        erro.textContent = texto;
        erro.hidden = texto === '';
    }

    function limpar() {
        lista.innerHTML = '';
        resultados = [];
        vazio.hidden = true;
        mostrarErro('');
    }

    function abrir() {
        painel.hidden = false;
        if (botaoAbrir) { botaoAbrir.setAttribute('aria-expanded', 'true'); }
        input.focus();
    }

    function fechar() {
        painel.hidden = true;
        if (botaoAbrir) { botaoAbrir.setAttribute('aria-expanded', 'false'); }
        clearTimeout(timer);
        sequencia++;
        input.value = '';
        limpar();
    }

    function montarItem(c) {
        var selo = SELO[c.selo] || SELO.incompleto;

        var item = document.createElement('button');
        item.type = 'button';
        item.className = 'ps-vinc-item';
        item.setAttribute('role', 'option');
        item.setAttribute('data-cliente-id', String(c.id));
        item.setAttribute('data-selo', c.selo || '');

        var corpo = document.createElement('span');
        corpo.className = 'ps-vinc-item-corpo';

        var nome = document.createElement('span');
        nome.className = 'ps-vinc-item-nome';
        nome.textContent = c.nome || '';
        corpo.appendChild(nome);

        if (c.documento) {
            var doc = document.createElement('span');
            doc.className = 'ps-vinc-item-doc';
            doc.textContent = (c.documentoRotulo || BJ_T.t('pasta_cabecalho.js.busca.documento')) + ' ' + c.documento;
            corpo.appendChild(doc);
        }

        var tag = document.createElement('span');
        tag.className = 'ps-vinc-selo ' + selo.classe;
        tag.textContent = BJ_T.t(selo.texto);

        item.appendChild(corpo);
        item.appendChild(tag);
        item.addEventListener('click', function () { escolher(c); });

        return item;
    }

    function buscar(termo) {
        var minha = ++sequencia;
        var url = urlBusca + (urlBusca.indexOf('?') === -1 ? '?' : '&')
            + 'q=' + encodeURIComponent(termo) + '&incluirVinculados=1';

        fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (resp) {
                if (!resp.ok) { throw new Error('busca'); }

                return resp.json();
            })
            .then(function (dados) {
                if (minha !== sequencia) { return; } // resposta atrasada de um termo antigo
                limpar();
                resultados = Array.isArray(dados) ? dados.slice(0, 6) : [];
                resultados.forEach(function (c) { lista.appendChild(montarItem(c)); });
                vazio.hidden = resultados.length > 0;
            })
            .catch(function () {
                if (minha !== sequencia) { return; }
                limpar();
                mostrarErro(BJ_T.t('pasta_cabecalho.js.busca.erro_busca'));
            });
    }

    /* A linha nova vem pronta do servidor (`html`, _cliente_linha.html.twig) e
       quem a insere é o JS de clientes do show — o MESMO caminho do modal, que
       sabe o lugar dela (principal x outros), a estrela e a Média por CPF.
       Devolve true quando ele confirmou (preventDefault) que a linha entrou. */
    function entregarLinha(dados) {
        if (typeof dados.html !== 'string' || dados.html === '') { return false; }

        var evento = new CustomEvent('pasta:cliente-vinculado', {
            cancelable: true,
            detail: { html: dados.html, principal: dados.principal, total: dados.total }
        });

        return !document.dispatchEvent(evento);
    }

    function escolher(c) {
        if (c.jaVinculado || c.selo === 'ja_vinculado') { fechar(); return; }
        if (vinculando) { return; }
        vinculando = true;
        mostrarErro('');

        var corpo = new FormData();
        corpo.append('_token', token);
        corpo.append('cliente_id', String(c.id));

        fetch(urlVincular, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: corpo
        })
            .then(function (resp) {
                return resp.json().catch(function () { return {}; }).then(function (dados) {
                    return { ok: resp.ok, dados: dados };
                });
            })
            .then(function (r) {
                if (!r.ok || !r.dados.sucesso) {
                    vinculando = false;
                    mostrarErro(r.dados.erro || BJ_T.t('pasta_cabecalho.js.busca.erro_vincular'));
                    return;
                }
                vinculando = false;
                if (!entregarLinha(r.dados)) {
                    // Fallback: ninguém pôs a linha na tela (resposta sem `html`, show sem o
                    // modal). O vínculo JÁ foi gravado — recarregar mostra o estado real.
                    window.location.reload();
                    return;
                }
                fechar();
            })
            .catch(function () {
                vinculando = false;
                mostrarErro(BJ_T.t('pasta_cabecalho.js.busca.erro_vincular'));
            });
    }

    /* "Cadastrar cliente": leva o que foi digitado para o cadastro do modal —
       documento (6+ dígitos, como no desenho) ou nome. O modal abre pelo
       data-bs-toggle do próprio botão; aqui só se preenche. */
    function preencherCadastro() {
        var modal = document.getElementById('modalAdicionarCliente');
        var termo = input.value.trim();
        if (modal && termo !== '') {
            var d = soDigitos(termo);
            /* CNPJ novo, com letras: as 14 posições (12 de letras ou números e 2 dígitos) vão inteiras ao campo do CNPJ. */
            var alfa = String(termo).replace(/[^0-9A-Za-z]/g, '').toUpperCase();
            if (/^[0-9A-Z]{12}\d{2}$/.test(alfa) && /[A-Z]/.test(alfa)) { d = alfa; }
            var campos = d.length >= 6
                ? (d.length === 14 ? { cnpj: d } : { cpf: d })
                : { nomeCompleto: termo, razaoSocial: termo };
            Object.keys(campos).forEach(function (nome) {
                var campo = modal.querySelector('[name="' + nome + '"]');
                if (campo) { campo.value = campos[nome]; }
            });
        }
        fechar();
    }

    if (botaoAbrir) {
        botaoAbrir.addEventListener('click', function () {
            if (painel.hidden) { abrir(); } else { fechar(); }
        });
    }

    if (cadastrar) { cadastrar.addEventListener('click', preencherCadastro); }

    input.addEventListener('input', function () {
        clearTimeout(timer);
        var termo = input.value.trim();
        if (termo.length < 2) {
            sequencia++;
            limpar();
            return;
        }
        timer = setTimeout(function () { buscar(termo); }, 250);
    });

    input.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            e.preventDefault();
            fechar();
            if (botaoAbrir) { botaoAbrir.focus(); }
            return;
        }
        if (e.key === 'Enter') {
            e.preventDefault();
            if (resultados[0]) { escolher(resultados[0]); }
        }
    });
})();
