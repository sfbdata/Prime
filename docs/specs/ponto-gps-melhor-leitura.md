# Ponto: melhor leitura do GPS e hora da fila ancorada no servidor (frente 38, M4 fase 1)

Risco **ALTO** (ponto eletrônico). Aberta em 07/12/2026. Base `origin/master`.

## 1. Fontes

- Pedido do Farlei (07/12/2026, M4): "Melhorar o GPS da folha de ponto para validação": muitas mensagens de erro
  com a pessoa dentro do raio; "garantir que o documento seja correspondente a realidade sem inventar dados"; "não
  acrescentar funcionalidades visuais".
- Análise de 07/12: hoje vale a **última** leitura, não a melhor. O toque pede uma leitura nova (5 s) que pode
  piorar (15 m vira 97 m). Na fila sem internet vale a hora do aparelho: relógio atrasado passa sem prova.
- Decisão do Coordenador (07/12): fase 1 só com (a) e (c) abaixo. **Sem mudança visual, sem tabela, sem coluna e
  sem mexer na regra da cerca** (`CercaDoPonto` fica igual). Quando as horas divergem, a divergência só é
  registrada na trilha, sem recusar (decisão do Samuel, 07/12: fica como está; ver §4.3).

## 2. Limites desta fase

- Nenhum elemento novo na tela. Os avisos de hoje continuam, com os mesmos textos; só muda **qual leitura** eles
  descrevem (a que será enviada). A única exceção é o texto do aviso amarelo durante a busca (seção 3.4).
- `CercaDoPonto`, `PosicaoNaCerca`, `SedesDaCercaDoPonto` e `PontoBatida.avaliarPosicao` não mudam.
- Nenhuma migration. Nenhuma recusa nova. Nenhuma recusa de hoje some.
- O atalho do cabeçalho (`presenca-ponto.js`) não muda nesta fase.
- Página antiga no cache (JS sem os campos novos) continua funcionando como hoje: todo campo novo é opcional.

## 3. (a) Melhor leitura recente

### 3.1 Guarda das leituras (módulo `public/js/ponto-batida.js`, puro)

`PontoBatida.novaGuardaDeLeituras()` devolve um objeto com:

- `guardar(leitura, agora)`: `leitura` é `{ latitude, longitude, precisaoGps, medidaEmMs? }` (`medidaEmMs` é o
  `position.timestamp` do navegador, quando veio); `agora` é `{ decorridoMs, relogioMs }` (`performance.now()` e
  `Date.now()` do mesmo instante). Leitura com coordenada ou precisão que não é número finito, ou precisão menor ou
  igual a zero, não entra.
- `melhor(agora)`: a leitura de **menor `precisaoGps`** entre as que têm até `LEITURA_VALIDADE_MS` de idade, com a
  idade: `{ latitude, longitude, precisaoGps, idadeMs }`, ou `null`. Empate: a mais nova.
- `esvaziar()`: tira todas as leituras.

Regras:

- **L1** `LEITURA_VALIDADE_MS = 90000` (90 s). Leitura mais velha sai da guarda.
- **L1b (idade pelos dois relógios; achados das revisões de 07/12)**: cada leitura guarda a chegada nos dois
  relógios (`chegadaDecorridoMs`, `chegadaRelogioMs`) e o **atraso da medição** na chegada: `atrasoMs =
  chegadaRelogioMs - medidaEmMs`, limitado à faixa de 0 a `ATRASO_DA_MEDICAO_MAXIMO_MS = 60000`: `medidaEmMs` não
  finito ou atraso negativo dá 0; atraso acima de 60 s vale 60 s (o navegador pode carimbar a medição com um relógio
  que não é o do aparelho, e uma leitura nova não pode ser jogada fora por isso; mas uma posição de cache velha de
  verdade não pode valer como nova nem passar à frente das mais novas: com 60 s ela vale só mais 30 s). A idade é
  `atrasoMs + max(decorrido desde a chegada, relógio desde a chegada, 0)`.
  O relógio de tempo decorrido **para com o aparelho dormindo**: só com ele, a leitura feita no escritório 20 minutos
  antes passaria por recente e sairia no toque sem leitura nova. O relógio de parede pode ser atrasado pela pessoa:
  só com ele, o mesmo aconteceria. Pelo maior dos dois, basta um deles estar certo.
- **L1d (ordem das medições)**: a hora da medição de cada leitura, para comparar duas leituras, é
  `chegadaDecorridoMs - atrasoMs` (no relógio de tempo decorrido, que não volta para trás). Uma leitura nova medida
  **antes** de uma guardada que não se sobrepõe a ela não entra e não tira nada (posição em cache que chega depois
  de uma mais nova). Mexer no relógio de parede entre duas leituras não muda essa ordem.
- **L1e** A guarda nunca rejeita uma leitura só pela idade na chegada: com o atraso limitado a 60 s, toda leitura
  válida entra (salvo L1d).
- **L1c** Quando a página volta a ficar visível depois de ter ficado oculta (`visibilitychange`), e em `pageshow`
  de página restaurada do cache, a tela **esvazia a guarda**: o que foi lido antes não vale para o toque seguinte.
  O toque então pede leitura nova (T3) e, se nenhuma vier no prazo, segue com a última posição conhecida, como hoje.
- **L2 (a pessoa andou)**: ao guardar uma leitura nova, toda leitura anterior cujo centro está a mais do que a soma
  das duas precisões do centro da nova **sai da guarda**. As duas leituras não descrevem o mesmo lugar: a pessoa se
  deslocou, e a leitura velha (mesmo mais precisa) não pode valer. Sem isto, quem saiu do escritório bateria como
  dentro por 90 s, e quem chegou ficaria travado por 90 s.
- **L3** A guarda nunca lança. No máximo 50 leituras (a mais velha sai).

### 3.2 Tela do ponto (`templates/ponto/index.html.twig`)

- Toda leitura que chega (carga, `watchPosition`, leitura do toque, dentro ou fora do prazo) entra na guarda por
  `guardarPosicao`. `currentLocation` passa a ser `melhor(agora)`: é a leitura que será enviada, e é dela que saem o
  estado do botão e os avisos de hoje (confirmada, imprecisa, fora da área).
- Antes de usar `currentLocation` no toque, a tela relê `melhor(agora)`; se a guarda esvaziou pela idade, fica a
  última posição conhecida, como hoje.

### 3.3 O toque

`PontoBatida.lerMelhorPosicao(guarda, opcoes)` com `opcoes = { prazoMs, precisaoAlvo, aoChegar }`:

- **T1** `GPS_PRECISAO_ALVO_METROS = 50` (a mesma medida que o servidor usa para aceitar a margem) e
  `GPS_PRAZO_MELHORIA_MS = 8000`.
- **T2** Se `guarda.melhor(agora)` já tem precisão menor ou igual ao alvo: responde na hora com ela, sem pedir
  leitura nova. Só vale porque a idade é a de L1b e a guarda é esvaziada em L1c.
- **T3** Senão, pede leituras novas em alta precisão (`watchPosition`, `enableHighAccuracy: true`, `maximumAge: 0`)
  e guarda cada uma. Responde assim que a melhor da guarda atinge o alvo, ou quando o prazo acaba, com a **melhor
  da guarda** naquele momento (a leitura nova só vale se for melhor; pior não troca). O `watch` aberto aqui é
  encerrado ao responder.
- **T3b** Se no fim a guarda está vazia mas chegou alguma leitura válida durante o toque, responde com a **última
  leitura recebida** no toque (nunca com `null` havendo leitura nova na mão).
- **T4** Nunca rejeita e, com a página rodando, nunca passa de `prazoMs`: os invariantes de `lerPosicaoComPrazo`
  continuam (prazo próprio por `setTimeout`, lançamento síncrono da API, navegador sem geolocalização, responder
  antes de chamar `aoChegar`). Guarda vazia no fim: devolve `null` e a tela segue com a última posição conhecida.
- **T5** `lerPosicaoComPrazo` continua existindo e exportada, sem mudança (o atalho do cabeçalho a usa).
- **T6** O toque já espera até `LIMITE_ATRASO_ENVIO_MS` (60 s) antes de desistir do envio; 8 s cabem com folga.
  A hora do aparelho e a hora ancorada (seção 4) são lidas **no toque**, antes da espera, como hoje.

O payload continua levando `latitude`, `longitude` e `precisaoGps` (agora da melhor leitura). Não há campo novo
para a idade da leitura nesta fase (não há coluna para ela).

### 3.4 A tela diz que está buscando (pedido do Samuel, 07/12/2026)

Enquanto a leitura está imprecisa, a tela mostra que o sistema está buscando a melhor localização, com a precisão
melhorando, como um aplicativo de mapa faz. **Sem elemento novo**: é o aviso amarelo que já existe ("GPS impreciso
(N m)..."), com outro texto durante a busca. Mesmo ícone, mesma cor, mesma caixa.

- **B1** A busca começa em toda chamada de `iniciarGps` (abrir a tela, botão de atualizar a localização, nova
  tentativa) e dura no máximo `GPS_BUSCA_MAXIMA_MS = 20000` (20 s), contados em tempo decorrido.
- **B2** Durante a busca, se a melhor leitura da guarda tem precisão acima de 50 m
  (`GPS_PRECISAO_ACEITAVEL_METROS`, o limite de hoje do aviso amarelo), o aviso amarelo mostra o texto novo
  `ponto_cartao.js.gps.buscando`: "Buscando a melhor localização. Precisão atual: {precisao} m." A cada leitura que
  entra na guarda o número é refeito com a melhor leitura (ele só melhora, salvo quando a pessoa andou, L2).
- **B3** A busca para quando a melhor leitura chega a 50 m ou menos (o aviso vira o verde de hoje, "confirmada") ou
  quando os 20 s acabam (o aviso amarelo volta ao texto de hoje, "GPS impreciso (N m). O sistema ainda validará...",
  com a melhor leitura). Depois disso a atualização contínua segue como hoje, em silêncio, e os avisos de hoje
  continuam valendo.
- **B4** A busca não bloqueia nem libera o botão: o estado do botão sai da cerca, como hoje. O aviso "fora da área"
  tem prioridade sobre o texto da busca, como hoje tem sobre o "GPS impreciso".
- **B5** O texto novo entra no catálogo em todos os idiomas em que `ponto_cartao.js.gps.impreciso` existe, sem
  travessão. É a única chave de tela nova desta fase.
- **B6** O fim dos 20 s é um `setTimeout` próprio que só troca o texto; se a aba ficou oculta, ele dispara na
  volta, e o texto se acerta.

## 4. (c) Hora da batida guardada sem internet

Só muda a batida que vem da fila (`semInternet: true`). Na batida normal a hora oficial continua sendo a de
chegada ao servidor.

### 4.1 No aparelho

- A tela já mede o deslocamento entre o relógio do servidor e o do aparelho ao abrir (`sincronizarComOServidor`,
  `data-agora-ms`). No mesmo instante ela passa a guardar a âncora: `{ servidorMs, decorridoMs: performance.now() }`.
  Cada sincronização nova (a tela buscada de novo) troca a âncora.
- No toque, se há âncora, o payload leva dois campos novos, inteiros em milissegundos:
  - `horaAncorada` = `servidorMs + (performance.now() - decorridoMs)`: a hora do servidor estimada sem usar o
    relógio de parede do aparelho;
  - `deslocamentoDoServidor` = o deslocamento medido na sincronização (`servidorMs - relógio do aparelho naquele
    instante`).
- `horaAparelho` continua igual (o `Date.now()` do toque).
- Sem âncora (página que não sincronizou): os campos não vão, e tudo segue como hoje.
- `ponto-fila.js` guarda e reenvia os dois campos (entram na lista de campos do contrato, com o tipo conferido).
  A ordem da fila e o teto de idade no aparelho continuam por `horaAparelho`.

### 4.2 No servidor (`EnvioDaBatida::ler`)

Os dois campos só valem juntos, inteiros, com `horaAncorada` dentro da faixa de hora possível (a mesma conferência
de `horaAparelho`) e `deslocamentoDoServidor` com módulo de até 10 anos em milissegundos. Um deles ausente ou
inválido: os dois são ignorados e a batida segue pela regra de hoje. **Nunca recusam.**

Com os dois válidos, na batida `semInternet`:

- `corrigida = horaAparelho + deslocamentoDoServidor` (o relógio do aparelho trazido para a hora do servidor; é
  igual à ancorada enquanto ninguém mexe no relógio e o relógio de tempo decorrido não para).
- Tolerância: a atual, `TOLERANCIA_DO_RELOGIO_SEGUNDOS` (120 s).

| Caso | Condição | Momento da batida | Divergência na trilha |
|---|---|---|---|
| H1 | `abs(corrigida - ancorada) <= 120 s` | a **maior** entre `corrigida` e `horaAncorada` | só se `abs(horaAparelho - momento) > 120 s` (relógio do aparelho errado desde a abertura) |
| H2 | `corrigida < ancorada - 120 s` (o relógio do aparelho foi atrasado depois da abertura) | `horaAncorada` | sim |
| H3 | `corrigida > ancorada + 120 s` (o relógio foi adiantado, **ou** o relógio de tempo decorrido parou com o aparelho dormindo; não dá para distinguir) | `horaAparelho`, como hoje | sim |

Por que H2 e H3 são diferentes: o relógio de tempo decorrido (`performance.now()`) pode **parar** (aparelho
dormindo), mas nunca corre mais que o tempo real. Então a ancorada pode ficar para trás, nunca para a frente. Se o
aparelho diz uma hora anterior à ancorada, o aparelho está errado. Se diz uma hora posterior, a ancorada pode estar
atrasada, e trocar a hora do aparelho por ela inventaria um horário.

Por que a maior das duas no H1 (achado da revisão de 07/12): a ancorada só erra para trás (aparelho dormindo,
latência da carga). Com o relógio do aparelho sem mexer, a corrigida é a hora certa do servidor; se a ancorada
ficou 90 s para trás por causa do sono, valer a ancorada gravaria a batida 90 s antes do real, sem rastro. A
corrigida só passa da ancorada por erro quando o relógio foi adiantado, e isso fica limitado aos 120 s da tolerância
(acima disso é H3) e à chegada.

- Os limites de hoje passam a valer sobre **o momento escolhido**: teto de 72 h antes da chegada (recusa "fila
  vencida"), mais de 120 s à frente da chegada (recusa "relógio adiantado") e, dentro da tolerância à frente, vale
  a chegada. Sem os campos novos, o momento escolhido é `horaAparelho`, e nada muda.
- `EnvioLidoDaBatida` ganha a divergência lida (`?DivergenciaDeHora`: hora do aparelho, hora ancorada, deslocamento,
  qual valeu e o caso H1, H2 ou H3). `horaAparelho` continua sendo gravada na batida como hoje (`setHoraAparelho`).

### 4.3 Registro da divergência

- Quando a batida da fila é **gravada** e há divergência, o controller registra na trilha existente
  (`TrilhaDoPonto::registrar`), na mesma transação da batida, uma ação própria com o detalhe: id da batida, hora do
  aparelho, hora ancorada, deslocamento, diferença em segundos, qual hora valeu e o caso. Nenhum dado pessoal além
  do que a trilha já guarda.
- A divergência **não recusa** e não muda a resposta ao aparelho nem a tela. **Decisão do Samuel
  (07/12/2026): fica como está.** A hora da batida sai da tabela H1, H2 e H3 (§4.2), a divergência só fica anotada
  na trilha e não há recusa. Não há decisão pendente.
- A ação nova precisa aparecer na auditoria do Ponto do jeito que as outras ações aparecem (rótulo no catálogo, em
  pt_BR e en), sem tela nova. Se a auditoria tiver lista fechada de ações, a nova entra na lista.

## 5. Testes

- JS (padrão dos testes de `tests/Ponto/Unit/*JsTest.php`): a guarda (melhor entre as recentes, validade, L2 nos
  dois sentidos, entradas inválidas), `lerMelhorPosicao` (T2 sem pedir leitura, T3 troca só por melhor, prazo, sem
  geolocalização, lançamento síncrono), a âncora no payload e a lista de campos da fila. Os testes que já existem
  (`BatidaNaoTravaNoGpsTest`, `CercaDaTelaNaoEndureceARegraTest`, `FilaSemInternetJsTest`...) continuam valendo.
- Unit de `EnvioDaBatida`: H1, H2, H3, as bordas de 120 s, campos ausentes e inválidos (igual a hoje), os limites
  sobre o momento escolhido, relógio do aparelho 10 min adiantado desde a abertura (hoje recusa, passa a gravar pela
  ancorada, com divergência), batida normal ignora os campos.
- Functional do controller: batida da fila com divergência grava a batida no momento certo e uma linha na trilha;
  sem divergência, nenhuma linha; campos inválidos não recusam; a resposta ao aparelho é a de hoje.

## 6. Fora desta fase (perguntas ao Samuel, com o Coordenador)

Regra da batida incerta (precisão acima de 50 m com o centro fora); gravar as recusas para medir; raio de 100 m e a
coordenada da sede QNF 03; batida sem posição na fila; o que fazer quando a hora diverge (recusar, marcar, pedir
justificativa); idade da leitura enviada ao servidor; o atalho do cabeçalho com a melhor leitura.
