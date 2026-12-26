/* "Importar pastas em lote" do Expediente (desenho 03 de 30/10, `montar`/`importar` do dc; spec
   docs/specs/importar-pastas-em-lote.md). Abre pelo evento `bj:importar-lote`, que o botão do modal
   Nova Pasta dispara. Cada subpasta escolhida vira uma pasta (rota expediente_importar_lote_pasta) e
   os arquivos sobem um a um pela rota de upload da aba Documentos, na categoria Demais documentos.
   "Importar do Google Drive" (spec docs/specs/importar-do-drive.md) usa este mesmo código: o servidor devolve a
   árvore da pasta do Drive e cada arquivo vira um item com a forma de um File do navegador (`webkitRelativePath`,
   `name`, `size`) mais o `driveId`. Pergunta, níveis, número, IA e recusados são os mesmos; só o envio muda. */
(function () {
    'use strict';

    var raiz = document.getElementById('il-raiz');
    if (!raiz) { return; }

    /* Lixo de sistema (desenho 03 de 09/12, bj-lote.js `LIXO` e `LIXO_EXT`): oculto (.DS_Store), temporário do
       Office (~$), Thumbs.db, desktop.ini, Icon do Mac, .tmp, .lnk, atalho .url e download pela metade. */
    var LIMITE_DA_CONFERENCIA = 500; /* o mesmo da rota (ConferenciaDoLote::LIMITE_DE_LINHAS) */
    var LIXO = /^(\.|~\$|thumbs\.db$|desktop\.ini$|\.ds_store$|icon\r?$)/i;
    var LIXO_EXT = /\.(tmp|temp|lnk|url|ini|db|part|crdownload)$/i;
    /* Arquivo de lixo ou oculto, ou arquivo dentro de PASTA oculta em qualquer nível abaixo da escolhida
       (".ocultos/rascunho.pdf", "ANA/.git/config"). A própria pasta escolhida (partes[0]) não conta.
       É descartado sem aviso e só contado no resumo do cabeçalho. */
    function ignorado(partes) {
        var nome = partes[partes.length - 1];
        if (LIXO.test(nome) || LIXO_EXT.test(nome)) { return true; }

        return partes.slice(1, -1).some(function (pasta) { return pasta.charAt(0) === '.'; });
    }
    // Só estes disparam ação; o rótulo dentro do botão também tem data-il e não pode interceptar o clique.
    var ACOES = '[data-il="fechar"], [data-il="trocar"], [data-il="importar"], [data-il="sugerir"], [data-il="voltar-regra"], [data-il="ler-drive"]';
    /* Leitura do nome da pasta (porte do `lerNome` do desenho, bj-lote.js): tira do nome o processo CNJ, o CPF ou CNPJ
       (só com dígitos verificadores válidos; inválido fica no nome), o código de origem e o complemento (parênteses,
       texto depois de separador, referência, número solto e palavra de matéria no fim). O documento vem SÓ do nome da
       pasta. O navegador só lê: o servidor revalida o documento e a existência do cliente. */
    var RE_CPF = /(?:^|[^\d])(\d{3}\.?\d{3}\.?\d{3}-?\d{2})(?![\d])/;
    var RE_CNPJ = /(?:^|[^\d])(\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2})(?![\d])/;
    var RE_CNJ = /(\d{7}-?\d{2}\.?\d{4}\.?\d\.?\d{2}\.?\d{4})/;
    /* palavra antes de um número que faz parte do próprio nome: BLOCO 3, LOTE 25 */
    var PRESO = /\b(BLOCO|QUADRA|QD|LOTE|LT|APTO|APARTAMENTO|CASA|SALA|CONJUNTO|CJ|TORRE|EDIFICIO|ED|RUA|AVENIDA|AV|KM|N|NO|NUM|NUMERO|GRUPO|TURMA|UNIDADE|UND|FILIAL|CNM|QNM|QNA|QNF|QND|QE|QI|SHIS|SQN|SQS|CLN|CLS)\.?\s*$/;
    /* o que, no fim do nome, é referência da matéria e não parte do nome do cliente */
    var RE_ART = /\b(ART(?:IGO)?\.?\s*\d+[\wº°.\-\/]*(?:\s*(?:DO|DA|DE)\s+[A-Z]{2,6})?)\s*$/i;
    var RE_REF = /\b((?:PROC(?:ESSO)?|PASTA|PROTOCOLO|CONTRATO|OF(?:ICIO)?|REF|COD(?:IGO)?|N[º°])\.?\s*(?:N?[ºo°.]*\s*)?[\w.\-\/]+)\s*$/i;
    /* pastas que servem para organizar, e não nomeiam cliente */
    var ORG = ['CLIENTE', 'CLIENTES', 'MEUS CLIENTES', 'ACERVO', 'ACERVO GERAL', 'PASTA', 'PASTAS', 'PROCESSO', 'PROCESSOS', 'DOCUMENTO', 'DOCUMENTOS', 'DOCS', 'DOC',
        'ARQUIVO', 'ARQUIVOS', 'ARQUIVO MORTO', 'BACKUP', 'BACKUPS', 'ESCRITORIO', 'GERAL', 'DIVERSOS', 'OUTROS', 'ANO', 'ANOS',
        'ATIVOS', 'ATIVAS', 'ARQUIVADOS', 'ARQUIVADAS', 'ENCERRADOS', 'ENCERRADAS', 'ANDAMENTO', 'EM ANDAMENTO', 'NOVOS', 'NOVAS',
        'JURIDICO', 'CIVEL', 'CRIMINAL', 'TRABALHISTA', 'FAMILIA', 'PREVIDENCIARIO', 'TRIBUTARIO', 'CONSUMIDOR', 'EMPRESARIAL',
        'CONDOMINIAL', 'CONDOMINIOS', 'ADMINISTRATIVO', 'CONTRATOS', 'EXTRAJUDICIAL', 'JUDICIAL', 'CONSULTIVO', 'ADVOCACIA',
        'DESKTOP', 'AREA DE TRABALHO', 'DOWNLOADS', 'DOCUMENTS', 'DROPBOX', 'ONEDRIVE', 'GOOGLE DRIVE', 'NUVEM'];
    var MATERIAS = ['DIVORCIO', 'INVENTARIO', 'COBRANCA', 'ALIMENTOS', 'INDENIZATORIA', 'TRABALHISTA', 'CRIMINAL', 'EXECUCAO', 'USUCAPIAO',
        'DESPEJO', 'LOCACAO', 'RECLAMATORIA', 'APOSENTADORIA', 'BUSCA E APREENSAO', 'MONITORIA', 'CONSIGNACAO', 'REVISIONAL',
        'GUARDA', 'PARTILHA', 'TESTAMENTO', 'ARROLAMENTO', 'EMBARGOS', 'MANDADO DE SEGURANCA', 'RESCISAO', 'ACORDO', 'HONORARIOS'];
    var REF_PALAVRA = ['PROC', 'PROCESSO', 'PASTA', 'PROTOCOLO', 'CONTRATO', 'OFICIO', 'REF', 'COD', 'CODIGO', 'DOC', 'DOCUMENTO', 'N', 'NO', 'NUMERO'];
    /* pastas que o usuário cria dentro da pasta de um cliente */
    var INTERNA = ['ANEXOS', 'ANEXO', 'FINANCEIRO', 'PETICOES', 'PETICAO', 'COMPROVANTES', 'RECIBOS', 'NOTAS', 'FOTOS', 'IMAGENS',
        'AUDIENCIA', 'AUDIENCIAS', 'DECISOES', 'SENTENCA', 'CONTESTACAO', 'PROVAS', 'CORRESPONDENCIA', 'E-MAILS', 'EMAILS',
        'PESSOAL', 'PESSOAIS', 'IDENTIFICACAO', 'PROCURACAO', 'PROCURACOES', 'DIGITALIZADOS', 'SCANNER', 'ANDAMENTOS', 'CALCULOS'];
    /* Resumo por tipo de cada linha (desenho 03 de 09/12, bj-lote.js `TIPOS`), nesta ordem de desempate. As chaves
       de tradução vão inteiras (singular e plural): o CatalogoDeTraducaoTest só reconhece chave literal. */
    var TIPOS_DO_LOTE = [
        ['documento', /\.(pdf|doc|docx|odt|rtf|txt|md|pages)$/i, 'expediente.js.lote.tipo_documento_um', 'expediente.js.lote.tipo_documento_n'],
        ['planilha', /\.(xls|xlsx|xlsm|csv|ods|numbers)$/i, 'expediente.js.lote.tipo_planilha_um', 'expediente.js.lote.tipo_planilha_n'],
        ['imagem', /\.(jpe?g|png|gif|bmp|tiff?|webp|heic|heif|svg)$/i, 'expediente.js.lote.tipo_imagem_um', 'expediente.js.lote.tipo_imagem_n'],
        ['apresentacao', /\.(ppt|pptx|odp|key)$/i, 'expediente.js.lote.tipo_apresentacao_um', 'expediente.js.lote.tipo_apresentacao_n'],
        ['audio_video', /\.(mp3|m4a|wav|ogg|opus|amr|mp4|mov|avi|mkv|wmv|3gp)$/i, 'expediente.js.lote.tipo_audio_video_um', 'expediente.js.lote.tipo_audio_video_n'],
        ['email', /\.(eml|msg|mbox)$/i, 'expediente.js.lote.tipo_email_um', 'expediente.js.lote.tipo_email_n'],
        ['compactado', /\.(zip|rar|7z|tar|gz)$/i, 'expediente.js.lote.tipo_compactado_um', 'expediente.js.lote.tipo_compactado_n'],
        ['assinatura', /\.(p7s|p7m|pfx|cer|crt)$/i, 'expediente.js.lote.tipo_assinatura_um', 'expediente.js.lote.tipo_assinatura_n'],
        ['outro', null, 'expediente.js.lote.tipo_outro_um', 'expediente.js.lote.tipo_outro_n']
    ];
    var COMPACTADO_ACEITO = /\.(zip|rar|7z|tar|gz)$/i;
    var MESES = ['JANEIRO', 'FEVEREIRO', 'MARCO', 'ABRIL', 'MAIO', 'JUNHO', 'JULHO', 'AGOSTO', 'SETEMBRO', 'OUTUBRO', 'NOVEMBRO', 'DEZEMBRO'];

    function semAcento(texto) { return String(texto || '').normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
    function normal(texto) { return semAcento(texto).toUpperCase().replace(/\s+/g, ' ').trim(); }

    function ehOrganizacional(nome) {
        var n = normal(nome);
        if (!n) { return true; }
        if (ORG.indexOf(n) >= 0 || MESES.indexOf(n) >= 0) { return true; }
        if (/^(19|20)\d{2}$/.test(n)) { return true; }
        if (/^ANO\s*(DE\s*)?(19|20)\d{2}$/.test(n)) { return true; }
        if (/^[A-Z]$/.test(n)) { return true; }
        if (/^[A-Z]\s*(-|A|ATE|AO)\s*[A-Z]$/.test(n)) { return true; }
        if (/^(LETRA|GRUPO|CAIXA|VOLUME|VOL)\s*[A-Z0-9]{1,3}$/.test(n)) { return true; }
        if (/^(PROCESSO|PROC|PASTA|CASO|PARTE|VOLUME|ANEXO|ANEXOS|AUTOS)\s*\d*$/.test(n)) { return true; }
        if (INTERNA.indexOf(n) >= 0) { return true; }

        return /^\d{1,3}$/.test(n);
    }

    function soDigitos(texto) { return String(texto || '').replace(/\D/g, ''); }

    function cpfValido(d) {
        if (d.length !== 11 || /^(\d)\1{10}$/.test(d)) { return false; }
        for (var n = 9; n <= 10; n++) {
            var soma = 0;
            for (var i = 0; i < n; i++) { soma += +d[i] * (n + 1 - i); }
            if ((soma * 10) % 11 % 10 !== +d[n]) { return false; }
        }

        return true;
    }

    function cnpjValido(d) {
        if (d.length !== 14 || /^(\d)\1{13}$/.test(d)) { return false; }
        var pesos = [[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]];
        for (var k = 0; k < 2; k++) {
            var soma = 0;
            for (var i = 0; i < pesos[k].length; i++) { soma += +d[i] * pesos[k][i]; }
            var resto = soma % 11;
            if (+d[12 + k] !== (resto < 2 ? 0 : 11 - resto)) { return false; }
        }

        return true;
    }

    function documentoValido(d) { return d.length === 14 ? cnpjValido(d) : cpfValido(d); }

    function formatarDocumento(d) {
        return d.length === 14 ? d.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/, '$1.$2.$3/$4-$5') : d.replace(/^(\d{3})(\d{3})(\d{3})(\d{2})$/, '$1.$2.$3-$4');
    }

    function digitos(texto) { return String(texto || '').replace(/\D/g, ''); }

    /* Porte fiel do `lerNome` do desenho (bj-lote.js). Única diferença: o documento só vale com dígitos verificadores
       (o desenho cai em "11 ou 14 dígitos" quando não tem o leitor de clientes). */
    function lerNome(bruto) {
        var orig = String(bruto || '').trim(), t = orig, r = { original: orig, nome: '', codigo: '', complemento: '', doc: '', processo: '', semNome: false };

        var m = RE_CNJ.exec(t);
        if (m) { r.processo = m[1]; t = t.replace(m[1], ' '); }
        m = RE_CNPJ.exec(t);
        if (m && documentoValido(digitos(m[1]))) {
            r.doc = digitos(m[1]); t = t.replace(m[1], ' ');
        } else {
            m = RE_CPF.exec(t);
            if (m && documentoValido(digitos(m[1]))) { r.doc = digitos(m[1]); t = t.replace(m[1], ' '); }
        }

        t = t.replace(/_+/g, ' ');

        t = t.replace(/[\(\[\{]([^\)\]\}]*)[\)\]\}]/g, function (tudo, dentro, pos) {
            var d = String(dentro).trim();
            if (!d) { return ' '; }
            if (!r.codigo && pos === 0 && /^\d{1,6}$/.test(d)) { r.codigo = d; return ' '; }
            r.complemento = r.complemento ? r.complemento + ' · ' + d : d;

            return ' ';
        });

        m = /^\s*(\d{1,6})\s*[-\u2013\u2014_.·|)\]]+\s*(.+)$/.exec(t);
        if (!m) { m = /^\s*(\d{2,6})\s+(\D.+)$/.exec(t); }
        if (m && /[A-Za-zÀ-ÿ]/.test(m[2])) { r.codigo = m[1]; t = m[2]; }

        var partes = t.split(/\s*[·|\u2013\u2014]\s*|\s+-\s+|\s*;\s*/).map(function (x) { return x.trim(); }).filter(Boolean);
        if (partes.length > 1) {
            var iNome = -1;
            for (var i = 0; i < partes.length; i++) {
                if (/[A-Za-zÀ-ÿ]{2,}/.test(partes[i]) && !RE_ART.test(partes[i]) && !RE_REF.test(partes[i])) { iNome = i; break; }
            }
            if (iNome < 0) { iNome = 0; }
            t = partes[iNome];
            var resto = partes.filter(function (x, j) { return j !== iNome; }).join(' · ');
            if (resto) { r.complemento = r.complemento ? r.complemento + ' · ' + resto : resto; }
        }

        m = RE_ART.exec(t) || RE_REF.exec(t);
        if (m) { r.complemento = (m[1].trim() + (r.complemento ? ' · ' + r.complemento : '')).trim(); t = t.slice(0, m.index); }

        m = /\s(\d{1,6})[\wº°]*\s*$/.exec(t);
        if (m) {
            var antes = normal(t.slice(0, m.index));
            var sobra = t.slice(0, m.index).replace(/[\s\-_.]+$/, '');
            if (!PRESO.test(antes) && /[A-Za-zÀ-ÿ]{3,}/.test(sobra)) {
                r.complemento = (m[1] + (r.complemento ? ' · ' + r.complemento : '')).trim();
                t = sobra;
            }
        }

        var pal = t.trim().split(/\s+/), corte = -1;
        for (var q = pal.length - 1; q > 0; q--) {
            if (MATERIAS.indexOf(normal(pal.slice(q).join(' '))) >= 0 || MATERIAS.indexOf(normal(pal[q])) >= 0) { corte = q; } else { break; }
        }
        if (corte > 0 && /[A-Za-zÀ-ÿ]{3,}/.test(pal.slice(0, corte).join(' '))) {
            var mat = pal.slice(corte).join(' ');
            r.complemento = r.complemento ? mat + ' · ' + r.complemento : mat;
            t = pal.slice(0, corte).join(' ');
        }

        t = t.replace(/[_]+/g, ' ').replace(/\s*\.\s*/g, ' ').replace(/[\s\-\u2013\u2014.,;:]+$/g, '').replace(/^[\s\-\u2013\u2014.,;:]+/g, '').replace(/\s+/g, ' ').trim();
        r.nome = t.toUpperCase();
        if (!/[A-Za-zÀ-ÿ]{2,}/.test(r.nome) || REF_PALAVRA.indexOf(normal(r.nome)) >= 0 || ehOrganizacional(r.nome)) {
            r.nome = orig.replace(/[_]+/g, ' ').replace(/\s+/g, ' ').trim().toUpperCase();
            r.semNome = true;
        }

        return r;
    }

    var falhaIa = function () { return BJ_T.t('expediente.js.lote.falha_ia'); };
    var el = function (nome) { return raiz.querySelector('[data-il="' + nome + '"]'); };
    /* Etapa 2 (IA): `origem` guarda os arquivos e a regra do último `montar`, para a IA e o "Voltar"; `modo` é
       'regra' ou 'ia'; `iniciou` some com os botões da IA assim que o Importar começa. */
    function estadoInicial() {
        return { lote: null, base: null, rodando: false, criou: false, fim: '', erro: '',
            origem: null, modo: 'regra', aviso: '', analisando: false, iniciou: false, vezIa: 0, doDrive: false, drive: null, lendo: false,
            vezConferir: 0, timerConferir: 0 };
    }
    var s = estadoInicial();
    /* Ids das pastas que o servidor já confirmou nesta página, de qualquer lote: numa nova tentativa, o servidor as
       descarta ao procurar a pasta que pode ter nascido sem a resposta chegar. */
    var idsConfirmados = [];

    function tamanho(b) {
        return b > 1048576 ? (b / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';
    }

    /* Marcadas e ainda não criadas, ou criadas com arquivos que a queda da conexão deixou para trás (`envio`): depois de
       uma interrupção, o botão retoma só estas (D6). */
    function pendentes() {
        return s.lote ? s.lote.filter(function (p) { return p.on && (!p.feita || p.envio); }) : [];
    }

    function totalDeArquivos(lista) {
        return lista.reduce(function (a, p) { return a + p.files.length; }, 0);
    }

    /* Os arquivos que ainda vão ser enviados: na pasta retomada, só os que faltam. */
    function arquivosAEnviar(lista) {
        return lista.reduce(function (a, p) { return a + p.files.length - (p.envio ? p.envio.proximo : 0); }, 0);
    }

    function abrir(e) {
        s = estadoInicial();
        s.doDrive = !!(e && e.detail && e.detail.drive && raiz.dataset.urlArvore);
        raiz.hidden = false;
        render();
        raiz.querySelector('.il-x').focus();
        // A coluna Nº PASTA é previsão; o número gravado é sempre o do servidor (D5).
        fetch(raiz.dataset.urlProximo + '?q=', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                var n = d ? parseInt(d.proximoNumero, 10) : NaN;
                if (!isNaN(n)) { s.base = n; render(); }
            })
            .catch(function () {});
    }

    function fechar() {
        if (s.rodando) { return; }
        // A lista é do servidor: se alguma pasta foi criada, recarrega para ela aparecer (D8).
        if (s.criou) { window.location.reload(); return; }
        raiz.hidden = true;
        s.lote = null;
    }

    function partesDe(fl) {
        return String(fl.webkitRelativePath || fl.name).split('/');
    }

    /* Importar é copiar a organização do computador (Samuel, 04/11/2026): as pastas do computador abaixo da pasta
       do BlueJus viram SUBPASTAS dos Documentos, pela mesma rota do explorador (`pasta_secao_criar`). `base` é quantos
       pedaços do caminho formam a pasta do BlueJus: 1 em "1 pasta só" e em "Arquivos sem caso", o tamanho do caminho
       da pasta na linha da IA e 0 nos arquivos soltos. Nas pastas de nível (L2) vale `nivel`: a pasta nova é a do nível
       escolhido (0 é a própria pasta escolhida) e o arquivo mais raso fica na pasta do pai. */
    var NIVEIS = 10; // CriarPastaSecaoUseCase::PROFUNDIDADE_MAXIMA

    function baseDa(p, partes) {
        if (p.pastaIa) { return p.pastaIa.split('/').length; }
        /* Nível da pasta nova (L2): 0 é a própria pasta escolhida. Arquivo mais raso que o nível fica na pasta do pai. */
        if (p.nivel !== undefined) { return Math.max(1, Math.min(p.nivel + 1, partes.length - 1)); }

        return p.base;
    }

    /* Onde o arquivo vai: as subpastas (até 10 níveis) e a descrição, que só leva o resto do caminho quando ele
       passa de 10 níveis (as pastas que sobraram, "N11/N12"). */
    function destinoDo(p, fl) {
        var partes = partesDe(fl);
        var pastas = partes.slice(baseDa(p, partes), -1).map(function (n) { return n.trim(); }).filter(function (n) { return n !== ''; });
        if (pastas.length <= NIVEIS) { return { pastas: pastas, descricao: '' }; }

        return { pastas: pastas.slice(0, NIVEIS), descricao: pastas.slice(NIVEIS).join('/') };
    }

    /* M1 do Farlei (11/12, desenho 03 de 09/12): o nível do cliente é descoberto pela árvore (`nivelDoCliente`) e a
       lista já vem montada nele. Substitui a pergunta D11 ("Esta é a pasta de um cliente só?", 04/11): as duas
       respostas continuam no seletor "Cada pasta nova vem de:" (nível 0 = 1 pasta só; 1º nível = uma por subpasta). */
    function lerPasta(files) {
        var lista = Array.prototype.slice.call(files);
        montar(lista, false, nivelDoCliente(lista));
    }

    /* "001 - Fulano", "01_Fulano", "1. Fulano" viram "Fulano": só o número da frente seguido de separador
       (espaço, -, _, ., ) ou º) e com nome depois. Nome que é só número ("2024") fica como está. */
    function semNumeroNaFrente(nome) {
        return nome.replace(/^\s*\d+(?:\s*[-_.)ºª°]+\s*|\s+)(?=[^\s\-_.)ºª°])/, '');
    }

    /* L2: as pastas do computador por nível, até 6 (0 a 5; eram 4 até a detecção do nível chegar, para caber
       Clientes/ano/letra/área/cliente) e parando no primeiro nível sem pastas. `exemplo` é a
       primeira pasta do nível (na ordem em que aparece) e `quantos` conta as pastas distintas dele. */
    function niveisDe(files) {
        var nomes = [], vistos = [];
        files.forEach(function (fl) {
            var pastas = partesDe(fl).slice(0, -1);
            pastas.forEach(function (nome, z) {
                if (z >= 6) { return; }
                var caminho = pastas.slice(0, z + 1).join('/');
                nomes[z] = nomes[z] || [];
                vistos[z] = vistos[z] || {};
                if (!vistos[z][caminho]) { vistos[z][caminho] = true; nomes[z].push(nome); }
            });
        });

        return nomes.map(function (lista, z) { return { nivel: z, exemplo: lista[0], quantos: lista.length }; });
    }

    /* Nível em que mora a pasta do cliente, descoberto pela árvore (desenho 03 de 09/12, bj-lote.js `nivelCliente`;
       M1 do Farlei, 11/12). Nível 0 é a própria pasta escolhida: nome de gente ou empresa, com arquivo solto ou só com
       subpastas internas (Anexos, Petições, Processo 1). Senão desce enquanto o nível de baixo for só divisória (ano,
       letra, área, Clientes, Acervo) e ainda houver pastas abaixo dele. Para no 5º nível, o último do seletor.
       Arquivo solto na escolhida só a faz pasta de um cliente quando abaixo dela não há duas ou mais pastas com nome de
       cliente (M5.2 do Farlei, 26/12): a planilha ou o leia-me na pasta de vários clientes juntava todos numa só. */
    function nivelDoCliente(files) {
        var porNivel = [], soltos = false;
        files.forEach(function (fl) {
            var partes = partesDe(fl);
            if (ignorado(partes)) { return; }
            if (partes.length === 2) { soltos = true; }
            for (var z = 0; z < partes.length - 1; z++) {
                porNivel[z] = porNivel[z] || {};
                porNivel[z][partes[z]] = true;
            }
        });
        var N = porNivel.map(function (o) { return Object.keys(o); });
        if (!N.length) { return 0; }
        var raiz = N[0][0] || '';
        if (raiz && !ehOrganizacional(raiz)) {
            if (soltos && (N[1] || []).filter(pareceCliente).length < 2) { return 0; }
            var n1 = N[1] || [];
            var clientesAbaixo = !!(N[2] && N[2].length && !N[2].every(ehOrganizacional));
            if (n1.length && n1.every(ehOrganizacional) && !clientesAbaixo) { return 0; }
        }
        var d = 0;
        while (N[d + 1] && N[d + 1].length && N[d + 1].every(ehOrganizacional) && N[d + 2] && N[d + 2].length) { d++; }

        return Math.min(d + 1, 5);
    }

    /* Pasta com nome de cliente (M5.2): fora divisória e pasta interna (`ehOrganizacional`), com nome que sobra da leitura
       e que não começa por divisória, pasta interna, matéria, peça ou bem ("Documentos pessoais", "Divórcio", "Ação de
       despejo", "Recurso", "Imóvel Rua X"). Só desempata o arquivo solto: na dúvida que sobra, separa (o erro que o Farlei
       relatou foi juntar) e o seletor "Cada pasta nova vem de:" volta para uma pasta só. */
    var PECAS = ['ACAO', 'PROCESSO', 'PROC', 'RECURSO', 'AGRAVO', 'APELACAO', 'RECLAMACAO', 'MANDADO', 'PEDIDO', 'REQUERIMENTO',
        'CONTRATO', 'CONTRATOS', 'PETICAO', 'PETICOES', 'MODELO', 'MODELOS', 'CERTIDAO', 'CERTIDOES', 'IMOVEL', 'IMOVEIS',
        'VEICULO', 'VEICULOS', 'CARRO', 'PENSAO', 'BENEFICIO', 'LAUDO', 'LAUDOS', 'EXAMES', 'PROVA'];
    function pareceCliente(nome) {
        if (ehOrganizacional(nome)) { return false; }
        var lido = lerNome(nome);
        if (lido.semNome) { return false; }
        var primeira = normal(lido.nome).split(' ')[0];

        return MATERIAS.indexOf(normal(lido.nome)) < 0 && MATERIAS.indexOf(primeira) < 0 && PECAS.indexOf(primeira) < 0
            && !ehOrganizacional(primeira);
    }

    /* Pasta nova de cada arquivo no nível `nivel`: a pasta daquele nível, ou a do pai quando o arquivo está mais raso. */
    function chaveDoGrupo(partes, nivel) {
        var pastas = partes.slice(0, -1);
        if (!pastas.length) { return 'NOVA PASTA'; }

        return pastas.length > nivel ? pastas.slice(0, nivel + 1).join('/') : pastas.join('/');
    }

    function subpastasMantidas(p) {
        var vistas = {};
        p.files.forEach(function (fl) {
            var pastas = destinoDo(p, fl).pastas;
            if (pastas.length) { vistas[pastas.join('/')] = true; }
        });

        return Object.keys(vistas).length;
    }

    /* O que o nome da pasta do computador diz (chips do desenho): vira o nome do cliente, o código, o documento, o
       processo e o complemento. Sem nome utilizável (só ano, "Anexos"...), fica o nome original e a linha avisa. */
    function lerGrupo(chave) {
        var bruto = chave.split('/').pop();
        var lido = lerNome(bruto);
        var cli = lido.semNome ? lido.nome : lido.nome.replace(/[_-]+/g, ' ').replace(/\s+/g, ' ').trim();
        var avisos = [];
        if (lido.semNome) { avisos.push(BJ_T.t('expediente.js.lote.aviso_sem_nome')); }
        if (cli.length > 70) { avisos.push(BJ_T.t('expediente.js.lote.aviso_nome_longo')); }

        return { cli: cli, bruto: bruto, codigo: lido.codigo, doc: lido.doc, processo: lido.processo, complemento: lido.complemento, semNome: lido.semNome, avisos: avisos };
    }

    /* `nivel` (0 a 5) só vale para pasta do computador; arquivos soltos viram uma pasta só. */
    function montar(files, solta, nivel) {
        s.origem = { files: Array.prototype.slice.call(files), solta: !!solta, nivel: nivel, ignorados: 0 };
        s.modo = 'regra';
        s.aviso = '';
        var grupos = {};
        Array.prototype.forEach.call(files, function (fl) {
            var partes = partesDe(fl);
            if (ignorado(partes)) { s.origem.ignorados++; return; }
            var k = solta ? 'NOVA PASTA' : chaveDoGrupo(partes, nivel);
            (grupos[k] = grupos[k] || []).push(fl);
        });
        var lote = Object.keys(grupos).sort(function (a, b) { return a.localeCompare(b, 'pt-BR'); }).map(function (k) {
            var p = { cli: '', files: grupos[k], on: true, feita: false, st: '', nup: '', avisos: [] };
            if (solta) {
                p.base = 0;
                p.cli = semNumeroNaFrente(k).replace(/[_-]+/g, ' ').replace(/\s+/g, ' ').trim().toUpperCase();

                return p;
            }
            p.nivel = nivel;
            var lido = lerGrupo(k);
            Object.keys(lido).forEach(function (campo) { p[campo] = lido[campo]; });
            p.subpastas = subpastasMantidas(p);

            return p;
        });
        if (!lote.length) {
            s.erro = BJ_T.t('expediente.js.lote.sem_arquivo');
            render();

            return;
        }
        s.lote = lote;
        s.erro = '';
        s.fim = '';
        render();
        conferirLote();
    }

    function resumo() {
        var sel = s.lote.filter(function (p) { return p.on; });

        var lixo = s.origem ? s.origem.ignorados : 0;

        return BJ_T.t('expediente.js.lote.resumo', { pastas: sel.length, arquivos: totalDeArquivos(sel) })
            + (s.base !== null ? BJ_T.t('expediente.js.lote.resumo_numeracao', { base: s.base }) : '')
            + (lixo ? BJ_T.t('expediente.js.lote.resumo_ignorados', { n: lixo }) : '');
    }

    /* `p.st` guarda o texto da situação já no idioma da página; a importada é a única comparada. */
    function textoImportada() { return BJ_T.t('expediente.js.lote.situacao_importada'); }

    function situacao(p) {
        if (p.st === textoImportada()) { return [p.st, 'importada']; }
        if (p.erroLinha) { return [p.st, 'recusada']; }
        if (p.st) { return [p.st, 'andando']; }
        if (p.ia && p.on) { return [BJ_T.t('expediente.js.lote.situacao_sugerida'), '']; }

        return p.on ? [BJ_T.t('expediente.js.lote.situacao_pronta'), ''] : [BJ_T.t('expediente.js.lote.situacao_ignorada'), 'ignorada'];
    }

    /* Atualiza só a linha da pasta, sem recriar os campos: quem digita o nome de outra linha não perde o foco. */
    function atualizarLinha(p) {
        var sit = situacao(p);
        p.ref.linha.className = 'il-linha' + (p.st === textoImportada() ? ' importada' : '');
        p.ref.nup.textContent = p.nup || p.previsto;
        p.ref.st.className = 'il-dir il-sit ' + sit[1];
        p.ref.st.textContent = sit[0];
        p.ref.cli.disabled = p.feita;
        p.ref.aviso.hidden = !p.aviso;
        p.ref.aviso.textContent = '';
        if (p.aviso) { p.ref.aviso.appendChild(iconeAviso()); p.ref.aviso.appendChild(document.createTextNode(' ' + p.aviso)); }
        p.ref.erro.hidden = !p.erroLinha;
        p.ref.erro.textContent = p.erroLinha || '';
        pintarConferencia(p);
    }

    /* Avisos da conferência no servidor (docs/specs/importar-lote-avisos-cliente-e-origem.md; desenho: achaCli, jaVeio):
       o cliente que já tem pastas e a pasta de origem já importada. Só informa: a pessoa decide e pode desmarcar. */
    function conferirLote() {
        var url = raiz.dataset.urlConferir;
        /* Depois de começar a importar, não confere mais: a pasta recém-criada acusaria a si mesma. */
        if (!url || !s.lote || s.iniciou || s.rodando) { return; }
        var lote = s.lote, vez = ++s.vezConferir;
        var linhas = lote.slice(0, LIMITE_DA_CONFERENCIA).map(function (p) { return { nome: p.cli || '', documento: p.doc || '', codigo_origem: p.codigo || '' }; });
        fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ _token: raiz.dataset.token, linhas: linhas })
        })
            .then(function (r) { return r.ok ? r.json() : null; })
            .catch(function () { return null; })
            .then(function (d) {
                if (vez !== s.vezConferir || s.lote !== lote || s.iniciou) { return; }
                /* Sem resposta, nenhum aviso velho fica na tela (o nome pode ter mudado). */
                var linhasDaResposta = d && Array.isArray(d.linhas) ? d.linhas : [];
                lote.forEach(function (p, i) {
                    var r = linhasDaResposta[i] || {};
                    p.jaTem = r.cliente || null;
                    p.origemJa = r.origem || null;
                    if (p.ref) { pintarConferencia(p); }
                });
            });
    }

    /* Trocar o nome da linha confere de novo, sem redesenhar a lista (quem digita não perde o foco). */
    function conferirDepoisDeDigitar() {
        clearTimeout(s.timerConferir);
        s.timerConferir = setTimeout(conferirLote, 400);
    }

    function pintarConferencia(p) {
        var ja = p.jaTem;
        p.ref.ja.hidden = !ja;
        p.ref.ja.textContent = ja ? BJ_T.t('expediente.js.lote.chip_cliente_ja_tem', { n: ja.pastas, nups: ja.nups.join(', ') }) : '';
        p.ref.chips.hidden = !p.ref.temChips && !ja;
        p.ref.jaVeio.hidden = !p.origemJa;
        p.ref.jaVeio.textContent = '';
        if (p.origemJa) {
            p.ref.jaVeio.appendChild(iconeAviso());
            p.ref.jaVeio.appendChild(document.createTextNode(' ' + BJ_T.t('expediente.js.lote.aviso_origem_ja_importada', { nup: p.origemJa })));
        }
    }

    function iconeAviso() {
        var i = document.createElement('i');
        i.className = 'bi bi-exclamation-triangle-fill';

        return i;
    }

    function chip(classe, texto) {
        var c = document.createElement('span');
        c.className = 'il-chip' + (classe ? ' ' + classe : '');
        c.textContent = texto;

        return c;
    }

    /* Chips do desenho (A2), nesta ordem: código de origem, CPF/CNPJ, processo, complemento, subpastas mantidas.
       A linha só existe se há pelo menos um. O chip de vínculo do desenho não entra (a ligação aparece só na mensagem do fim). */
    function chipsDe(p) {
        var lista = [];
        if (p.codigo) { lista.push(chip('', BJ_T.t('expediente.js.lote.chip_codigo', { codigo: p.codigo }))); }
        if (p.doc) { lista.push(chip('doc', (p.doc.length === 14 ? 'CNPJ ' : 'CPF ') + formatarDocumento(p.doc))); }
        if (p.processo) { lista.push(chip('processo', BJ_T.t('expediente.js.lote.chip_processo', { numero: p.processo }))); }
        if (p.complemento) { lista.push(chip('complemento', p.complemento)); }
        if (p.subpastas > 0) { lista.push(chip('', BJ_T.t('expediente.js.lote.chip_subpastas', { n: p.subpastas }))); }
        if (!lista.length) { return null; }
        var linha = document.createElement('span');
        linha.className = 'il-chips';
        lista.forEach(function (c) { linha.appendChild(c); });

        return linha;
    }

    function tipoDoArquivo(fl) {
        var nome = String(fl.name || '');
        for (var i = 0; i < TIPOS_DO_LOTE.length; i++) {
            if (TIPOS_DO_LOTE[i][1] && TIPOS_DO_LOTE[i][1].test(nome)) { return TIPOS_DO_LOTE[i][0]; }
        }

        return 'outro';
    }

    /* Conta por tipo e devolve "3 documentos · 1 imagem", do tipo com mais arquivos para o com menos (bj-lote.js
       `resumoTipos`). O plural vem da tradução, não do sufixo do desenho (que daria "apresentaçãos"). */
    function contarTipos(files) {
        var conta = {};
        files.forEach(function (fl) { var k = tipoDoArquivo(fl); conta[k] = (conta[k] || 0) + 1; });

        return conta;
    }

    function resumoDosTipos(conta) {
        return TIPOS_DO_LOTE.filter(function (t) { return conta[t[0]]; })
            .sort(function (a, b) { return conta[b[0]] - conta[a[0]]; })
            .map(function (t) { var n = conta[t[0]]; return BJ_T.t(n === 1 ? t[2] : t[3], { n: n }); })
            .join(' · ');
    }

    function avisoDaLinha(texto) {
        var av = document.createElement('div');
        av.className = 'il-aviso-linha';
        av.appendChild(iconeAviso());
        av.appendChild(document.createTextNode(' ' + texto));

        return av;
    }

    function renderLinhas() {
        var caixa = el('linhas');
        caixa.textContent = '';
        var k = 0;
        s.lote.forEach(function (p) {
            p.previsto = p.on && !p.feita && s.base !== null ? s.base + (k++) : '';
            var linha = document.createElement('div');

            var marca = document.createElement('input');
            marca.type = 'checkbox';
            marca.checked = p.on;
            marca.addEventListener('change', function () {
                if (s.rodando || p.feita) { marca.checked = p.on; return; }
                p.on = marca.checked;
                render();
            });

            var nup = document.createElement('b');
            nup.className = 'il-nup';

            var cli = document.createElement('input');
            cli.className = 'il-cli';
            cli.value = p.cli;
            cli.maxLength = 255;
            if (!p.cli) { cli.placeholder = BJ_T.t('expediente.js.lote.nome_cliente'); }
            cli.addEventListener('input', function () { p.cli = cli.value.toUpperCase(); conferirDepoisDeDigitar(); });

            if (p.semNome) { cli.className += ' sem-nome'; }

            /* Sob o nome: chips lidos do nome da pasta, "mesmo cliente que ..." ou "Arquivos sem caso" (IA), avisos
               de leitura, a pasta de origem e, na importação, o aviso ou o erro da resposta do servidor. */
            var nome = document.createElement('div');
            nome.className = 'il-nome';
            nome.appendChild(cli);
            var chips = chipsDe(p);
            var temChips = !!chips;
            if (!chips) { chips = document.createElement('span'); chips.className = 'il-chips'; }
            /* Por último entre os chips, como no desenho: "cliente já tem N pasta(s): ...". */
            var ja = chip('doc', '');
            chips.appendChild(ja);
            nome.appendChild(chips);
            var conta = contarTipos(p.files);
            if (p.files.length) {
                var tipos = document.createElement('span');
                tipos.className = 'il-tipos';
                tipos.textContent = resumoDosTipos(conta);
                nome.appendChild(tipos);
            }
            if (p.sub) {
                var sub = document.createElement('small');
                sub.className = 'il-mesmo';
                sub.textContent = p.sub;
                nome.appendChild(sub);
            }
            (p.avisos || []).forEach(function (texto) { nome.appendChild(avisoDaLinha(texto)); });
            /* Depois dos avisos de leitura, como no desenho: "Esta mesma pasta de origem já foi importada antes...". */
            var jaVeio = document.createElement('div');
            jaVeio.className = 'il-aviso-linha';
            nome.appendChild(jaVeio);
            // Compactado (.zip, .rar, .7z, .tar, .gz) vai como está: o conteúdo não é aberto nem vira documentos soltos.
            /* Os mesmos compactados que o upload aceita (#1129; .tar e .gz desde 11/12/2026): o aviso só conta
               o que entra de fato. */
            var guardados = p.files.filter(function (fl) { return COMPACTADO_ACEITO.test(String(fl.name || '')); }).length;
            if (guardados) { nome.appendChild(avisoDaLinha(BJ_T.t('expediente.js.lote.aviso_compactado', { n: guardados }))); }
            if (p.bruto && p.bruto !== p.cli) {
                var origem = document.createElement('div');
                origem.className = 'il-origem';
                origem.textContent = BJ_T.t('expediente.js.lote.pasta_de_origem', { nome: p.bruto });
                nome.appendChild(origem);
            }
            var aviso = document.createElement('div');
            aviso.className = 'il-aviso-linha';
            var erro = document.createElement('div');
            erro.className = 'il-erro-linha';
            nome.appendChild(aviso);
            nome.appendChild(erro);

            var qtd = document.createElement('span');
            qtd.className = 'il-dir il-qtd';
            qtd.textContent = p.files.length + ' · ' + tamanho(p.files.reduce(function (a, f) { return a + f.size; }, 0));

            var st = document.createElement('span');

            [marca, nup, nome, qtd, st].forEach(function (n) { linha.appendChild(n); });
            caixa.appendChild(linha);
            p.ref = { linha: linha, nup: nup, cli: cli, st: st, aviso: aviso, erro: erro, chips: chips, temChips: temChips, ja: ja, jaVeio: jaVeio };
            atualizarLinha(p);
        });
    }

    function render() {
        var sel = pendentes();
        el('vazio').hidden = s.doDrive || !!s.lote;
        el('drive').hidden = !s.doDrive || !!s.lote;
        el('ler-drive').disabled = s.lendo;
        el('ler-drive-txt').textContent = s.lendo ? BJ_T.t('expediente.js.lote.lendo_pasta') : BJ_T.t('expediente.js.lote.ler_pasta');
        el('tem').hidden = !s.lote;
        if (s.lote) {
            el('resumo').textContent = resumo();
            renderLinhas();
        }
        el('progresso').hidden = !s.rodando;
        el('fim').hidden = !s.fim;
        el('fim-txt').textContent = s.fim;
        renderIa();
        renderNivel();
        el('erro').hidden = !s.erro;
        el('erro').textContent = s.erro;
        el('importar').hidden = !(s.lote && !s.fim && sel.length > 0);
        el('btn-txt').textContent = s.rodando ? BJ_T.t('expediente.js.lote.importando') : BJ_T.t('expediente.js.lote.importar_n', { n: sel.length });
        raiz.querySelector('.il-cancelar').textContent = s.fim ? BJ_T.t('expediente.js.lote.concluir') : BJ_T.t('expediente.js.lote.cancelar');
    }

    /* L2: "Cada pasta nova vem de:". Só para pasta do computador (nunca arquivos soltos nem a sugestão da IA) e só com 2
       ou mais níveis, inclusive quando a detecção escolheu o nível 0. Começa no nível descoberto e trava assim que a importação começa. */
    function renderNivel() {
        var caixa = el('nivel-caixa'), select = el('nivel');
        var ops = s.lote && s.origem && !s.origem.solta && s.modo === 'regra' ? niveisDe(arquivosDaOrigem()) : [];
        caixa.hidden = ops.length < 2;
        if (caixa.hidden) { return; }
        select.textContent = '';
        ops.forEach(function (o) {
            var op = document.createElement('option');
            op.value = String(o.nivel);
            op.textContent = o.nivel === 0
                ? BJ_T.t('expediente.js.lote.nivel_propria', { exemplo: o.exemplo })
                : BJ_T.t('expediente.js.lote.nivel_n', { nivel: o.nivel, quantos: o.quantos, exemplo: o.exemplo });
            select.appendChild(op);
        });
        select.value = String(s.origem.nivel);
        select.disabled = s.rodando || s.iniciou;
    }

    /* Trocar o nível reanalisa a pasta e descarta nomes editados e linhas desmarcadas (como no desenho). */
    function trocarNivel(nivel) {
        if (!s.origem || s.origem.solta || s.rodando || s.iniciou || isNaN(nivel)) { return; }
        montar(s.origem.files, false, nivel);
    }

    /* Os botões da IA só existem quando a BlueJus IA está disponível (o Twig não os renderiza fora disso). Só para
       lote de pasta, nunca para arquivos soltos, e somem quando o Importar começa. */
    function renderIa() {
        var sugerir = el('sugerir'), voltar = el('voltar-regra');
        var pode = !!(s.lote && s.origem && !s.origem.solta && !s.iniciou && !s.fim);
        if (sugerir) {
            sugerir.hidden = !(pode && s.modo === 'regra');
            sugerir.disabled = s.analisando;
            el('sugerir-txt').textContent = s.analisando ? BJ_T.t('expediente.js.lote.analisando') : BJ_T.t('expediente.js.lote.sugerir');
        }
        if (voltar) { voltar.hidden = !(pode && s.modo === 'ia') || s.analisando; }
        el('aviso-ia').hidden = !(s.lote && s.modo === 'ia' && s.aviso);
        el('aviso-ia').textContent = s.aviso;
    }

    function caminhoDe(fl) {
        return partesDe(fl).join('/');
    }

    /* Só os arquivos que a regra aceitou (sem lixo nem oculto), os mesmos do "Voltar". */
    function arquivosDaOrigem() {
        return s.origem.files.filter(function (fl) { return !ignorado(partesDe(fl)); });
    }

    function nomeDaPasta(caminho) {
        var partes = caminho.split('/');

        return partes[partes.length - 1];
    }

    /* A sugestão só troca as linhas: um caso por pasta do computador, com os arquivos de caminho que começa com
       `pasta + '/'`. O que não caiu em caso vai para "Arquivos sem caso", desmarcada. Nada some. */
    function aplicarSugestao(d) {
        var arquivos = arquivosDaOrigem(), usados = [], lote = [];
        (d.casos || []).forEach(function (c) {
            var prefixo = c.pasta + '/';
            var files = arquivos.filter(function (fl, i) {
                if (usados[i] || caminhoDe(fl).indexOf(prefixo) !== 0) { return false; }
                usados[i] = true;

                return true;
            });
            if (!files.length) { return; }
            lote.push({ cli: String(c.cliente || '').toUpperCase(), files: files, on: true, feita: false, st: '', nup: '',
                base: 0, ia: true, pastaIa: c.pasta, sub: c.mesmoClienteQue ? BJ_T.t('expediente.js.lote.mesmo_cliente', { pasta: nomeDaPasta(c.mesmoClienteQue) }) : '' });
        });
        var resto = arquivos.filter(function (fl, i) { return !usados[i]; });
        if (resto.length) {
            lote.push({ cli: '', files: resto, on: false, feita: false, st: '', nup: '', base: 1, ia: true, pastaIa: '',
                sub: BJ_T.t('expediente.js.lote.sem_caso') });
        }
        s.lote = lote;
        conferirLote();
        s.modo = 'ia';
        s.aviso = BJ_T.t('expediente.js.lote.aviso_ia')
            + (d.truncado ? BJ_T.t('expediente.js.lote.aviso_ia_truncado') : '');
        s.erro = '';
    }

    function sugerir() {
        if (!s.origem || s.origem.solta || s.analisando || s.rodando || s.iniciou) { return; }
        var origem = s.origem, vez = ++s.vezIa;
        s.analisando = true;
        s.erro = '';
        render();
        fetch(raiz.dataset.urlSugerir, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ _token: raiz.dataset.token, caminhos: arquivosDaOrigem().map(caminhoDe) })
        })
            .then(function (r) { return r.json().catch(function () { return { status: 'erro', mensagem: falhaIa() }; }); })
            .catch(function () { return { status: 'erro', mensagem: falhaIa() }; })
            .then(function (d) {
                /* Trocou de pasta, voltou ou começou a importar enquanto a IA pensava: a resposta não vale mais. */
                if (vez !== s.vezIa || s.origem !== origem) { return; }
                s.analisando = false;
                if (s.iniciou || s.rodando) { render(); return; }
                if (d && d.status === 'ok') {
                    aplicarSugestao(d);
                } else {
                    s.erro = (d && d.mensagem) || falhaIa();
                    /* I.A. gratuita da pessoa acabou: abre a janela do convite (ia-saldo.js, quando a página a tem). */
                    if (d && window.BJIaSaldo) { window.BJIaSaldo.recusou(d); }
                }
                render();
            });
    }

    function voltarARegra() {
        if (!s.origem || s.rodando || s.iniciou) { return; }
        s.vezIa++;
        s.analisando = false;
        montar(s.origem.files, s.origem.solta, s.origem.nivel);
    }

    /* Drive: a árvore do servidor vira a mesma lista que o navegador dá no lote do computador. */
    function lerDrive() {
        var link = el('drive-link').value.trim();
        if (!link || s.lendo) { return; }
        s.lendo = true;
        s.erro = '';
        render();
        fetch(raiz.dataset.urlArvore + '?pasta=' + encodeURIComponent(link), { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json().catch(function () { return { status: 'erro' }; }); })
            .catch(function () { return { status: 'erro' }; })
            .then(function (d) {
                s.lendo = false;
                if (!d || d.status !== 'ok') {
                    s.erro = (d && d.mensagem) || BJ_T.t('expediente.js.lote.drive_erro');
                    render();

                    return;
                }
                s.drive = d;
                var itens = d.itens.map(function (i) {
                    return { webkitRelativePath: i.caminho, name: nomeDaPasta(i.caminho), size: i.tamanho, driveId: i.id, recusa: i.recusa };
                });
                if (!itens.length) {
                    s.erro = BJ_T.t('expediente.js.lote.sem_arquivo');
                    render();

                    return;
                }
                lerPasta(itens);
                if (d.truncado) {
                    s.erro = BJ_T.t('expediente.js.lote.drive_truncado');
                    render();
                }
            });
    }

    /* A pasta do Drive que corresponde à linha, para a pasta criada ficar ligada a ela (o envio automático usa a
       pasta de origem e não a renomeia). Só quando a pasta do Drive tem os arquivos desta linha e de nenhuma outra:
       ligar a pasta de vários clientes a um deles traria os arquivos dos outros de volta. */
    function pastaDoDrive(p) {
        if (!s.drive || !p.files.length || !p.files[0].driveId) { return ''; }
        var partes = partesDe(p.files[0]);
        var prefixo = partes.slice(0, baseDa(p, partes)).join('/');
        if (!prefixo) { return ''; }
        var dentro = function (fl) { return caminhoDe(fl).indexOf(prefixo + '/') === 0; };
        if (!p.files.every(dentro)) { return ''; }
        var naPasta = s.drive.itens.filter(function (i) {
            return i.caminho.indexOf(prefixo + '/') === 0 && !ignorado(i.caminho.split('/'));
        }).length;
        if (naPasta !== p.files.length) { return ''; }
        var achada = s.drive.pastas.filter(function (x) { return x.caminho === prefixo; })[0];

        return achada ? achada.id : '';
    }

    function progresso(texto, fracao) {
        if (texto !== null) { el('prog-txt').textContent = texto; }
        if (fracao === null) { return; }
        var pct = Math.round(fracao * 100) + '%';
        el('pct').textContent = pct;
        el('barra').style.width = pct;
    }

    function postar(url, dados) {
        return fetch(url, { method: 'POST', body: dados, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) {
                var http = r.status;

                return r.json().then(function (d) {
                    if (d && typeof d === 'object') { d.http = http; }

                    return d;
                }).catch(function () {
                    // Resposta 2xx cortada no meio também é queda: o servidor pode ter feito o pedido. Desviado = login.
                    return { status: 'erro', error: BJ_T.t('expediente.js.lote.motivo_nao_enviar'), http: http, caiu: r.ok && !r.redirected, desviado: r.redirected };
                });
            });
    }

    /* O pedido não teve resposta do sistema: a conexão caiu, ou quem respondeu foi o servidor da frente com o sistema
       fora do ar (502 em diante: publicação ou reinício). O erro 500 não entra: é só daquele pedido. */
    function semResposta(r) { return !!r && (!!r.caiu || r.http >= 502); }

    /* Um envio pode falhar por causa do próprio arquivo (apagado ou mudado no computador) com a conexão boa. Só esta
       conferência separa os dois casos: true quando o sistema responde. */
    function conexaoViva() {
        if (navigator.onLine === false) { return Promise.resolve(false); }

        return fetch(raiz.dataset.urlProximo + '?q=', { cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.status < 502; })
            .catch(function () { return false; });
    }

    /* Cria, na pasta nova, as subpastas que os arquivos da linha pedem, em ordem alfabética (o pai antes do filho),
       pela rota do explorador. Devolve `lugar(destino)`: a subpasta mais funda que existe e a descrição. Se uma
       subpasta não pôde ser criada, o arquivo fica na mais funda que deu certo e o resto do caminho vai na descrição:
       nenhum arquivo deixa de ser enviado por causa da subpasta. Devolve null se a conexão caiu; as já criadas ficam em
       `p.envio.ids` e não se repetem na retomada. */
    async function criarSubpastas(p) {
        var criada = p.envio.criada;
        var ids = p.envio.ids;
        var caminhos = {};
        p.files.forEach(function (fl) {
            var pastas = destinoDo(p, fl).pastas;
            for (var n = 1; n <= pastas.length; n++) { caminhos[pastas.slice(0, n).join('/')] = pastas.slice(0, n); }
        });
        var ordem = Object.keys(caminhos).sort(function (a, b) {
            var pa = caminhos[a], pb = caminhos[b];
            for (var n = 0; n < Math.min(pa.length, pb.length); n++) {
                var c = pa[n].localeCompare(pb[n], 'pt-BR');
                if (c !== 0) { return c; }
            }

            return pa.length - pb.length;
        });
        if (ordem.length && criada.secaoUrl) {
            progresso(BJ_T.t('expediente.js.lote.criando_subpastas', { cliente: p.cli }), null);
            for (var i = 0; i < ordem.length; i++) {
                var pastas = caminhos[ordem[i]];
                var pai = pastas.length > 1 ? ids[pastas.slice(0, -1).join('/')] : null;
                if (ids[ordem[i]] || (pastas.length > 1 && !pai)) { continue; }
                var dados = new FormData();
                dados.append('_token', criada.secaoToken);
                dados.append('nome', pastas[pastas.length - 1]);
                if (pai) { dados.append('paiId', String(pai)); }
                var r;
                try {
                    r = await postar(criada.secaoUrl, dados);
                } catch (e) {
                    r = { caiu: true };
                }
                if (r && r.id) { ids[ordem[i]] = r.id; }
                if (semResposta(r) && !(await conexaoViva())) { return null; }
            }
        }

        return {
            lugar: function (destino) {
                var n = destino.pastas.length;
                while (n > 0 && !ids[destino.pastas.slice(0, n).join('/')]) { n--; }
                var resto = destino.pastas.slice(n);
                var descricao = resto.concat(destino.descricao ? [destino.descricao] : []).join('/');

                return { secaoId: n > 0 ? ids[destino.pastas.slice(0, n).join('/')] : null, descricao: descricao };
            }
        };
    }

    /* Motivo curto da recusa do upload, sem repetir o nome do arquivo (o servidor manda '"nome": excede ...'). */
    function motivoCurto(erro) {
        var limite = /excede o limite de (\d+) MB/.exec(erro);
        if (limite) { return BJ_T.t('expediente.js.lote.motivo_passa_de', { mb: limite[1] }); }
        if (/Tipo de arquivo não permitido/i.test(erro)) { return BJ_T.t('expediente.js.lote.motivo_tipo'); }
        var pacote = /não é um arquivo (\.\w+) válido/.exec(erro);
        if (pacote) { return BJ_T.t('expediente.js.lote.motivo_invalido', { ext: pacote[1] }); }
        var resto = erro.replace(/^"[^"]*":\s*/, '').replace(/\.\s*$/, '').trim();

        return resto ? resto.charAt(0).toLowerCase() + resto.slice(1) : BJ_T.t('expediente.js.lote.motivo_nao_enviar');
    }

    /* "2 arquivos não foram anexados: a.jpg (passa de 3 MB) e b.exe (tipo não aceito)". Até 5 pelo nome;
       passou disso, "e mais N". */
    function fraseDosRecusados(lista) {
        var MAX = 5;
        var itens = lista.slice(0, MAX).map(function (x) { return x.nome + ' (' + x.motivo + ')'; });
        var resto = lista.length - itens.length;
        var juntos = resto > 0
            ? itens.join(', ') + BJ_T.t('expediente.js.lote.recusados_e_mais', { n: resto })
            : itens.length > 1 ? itens.slice(0, -1).join(', ') + BJ_T.t('expediente.js.lote.recusados_e') + itens[itens.length - 1] : itens[0];

        return (lista.length === 1 ? BJ_T.t('expediente.js.lote.recusados_um') : BJ_T.t('expediente.js.lote.recusados_n', { n: lista.length })) + juntos;
    }

    function avancar(conta, quantos) {
        conta.feitos += quantos;
        progresso(null, conta.tot ? conta.feitos / conta.tot : 1);
    }

    function dadosDaPasta(p) {
        var dados = new FormData();
        dados.append('_token', raiz.dataset.token);
        dados.append('nome_cliente', p.cli.trim());
        var origemNoDrive = pastaDoDrive(p);
        if (origemNoDrive) { dados.append('drive_folder_id', origemNoDrive); }
        // CPF/CNPJ lido do nome da pasta (dígitos): o servidor revalida e decide se liga ou cria o cadastro.
        if (p.doc) { dados.append('documento', p.doc); }
        // Complemento lido do nome (o servidor o grava como ação da pasta quando a linha não tem ação).
        if (p.complemento) { dados.append('complemento', p.complemento); }
        // Código de origem e processo (CNJ) lidos do nome: o servidor revalida o processo e só então grava.
        if (p.codigo) { dados.append('codigo_origem', p.codigo); }
        if (p.processo) { dados.append('processo', p.processo); }
        // Nova tentativa depois de um pedido sem resposta certa: a pasta pode ter nascido. O servidor a procura antes
        // de criar outra (há quantos segundos foi a primeira tentativa, com que nome, e as pastas já confirmadas).
        if (p.duvida) {
            dados.append('tentou_ha', String(Math.max(0, Math.ceil((Date.now() - p.duvida.quando) / 1000))));
            dados.append('nome_tentado', p.duvida.nome);
            dados.append('confirmadas', idsConfirmados.join(','));
        }

        return dados;
    }

    /* Cria a pasta da linha. Recusa ou erro desta pasta: o motivo fica na linha e o lote segue. `s.erro` preenchido:
       o lote para (conexão caída, sessão vencida, sem permissão). Devolve true se a pasta existe e recebe arquivos. */
    async function criarPastaDaLinha(p, conta) {
        var tentativa = { quando: Date.now(), nome: p.cli.trim() };
        var criada;
        try {
            criada = await postar(raiz.dataset.urlPasta, dadosDaPasta(p));
        } catch (e) {
            criada = { caiu: true };
        }
        criada = criada || {};
        if (criada.status !== 'ok' && (semResposta(criada) || criada.http >= 500)) { p.duvida = p.duvida || tentativa; }
        if (semResposta(criada)) {
            s.erro = BJ_T.t('expediente.js.lote.criar_falha_conexao', { cliente: p.cli });

            return false;
        }
        if (criada.status !== 'ok' && (criada.http === 409 || criada.http === 422 || criada.http === 500)) {
            // Só esta pasta não nasce: o aviso fica na linha e o lote continua.
            p.st = BJ_T.t('expediente.js.lote.situacao_nao_criada');
            p.erroLinha = criada.erro || criada.mensagem || BJ_T.t('expediente.js.lote.criar_erro', { cliente: p.cli });
            conta.naoCriadas++;
            avancar(conta, p.files.length);
            atualizarLinha(p);

            return false;
        }
        if (criada.status !== 'ok') {
            s.erro = criada.mensagem || (criada.desviado ? BJ_T.t('expediente.js.lote.sessao_expirada') : BJ_T.t('expediente.js.lote.criar_erro', { cliente: p.cli }));

            return false;
        }
        // Criada é criada: daqui em diante a linha não volta para a fila, nem se o lote parar no meio.
        p.feita = true;
        p.duvida = null;
        p.nup = criada.nup;
        p.st = '';
        p.erroLinha = '';
        p.aviso = criada.aviso || '';
        if (criada.recuperada) { p.cli = criada.cliente; p.ref.cli.value = p.cli; }
        idsConfirmados.push(criada.id);
        if (criada.ligada) { conta.ligadas++; }
        conta.novas.push(criada.nup);
        s.criou = true;
        progresso(BJ_T.t('expediente.js.lote.progresso_pasta', { nup: criada.nup, cliente: p.cli }), conta.tot ? conta.feitos / conta.tot : 0);
        if (!criada.uploadUrl) {
            // Pasta criada, mas a pessoa não pode anexar nela (D2).
            p.st = BJ_T.t('expediente.js.lote.situacao_sem_permissao');
            avancar(conta, p.files.length);
            atualizarLinha(p);

            return false;
        }
        p.envio = { criada: criada, ids: {}, proximo: 0 };

        return true;
    }

    async function enviarArquivo(p, fl, secoes) {
        var criada = p.envio.criada, arq = new FormData(), destino = destinoDo(p, fl), lugar = secoes.lugar(destino);
        arq.append('_token', criada.uploadToken);
        // A única diferença entre as origens: o arquivo do computador sobe; o do Drive o servidor baixa.
        if (fl.driveId) {
            arq.append('drive_file_id', fl.driveId);
        } else {
            arq.append('arquivo', fl);
        }
        arq.append('categoria', 'DEMAIS');
        if (lugar.secaoId) { arq.append('secao_id', String(lugar.secaoId)); }
        if (lugar.descricao) { arq.append('descricao', lugar.descricao); }
        try {
            return await postar(fl.driveId ? criada.uploadDriveUrl : criada.uploadUrl, arq);
        } catch (e) {
            return { success: false, caiu: true, error: BJ_T.t('expediente.js.lote.motivo_conexao') };
        }
    }

    function pararNoEnvio(p) {
        s.erro = BJ_T.t('expediente.js.lote.enviar_falha_conexao', { cliente: p.cli });
        p.st = BJ_T.t('expediente.js.lote.situacao_incompleta');
        atualizarLinha(p);

        return false;
    }

    /* Envia os arquivos da linha, do `p.envio.proximo` em diante. Devolve false quando o lote tem de parar: com a conexão
       caída, `p.envio` fica e o Importar segue dali. O arquivo que estava a caminho na queda não é reenviado (ele pode
       ter chegado): entra na lista dos não anexados, com o motivo. */
    async function anexarDaLinha(p, conta) {
        var secoes = await criarSubpastas(p);
        if (!secoes) { return pararNoEnvio(p); }
        while (p.envio.proximo < p.files.length) {
            var fl = p.files[p.envio.proximo++];
            if (fl.recusa) {
                // Drive: o que não dá para baixar (formulário, atalho, grande demais) nem sai do Drive.
                conta.recusados.push({ nome: fl.name, motivo: fl.recusa });
                avancar(conta, 1);
                continue;
            }
            var r = (await enviarArquivo(p, fl, secoes)) || {};
            if (r.success) {
                conta.anexados++;
                if (r.duplicadoDe && r.duplicadoDe.length) { conta.iguais++; }
            } else if (r.codigo === 'espaco_esgotado') {
                // Cota do plano acabou: os próximos arquivos falhariam todos (D6).
                s.erro = r.mensagem || r.error;
                p.st = BJ_T.t('expediente.js.lote.situacao_incompleta');
                p.envio = null;
                atualizarLinha(p);

                return false;
            } else {
                conta.recusados.push({ nome: fl.name, motivo: motivoCurto(r.error || r.mensagem || '') });
                if (semResposta(r) && !(await conexaoViva())) { return pararNoEnvio(p); }
            }
            avancar(conta, 1);
        }
        p.envio = null;
        p.st = textoImportada();
        atualizarLinha(p);

        return true;
    }

    /* "N pasta(s) criada(s) (nº ...) com N documento(s)..."; quando só retomou envios, "N documento(s) anexado(s)". */
    function fraseDoFim(conta) {
        var novas = conta.novas;
        if (!novas.length && !conta.retomadas) { return ''; }
        var comeco = novas.length
            ? BJ_T.t('expediente.js.lote.fim', { pastas: novas.length, numeros: novas.length > 1 ? BJ_T.t('expediente.js.lote.faixa', { de: novas[0], ate: novas[novas.length - 1] }) : novas[0], docs: conta.anexados })
            : BJ_T.t('expediente.js.lote.fim_so_documentos', { docs: conta.anexados });

        return comeco
            + (conta.iguais ? BJ_T.t('expediente.js.lote.fim_iguais', { n: conta.iguais }) : '')
            + (conta.ligadas ? BJ_T.t('expediente.js.lote.fim_ligadas', { n: conta.ligadas }) : '')
            + (conta.recusados.length ? '. ' + fraseDosRecusados(conta.recusados) : '')
            + '.';
    }

    async function importar() {
        var sel = pendentes();
        if (!sel.length || s.rodando) { return; }
        if (sel.some(function (p) { return !p.cli.trim(); })) {
            s.erro = BJ_T.t('expediente.js.lote.nome_obrigatorio');
            render();

            return;
        }

        var conta = { tot: arquivosAEnviar(sel), feitos: 0, anexados: 0, iguais: 0, ligadas: 0, naoCriadas: 0, retomadas: 0, recusados: [], novas: [] };
        s.rodando = true;
        s.iniciou = true;
        s.analisando = false;
        s.vezIa++;
        s.erro = '';
        render();
        progresso(BJ_T.t('expediente.js.lote.preparando'), 0);

        for (var i = 0; i < sel.length && !s.erro; i++) {
            var p = sel[i];
            if (p.envio) {
                conta.retomadas++;
                progresso(BJ_T.t('expediente.js.lote.progresso_pasta', { nup: p.nup, cliente: p.cli }), null);
            } else if (!(await criarPastaDaLinha(p, conta))) {
                continue;
            }
            await anexarDaLinha(p, conta);
        }

        s.rodando = false;
        var frase = fraseDoFim(conta);
        if (!s.erro && conta.naoCriadas) { s.erro = BJ_T.t('expediente.js.lote.fim_nao_criadas', { n: conta.naoCriadas }); }
        if (s.erro) {
            // Interrompido ou com pasta não criada: o que já foi feito fica dito junto do erro, e o botão retoma o resto.
            s.erro += frase ? ' ' + frase : '';
        } else {
            s.fim = frase;
        }
        render();
    }

    raiz.addEventListener('click', function (e) {
        var alvo = e.target.closest(ACOES);
        if (!alvo) { return; }
        var acao = alvo.getAttribute('data-il');
        if (acao === 'fechar') { fechar(); }
        if (acao === 'trocar' && !s.rodando) {
            s.lote = null; s.fim = ''; s.erro = ''; s.origem = null; s.modo = 'regra'; s.aviso = '';
            s.analisando = false; s.iniciou = false; s.vezIa++;
            render();
        }
        if (acao === 'sugerir') { sugerir(); }
        if (acao === 'voltar-regra') { voltarARegra(); }
        if (acao === 'importar') { importar(); }
        if (acao === 'ler-drive') { lerDrive(); }
    });
    el('drive-link').addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); lerDrive(); }
    });
    /* Janela aberta POR CIMA do lote: o convite do saldo da IA (ia-saldo.js, aberto pelo `sugerir`) ou um modal do
       Bootstrap que ele abre (indicação). O Esc é dela, não do lote. */
    function camadaPorCima() {
        var convite = document.querySelector('[data-ia-saldo-janela]');

        return !!(convite && !convite.hidden) || !!document.querySelector('.modal.show');
    }

    /* Esc em camadas (desenho 03 de 09/12, `_esc`): com o lote aberto, o Esc é só dele (captura na janela, antes dos
       outros ouvintes da tela) e não fecha nada embaixo; durante a importação não fecha nem o lote (`fechar` sai).
       Se há janela por cima do lote, o Esc segue para ela. */
    window.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || raiz.hidden || camadaPorCima()) { return; }
        e.preventDefault();
        e.stopImmediatePropagation();
        fechar();
    }, true);
    el('nivel').addEventListener('change', function (e) { trocarNivel(parseInt(e.target.value, 10)); });
    el('ler-pasta').addEventListener('change', function (e) { lerPasta(e.target.files); e.target.value = ''; });
    el('ler-arquivos').addEventListener('change', function (e) { montar(e.target.files, true, 0); e.target.value = ''; });

    document.addEventListener('bj:importar-lote', abrir);
})();
