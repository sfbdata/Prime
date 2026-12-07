<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Melhor leitura do GPS e hora da fila ancorada no servidor (spec `docs/specs/ponto-gps-melhor-leitura.md` §3 e §4.1).
 *
 * Antes valia a ÚLTIMA leitura do GPS, e a leitura pedida no toque podia piorar a posição (15 m virava 97 m). Agora a
 * tela guarda as leituras dos últimos 90 s (`PontoBatida.novaGuardaDeLeituras`) e vale a de menor precisão em metros;
 * leitura nova que não se sobrepõe a uma anterior tira a anterior (a pessoa andou). No toque, `lerMelhorPosicao` responde
 * na hora quando a melhor já tem até 50 m e, senão, tenta melhorar por até 8 s, sem nunca rejeitar. Na fila sem
 * internet, o toque leva também a hora do servidor estimada pelo relógio de tempo decorrido (`horaAncorada`) e o
 * deslocamento medido na abertura (`deslocamentoDoServidor`), e a fila os guarda e reenvia juntos. Durante a busca (até
 * 20 s a cada `iniciarGps`, §3.4), o aviso amarelo de hoje diz que está buscando, com a precisão atual.
 *
 * Lido no texto dos scripts (o container não tem node; o smoke no navegador é do dono), como os outros testes do JS do
 * Ponto. Os invariantes de `BatidaNaoTravaNoGpsTest` e `HoraDoAparelhoEEnvioUnicoJsTest` continuam valendo lá.
 */
final class MelhorLeituraEHoraAncoradaJsTest extends TestCase
{
    private static function modulo(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../public/js/ponto-batida.js');
    }

    private static function tela(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../templates/ponto/index.html.twig');
    }

    private static function fila(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../public/js/ponto-fila.js');
    }

    /** Corpo de uma função, delimitado por contagem de chaves a partir da assinatura. */
    private static function corpo(string $fonte, string $assinatura): string
    {
        $inicio = strpos($fonte, $assinatura);
        self::assertIsInt($inicio, 'faltou: ' . $assinatura);
        $abre = strpos($fonte, '{', $inicio);
        self::assertIsInt($abre);

        $profundidade = 0;
        for ($i = $abre, $n = strlen($fonte); $i < $n; $i++) {
            if ($fonte[$i] === '{') {
                $profundidade++;
            } elseif ($fonte[$i] === '}' && --$profundidade === 0) {
                return substr($fonte, $inicio, $i - $inicio + 1);
            }
        }

        self::fail('o corpo não fecha: ' . $assinatura);
    }

    /** O trecho sem as linhas de comentário `//` (os comentários citam nomes que o código não pode usar). */
    private static function semComentarios(string $trecho): string
    {
        return (string) preg_replace('~^\s*//[^\n]*\n~m', '', $trecho);
    }

    #[TestDox('As medidas da spec: validade de 90 s, no máximo 50 leituras, alvo de 50 m e prazo de 8 s; o prazo de antes continua')]
    public function testMedidasDaSpec(): void
    {
        $modulo = self::modulo();

        self::assertStringContainsString('const LEITURA_VALIDADE_MS = 90000;', $modulo);
        self::assertStringContainsString('const LEITURAS_NA_GUARDA_NO_MAXIMO = 50;', $modulo);
        self::assertStringContainsString('const GPS_PRECISAO_ALVO_METROS = 50;', $modulo);
        self::assertStringContainsString('const GPS_PRAZO_MELHORIA_MS = 8000;', $modulo);
        self::assertStringContainsString('const GPS_PRAZO_ATUALIZACAO_MS = 5000;', $modulo, 'o leitor de antes fica igual (o atalho do cabeçalho o usa)');
        self::assertStringContainsString('const LIMITE_ATRASO_ENVIO_MS = 60000;', $modulo, 'os 8 s cabem com folga na espera do toque');

        $exportados = self::corpo($modulo, 'window.PontoBatida = Object.freeze(');
        foreach (['GPS_PRAZO_ATUALIZACAO_MS,', 'lerPosicaoComPrazo,', 'avaliarPosicao,', 'LEITURA_VALIDADE_MS,', 'GPS_PRECISAO_ALVO_METROS,', 'GPS_PRAZO_MELHORIA_MS,', 'novaGuardaDeLeituras,', 'lerMelhorPosicao,'] as $nome) {
            self::assertStringContainsString($nome, $exportados, 'exportado: ' . $nome);
        }
    }

    #[TestDox('A guarda: só entra leitura com números finitos e precisão positiva, e o tempo é o decorrido, nunca o relógio de parede')]
    public function testGuardaConfereAsEntradas(): void
    {
        $guarda = self::corpo(self::modulo(), 'function novaGuardaDeLeituras() {');

        self::assertStringContainsString("if (!leitura || typeof leitura !== 'object' || !Number.isFinite(agoraMs)) {", $guarda);
        self::assertStringContainsString('if (!Number.isFinite(latitude) || !Number.isFinite(longitude) || !Number.isFinite(precisaoGps) || precisaoGps <= 0) {', $guarda);
        self::assertStringNotContainsString('Date.now', $guarda, 'a idade da leitura é medida em tempo decorrido');
        self::assertStringNotContainsString('getCurrentPosition', $guarda, 'a guarda é pura: não lê o GPS');
        self::assertStringNotContainsString('document.', $guarda, 'a guarda é pura: não toca a tela');
    }

    #[TestDox('L1 e L3: leitura com mais de 90 s sai; no máximo 50, a mais velha sai; guardar e melhor nunca lançam')]
    public function testValidadeTetoENuncaLanca(): void
    {
        $guarda = self::corpo(self::modulo(), 'function novaGuardaDeLeituras() {');

        self::assertStringContainsString('leituras = leituras.filter((leitura) => agoraMs - leitura.chegouEmMs <= LEITURA_VALIDADE_MS);', $guarda);
        self::assertMatchesRegularExpression('/while \(leituras\.length > LEITURAS_NA_GUARDA_NO_MAXIMO\) \{\s+leituras\.shift\(\);/', $guarda);
        self::assertMatchesRegularExpression('/function guardar\(leitura, agoraMs\) \{\s+try \{/', $guarda, 'guardar inteiro dentro do try');
        self::assertMatchesRegularExpression('/function melhor\(agoraMs\) \{\s+try \{/', $guarda, 'melhor inteiro dentro do try');
        self::assertMatchesRegularExpression('/\} catch \(erro\) \{\s+return null;\s+\}/', $guarda, 'melhor que falha devolve null');
        self::assertStringContainsString('return Object.freeze({ guardar, melhor });', $guarda);
    }

    #[TestDox('L2: a leitura anterior cujo centro está a mais que a soma das duas precisões sai da guarda (a pessoa andou)')]
    public function testLeituraQueNaoSeSobrepoeSai(): void
    {
        $guardar = self::corpo(self::corpo(self::modulo(), 'function novaGuardaDeLeituras() {'), 'function guardar(leitura, agoraMs) {');

        self::assertMatchesRegularExpression(
            '/leituras = leituras\.filter\(\(anterior\) => !\(\s+distanciaEmMetros\(anterior\.latitude, anterior\.longitude, latitude, longitude\) > anterior\.precisaoGps \+ precisaoGps\s+\)\);/',
            $guardar
        );
        $l2 = strpos($guardar, 'leituras = leituras.filter((anterior)');
        $entra = strpos($guardar, 'leituras.push({ latitude, longitude, precisaoGps, chegouEmMs: agoraMs });');
        self::assertIsInt($l2);
        self::assertIsInt($entra);
        self::assertLessThan($entra, $l2, 'as que não se sobrepõem saem antes de a nova entrar');
    }

    #[TestDox('A melhor: a de menor precisão; no empate, a mais nova; volta com a idade')]
    public function testMelhorEntreAsRecentes(): void
    {
        $melhor = self::corpo(self::corpo(self::modulo(), 'function novaGuardaDeLeituras() {'), 'function melhor(agoraMs) {');

        self::assertMatchesRegularExpression(
            '/if \(escolhida === null \|\| leitura\.precisaoGps < escolhida\.precisaoGps\s+\|\| \(leitura\.precisaoGps === escolhida\.precisaoGps && leitura\.chegouEmMs >= escolhida\.chegouEmMs\)\) \{/',
            $melhor
        );
        self::assertStringContainsString('idadeMs: agoraMs - escolhida.chegouEmMs,', $melhor);
        self::assertStringContainsString('semAsVencidas(agoraMs);', $melhor, 'a validade vale também na leitura');
    }

    #[TestDox('lerMelhorPosicao nunca rejeita; T2 responde na hora sem pedir leitura quando a melhor já atinge o alvo')]
    public function testLerMelhorPosicaoT2(): void
    {
        $leitor = self::semComentarios(self::corpo(self::modulo(), 'function lerMelhorPosicao(guarda, opcoes) {'));

        self::assertMatchesRegularExpression('/return new Promise\(\(resolve\) => \{/', $leitor);
        self::assertStringNotContainsString('reject', $leitor, 'nunca rejeita: quem não melhorou segue com a melhor da guarda');
        self::assertStringNotContainsString('getCurrentPosition', $leitor);
        self::assertMatchesRegularExpression('/const inicial = melhorDaGuarda\(\);\s+if \(atingiuOAlvo\(inicial\)\) \{\s+resolve\(inicial\);[^\n]*\n\s+return;/', $leitor);
        self::assertStringContainsString('const atingiuOAlvo = (leitura) => !!leitura && leitura.precisaoGps <= precisaoAlvo;', $leitor, 'menor ou igual ao alvo');
        self::assertLessThan(strpos($leitor, 'watchPosition('), strpos($leitor, 'resolve(inicial);'), 'a resposta na hora vem antes de pedir leitura');
        self::assertStringContainsString('guarda.melhor(performance.now())', $leitor, 'tempo decorrido');
        self::assertStringNotContainsString('Date.now', $leitor);
    }

    #[TestDox('T3: pede leituras em alta precisão, guarda cada uma, responde com a melhor da guarda no alvo ou no prazo e encerra o watch')]
    public function testLerMelhorPosicaoT3(): void
    {
        $leitor = self::semComentarios(self::corpo(self::modulo(), 'function lerMelhorPosicao(guarda, opcoes) {'));

        self::assertStringContainsString('navigator.geolocation.watchPosition(guardarEResponder, falhou, { enableHighAccuracy: true, maximumAge: 0 });', $leitor);
        self::assertStringContainsString('guarda.guardar({ latitude: coords.latitude, longitude: coords.longitude, precisaoGps: coords.accuracy }, performance.now());', $leitor);
        self::assertMatchesRegularExpression('/if \(atingiuOAlvo\(melhorDaGuarda\(\)\)\) \{\s+responder\(\);/', $leitor, 'a leitura nova só vale pela guarda: pior não troca');

        $responder = self::corpo($leitor, 'const responder = () => {');
        self::assertMatchesRegularExpression('/jaRespondeu = true;\s+clearTimeout\(prazo\);\s+encerrarOWatch\(\);\s+resolve\(melhorDaGuarda\(\)\);/', $responder);
        self::assertStringContainsString('navigator.geolocation.clearWatch(idDoWatch);', self::corpo($leitor, 'const encerrarOWatch = () => {'));
    }

    #[TestDox('T4: prazo próprio, navegador sem geolocalização, lançamento síncrono e permissão negada respondem; resposta antes de aoChegar')]
    public function testLerMelhorPosicaoT4(): void
    {
        $leitor = self::semComentarios(self::corpo(self::modulo(), 'function lerMelhorPosicao(guarda, opcoes) {'));

        self::assertStringContainsString('prazo = setTimeout(responder, prazoMs);', $leitor);
        self::assertLessThan(strpos($leitor, 'watchPosition('), strpos($leitor, 'prazo = setTimeout(responder, prazoMs);'), 'o prazo corre antes de pedir a posição');
        self::assertMatchesRegularExpression('/if \(!\("geolocation" in navigator\)\) \{\s+responder\(\);\s+return;/', $leitor);
        self::assertMatchesRegularExpression('/\} catch \(erro\) \{\s+responder\(\);\s+\}\s+\}\);\s+\}$/', $leitor, 'lançamento síncrono responde, e é o último catch');
        self::assertMatchesRegularExpression('/if \(erro && erro\.code === 1\) \{\s+responder\(\);/', self::corpo($leitor, 'const falhou = (erro) => {'));

        $chegou = self::corpo($leitor, 'const guardarEResponder = (position) => {');
        $resposta = strpos($chegou, 'responder();');
        $entrega = strpos($chegou, 'aoChegar(position);');
        self::assertIsInt($resposta);
        self::assertIsInt($entrega);
        self::assertLessThan($entrega, $resposta, 'responde antes de entregar');
        self::assertMatchesRegularExpression('/try \{\s+aoChegar\(position\);\s+\} catch \(erro\) \{/', $chegou, 'aoChegar dentro de um try');
    }

    #[TestDox('A tela cria a guarda só com o módulo novo; toda leitura que chega entra por guardarPosicao e a posição da tela é a melhor')]
    public function testTelaGuardaAsLeituras(): void
    {
        $tela = self::tela();

        self::assertStringContainsString("const guardaDeLeituras = window.PontoBatida && typeof window.PontoBatida.novaGuardaDeLeituras === 'function'\n        ? window.PontoBatida.novaGuardaDeLeituras()\n        : null;", $tela, 'módulo antigo no cache: sem guarda, como antes');
        self::assertLessThan(strpos($tela, 'function guardarPosicao('), strpos($tela, 'const guardaDeLeituras = '), 'declarada antes do retorno do GPS que a usa');

        $guardar = self::corpo($tela, 'function guardarPosicao(position, entraNaGuarda) {');
        self::assertMatchesRegularExpression('/if \(entraNaGuarda !== false\) \{\s+guardaDeLeituras\.guardar\(leitura, agora\);\s+\}\s+melhor = guardaDeLeituras\.melhor\(agora\);/', $guardar);
        self::assertStringContainsString('const agora = performance.now();', $guardar);
        self::assertMatchesRegularExpression('/currentLocation = melhor\s+\? \{ latitude: melhor\.latitude, longitude: melhor\.longitude, precisaoGps: melhor\.precisaoGps \}\s+: leitura;/', $guardar);
        self::assertStringContainsString('const accuracy = currentLocation.precisaoGps;', $guardar, 'o aviso de precisão descreve a leitura que será enviada');
        self::assertLessThan(strpos($guardar, 'PontoBatida.avaliarPosicao(currentLocation, SEDES)'), strpos($guardar, 'currentLocation = melhor'), 'o fora da área sai da melhor');

        self::assertStringContainsString('} }, false);', self::corpo($tela, 'function redesenharUltimaPosicao() {'), 'a última posição redesenhada não entra de novo na guarda como leitura nova');
        self::assertMatchesRegularExpression('/watchPosition\(\s*aplicarPosicao/', $tela, 'a atualização contínua continua passando por guardarPosicao');
    }

    #[TestDox('No toque: relê a melhor antes de usar a posição; com o módulo novo usa lerMelhorPosicao, senão o leitor de antes')]
    public function testToqueUsaAMelhorLeitura(): void
    {
        $clique = self::corpo(self::tela(), "btnPonto.addEventListener('click', async function() {");

        $rele = strpos($clique, 'relerMelhorLeitura();');
        self::assertIsInt($rele);
        self::assertLessThan((int) strpos($clique, '!dispensaLocalizacao && !currentLocation'), $rele, 'relê antes de conferir a posição e a cerca do toque');
        self::assertStringContainsString(
            'const melhor = guardaDeLeituras !== null ? guardaDeLeituras.melhor(performance.now()) : null;',
            self::corpo(self::tela(), 'function relerMelhorLeitura() {')
        );

        self::assertMatchesRegularExpression(
            "/\\} else \\{\\s+const melhor = await PontoBatida\\.lerMelhorPosicao\\(guardaDeLeituras, \\{\\s+prazoMs: PontoBatida\\.GPS_PRAZO_MELHORIA_MS,\\s+precisaoAlvo: PontoBatida\\.GPS_PRECISAO_ALVO_METROS,\\s+aoChegar: \\(chegou\\) => guardarPosicao\\(chegou, false\\),\\s+\\}\\);/",
            $clique
        );
        self::assertMatchesRegularExpression('/if \(melhor\) \{\s+latitude = melhor\.latitude;\s+longitude = melhor\.longitude;\s+precisaoGps = melhor\.precisaoGps;\s+currentLocation = \{ latitude, longitude, precisaoGps \};/', $clique);
        self::assertMatchesRegularExpression(
            "/if \\(typeof PontoBatida\\.lerMelhorPosicao !== 'function' \\|\\| guardaDeLeituras === null\\) \\{\\s+(?:\\/\\/[^\\n]*\\n\\s*)*const position = await PontoBatida\\.lerPosicaoComPrazo\\(PontoBatida\\.GPS_PRAZO_ATUALIZACAO_MS, guardarPosicao\\);/",
            $clique,
            'sem a função nova (módulo antigo no cache) ou sem a guarda, o caminho de antes, igual'
        );
        self::assertStringContainsString("payload.precisaoGps = precisaoGps;", $clique, 'o payload continua com os três campos da posição');
    }

    #[TestDox('A âncora: o instante do servidor e o tempo decorrido do mesmo instante, trocada a cada sincronização')]
    public function testAncoraNaSincronizacao(): void
    {
        $tela = self::tela();
        $sincronizar = self::corpo($tela, 'function sincronizarComOServidor(agoraMs, chegadaMs, chegadaDecorridaMs) {');

        self::assertStringContainsString('deslocamentoDoServidor = agoraMs - chegadaMs;', $sincronizar);
        self::assertMatchesRegularExpression('/ancoraDoServidor = \{\s+servidorMs: agoraMs,\s+decorridoMs: Number\.isFinite\(chegadaDecorridaMs\) \? chegadaDecorridaMs : performance\.now\(\),\s+deslocamentoMs: deslocamentoDoServidor,\s+\};/', $sincronizar);
        self::assertStringContainsString('let ancoraDoServidor = null;', $tela);

        $carga = self::corpo($tela, 'function sincronizarNaCarga() {');
        self::assertStringContainsString('const chegadaDecorrida = navegacao && navegacao.responseStart > 0 ? navegacao.responseStart : performance.now();', $carga, 'o mesmo instante da chegada no tempo decorrido');
        self::assertStringContainsString('sincronizarComOServidor(Number(horaOficialEl.dataset.agoraMs), chegada, chegadaDecorrida);', $carga);
        self::assertStringContainsString('sincronizarComOServidor(Number(nova && nova.dataset.agoraMs), Date.now(), performance.now());', $carga);
    }

    #[TestDox('No toque, a hora ancorada e o deslocamento vão inteiros no payload, lidos antes de qualquer espera; sem âncora, nada vai')]
    public function testAncoraNoPayloadDoToque(): void
    {
        $tela = self::tela();
        $aplicar = self::corpo($tela, 'function aplicarHoraAncorada(payload, momentoDoToque) {');

        self::assertMatchesRegularExpression('/if \(ancoraDoServidor === null \|\| !Number\.isFinite\(momentoDoToque\)\) \{\s+return;/', $aplicar);
        self::assertStringContainsString('const horaAncorada = Math.round(ancoraDoServidor.servidorMs + (momentoDoToque - ancoraDoServidor.decorridoMs));', $aplicar);
        self::assertStringContainsString('const deslocamento = Math.round(ancoraDoServidor.deslocamentoMs);', $aplicar);
        self::assertMatchesRegularExpression('/if \(Number\.isSafeInteger\(horaAncorada\) && Number\.isSafeInteger\(deslocamento\)\) \{\s+payload\.horaAncorada = horaAncorada;\s+payload\.deslocamentoDoServidor = deslocamento;/', $aplicar);
        self::assertStringNotContainsString('Date.now', self::semComentarios($aplicar), 'a hora ancorada não usa o relógio de parede do aparelho');

        $clique = self::corpo($tela, "btnPonto.addEventListener('click', async function() {");
        $aplica = strpos($clique, 'aplicarHoraAncorada(payload, momentoDoToque);');
        self::assertIsInt($aplica);
        self::assertLessThan((int) strpos($clique, 'await '), $aplica, 'lida no toque, antes da espera');
        self::assertGreaterThan((int) strpos($clique, 'const payload = { tipo: tipoRegistro.value, idEnvio: idDoEnvio(), horaAparelho };'), $aplica);
        self::assertSame(1, substr_count($clique, 'horaAparelho = '), 'a hora do aparelho continua a do toque, tirada uma vez');
    }

    #[TestDox('A fila guarda e reenvia a hora ancorada e o deslocamento, os dois inteiros juntos ou nenhum; a ordem continua pela hora do aparelho')]
    public function testFilaGuardaEReenviaAAncora(): void
    {
        $fila = self::fila();

        self::assertStringContainsString("const CAMPOS_DA_HORA_ANCORADA = ['horaAncorada', 'deslocamentoDoServidor'];", $fila);
        $juntos = '/if \(CAMPOS_DA_HORA_ANCORADA\.every\(\(campo\) => Number\.isSafeInteger\(entrada\[campo\]\)\)\) \{\s+CAMPOS_DA_HORA_ANCORADA\.forEach\(\(campo\) => \{\s+%s\[campo\] = entrada\[campo\];/';
        self::assertMatchesRegularExpression(sprintf($juntos, 'limpa'), self::corpo($fila, 'function normalizar(entrada) {'), 'guardada com o tipo conferido');
        self::assertMatchesRegularExpression(sprintf($juntos, 'payload'), self::corpo($fila, 'function payloadDe(entrada) {'), 'reenviada como foi guardada');
        self::assertStringContainsString('return entradas.sort((a, b) => a.horaAparelho - b.horaAparelho);', $fila, 'a ordem da fila continua pela hora do aparelho');
        self::assertStringNotContainsString('horaAncorada', self::corpo($fila, 'function normalizarRecusa(recusa) {'), 'a recusa guarda só o que diz à pessoa');
    }

    #[TestDox('B1: toda chamada de iniciarGps abre uma busca de até 20 s, contados em tempo decorrido, com o próprio setTimeout')]
    public function testBuscaComecaEmTodoIniciarGps(): void
    {
        $tela = self::tela();
        self::assertStringContainsString('const GPS_BUSCA_MAXIMA_MS = 20000;', $tela);
        self::assertLessThan(strpos($tela, 'function guardarPosicao('), strpos($tela, 'let buscaDoGpsAte = null;'), 'declarada antes do retorno do GPS que a usa');

        $iniciar = self::semComentarios(self::corpo($tela, 'function iniciarGps(manterWatch) {'));
        self::assertStringContainsString('comecarBuscaDoGps();', $iniciar);
        self::assertLessThan(strpos($iniciar, 'getCurrentPosition'), strpos($iniciar, 'comecarBuscaDoGps();'), 'antes da primeira leitura');
        self::assertLessThan(strpos($iniciar, 'if (manterWatch === true'), strpos($iniciar, 'comecarBuscaDoGps();'), 'também na busca que recomeça sozinha');

        $comecar = self::semComentarios(self::corpo($tela, 'function comecarBuscaDoGps() {'));
        self::assertStringContainsString('clearTimeout(fimDaBuscaDoGps);', $comecar, 'uma busca nova recomeça a contagem');
        self::assertStringContainsString('buscaDoGpsAte = performance.now() + GPS_BUSCA_MAXIMA_MS;', $comecar);
        self::assertStringContainsString('fimDaBuscaDoGps = setTimeout(acabouOTempoDaBuscaDoGps, GPS_BUSCA_MAXIMA_MS);', $comecar);
        self::assertStringNotContainsString('Date.now', $comecar, 'tempo decorrido, nunca o relógio de parede');
    }

    #[TestDox('B2: durante a busca e acima de 50 m, o aviso amarelo de hoje (mesmo ícone) diz que está buscando, com a precisão da melhor leitura')]
    public function testAvisoDaBusca(): void
    {
        $guardar = self::semComentarios(self::corpo(self::tela(), 'function guardarPosicao(position, entraNaGuarda) {'));
        $busca = strpos($guardar, 'if (emBuscaDoGps()) {');
        self::assertIsInt($busca);
        self::assertLessThan(strpos($guardar, "'ponto_cartao.js.gps.impreciso'"), $busca, 'o texto da busca vem antes do "GPS impreciso"');
        self::assertLessThan($busca, strpos($guardar, 'if (accuracy <= GPS_PRECISAO_ACEITAVEL_METROS) {' . "\n" . '            mostrarGps(\'success\''), 'só acima de 50 m');
        self::assertStringContainsString(
            "textoDaBuscaNaTela = BJ_T.t('ponto_cartao.js.gps.buscando', { precisao: window.BJFormato.numero(Math.round(accuracy)) });\n            mostrarGps('warning', 'bi-exclamation-triangle', textoDaBuscaNaTela);",
            $guardar,
            'o mesmo aviso amarelo, com o número formatado como o de hoje; accuracy é a da melhor leitura'
        );
        self::assertStringNotContainsString('createElement', $guardar, 'sem elemento novo');

        $emBusca = self::semComentarios(self::corpo(self::tela(), 'function emBuscaDoGps() {'));
        self::assertStringContainsString('guardaDeLeituras !== null', $emBusca, 'com o módulo antigo no cache, o aviso é o de hoje');
        self::assertStringContainsString('performance.now() < buscaDoGpsAte', $emBusca, 'os 20 s valem mesmo se o setTimeout atrasar');
    }

    #[TestDox('B3: a busca acaba ao chegar a 50 m ou menos, ou quando os 20 s acabam, e aí volta o "GPS impreciso" de hoje')]
    public function testFimDaBusca(): void
    {
        $tela = self::tela();
        $guardar = self::semComentarios(self::corpo($tela, 'function guardarPosicao(position, entraNaGuarda) {'));
        self::assertMatchesRegularExpression('/if \(accuracy <= GPS_PRECISAO_ACEITAVEL_METROS\) \{\s+encerrarBuscaDoGps\(\);\s+\}/', $guardar);
        self::assertLessThan(strpos($guardar, "onde.situacao === 'fora'"), strpos($guardar, 'encerrarBuscaDoGps();'), 'a leitura de 50 m acaba a busca mesmo fora da área');

        $encerrar = self::semComentarios(self::corpo($tela, 'function encerrarBuscaDoGps() {'));
        self::assertStringContainsString('clearTimeout(fimDaBuscaDoGps);', $encerrar);
        self::assertStringContainsString('buscaDoGpsAte = null;', $encerrar);

        $acabou = self::semComentarios(self::corpo($tela, 'function acabouOTempoDaBuscaDoGps() {'));
        self::assertStringContainsString('encerrarBuscaDoGps();', $acabou);
        self::assertStringContainsString('redesenharUltimaPosicao();', $acabou, 'redesenha com a melhor leitura, sem guardar leitura nova');
    }

    #[TestDox('B4: a busca não mexe no botão, e o "fora da área" continua na frente do texto da busca')]
    public function testBuscaNaoMexeNoBotao(): void
    {
        $tela = self::tela();
        foreach (['function comecarBuscaDoGps() {', 'function encerrarBuscaDoGps() {', 'function emBuscaDoGps() {', 'function acabouOTempoDaBuscaDoGps() {'] as $assinatura) {
            $trecho = self::semComentarios(self::corpo($tela, $assinatura));
            foreach (['updateButtonState', 'disabled', 'btnBaterPonto', 'btnAtualizarPagina'] as $proibido) {
                self::assertStringNotContainsString($proibido, $trecho, $assinatura . ' não pode tocar ' . $proibido);
            }
        }
        $guardar = self::semComentarios(self::corpo($tela, 'function guardarPosicao(position, entraNaGuarda) {'));
        self::assertLessThan(strpos($guardar, 'if (emBuscaDoGps()) {'), strpos($guardar, 'mostrarForaDaArea('), 'o fora da área tem prioridade');
    }

    #[TestDox('B5: o texto da busca está em todo idioma que tem o "GPS impreciso", com a precisão e sem travessão')]
    public function testTextoDaBuscaNoCatalogo(): void
    {
        $arquivos = glob(__DIR__ . '/../../../translations/ponto_cartao/messages+intl-icu.*.yaml') ?: [];
        self::assertNotEmpty($arquivos);
        $idiomas = [];
        foreach ($arquivos as $arquivo) {
            $gps = Yaml::parseFile($arquivo)['ponto_cartao']['js']['gps'] ?? [];
            if (!isset($gps['impreciso'])) {
                continue;
            }
            $idioma = basename($arquivo);
            $idiomas[] = $idioma;
            self::assertIsString($gps['buscando'] ?? null, 'faltou ponto_cartao.js.gps.buscando em ' . $idioma);
            self::assertStringContainsString('{precisao}', $gps['buscando'], $idioma);
            self::assertDoesNotMatchRegularExpression('/[–—]/u', $gps['buscando'], $idioma);
        }
        self::assertContains('messages+intl-icu.pt_BR.yaml', $idiomas);
        self::assertContains('messages+intl-icu.en.yaml', $idiomas);

        $pt = Yaml::parseFile(__DIR__ . '/../../../translations/ponto_cartao/messages+intl-icu.pt_BR.yaml');
        self::assertSame('Buscando a melhor localização. Precisão atual: {precisao} m.', $pt['ponto_cartao']['js']['gps']['buscando']);
    }

    #[TestDox('B6: o fim dos 20 s só troca o texto, e só se a caixa ainda mostra o da busca; outro aviso fica como está')]
    public function testFimDosVinteSegundosSoTrocaOTexto(): void
    {
        $acabou = self::semComentarios(self::corpo(self::tela(), 'function acabouOTempoDaBuscaDoGps() {'));
        self::assertStringContainsString("gpsStatus.querySelector('.pe-caixa-texto')", $acabou);
        self::assertStringContainsString('corpo.textContent === textoDaBuscaNaTela', $acabou, 'fora da área, erro ou confirmada não são trocados');
        self::assertStringContainsString('&& currentLocation', $acabou, 'sem posição, nada a redesenhar');
        self::assertStringNotContainsString('mostrarGps(', $acabou, 'o texto sai do redesenho, nunca de um aviso próprio');
        self::assertStringNotContainsString('createElement', $acabou, 'sem elemento novo');
    }

    #[TestDox('Sem travessão no que esta frente escreveu')]
    public function testSemTravessao(): void
    {
        $trechos = [
            self::corpo(self::modulo(), 'function novaGuardaDeLeituras() {'),
            self::corpo(self::modulo(), 'function lerMelhorPosicao(guarda, opcoes) {'),
            self::corpo(self::tela(), 'function aplicarHoraAncorada(payload, momentoDoToque) {'),
            self::corpo(self::tela(), 'function relerMelhorLeitura() {'),
            self::corpo(self::tela(), 'function guardarPosicao(position, entraNaGuarda) {'),
            self::corpo(self::tela(), 'function comecarBuscaDoGps() {'),
            self::corpo(self::tela(), 'function encerrarBuscaDoGps() {'),
            self::corpo(self::tela(), 'function emBuscaDoGps() {'),
            self::corpo(self::tela(), 'function acabouOTempoDaBuscaDoGps() {'),
        ];
        foreach ($trechos as $trecho) {
            self::assertDoesNotMatchRegularExpression('/[–—]/u', $trecho);
        }
        self::assertDoesNotMatchRegularExpression('/[–—]/u', self::fila());
    }
}
