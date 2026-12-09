/**
 * Partes puras da batida do ponto, num lugar só.
 *
 * Saíram de `templates/ponto/index.html.twig` para que a tela do ponto e o atalho do cabeçalho
 * usem a MESMA avaliação de cerca, o MESMO leitor de posição com prazo e a MESMA classificação da
 * resposta. Nada aqui lê ou escreve na tela: quem chama passa a posição, as sedes, a URL e o que
 * fazer quando a posição chega, e traduz a classificação devolvida nos próprios avisos.
 *
 * Specs: `docs/specs/ponto-batida-nao-se-perde-no-navegador.md`,
 * `docs/specs/ponto-batida-que-responde-e-conta-certa.md` e
 * `docs/specs/presenca-e-ponto-no-cabecalho.md` (§3, "Envio, com a lógica da tela do ponto num
 * lugar só").
 *
 * Exposto em `window.PontoBatida`.
 */
(function () {
    'use strict';

    // Prazo próprio para atualizar a posição antes de enviar a batida.
    //
    // `getCurrentPosition` resolve apenas pelos callbacks do navegador, e existe um estado em que
    // ele não chama nenhum dos dois: com o documento oculto (tela apagada, troca de aplicativo,
    // celular no bolso) o Android SUSPENDE a geolocalização — e aí o `timeout` da própria API
    // também não corre, porque o relógio dele é do pedido de posição. Um `await` direto nessa
    // promessa trava para sempre e a batida NUNCA chega a ser enviada: sem erro, sem aviso e sem
    // linha no banco. Foi o defeito que originou esta frente
    // (`docs/specs/ponto-batida-nao-se-perde-no-navegador.md`).
    //
    // 🔑 O ganho é sobre a SUSPENSÃO, não sobre o relógio: `setTimeout` também é do navegador, e
    // aba oculta o estrangula (e página congelada nem roda JS). A diferença é que timer estrangulado
    // volta a disparar quando a página volta, enquanto a geolocalização suspensa pode não chamar
    // callback nenhum. Por isso o invariante abaixo vale em tempo de PÁGINA RODANDO, não em tempo
    // de relógio de parede — e é por isso que existe o `LIMITE_ATRASO_ENVIO_MS` lá no envio.
    //
    // Invariante: `lerPosicaoComPrazo` NUNCA rejeita e, com a página rodando, NUNCA demora mais que
    // `prazoMs`. É o que garante que o `fetch` da batida sempre acontece. Devolve `null` quando não
    // deu para atualizar a posição — e aí vale a que já está na mão, mesmo comportamento do antigo
    // ramo de erro.
    const GPS_PRAZO_ATUALIZACAO_MS = 5000;

    // Melhor leitura recente (spec `docs/specs/ponto-gps-melhor-leitura.md` §3). Antes valia a ÚLTIMA leitura, e a
    // leitura pedida no toque podia piorar a posição (15 m virava 97 m) e recusar quem estava dentro do raio. Agora a
    // tela guarda as leituras dos últimos `LEITURA_VALIDADE_MS` e vale a de menor precisão em metros entre elas.
    //
    // L1: leitura com mais de 90 s sai da guarda. L2: leitura nova que não se sobrepõe a uma anterior (centros mais
    // distantes que a soma das duas precisões) tira a anterior: a pessoa andou, e a leitura velha, mesmo mais precisa,
    // não descreve mais onde ela está. L3: a guarda nunca lança e guarda no máximo `LEITURAS_NA_GUARDA_NO_MAXIMO`.
    //
    // L1b: a idade é o atraso da medição na chegada mais o MAIOR entre o tempo decorrido e o relógio desde a chegada.
    // O tempo decorrido para com o aparelho dormindo, e o relógio pode ser atrasado pela pessoa: pelo maior dos dois,
    // basta um estar certo para a leitura velha não passar por recente. O atraso (`position.timestamp` antes da
    // chegada) só conta entre 0 e `ATRASO_DA_MEDICAO_MAXIMO_MS`; fora disso é 0, porque o navegador pode carimbar a
    // medição com um relógio que não é o do aparelho, e a leitura nova não pode ser jogada fora por isso (L1e).
    // L1c: a tela esvazia a guarda quando volta a ficar visível (ver `esvaziar`).
    const LEITURA_VALIDADE_MS = 90000;
    const ATRASO_DA_MEDICAO_MAXIMO_MS = 60000;
    const LEITURAS_NA_GUARDA_NO_MAXIMO = 50;

    // No toque (T1): a precisão que já basta, a mesma medida que o servidor usa para aceitar a margem, e o prazo para
    // tentar chegar nela. O toque espera até `LIMITE_ATRASO_ENVIO_MS` antes de desistir do envio: 8 s cabem com folga.
    const GPS_PRECISAO_ALVO_METROS = 50;
    const GPS_PRAZO_MELHORIA_MS = 8000;

    // Teto entre o toque e o envio. O caminho normal gasta no máximo o prazo do GPS acima; só
    // estoura quando a aba ficou congelada no meio. Ver a guarda em `enviarBatida`.
    const LIMITE_ATRASO_ENVIO_MS = 60000;

    // Teto do envio em si. Sem ele, conexão pendurada deixa o botão em "Registrando..." para
    // sempre — o MESMO sintoma que o prazo do GPS resolveu, por outro caminho. `fetch` só
    // desiste sozinho quando o sistema operacional decide, o que pode não acontecer nunca.
    const ENVIO_PRAZO_MS = 15000;

    // Teto da busca da tela do ponto depois de uma batida com sucesso. Mesmo motivo do prazo do
    // envio: sem ele, uma conexão pendurada deixaria o botão travado para sempre esperando a tela
    // atualizar. Estourou: quem chama trata como falha e cai no plano B (recarregar).
    const TELA_PRAZO_MS = 15000;

    function distanciaEmMetros(lat1, lon1, lat2, lon2) {
        const raioTerra = 6371000;
        const rad = (g) => g * Math.PI / 180;
        const dLat = rad(lat2 - lat1);
        const dLon = rad(lon2 - lon1);
        const a = Math.sin(dLat / 2) ** 2
            + Math.cos(rad(lat1)) * Math.cos(rad(lat2)) * Math.sin(dLon / 2) ** 2;

        return raioTerra * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    }

    /**
     * Onde a pessoa está, em relação às sedes.
     *
     * `posicao` é `{ latitude, longitude, precisaoGps }` (ou `null`); `sedes` é a lista
     * `{ nome, latitude, longitude, raio }` do escritório ativo.
     *
     * 🔑 Três situações, não duas. `indeterminado` existe porque precisão de GPS não é enfeite: com
     * 120 m de erro e 70 m de distância o aparelho LITERALMENTE não sabe dizer se está dentro. A
     * tela trata isso como "pode tentar" e deixa o servidor decidir.
     *
     * 🔑 Esta avaliação é de propósito MAIS PERMISSIVA que a do servidor: só acusa `fora` quando a
     * distância supera o raio mesmo descontando a margem de precisão. A regra continua sendo a do
     * servidor, e divergir para o lado permissivo é seguro — divergir para o rígido transformaria
     * imprecisão de GPS em falta, que é o que não pode acontecer.
     */
    function avaliarPosicao(posicao, sedes) {
        if (!posicao || sedes.length === 0) {
            return { situacao: 'indeterminado', distancia: null, sede: null };
        }

        let maisProxima = null;
        let menorDistancia = Infinity;
        let menorExcedente = Infinity;
        let decisiva = null;
        let distanciaDecisiva = null;
        let dentro = false;

        for (const sede of sedes) {
            const distancia = distanciaEmMetros(
                posicao.latitude, posicao.longitude, sede.latitude, sede.longitude
            );
            // Coordenada que não vira número devolve NaN, e `NaN < x` é falso: sem esta guarda a
            // sede mais próxima ficaria null e o `.raio` lá embaixo lançaria, deixando o botão
            // desabilitado desde a carga sem explicação nenhuma.
            if (!Number.isFinite(distancia)) {
                continue;
            }
            if (distancia < menorDistancia) {
                menorDistancia = distancia;
                maisProxima = sede;
            }
            // 🔑 O que decide "fora" é o MENOR excedente, não a sede mais próxima. Com raios
            // diferentes, a sede mais próxima pode ter raio pequeno enquanto outra, mais distante,
            // tem raio grande o bastante para a pessoa estar dentro. Olhar só a mais próxima
            // bloquearia quem o servidor aceitaria — a tela ficaria mais rígida que a regra.
            //
            // A sede DEVOLVIDA aqui é a decisiva (com raios diferentes, ela e a mais perto em metros
            // divergem). Ela decide o `fora` e é a que o atalho do cabeçalho cita. A tela do ponto, desde a
            // E12, CITA a mais próxima em metros (`sedeMaisProxima`), como o servidor e o desenho (L528).
            if ((distancia - sede.raio) < menorExcedente) {
                menorExcedente = distancia - sede.raio;
                decisiva = sede;
                distanciaDecisiva = distancia;
            }
            if (distancia <= sede.raio) {
                dentro = true;
            }
        }

        if (maisProxima === null) {
            return { situacao: 'indeterminado', distancia: null, sede: null };
        }

        if (dentro) {
            return { situacao: 'dentro', distancia: menorDistancia, sede: maisProxima };
        }

        // `Math.max(..., 0)` porque precisão negativa somaria à distância e ENDURECERIA a tela.
        const margem = Math.max(Number(posicao.precisaoGps) || 0, 0);
        const certamenteFora = (menorExcedente - margem) > 0;

        return {
            situacao: certamenteFora ? 'fora' : 'indeterminado',
            distancia: distanciaDecisiva,
            sede: decisiva,
        };
    }

    // E12 (P18; desenho L528): o título do "fora do raio", o mesmo do servidor.
    // Lido na hora do uso (idioma da tela).
    const tituloForaDoRaio = function () { return BJ_T.t('ponto_cartao.js.batida.fora_do_raio'); };

    /**
     * A sede que a tela CITA quando a pessoa está fora: a válida mais próxima em metros (desenho L528, `maisProx`), a
     * mesma do servidor (`CercaDoPonto`). Não é a decisiva de `avaliarPosicao` (a do menor excedente), que continua
     * decidindo o `fora`. Válida: a distância é número e o raio é positivo (as sedes da tela já chegam só com as
     * válidas, `SedesDaCercaDoPonto`). Na mesma distância, a primeira, como no servidor. Devolve `{ sede, distancia }`,
     * ou `null` sem posição ou sem sede válida. Usada pelo bloco do toque (`textosDoForaDoRaio`) e pela caixa da
     * localização da tela: as duas citam a mesma sede.
     */
    function sedeMaisProxima(posicao, sedes) {
        let maisProxima = null;
        if (!posicao || !Array.isArray(sedes)) {
            return maisProxima;
        }
        for (const candidata of sedes) {
            const medida = distanciaEmMetros(posicao.latitude, posicao.longitude, candidata.latitude, candidata.longitude);
            // `Number(null)` é 0 e `NaN > 0` é falso: raio ausente ou inválido não entra (nem vira "0 m").
            const raio = Number(candidata.raio);
            if (Number.isFinite(medida) && Number.isFinite(raio) && raio > 0 && (maisProxima === null || medida < maisProxima.distancia)) {
                maisProxima = { sede: candidata, distancia: medida };
            }
        }

        return maisProxima;
    }

    /**
     * Os textos de "fora do raio" quando a avaliação LOCAL (`avaliarPosicao`) dá `fora`, na mesma forma do
     * `foraDoRaio` que o servidor devolve na recusa (`{ titulo, detalhe, trabalhoExterno }`): a tela mostra os dois
     * pelo mesmo caminho. Textos do desenho (L528), iguais aos do servidor: "A sede mais próxima é NOME, a N m. O raio
     * permitido é de R m."; sem sede, "O registro exige estar dentro do raio de uma sede do escritório."; com o trabalho
     * externo permitido no escritório (P74), mais " Aproxime-se ou informe o trabalho externo.".
     *
     * Distância e raio saem com o ponto de milhar do idioma da pessoa (`BJFormato.numero`); em português é o do servidor (`PosicaoNaCerca`, `number_format`). Abaixo
     * de 1000 m, o texto é o do desenho.
     *
     * A sede citada é a de `sedeMaisProxima` (a válida mais próxima em metros, como o servidor), e não a decisiva de
     * `avaliarPosicao`, que continua decidindo o `fora` da tela. Puro: o nome da sede volta dentro de uma string, e quem
     * mostra põe por `textContent`.
     */
    function textosDoForaDoRaio(posicao, sedes, trabalhoExternoPermitido) {
        const maisProxima = sedeMaisProxima(posicao, sedes);
        let detalhe = BJ_T.t('ponto_cartao.js.batida.exige_raio');
        if (maisProxima) {
            detalhe = BJ_T.t('ponto_cartao.js.batida.sede_mais_proxima', {
                sede: String(maisProxima.sede.nome),
                distancia: window.BJFormato.numero(Math.round(maisProxima.distancia)),
                raio: window.BJFormato.numero(Math.round(Number(maisProxima.sede.raio))),
            });
        }
        const permitido = trabalhoExternoPermitido === true;
        if (permitido) {
            detalhe += ' ' + BJ_T.t('ponto_cartao.js.batida.aproxime_se');
        }

        return { titulo: tituloForaDoRaio(), detalhe, trabalhoExterno: permitido };
    }

    /**
     * O `foraDoRaio` da resposta do servidor (403 fora do raio, 422 GPS impreciso), conferido: `{ titulo, detalhe,
     * trabalhoExterno }` com o título em texto, ou `null` quando a resposta não traz (as outras recusas). O botão do
     * trabalho externo só com `trabalhoExterno === true`.
     */
    function foraDoRaioDaResposta(data) {
        const fora = data && typeof data === 'object' ? data.foraDoRaio : null;
        if (!fora || typeof fora !== 'object' || typeof fora.titulo !== 'string' || fora.titulo === '') {
            return null;
        }

        return {
            titulo: fora.titulo,
            detalhe: typeof fora.detalhe === 'string' ? fora.detalhe : '',
            trabalhoExterno: fora.trabalhoExterno === true,
        };
    }

    /**
     * Pede uma posição nova com prazo próprio. Responde com a `position` do navegador ou com
     * `null`; nunca rejeita (ver o comentário de `GPS_PRAZO_ATUALIZACAO_MS`).
     *
     * `aoChegar(position)` é chamado em TODA chegada de posição, dentro ou fora do prazo, sempre
     * DEPOIS de responder e dentro de um `try`: quem chama decide o que guardar dela.
     */
    function lerPosicaoComPrazo(prazoMs, aoChegar) {
        return new Promise((resolve) => {
            let jaRespondeu = false;
            const responder = (valor) => {
                if (jaRespondeu) return;
                jaRespondeu = true;
                resolve(valor);
            };

            const prazo = setTimeout(() => responder(null), prazoMs);

            // Posição que chega DEPOIS do prazo não serve mais para esta batida (já respondemos),
            // mas serve para a próxima: entregá-la a `aoChegar` evita a página aberta o dia todo
            // ficar presa na posição da carga. Na tela do ponto, `aoChegar` é `guardarPosicao`, que
            // também acerta o aviso de precisão — sem isso a tela seguiria anunciando 12 m enquanto
            // a próxima batida sairia com 800 m.
            //
            // 🔑 Ordem importa: responde ANTES de entregar. Nada depois de `responder` pode impedir
            // o envio — se `aoChegar` lançasse antes dele, com o prazo já cancelado, a promessa
            // nunca resolveria e o travamento voltaria pela porta dos fundos.
            const guardarEResponder = (position) => {
                clearTimeout(prazo);
                responder(position);
                try {
                    aoChegar(position);
                } catch (erro) {
                    console.log('Não consegui guardar a posição para a próxima batida:', erro);
                }
            };

            try {
                if (!("geolocation" in navigator)) {
                    clearTimeout(prazo);
                    responder(null);
                    return;
                }

                navigator.geolocation.getCurrentPosition(
                    guardarEResponder,
                    () => { clearTimeout(prazo); responder(null); },
                    { enableHighAccuracy: true, timeout: prazoMs }
                );
            } catch (erro) {
                // Lançamento SÍNCRONO (extensão de privacidade que stuba a API, WebView de MDM):
                // sem este catch a promessa rejeitaria e o botão travaria — o sintoma original.
                clearTimeout(prazo);
                responder(null);
            }
        });
    }

    /**
     * A guarda das leituras de posição da tela do ponto (spec `ponto-gps-melhor-leitura.md` §3.1, regras L1 a L3 no
     * comentário de `LEITURA_VALIDADE_MS`). Devolve `{ guardar, melhor, esvaziar }`:
     *
     * - `guardar(leitura, agora)`: `leitura` é `{ latitude, longitude, precisaoGps, medidaEmMs? }` (`medidaEmMs` é o
     *   `position.timestamp` do navegador, quando veio); `agora` é `{ decorridoMs, relogioMs }`, o `performance.now()` e o
     *   `Date.now()` do mesmo instante. Coordenada ou precisão que não é número finito, ou precisão menor ou igual a zero,
     *   não entra. Nenhuma leitura válida é rejeitada só pela idade na chegada (L1e);
     * - `melhor(agora)`: a leitura de menor `precisaoGps` entre as que têm até `LEITURA_VALIDADE_MS` de idade, como
     *   `{ latitude, longitude, precisaoGps, idadeMs }`, ou `null`. Empate: a mais nova;
     * - `esvaziar()`: tira todas as leituras (L1c: a tela voltou a ficar visível, e o que foi lido antes não vale).
     *
     * L1b: cada leitura guarda a chegada nos dois relógios e o atraso da medição na chegada (`atrasoMs`, o relógio da
     * chegada menos `medidaEmMs`, só quando é número finito entre 0 e `ATRASO_DA_MEDICAO_MAXIMO_MS`; fora disso, 0). A
     * idade é `atrasoMs + max(decorrido desde a chegada, relógio desde a chegada, 0)`. `idadeMs` é essa idade.
     *
     * L1d (ordem das medições): a hora da medição, para comparar duas leituras, é `chegouDecorridoMs - atrasoMs`, no
     * relógio de tempo decorrido, que não volta para trás. A nova medida antes de uma guardada que não se sobrepõe a ela
     * não entra e não tira nada (posição em cache que chega depois de uma mais nova); senão, como antes, a guardada sai.
     * Mexer no relógio de parede entre duas leituras não muda essa ordem.
     *
     * Pura: não lê o GPS nem a tela. Nunca lança.
     */
    function novaGuardaDeLeituras() {
        let leituras = [];

        function instanteValido(agora) {
            return !!agora && typeof agora === 'object' && Number.isFinite(agora.decorridoMs) && Number.isFinite(agora.relogioMs);
        }

        // L1b: o atraso da medição na chegada, mais o maior dos dois relógios desde a chegada (cada um que andou para
        // trás conta zero).
        function idadeDe(leitura, agora) {
            return leitura.atrasoMs + Math.max(
                agora.decorridoMs - leitura.chegouDecorridoMs,
                agora.relogioMs - leitura.chegouRelogioMs,
                0
            );
        }

        // L1b: `position.timestamp` antes da chegada, de 0 a 60 s: negativo vira 0, acima de 60 s vira 60 s (L1e).
        function atrasoDaMedicao(medidaEmMs, chegadaRelogioMs) {
            if (!Number.isFinite(medidaEmMs)) {
                return 0;
            }
            const atraso = chegadaRelogioMs - medidaEmMs;

            if (!(atraso >= 0)) {
                return 0;
            }

            return Math.min(atraso, ATRASO_DA_MEDICAO_MAXIMO_MS);
        }

        // L1d: a hora da medição no relógio de tempo decorrido.
        function medidaDecorrida(leitura) {
            return leitura.chegouDecorridoMs - leitura.atrasoMs;
        }

        function semAsVencidas(agora) {
            leituras = leituras.filter((leitura) => idadeDe(leitura, agora) <= LEITURA_VALIDADE_MS);
        }

        function guardar(leitura, agora) {
            try {
                if (!leitura || typeof leitura !== 'object' || !instanteValido(agora)) {
                    return;
                }
                const latitude = leitura.latitude;
                const longitude = leitura.longitude;
                const precisaoGps = leitura.precisaoGps;
                if (!Number.isFinite(latitude) || !Number.isFinite(longitude) || !Number.isFinite(precisaoGps) || precisaoGps <= 0) {
                    return;
                }
                const nova = {
                    latitude,
                    longitude,
                    precisaoGps,
                    chegouDecorridoMs: agora.decorridoMs,
                    chegouRelogioMs: agora.relogioMs,
                    atrasoMs: atrasoDaMedicao(leitura.medidaEmMs, agora.relogioMs),
                };
                semAsVencidas(agora);
                // L1e: a nova entra mesmo com o atraso da medição; não há recusa pela idade na chegada.
                const naoSeSobrepoe = (anterior) => distanciaEmMetros(anterior.latitude, anterior.longitude, latitude, longitude) > anterior.precisaoGps + precisaoGps;
                const medidaAntes = (anterior) => medidaDecorrida(nova) < medidaDecorrida(anterior);
                // L1d: a nova medida antes de uma guardada de outro lugar não entra e não tira nada.
                if (leituras.some((anterior) => naoSeSobrepoe(anterior) && medidaAntes(anterior))) {
                    return;
                }
                // L2: a anterior que não se sobrepõe à nova descreve outro lugar, e sai.
                leituras = leituras.filter((anterior) => !naoSeSobrepoe(anterior));
                leituras.push(nova);
                while (leituras.length > LEITURAS_NA_GUARDA_NO_MAXIMO) {
                    leituras.shift();   // a mais velha sai
                }
            } catch (erro) {
                // L3: a guarda nunca lança; a leitura que não deu para guardar fica de fora.
            }
        }

        function melhor(agora) {
            try {
                if (!instanteValido(agora)) {
                    return null;
                }
                semAsVencidas(agora);
                let escolhida = null;
                let idadeDaEscolhida = 0;
                for (const leitura of leituras) {
                    const idade = idadeDe(leitura, agora);
                    if (escolhida === null || leitura.precisaoGps < escolhida.precisaoGps
                        || (leitura.precisaoGps === escolhida.precisaoGps && idade <= idadeDaEscolhida)) {
                        escolhida = leitura;
                        idadeDaEscolhida = idade;
                    }
                }
                if (escolhida === null) {
                    return null;
                }

                return {
                    latitude: escolhida.latitude,
                    longitude: escolhida.longitude,
                    precisaoGps: escolhida.precisaoGps,
                    idadeMs: idadeDaEscolhida,
                };
            } catch (erro) {
                return null;
            }
        }

        function esvaziar() {
            leituras = [];
        }

        return Object.freeze({ guardar, melhor, esvaziar });
    }

    // O instante de agora nos dois relógios, como a guarda pede (L1b).
    function agoraNosDoisRelogios() {
        return { decorridoMs: performance.now(), relogioMs: Date.now() };
    }

    /**
     * A posição do toque pela melhor leitura recente (spec `ponto-gps-melhor-leitura.md` §3.3). `guarda` é a de
     * `novaGuardaDeLeituras`; `opcoes` é `{ prazoMs, precisaoAlvo, aoChegar }`. Responde com a melhor da guarda
     * (`{ latitude, longitude, precisaoGps, idadeMs }`) ou `null`, e nunca rejeita.
     *
     * - T2: a melhor da guarda já tem precisão menor ou igual ao alvo: responde na hora com ela, sem pedir leitura nova.
     *   Só vale porque a idade é a de L1b (os dois relógios) e a tela esvazia a guarda ao voltar a ficar visível (L1c);
     * - T3: senão, pede leituras novas em alta precisão (`watchPosition`, sem posição guardada pelo navegador) e guarda
     *   cada uma, com a hora da medição do navegador (`position.timestamp`). Responde assim que a melhor da guarda atinge o alvo, ou quando o prazo acaba, com a melhor da guarda
     *   naquele momento: a leitura nova só vale se for melhor, pior não troca. O `watch` aberto aqui é encerrado ao
     *   responder. T3b: se no fim a guarda está vazia mas chegou leitura válida no toque, responde com a última recebida
     *   (`idadeMs: 0`), nunca com `null`;
     * - T4: os invariantes de `lerPosicaoComPrazo` continuam. Prazo próprio por `setTimeout` (com a página rodando,
     *   nunca passa de `prazoMs`), lançamento síncrono da API e navegador sem geolocalização respondem com a melhor da
     *   guarda, e a resposta vem ANTES de `aoChegar`. Guarda vazia no fim: `null`, e quem chama segue com a última
     *   posição conhecida. Permissão negada responde na hora; as outras falhas esperam o prazo, porque a leitura
     *   seguinte pode chegar.
     *
     * `aoChegar(position)` é chamado em toda leitura que chega por aqui, depois de ela entrar na guarda e depois de
     * responder, dentro de um `try`: quem chama acerta a tela com a melhor da guarda (sem guardar a mesma leitura de
     * novo).
     */
    function lerMelhorPosicao(guarda, opcoes) {
        const config = opcoes && typeof opcoes === 'object' ? opcoes : {};
        const prazoMs = Number.isFinite(config.prazoMs) && config.prazoMs >= 0 ? config.prazoMs : GPS_PRAZO_MELHORIA_MS;
        const precisaoAlvo = Number.isFinite(config.precisaoAlvo) ? config.precisaoAlvo : GPS_PRECISAO_ALVO_METROS;
        const aoChegar = typeof config.aoChegar === 'function' ? config.aoChegar : function () {};

        const melhorDaGuarda = () => {
            try {
                return guarda && typeof guarda.melhor === 'function' ? guarda.melhor(agoraNosDoisRelogios()) : null;
            } catch (erro) {
                return null;
            }
        };
        const atingiuOAlvo = (leitura) => !!leitura && leitura.precisaoGps <= precisaoAlvo;

        return new Promise((resolve) => {
            const inicial = melhorDaGuarda();
            if (atingiuOAlvo(inicial)) {
                resolve(inicial);   // T2: já basta, sem pedir leitura nova
                return;
            }

            let jaRespondeu = false;
            let ultimaRecebida = null;   // T3b: a última leitura válida que chegou neste toque
            let idDoWatch = null;
            let prazo = null;
            const encerrarOWatch = () => {
                if (idDoWatch === null) {
                    return;
                }
                try {
                    navigator.geolocation.clearWatch(idDoWatch);
                } catch (erro) {
                    // Sem como encerrar: o navegador solta o pedido quando a página sai.
                }
                idDoWatch = null;
            };
            const responder = () => {
                if (jaRespondeu) {
                    return;
                }
                jaRespondeu = true;
                clearTimeout(prazo);
                encerrarOWatch();
                // T3b: guarda vazia, mas chegou leitura válida no toque: vale a última recebida, nunca null.
                const melhor = melhorDaGuarda();
                resolve(melhor !== null ? melhor : ultimaRecebida);
            };

            // 🔑 Ordem importa, como em `lerPosicaoComPrazo`: guarda, responde e só então entrega. Nada depois de
            // `responder` pode impedir o envio.
            const guardarEResponder = (position) => {
                try {
                    const coords = position && position.coords;
                    if (coords && Number.isFinite(coords.latitude) && Number.isFinite(coords.longitude)
                        && Number.isFinite(coords.accuracy) && coords.accuracy > 0) {
                        ultimaRecebida = { latitude: coords.latitude, longitude: coords.longitude, precisaoGps: coords.accuracy, idadeMs: 0 };
                    }
                    if (coords && guarda && typeof guarda.guardar === 'function') {
                        guarda.guardar({
                            latitude: coords.latitude,
                            longitude: coords.longitude,
                            precisaoGps: coords.accuracy,
                            medidaEmMs: position.timestamp,
                        }, agoraNosDoisRelogios());
                    }
                } catch (erro) {
                    // A guarda nunca lança; a leitura que não entrou não muda a resposta.
                }
                if (atingiuOAlvo(melhorDaGuarda())) {
                    responder();
                }
                try {
                    aoChegar(position);
                } catch (erro) {
                    console.log('aoChegar falhou:', erro);
                }
            };
            const falhou = (erro) => {
                if (erro && erro.code === 1) {
                    responder();   // permissão negada não volta sozinha
                }
            };

            prazo = setTimeout(responder, prazoMs);

            try {
                if (!("geolocation" in navigator)) {
                    responder();
                    return;
                }
                idDoWatch = navigator.geolocation.watchPosition(guardarEResponder, falhou, { enableHighAccuracy: true, maximumAge: 0 });
                if (jaRespondeu) {
                    encerrarOWatch();   // respondeu antes de o identificador do watch voltar
                }
            } catch (erro) {
                // Lançamento SÍNCRONO (extensão de privacidade, WebView de MDM): responde com a melhor da guarda.
                responder();
            }
        });
    }

    /**
     * Identificador único do envio de uma batida (E13): UUID v4 em minúsculas, feito UMA vez no toque e repetido em
     * toda nova tentativa daquela batida (a fila sem internet da tela do ponto, E14). O servidor não grava duas
     * batidas com o mesmo identificador: a segunda resposta diz que ela já tinha sido registrada.
     *
     * `crypto.randomUUID` só existe em contexto seguro (https ou localhost); fora dele (o http://127.0.0.1.nip.io do
     * dev) o v4 é montado com `crypto.getRandomValues`, que existe em qualquer página. Nunca lança: sem nenhum dos dois
     * (navegador muito antigo), os bytes saem do `Math.random`, o que ainda basta para não repetir na mesma pessoa.
     */
    function novoIdDeEnvio() {
        try {
            if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
                return String(crypto.randomUUID()).toLowerCase();
            }
        } catch (erro) {
            // Segue para a montagem do v4 abaixo.
        }

        const bytes = new Uint8Array(16);
        try {
            crypto.getRandomValues(bytes);
        } catch (erro) {
            for (let i = 0; i < bytes.length; i++) {
                bytes[i] = Math.floor(Math.random() * 256);
            }
        }
        bytes[6] = (bytes[6] & 0x0f) | 0x40;   // versão 4
        bytes[8] = (bytes[8] & 0x3f) | 0x80;   // variante RFC 4122
        const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');

        return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
    }

    /**
     * Envia a batida e CLASSIFICA o que aconteceu, sem mexer na tela.
     *
     * Resolve com `{ tipo, mensagem, data, status, falhaDeRede }`. `status` é o código HTTP da resposta (`null`
     * quando nenhuma resposta voltou); `falhaDeRede` é `true` só quando o próprio envio falhou (erro de rede ou prazo
     * estourado, o `catch` do `fetch`), que é o caso em que a tela do ponto guarda a batida na fila (E14). O `tipo` é:
     * - `atrasado`: passou de `LIMITE_ATRASO_ENVIO_MS` desde o toque e NADA foi enviado;
     * - `sucesso`: o servidor confirmou (`mensagem` é a dele);
     * - `recusa`: o servidor respondeu com mensagem e não gravou (`mensagem` é a dele);
     * - `nao_entrou`: 401, 403 ou redirecionamento sem mensagem; o servidor barrou antes de gravar;
     * - `sem_confirmacao`: qualquer outra resposta, inclusive 500 com HTML ou corpo que não é JSON,
     *   e erro de envio com rede; a batida PODE ter entrado;
     * - `sem_rede`: erro de envio com o aparelho sabidamente sem rede; a batida PODE ter entrado.
     *
     * `data` é o JSON da resposta quando ela veio e pôde ser lido; `null` nos outros casos.
     */
    async function enviarBatida(url, payload, momentoDoToque) {
        // Na batida normal, o servidor carimba a hora de CHEGADA da requisição
        // (`PontoController::batida` → `setDataHora(new \DateTime())`); a hora do aparelho que o
        // payload leva desde a E13 (`horaAparelho`) fica guardada ao lado, como informação. A
        // exceção é a batida que vem da fila sem internet (`semInternet`, E14): nela vale a hora do
        // aparelho no toque, e quem envia a fila passa o próprio instante do envio, então esta guarda
        // não a barra. Se a aba foi congelada e o envio normal só sair minutos depois, a batida
        // entraria com a hora errada e com cara de certa. Num módulo de risco ALTO, dado errado
        // silencioso é pior que ausência visível — então aqui NÃO se envia: quem chama devolve o
        // botão e manda repetir, que é o comportamento que a pessoa já conhecia.
        if (performance.now() - momentoDoToque > LIMITE_ATRASO_ENVIO_MS) {
            return { tipo: 'atrasado', mensagem: null, data: null, status: null, falhaDeRede: false };
        }

        const abortoDoEnvio = new AbortController();
        const prazoDoEnvio  = setTimeout(() => abortoDoEnvio.abort(), ENVIO_PRAZO_MS);

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify(payload),
                signal: abortoDoEnvio.signal
            });

            // Resposta que não é JSON (sessão expirada devolve a tela de login, erro do servidor
            // devolve HTML) quebrava no `.json()` e caía no catch como "erro de conexão", que é
            // diagnóstico errado e manda a pessoa tentar de novo sem sair do lugar.
            let data = null;
            try {
                data = await response.json();
            } catch (erroDeLeitura) {
                data = null;
            }
            // E13: o código vai junto da classificação, para a fila sem internet (E14) separar o 409 (batida de
            // outra conta ou escritório, que fica guardada) das outras recusas. A classificação não muda.
            const status = response.status;

            if (response.ok && data && data.success) {
                return { tipo: 'sucesso', mensagem: data.message, data, status, falhaDeRede: false };
            } else if (data && data.message) {
                return { tipo: 'recusa', mensagem: data.message, data, status, falhaDeRede: false };
            } else if (response.status === 401 || response.status === 403 || response.redirected) {
                // Recusa de regra vem com JSON e foi tratada no ramo acima. Chegar aqui com 401/403
                // é sessão expirada ou token de segurança inválido: nesses o servidor barra ANTES
                // de gravar, então dá para afirmar que a batida não entrou.
                return { tipo: 'nao_entrou', mensagem: null, data, status, falhaDeRede: false };
            } else {
                return { tipo: 'sem_confirmacao', mensagem: null, data, status, falhaDeRede: false };
            }
        } catch (error) {
            // 🔑 Aqui o navegador NÃO SABE se a batida entrou. O aborto cancela só o lado de cá: a
            // requisição já saiu e o servidor pode ter gravado antes de a resposta se perder. Dizer
            // "não foi registrada" e mandar repetir produzia batida duplicada. Desde a E13 o servidor
            // não grava duas vezes o mesmo `idEnvio`, mas essa guarda só vale para a MESMA tentativa
            // mandada de novo (a fila sem internet faz isso): um toque novo da pessoa leva outro
            // `idEnvio` e entraria como segunda batida. Por isso o aviso manda CONFERIR o bloco de
            // hoje, que mostra inclusive quantos registros existem de cada tipo.
            // `navigator.onLine` só é confiável quando diz FALSO (o sistema sabe que não há rota).
            // Usá-lo para ESCONDER o botão de atualizar é seguro; usá-lo para afirmar que há
            // internet não seria.
            const semRede = navigator.onLine === false;
            console.error('Erro ao registrar ponto:', error);
            // `falhaDeRede` só aqui: nenhuma resposta voltou. Com o mesmo `idEnvio`, mandar de novo é seguro (E13).
            return { tipo: semRede ? 'sem_rede' : 'sem_confirmacao', mensagem: null, data: null, status: null, falhaDeRede: true };
        } finally {
            clearTimeout(prazoDoEnvio);
        }
    }

    /**
     * Manda ao servidor a leitura do GPS que confere o local da batida aceita pela rede do escritório (spec
     * ponto-sem-gps-rede-do-escritorio §5.3, K2 a K4). Não mexe na tela e não guarda nada na fila sem internet.
     *
     * Resolve com `true` quando vale mandar outra leitura depois: o servidor respondeu `incerta`, ou o envio falhou
     * (sem rede, ou `ENVIO_PRAZO_MS` estourado). Qualquer outra resposta resolve com `false`: `conferido`,
     * `divergente` e toda recusa (401, 403, 404, 409, 422, 500). Nunca rejeita.
     */
    async function enviarConferenciaDoLocal(url, leitura) {
        const abortoDoEnvio = new AbortController();
        const prazoDoEnvio  = setTimeout(() => abortoDoEnvio.abort(), ENVIO_PRAZO_MS);
        try {
            const resposta = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ latitude: leitura.latitude, longitude: leitura.longitude, precisaoGps: leitura.precisaoGps }),
                signal: abortoDoEnvio.signal
            });
            const corpo = resposta.ok ? await resposta.json().catch(() => null) : null;

            return !!(corpo && corpo.data && corpo.data.resultado === 'incerta');
        } catch (erro) {
            return true;
        } finally {
            clearTimeout(prazoDoEnvio);
        }
    }

    /**
     * Busca o HTML atual da tela do ponto (mesma URL, `GET`, sem cache) e devolve o documento
     * lido, para quem chama trocar só as regiões que mudaram com a batida, sem recarregar a página.
     * Recarregar zerava a liberação de áudio do navegador e o toque seguinte do alerta do ponto
     * ficava mudo (`docs/specs/ponto-atualiza-sem-recarregar.md`).
     *
     * Rejeita quando a resposta não é 200, veio de redirecionamento (sessão caiu, troca de
     * escritório) ou estourou `TELA_PRAZO_MS`. Não toca na tela.
     */
    async function buscarTelaDoPonto(url) {
        const aborto = new AbortController();
        const prazo  = setTimeout(() => aborto.abort(), TELA_PRAZO_MS);
        try {
            const resposta = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'text/html' },
                signal: aborto.signal,
            });
            if (!resposta.ok || resposta.redirected) {
                throw new Error('Tela do ponto respondeu ' + resposta.status
                    + (resposta.redirected ? ' (redirecionada)' : ''));
            }
            const html = await resposta.text();
            return new DOMParser().parseFromString(html, 'text/html');
        } finally {
            clearTimeout(prazo);
        }
    }

    /**
     * Avisa o servidor de que uma rodada da fila sem internet enviou batidas (evento "Sincronização" da auditoria do
     * Ponto, E14; desenho 16, L438). POST JSON `{idsEnvio}` com prazo próprio (`ENVIO_PRAZO_MS`), como todo envio do
     * Ponto; o token `ajax` entra pelo interceptador do `base.html.twig`. Não espera a resposta e nunca lança: as
     * batidas já entraram, e a falha só vai para o console.
     */
    function avisarSincronizacaoDaFila(url, idsEnvio) {
        try {
            const aborto = new AbortController();
            const prazo  = setTimeout(() => aborto.abort(), ENVIO_PRAZO_MS);
            fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ idsEnvio }),
                signal: aborto.signal,
            }).then((resposta) => {
                if (!resposta.ok) {
                    console.error('A sincronização da fila não entrou na auditoria:', resposta.status);
                }
            }).catch((erro) => {
                console.error('A sincronização da fila não entrou na auditoria:', erro);
            }).finally(() => clearTimeout(prazo));
        } catch (erro) {
            console.error('A sincronização da fila não entrou na auditoria:', erro);
        }
    }

    /**
     * Pede a permissão de notificação do sistema (a "janelinha" do alerta do ponto, que aparece
     * mesmo com o navegador minimizado), só se a pessoa ainda não respondeu (`default`).
     *
     * Precisa ser chamada DENTRO do clique da pessoa, antes de qualquer `await`: pedida sem gesto
     * (como o aviso fazia ao abrir sozinho), o Chrome esconde o pedido e a notificação nunca sai.
     * Não espera a resposta e nunca lança: a batida segue igual, com ou sem permissão.
     */
    function pedirPermissaoDeNotificacao() {
        try {
            if (!('Notification' in window) || Notification.permission !== 'default') {
                return;
            }
            const pedido = Notification.requestPermission();
            if (pedido && typeof pedido.catch === 'function') {
                pedido.catch(() => {});
            }
        } catch (erro) {
            // Navegador sem a API ou que recusa o pedido: fica só o aviso dentro da página.
        }
    }

    window.PontoBatida = Object.freeze({
        GPS_PRAZO_ATUALIZACAO_MS,
        LIMITE_ATRASO_ENVIO_MS,
        ENVIO_PRAZO_MS,
        TELA_PRAZO_MS,
        distanciaEmMetros,
        avaliarPosicao,
        sedeMaisProxima,
        textosDoForaDoRaio,
        foraDoRaioDaResposta,
        lerPosicaoComPrazo,
        novoIdDeEnvio,
        enviarBatida,
        enviarConferenciaDoLocal,
        buscarTelaDoPonto,
        avisarSincronizacaoDaFila,
        pedirPermissaoDeNotificacao,
        // Melhor leitura recente (spec `ponto-gps-melhor-leitura.md` §3).
        LEITURA_VALIDADE_MS,
        GPS_PRECISAO_ALVO_METROS,
        GPS_PRAZO_MELHORIA_MS,
        novaGuardaDeLeituras,
        lerMelhorPosicao,
    });
})();
