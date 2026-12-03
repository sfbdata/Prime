<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Ponto\Facial\AjustesDaFacial;
use App\Ponto\Facial\DesafioDaFacial;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * M19.1, PR 3 e PR 4: o que o `ponto-facial.js` promete e o PHPUnit consegue travar lendo o fonte (a câmera e o giro são smoke
 * do dono): os tempos do desenho, a câmera sem espelho no quadro, o vídeo espelhado na tela, os textos pelo catálogo.
 */
#[Group('ponto')]
final class FacialNaTelaJsTest extends TestCase
{
    private const RAIZ = __DIR__ . '/../../..';

    #[TestDox('Os passos dão tempo de ler e virar (3 s, 5 s e 4 s), a espera de 2.500 ms por vídeo e os 12 quadros de 320 px')]
    public function testTemposEQuadros(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');

        foreach (['PASSO_2_EM_MS = 3000', 'PASSO_3_EM_MS = 8000', 'FIM_EM_MS = 12000', 'VIDEO_PRAZO_MS = 2500', 'QUADROS = 12', 'LARGURA_DO_QUADRO = 320'] as $trecho) {
            self::assertStringContainsString($trecho, $js);
        }
        self::assertStringContainsString("getUserMedia({ video: { facingMode: 'user', width: 640 }, audio: false })", $js);
        self::assertStringContainsString("toDataURL('image/jpeg'", $js);
    }

    #[TestDox('O quadro sai do canvas sem espelho; só o vídeo da tela é espelhado (esquerda é a da pessoa)')]
    public function testSemEspelhoNoQuadro(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $css = self::arquivo('public/css/ponto-eletronico.css');

        self::assertStringNotContainsString('scale(-1', $js);
        self::assertStringNotContainsString('translate(', $js);
        self::assertMatchesRegularExpression('/\.pe-tc-video \{[^}]*transform: scaleX\(-1\)/', $css);
    }

    #[TestDox('Todo texto do JS vem do catálogo: as chaves existem em pt_BR e en, sem travessão')]
    public function testTextosPeloCatalogo(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        preg_match_all("/BJ_T\\.t\\('([a-z_]+\\.[a-z_.]*[a-z_])'/", $js, $diretas);
        // O atalho `t('chave')` do arquivo lê `ponto_cartao.js.facial.<chave>`; também os `'passo_...'` do giro.
        preg_match_all("/(?<![A-Za-z_.])t\\('([a-z_]+)'/", $js, $atalho);
        preg_match_all("/'(passo_[a-z]+|sem_camera_[a-z]+)'/", $js, $nomes);
        $chaves = array_merge(
            $diretas[1],
            array_map(static fn (string $c): string => 'ponto_cartao.js.facial.' . $c, array_merge($atalho[1], $nomes[1])),
        );
        self::assertGreaterThan(10, \count($chaves));

        foreach (array_unique($chaves) as $chave) {
            foreach (['pt_BR', 'en'] as $idioma) {
                $catalogo = explode('.', $chave, 2)[0];
                $arvore = Yaml::parseFile(self::RAIZ . '/translations/' . $catalogo . '/messages+intl-icu.' . $idioma . '.yaml')[$catalogo];
                $valor = $arvore;
                foreach (explode('.', explode('.', $chave, 2)[1]) as $parte) {
                    self::assertIsArray($valor, $chave . ' ' . $idioma);
                    self::assertArrayHasKey($parte, $valor, $chave . ' ' . $idioma);
                    $valor = $valor[$parte];
                }
                self::assertIsString($valor, $chave);
                self::assertDoesNotMatchRegularExpression('/[—–]/u', $valor, $chave . ' ' . $idioma . ' com travessão');
            }
        }
    }

    #[TestDox('O passo do giro vem do lado sorteado no servidor (esquerda ou direita), nunca fixo')]
    public function testPassoDoGiro(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');

        self::assertStringContainsString('passo_esquerda', $js);
        self::assertStringContainsString('passo_direita', $js);
        self::assertStringContainsString("desafio.lado === 'esquerda'", $js);
        self::assertStringNotContainsString('Pisque', $js);
    }

    #[TestDox('Decisão (c): a câmera que só cadastra diz "Cadastro facial feito." e "Registrado no sistema", nunca "Identidade confirmada"')]
    public function testCadastroNaoDizIdentidadeConfirmada(): void
    {
        $facial = self::arquivo('public/js/ponto-facial.js');
        $tc = self::arquivo('public/js/ponto-tela-cheia.js');

        // A validação que nasce do envio dos quadros leva o texto do cadastro, pelo catálogo.
        self::assertStringContainsString("telaCheia.validar(Object.assign({ facial: true, cadastro: t('cadastro_feito') }, cfg.validacao()));", $facial);
        // PR 4: a outra validação da câmera é a da conferência (modo `conferir`), sem o texto do cadastro.
        self::assertSame(2, substr_count($facial, 'telaCheia.validar('), 'nenhuma outra validação da câmera');
        self::assertStringContainsString("telaCheia.validar(Object.assign({ facial: true }, cfg.validacao()));", self::trecho($facial, "if (dados.modo === 'conferir') {\n            // PR 4", 'conferirNaBatida(desafio, quadros);'));
        foreach (['pt_BR' => 'Cadastro facial feito.', 'en' => 'Facial enrollment done.'] as $idioma => $texto) {
            $catalogo = Yaml::parseFile(self::RAIZ . '/translations/ponto_cartao/messages+intl-icu.' . $idioma . '.yaml');
            self::assertSame($texto, $catalogo['ponto_cartao']['js']['facial']['cadastro_feito'], $idioma);
        }

        // A tela cheia guarda o texto só na validação da câmera, apaga na câmera e na validação seguinte.
        self::assertStringContainsString("textoDoCadastro = dados.facial === true && typeof dados.cadastro === 'string' ? dados.cadastro : '';", $tc);
        self::assertStringContainsString("textoDoCadastro = '';\n        mostrarFase('face');", $tc, 'a câmera recomeça sem o texto');
        // Sem a etapa "Identidade confirmada" no cadastro.
        self::assertStringContainsString("ajustarEtapas(dados.facial === true && textoDoCadastro === '');", $tc);
        // O sucesso: "Identidade confirmada por facial" só fora do cadastro; no cadastro, o texto dele e a linha de sempre.
        self::assertStringContainsString("const doCadastro = dados.facial === true && textoDoCadastro !== '';", $tc);
        self::assertStringContainsString("const padrao = dados.facial === true && !doCadastro && raiz().hasAttribute('data-padrao-facial')", $tc);
        self::assertStringContainsString("(doCadastro ? textoDoCadastro + ' ' : '') + String(padrao || '')", $tc);
        self::assertStringNotContainsString('identidade_facial', $facial);
    }

    #[TestDox('PR 5: a câmera captura o número de quadros do desafio (de 10 a 12); fora disso, os 12; quem perde quadro é o giro')]
    public function testQuadrosDoMaster(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');

        self::assertStringContainsString('Number.isInteger(pedido) && pedido >= QUADROS_MINIMOS_DO_MASTER && pedido <= QUADROS ? pedido : QUADROS', $js);
        self::assertStringContainsString('QUADROS_MINIMOS_DO_MASTER = ' . AjustesDaFacial::QUADROS_MINIMOS . ';', $js);
        self::assertStringContainsString('instantesDosQuadros(quadrosDoDesafio(desafio))', $js);
        self::assertStringContainsString('naJanela(JANELA_DO_GIRO_MS, total - 2 * QUADROS_DE_FRENTE)', $js);
    }

    #[TestDox('Os quadros de cada passo saem depois do tempo de leitura (1,8 s ou mais) e antes da instrução seguinte')]
    public function testQuadrosDepoisDoTempoDeLeitura(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $numero = static function (string $nome) use ($js): int {
            self::assertSame(1, preg_match('/const ' . $nome . ' = (\d+);/', $js, $m), $nome);

            return (int) $m[1];
        };
        $passos = [
            'JANELA_DA_FRENTE_MS' => [0, $numero('PASSO_2_EM_MS')],
            'JANELA_DO_GIRO_MS' => [$numero('PASSO_2_EM_MS'), $numero('PASSO_3_EM_MS')],
            'JANELA_DA_VOLTA_MS' => [$numero('PASSO_3_EM_MS'), $numero('FIM_EM_MS')],
        ];
        foreach ($passos as $janela => [$inicio, $fim]) {
            self::assertSame(1, preg_match('/const ' . $janela . ' = \[(\d+), (\d+)\];/', $js, $m), $janela);
            self::assertGreaterThanOrEqual($inicio + 1800, (int) $m[1], $janela . ': tempo de ler e fazer');
            self::assertLessThan($fim, (int) $m[2], $janela . ': antes da instrução seguinte');
        }
        // O servidor pede 2 quadros seguidos de frente no começo e no fim, e 2 virados.
        self::assertGreaterThanOrEqual(2, $numero('QUADROS_DE_FRENTE'));
        self::assertGreaterThanOrEqual(4, AjustesDaFacial::QUADROS_MINIMOS - 2 * $numero('QUADROS_DE_FRENTE'));
    }

    #[TestDox('A captura guiada espera a pessoa: só entra o quadro que o servidor viu na pose certa, e sem a consulta vale a captura por tempo')]
    public function testCapturaGuiada(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $guiar = self::trecho($js, 'async function guiar(minha, video, desafio) {', 'function prazoDaGuia() {');

        self::assertStringContainsString('guiar(minha, video, desafio.dados);', $js);
        self::assertStringContainsString("data-url-pose=\"{{ path('ponto_facial_pose') }}\"", self::arquivo('templates/ponto/index.html.twig'));
        self::assertMatchesRegularExpression('/const certo = resposta\.dados\.pose === passo\.pose;\s*if \(certo\) \{\s*quadros\.push\(quadro\);/', $guiar);
        self::assertSame(2, substr_count($guiar, 'conduzir(minha, video, desafio);'), 'sem o endereço e com o serviço fora do ar');
        self::assertSame(2, substr_count($guiar, 'if (minha !== geracao) {'), 'cancelar para a captura depois de cada espera');

        // O prazo da guia, a captura por tempo e o envio cabem na validade do desafio.
        self::assertSame(1, preg_match('/const GUIA_PRAZO_MS = (\d+);/', $js, $guia));
        self::assertSame(1, preg_match('/const FIM_EM_MS = (\d+);/', $js, $fim));
        self::assertLessThan(DesafioDaFacial::VALIDADE_EM_SEGUNDOS * 1000, (int) $guia[1] + (int) $fim[1] + 25000);
    }

    #[TestDox('A seta muda de cor no movimento certo e o vídeo se ajusta ao rosto, sem mexer no quadro enviado')]
    public function testSetaCertaEEnquadramento(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $css = self::arquivo('public/css/ponto-eletronico.css');

        self::assertStringContainsString("(certo ? ' pe-tc-seta--certa' : '')", $js);
        self::assertMatchesRegularExpression('/\.pe-tc-seta--certa \{ background: #59d98e;/', $css);
        self::assertStringContainsString('enquadrar(video, resposta.dados.rosto);', $js);
        self::assertStringContainsString('scale(var(--pe-tc-zoom, 1))', $css);
        self::assertStringContainsString('drawImage(video, 0, 0, tela2d.width, tela2d.height)', $js);
    }

    #[TestDox('A seta do giro e a contagem ficam sobre o vídeo, e o último passo pede para voltar a olhar para a câmera')]
    public function testSetaEContagemSobreOVideo(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $tela = self::trecho(self::arquivo('templates/ponto/_tela_cheia.html.twig'), 'data-tc-face-oval>', 'data-tc-face-apoio');

        self::assertStringContainsString('data-tc-face-seta hidden', $tela);
        self::assertStringContainsString('data-tc-face-contagem hidden', $tela);
        self::assertStringContainsString("mostrarPasso(t('passo_volte'), '', PASSO_3_EM_MS, FIM_EM_MS);", $js);
        self::assertStringNotContainsString('passo_mantenha', $js);
    }

    #[TestDox('PR 5: no Master, a carga que funciona limpa o aviso de erro da anterior')]
    public function testAvisoDaTaxaDeFalha(): void
    {
        self::assertStringContainsString(".then(d => { desenhar(d); avisar('', false); })", self::arquivo('public/js/master/configuracoes-facial.js'));
    }

    #[TestDox('O comentário dos quadros diz o que o código manda: 12, e o servidor aceita de 6 a 12')]
    public function testComentarioDosQuadros(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');

        self::assertStringNotContainsString('de 8 a 12', $js);
        self::assertStringContainsString('12 quadros', $js);
        self::assertStringContainsString('o servidor aceita de 6 a 12', $js);
    }

    #[TestDox('D4: "Excluir meu cadastro" só abre a janela de confirmação; só o "Excluir" da janela, com ela aberta, chama o servidor')]
    public function testExcluirPedeConfirmacao(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $pedir = self::trecho($js, 'function pedirExclusao(botao) {', 'async function confirmarExclusao(botao) {');
        $confirmar = self::trecho($js, 'async function confirmarExclusao(botao) {', '// ── Os eventos da página');

        self::assertStringContainsString("pedirExclusao(alvo.closest('[data-facial-excluir]'));", $js);
        self::assertStringContainsString("confirmarExclusao(alvo.closest('[data-facial-excluir-confirmar]'));", $js);
        self::assertStringContainsString("window.PontoAbas.abrirJanela('ponto-janela-excluir-facial', botao);", $pedir);
        self::assertStringNotContainsString('postar(', $pedir, 'o clique sozinho não apaga');
        self::assertStringNotContainsString('excluirCadastro', $js);
        $guarda = strpos($confirmar, "if (!fundo || fundo.hidden || fundo.dataset.ocupada === '1') {\n            return;\n        }");
        self::assertIsInt($guarda, 'sem a janela aberta (ou com o envio em curso), não faz nada');
        self::assertLessThan(strpos($confirmar, "postar(botao.getAttribute('data-url'), null)"), $guarda);
        self::assertSame(1, substr_count($js, "botao.getAttribute('data-url')"), 'a URL de excluir só é lida no botão da janela');

        $parcial = self::arquivo('templates/ponto/_config_facial.html.twig');
        self::assertMatchesRegularExpression('/<button [^>]*data-facial-excluir aria-haspopup="dialog">/', $parcial);
        self::assertDoesNotMatchRegularExpression('/data-facial-excluir [^>]*data-url/', $parcial, 'o botão da linha não leva a URL');
        self::assertStringContainsString('id="ponto-janela-excluir-facial" hidden', $parcial);
        self::assertMatchesRegularExpression('/data-facial-excluir-confirmar data-url="\{\{ path\(\'ponto_facial_excluir\'\) \}\}"/', $parcial);
    }

    #[TestDox('Recusa que não é falha da captura oferece "Registrar pelo sistema"; desligada ou cadastro já feito tiram a facial da tela')]
    public function testRecusaForaDaCapturaOfereceOSistema(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $abrir = self::trecho($js, 'async function abrirCamera() {', 'function conduzir(minha, video, desafio) {');
        $enviar = self::trecho($js, 'async function enviar(desafio, quadros) {', 'function sairSeNaoVale(resposta) {');
        $sair = self::trecho($js, 'function sairSeNaoVale(resposta) {', 'function cadastroFeito() {');

        self::assertStringContainsString("erroDaCaptura({ titulo: textoDoErro(desafio), detalhe: '', batidaNormal: true });", $abrir);
        self::assertStringContainsString('sairSeNaoVale(desafio);', $abrir);
        self::assertStringContainsString("const daCaptura = resposta.status === 422 && (resposta.dados.ok === false || resposta.dados.motivo === 'desafio');", $enviar);
        self::assertStringContainsString('batidaNormal: !daCaptura || resposta.dados.batidaNormal === true,', $enviar);
        self::assertStringContainsString('sairSeNaoVale(resposta);', $enviar);
        self::assertStringContainsString("if (motivo !== 'desligada' && motivo !== 'ja_cadastrado') {", $sair);
        self::assertStringContainsString('fora = true;', $sair);
        self::assertStringContainsString('cfg.atualizarRotulo();', $sair);
        // Com a facial fora da tela, o toque no botão principal volta a ser a batida de sempre.
        self::assertStringContainsString('if (!evento.isTrusted || !principalComFacial()) {', $js);
        self::assertStringContainsString('return ativo() && dados.obrigatoria;', $js);
    }

    #[TestDox('PR 4: no modo conferir, os quadros e o desafio vão na própria batida, lidos pelo toque antes de qualquer espera e apagados depois do envio; a fila nunca leva os quadros')]
    public function testConferenciaVaiNaBatida(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $twig = self::arquivo('templates/ponto/index.html.twig');
        $conferir = self::trecho($js, 'function conferirNaBatida(desafio, quadros) {', 'function consumirConferencia() {');

        self::assertStringContainsString("modo: no.getAttribute('data-modo') === 'conferir' ? 'conferir' : 'cadastrar',", $js);
        self::assertStringContainsString("conferencia = { facial: { desafio: desafio.id, quadros: quadrosDoEnvio }, confirmarAlerta: confirmarAlertaNaFacial };", $conferir);
        self::assertStringContainsString('quadros.length = 0;', $conferir);
        // O toque sai por `bater()`: o botão de sempre, ou o caminho do trabalho externo quando a facial veio dele.
        self::assertStringContainsString('bater();', $conferir);
        self::assertStringContainsString("cfg.botao.click();\n    }", self::trecho($js, 'function bater() {', '// A batida de sempre, sem passar pela câmera.'));
        self::assertStringContainsString('conferencia = null;', $conferir, 'o que o toque não leu não fica guardado');
        self::assertStringNotContainsString('dados.urlCadastrar', $conferir, 'a conferência não passa pelo cadastro');

        // O toque lê a conferência e o motivo sem facial antes do primeiro `await`.
        $toque = self::trecho($twig, "btnPonto.addEventListener('click', async function() {", 'const position = await PontoBatida.lerPosicaoComPrazo(');
        self::assertStringContainsString('window.PontoFacial.consumirConferencia()', $toque);
        self::assertStringContainsString('window.PontoFacial.consumirSemFacial()', $toque);
        self::assertStringNotContainsString('await ', $toque);
        self::assertStringContainsString("payload.facial = conferencia.facial;", $twig);
        self::assertStringContainsString("delete payload.facial;", $twig);
        $fila = self::trecho($twig, 'async function guardarNaFila(payload) {', 'if (!(await window.PontoFila.guardar(entrada))) {');
        self::assertStringContainsString('delete entrada.facial;', $fila);
        self::assertStringContainsString("entrada.semFacial = { motivo: 'sem_internet' };", $fila);
    }

    #[TestDox('PR 4: "Identidade confirmada por facial" só com o rosto conferido (data.metodo); o motor fora do ar diz "pelo sistema", pelo catálogo')]
    public function testSucessoSoComMetodoFacial(): void
    {
        $twig = self::arquivo('templates/ponto/index.html.twig');

        self::assertStringContainsString("const conferida = conferenciaNoToque === null || gravada.metodo === 'facial';", $twig);
        self::assertStringContainsString("if (!conferida && !jaRegistrada && telaCheiaVale()) {", $twig);
        self::assertStringContainsString("met: BJ_T.t('ponto_cartao.js.facial.pelo_sistema'), comprovante: comprovante, facial: false });", $twig);
        self::assertStringContainsString("BJ_T.t('ponto_cartao.js.facial.pelo_sistema')", $twig);
        foreach (['pt_BR', 'en'] as $idioma) {
            $catalogo = Yaml::parseFile(self::RAIZ . '/translations/ponto_cartao/messages+intl-icu.' . $idioma . '.yaml');
            self::assertDoesNotMatchRegularExpression('/[—–]/u', $catalogo['ponto_cartao']['js']['facial']['pelo_sistema'], $idioma);
        }
    }

    #[TestDox('PR 4: "Registrar sem facial" só confere na rota antiga e bate com semFacial `falhas`; sem câmera e "Registrar pelo sistema" levam o motivo quando a facial é obrigatória')]
    public function testSemFacialNaBatida(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $semFacial = self::trecho($js, 'async function registrarSemFacial() {', 'function cancelarCamera() {');
        $peloSistema = self::trecho($js, 'function baterPeloSistema(motivo) {', '// ── A janela "Cadastro facial"');

        self::assertStringContainsString('await postar(dados.urlNaoConferida, null);', $semFacial);
        self::assertStringContainsString("baterPeloSistema('falhas');", $semFacial);
        self::assertStringContainsString("if (motivo === 'falhas' || (ativo() && dados.obrigatoria && dados.modo === 'conferir' && situacao === 'autorizado')) {", $peloSistema);
        self::assertStringContainsString("baterPeloSistema('sem_camera');", $js);
        self::assertStringContainsString("aoClicar: function () { baterPeloSistema('recusa'); }", $js);
    }

    #[TestDox('PR 4: a prévia do alerta vem antes da câmera; com alerta, a janela "Antes de registrar" abre e o "Registrar assim mesmo" volta para a câmera com a confirmação')]
    public function testPreviaAntesDaCamera(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $twig = self::arquivo('templates/ponto/index.html.twig');
        $iniciar = self::trecho($js, 'function iniciar(origem) {', 'async function pedirPrevia(tipo) {');

        self::assertStringContainsString("if (dados.modo === 'conferir') {\n            previaEDepoisACamera();", $iniciar);
        self::assertStringContainsString('cfg.alertaAntesDaCamera(previa, conferirConfirmandoAlerta)', $iniciar);
        self::assertStringContainsString("dados.urlPrevia + '?tipo=' + encodeURIComponent(tipo)", $js);
        self::assertStringContainsString("data-url-previa=\"{{ path('ponto_batida_previa') }}\"", $twig);
        self::assertStringContainsString('data-modo="{{ facial.modo|e(\'html_attr\') }}"', $twig);
        // O ouvinte de sempre só fecha a janela (o `alertaEmEspera` fica vazio); o da facial, registrado depois, segue.
        $mostrar = self::trecho($twig, 'function mostrarAlertaDaFacial(texto, faltamDoIntervalo, continuar) {', 'return !!janelaDoAlerta');
        self::assertStringContainsString('alertaEmEspera = null;', $mostrar);
        self::assertStringContainsString('alertaDaFacial = continuar;', $mostrar);
        $ouvintes = self::trecho($twig, 'if (janelaDoAlerta) {', 'function mostrarAlertaDaFacial(');
        self::assertSame(2, substr_count($ouvintes, "addEventListener('click'"));
        self::assertStringContainsString("const continuar = alertaDaFacial;\n            alertaDaFacial = null;", $ouvintes);
        self::assertStringContainsString("mostrarAlertaDaFacial(resultado.data.alerta, resultado.data.contador === 'intervalo' ? resultado.data.faltamSegundos : null, window.PontoFacial.conferirConfirmandoAlerta);", $twig);
    }

    #[TestDox('PR 4: a recusa da conferência volta para a tela da captura; a facial obrigatória que faltou oferece a facial; sem_cadastro troca o modo')]
    public function testRecusaDaConferencia(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $twig = self::arquivo('templates/ponto/index.html.twig');
        $recusa = self::trecho($js, 'function recusaDaBatida(mensagem, facial) {', 'function pedirFacial(mensagem) {');

        self::assertStringContainsString("if (facial.motivo === 'sem_cadastro') {\n            dados.modo = 'cadastrar';", $recusa);
        self::assertStringContainsString('sairSeNaoVale({ dados: facial });', $recusa);
        self::assertStringContainsString("batidaNormal: facial.batidaNormal === true,", $recusa);
        self::assertStringContainsString("semFacial: facial.semFacial === true,", $recusa);
        self::assertStringContainsString("if (resultado.tipo === 'recusa' && recusaDaFacial(resultado)) {\n                return;", $twig);
        self::assertStringContainsString('return window.PontoFacial.recusaDaBatida(resultado.mensagem, dados.facial);', $twig);
        self::assertStringContainsString('return dados.facialObrigatoria === true && window.PontoFacial.pedirFacial(resultado.mensagem);', $twig);
    }

    #[TestDox('PR 4: alerta + semFacial: o "Registrar assim mesmo" da batida sem a facial refaz o toque com o mesmo semFacial, e a confirmação da prévia vale também no semFacial')]
    public function testAlertaComSemFacial(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $twig = self::arquivo('templates/ponto/index.html.twig');

        // O alerta guarda o motivo da batida sem a facial, e a confirmação o devolve ao toque refeito.
        $abrir = self::trecho($twig, 'function abrirAntesDeRegistrar(texto, payload, faltamDoIntervalo) {', 'function mostrarAntesDeRegistrar(');
        self::assertStringContainsString("if (payload.semFacial) {\n            alertaEmEspera.semFacial = payload.semFacial;", $abrir);
        $aplicar = self::trecho($twig, 'function aplicarConfirmacaoDoAlerta(payload) {', 'const AVISO_ALERTA_DURANTE_ENVIO');
        self::assertStringContainsString("if (confirmacaoDoAlerta.semFacial) {\n                payload.semFacial = confirmacaoDoAlerta.semFacial;", $aplicar);
        // O toque não apaga o semFacial do alerta: só troca quando a facial manda outro.
        $toque = self::trecho($twig, "btnPonto.addEventListener('click', async function() {", 'const position = await PontoBatida.lerPosicaoComPrazo(');
        self::assertStringContainsString("if (semFacial !== null) {\n            payload.semFacial = { motivo: semFacial.motivo };\n            if (semFacial.confirmarAlerta === true) {\n                payload.confirmarAlerta = true;", $toque);
        self::assertLessThan(strpos($toque, 'const semFacial = window.PontoFacial'), strpos($toque, 'aplicarConfirmacaoDoAlerta(payload);'));

        // A confirmação da prévia (ou da resposta) segue no semFacial desta captura e só sai no próximo `iniciar`.
        $peloSistema = self::trecho($js, 'function baterPeloSistema(motivo) {', '// ── A janela "Cadastro facial"');
        self::assertStringContainsString('semFacialPendente = { motivo: motivo, confirmarAlerta: confirmarAlertaNaFacial };', $peloSistema);
        $consumir = self::trecho($js, 'function consumirSemFacial() {', 'function recusaDaBatida(mensagem, facial) {');
        self::assertStringContainsString('return lido === null ? null : { motivo: lido.motivo, confirmarAlerta: lido.confirmarAlerta === true };', $consumir);
        $conferir = self::trecho($js, 'function conferirNaBatida(desafio, quadros) {', 'function consumirConferencia() {');
        self::assertSame(1, substr_count($conferir, 'confirmarAlertaNaFacial = false;'), 'só no botão travado; a confirmação sobrevive à conferência recusada');
        self::assertStringContainsString("confirmarAlertaNaFacial = false;\n        if (situacao !== 'autorizado') {", self::trecho($js, 'function iniciar(origem) {', 'async function previaEDepoisACamera() {'));
    }

    #[TestDox('PR 4: alerta depois da conferência (quadros já descartados): o "Registrar assim mesmo" reabre a câmera com a confirmação, uma vez, sem voltar ao alerta')]
    public function testAlertaDepoisDaConferencia(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $twig = self::arquivo('templates/ponto/index.html.twig');

        self::assertStringContainsString("if (resultado.tipo === 'recusa' && resultado.data && typeof resultado.data.alerta === 'string' && conferencia !== null && window.PontoFacial) {\n                mostrarAlertaDaFacial(resultado.data.alerta, resultado.data.contador === 'intervalo' ? resultado.data.faltamSegundos : null, window.PontoFacial.conferirConfirmandoAlerta);\n                return;", $twig);
        $confirmando = self::trecho($js, 'function conferirConfirmandoAlerta() {', 'function ligarBotoes() {');
        self::assertStringContainsString("confirmarAlertaNaFacial = true;\n        abrirCamera();", $confirmando);
        self::assertStringNotContainsString('previa', $confirmando, 'a confirmação vai direto à câmera, sem a prévia (que mostraria o alerta de novo)');
        // A conferência seguinte leva a confirmação no corpo.
        self::assertStringContainsString("if (conferencia.confirmarAlerta === true) {\n                payload.confirmarAlerta = true;", $twig);
        // Os quadros do envio não ficam na página.
        self::assertStringContainsString("conferencia.facial = null;", $twig);
    }

    #[TestDox('PR 4 + E12: trabalho externo + facial: o toque externo deixa o tipo e o motivo com a facial, e a câmera bate externa de novo (sem reabrir a janela do externo)')]
    public function testExternoComFacial(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $twig = self::arquivo('templates/ponto/index.html.twig');

        $toque = self::trecho($twig, "btnPonto.addEventListener('click', async function() {", 'const position = await PontoBatida.lerPosicaoComPrazo(');
        self::assertStringContainsString('window.PontoFacial.lembrarToque(externo, payload.confirmarAlerta === true);', $toque);
        self::assertStringContainsString('baterExterno: (externo) => registrarComoTrabalhoExterno(externo.motivo, externo.tipo),', $twig);
        $bater = self::trecho($js, 'function bater() {', '// A batida de sempre, sem passar pela câmera.');
        self::assertStringContainsString("if (externoDaFacial !== null && typeof cfg.baterExterno === 'function') {\n            cfg.baterExterno(externoDaFacial);", $bater);
        $conferir = self::trecho($js, 'function conferirNaBatida(desafio, quadros) {', 'function consumirConferencia() {');
        self::assertStringContainsString("toqueFacial = true;\n        bater();", $conferir);
        // O toque de verdade da pessoa (botão principal ou o da facial) começa sem o externo de antes.
        $ligar = self::trecho($js, 'function ligarBotoes() {', 'function lembrarToque(externo, alertaConfirmado) {');
        self::assertSame(2, substr_count($ligar, "externoDaFacial = null;\n"));
        self::assertStringContainsString('lembrarToque,', $js);
        // O caminho do externo continua o de sempre: o tipo e o motivo só durante o clique.
        self::assertStringContainsString("trabalhoExternoDoToque = { tipo: tipo || tipoRegistro.value, motivo };", $twig);
    }

    #[TestDox('PR 4 + E12: trabalho externo + semFacial: o "Registrar pelo sistema" e o "Registrar sem facial" batem externos, e o alerta de volta guarda o externo e o semFacial')]
    public function testExternoComSemFacial(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $twig = self::arquivo('templates/ponto/index.html.twig');

        $normal = self::trecho($js, 'function baterNormal() {', 'function baterPeloSistema(motivo) {');
        self::assertStringContainsString("toqueFacial = false;\n        bater();", $normal);
        $peloSistema = self::trecho($js, 'function baterPeloSistema(motivo) {', '// ── A janela "Cadastro facial"');
        self::assertStringContainsString('baterNormal();', $peloSistema);
        $abrir = self::trecho($twig, 'function abrirAntesDeRegistrar(texto, payload, faltamDoIntervalo) {', 'function mostrarAntesDeRegistrar(');
        self::assertStringContainsString('alertaEmEspera.externo = { tipo: payload.tipo, motivo: payload.motivoTrabalhoExterno };', $abrir);
        self::assertStringContainsString('alertaEmEspera.semFacial = payload.semFacial;', $abrir);
        self::assertStringContainsString("trabalhoExternoDoToque = batida.externo || null;", $twig);
    }

    #[TestDox('PR 4, decisão (c): obrigatória + modo cadastrar (também o que volta de sem_cadastro): o cadastro feito bate por `bater()`, a facial fica no modo conferir e a passagem da primeira batida é do servidor')]
    public function testCadastroNaObrigatoria(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $feito = self::trecho($js, 'function cadastroFeito() {', 'function conferirNaBatida(desafio, quadros) {');

        self::assertStringContainsString("if (dados.obrigatoria) {\n            dados.modo = 'conferir';\n        } else {\n            fora = true;\n        }", $feito);
        self::assertStringContainsString("toqueFacial = true;\n        bater();", $feito, 'o trabalho externo do toque segue no cadastro');
        self::assertStringNotContainsString('cfg.botao.click()', $feito);
        self::assertStringNotContainsString('semFacial', $feito, 'a passagem da primeira batida é a marca do servidor, não um pedido da tela');
        // A conferência que achou o template sumido volta ao cadastro; o cadastro feito volta a conferir.
        $recusa = self::trecho($js, 'function recusaDaBatida(mensagem, facial) {', 'function pedirFacial(mensagem) {');
        self::assertStringContainsString("if (facial.motivo === 'sem_cadastro') {\n            dados.modo = 'cadastrar';", $recusa);
    }

    #[TestDox('PR 4: obrigatória + alerta já confirmado no toque que voltou: o "Tentar novamente" abre a câmera com a confirmação, sem a prévia; o toque de verdade começa do zero')]
    public function testTentarDeNovoComOAlertaConfirmado(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $twig = self::arquivo('templates/ponto/index.html.twig');

        $pedir = self::trecho($js, 'function pedirFacial(mensagem) {', 'function erroDaCaptura(erro) {');
        self::assertStringContainsString('aoTentar: tentarAFacialDeNovo', $pedir);
        self::assertStringContainsString("if (alertaConfirmadoNoToque && !cfg.botao.disabled && cfg.tipo()) {\n            conferirConfirmandoAlerta();", $pedir);
        self::assertStringContainsString('iniciar(cfg.botao);', $pedir);
        self::assertStringContainsString('alertaConfirmadoNoToque = alertaConfirmado === true;', $js);
        self::assertSame(2, substr_count(self::trecho($js, 'function ligarBotoes() {', 'function lembrarToque(externo, alertaConfirmado) {'), 'alertaConfirmadoNoToque = false;'));
        self::assertStringContainsString('window.PontoFacial.lembrarToque(externo, payload.confirmarAlerta === true);', $twig);
    }

    #[TestDox('Câmera uma vez: no modo conferir, a ordem é cerca, janela do trabalho externo, prévia (o alerta, uma vez) e câmera (uma vez); cancelar a janela não abre a câmera')]
    public function testCercaAntesDaCamera(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $twig = self::arquivo('templates/ponto/index.html.twig');
        $iniciar = self::trecho($js, 'function iniciar(origem) {', 'async function previaEDepoisACamera() {');

        // A cerca vem antes da prévia; o externo já escolhido (o "Tentar novamente") não pergunta de novo.
        $cerca = strpos($iniciar, 'cfg.externoAntesDaCamera(continuarComExterno)');
        self::assertIsInt($cerca);
        self::assertLessThan(strpos($iniciar, "if (dados.modo === 'conferir') {\n            previaEDepoisACamera();"), $cerca);
        self::assertStringContainsString("if (dados.modo === 'conferir' && externoDaFacial === null && typeof cfg.externoAntesDaCamera === 'function'", $iniciar);
        self::assertStringContainsString("&& cfg.externoAntesDaCamera(continuarComExterno)) {\n            return;", $iniciar);
        // O "Registrar" da janela guarda o externo e segue para a prévia; nada mais abre a câmera por ele.
        $continuar = self::trecho($js, 'function continuarComExterno(externo) {', '// PR 4, decisão (b)');
        self::assertStringContainsString("lembrarToque(externo, false);\n        previaEDepoisACamera();", $continuar);
        self::assertStringNotContainsString('abrirCamera', $continuar);

        // Na tela: a mesma cerca do toque, só com o trabalho externo liberado; a janela devolve o tipo e o motivo à facial.
        $antes = self::trecho($twig, 'function externoAntesDaCamera(continuar) {', '// O envio do trabalho externo é o MESMO');
        self::assertStringContainsString("if (dispensaLocalizacao || !currentLocation || !window.PontoBatida || !window.PontoAbas) {\n            return false;", $antes);
        self::assertStringContainsString("PontoBatida.avaliarPosicao(currentLocation, SEDES).situacao !== 'fora' || foraDoRaioDaTela(currentLocation).trabalhoExterno !== true", $antes);
        self::assertStringContainsString("abrirJanelaDoTrabalhoExterno(origemDaJanelaExterna(), tipoRegistro.value);", $antes);
        self::assertStringContainsString('externoParaAFacial = continuar;', $antes);
        self::assertStringContainsString('externoAntesDaCamera: externoAntesDaCamera,', $twig);
        // Cancelar (Esc, "x", "Cancelar") só fecha: a próxima abertura da janela começa sem a facial.
        $abrir = self::trecho($twig, 'function abrirJanelaDoTrabalhoExterno(origem, tipo, erro) {', 'function origemDaJanelaExterna() {');
        self::assertStringContainsString('externoParaAFacial = null;', $abrir);
        $registrar = self::trecho($twig, "botaoRegistrarExterno.addEventListener('click', function () {", 'function externoAntesDaCamera(continuar) {');
        self::assertStringContainsString("const continuarNaFacial = externoParaAFacial;\n            externoParaAFacial = null;\n            if (continuarNaFacial) {\n                window.PontoAbas.fecharJanela();\n                soltarAEsperaDaJanela();\n                continuarNaFacial({ tipo: tipoDoTrabalhoExterno, motivo });", $registrar);
        self::assertStringContainsString('registrarComoTrabalhoExterno(motivo, tipoDoTrabalhoExterno);', $registrar, 'o externo sem facial continua igual');
    }

    #[TestDox('Câmera uma vez: a batida sai externa, com o rosto e a confirmação do alerta da prévia, num toque só')]
    public function testEnvioComExternoFacialEConfirmacao(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');
        $twig = self::arquivo('templates/ponto/index.html.twig');

        // A prévia com alerta: o "Registrar assim mesmo" vai à câmera com a confirmação.
        self::assertStringContainsString('cfg.alertaAntesDaCamera(previa, conferirConfirmandoAlerta)', $js);
        self::assertStringContainsString("confirmarAlertaNaFacial = true;\n        abrirCamera();", $js);
        // A conferência leva a confirmação; o toque sai pelo caminho do externo, com o tipo e o motivo da janela.
        self::assertStringContainsString("conferencia = { facial: { desafio: desafio.id, quadros: quadrosDoEnvio }, confirmarAlerta: confirmarAlertaNaFacial };", $js);
        self::assertStringContainsString("if (externoDaFacial !== null && typeof cfg.baterExterno === 'function') {\n            cfg.baterExterno(externoDaFacial);", $js);
        self::assertStringContainsString('baterExterno: (externo) => registrarComoTrabalhoExterno(externo.motivo, externo.tipo),', $twig);
        $toque = self::trecho($twig, "btnPonto.addEventListener('click', async function() {", 'const position = await PontoBatida.lerPosicaoComPrazo(');
        self::assertStringContainsString("payload.trabalhoExterno = true;\n            payload.motivoTrabalhoExterno = externo.motivo;", $toque);
        self::assertStringContainsString("payload.facial = conferencia.facial;\n            if (conferencia.confirmarAlerta === true) {\n                payload.confirmarAlerta = true;", $toque);
        // O toque externo não para na cerca da tela (o servidor decide).
        self::assertStringContainsString("if (externo === null && onde.situacao === 'fora') {", $toque);
    }

    private static function trecho(string $texto, string $inicio, string $fim): string
    {
        $de = strpos($texto, $inicio);
        self::assertIsInt($de, $inicio);
        $ate = strpos($texto, $fim, $de + \strlen($inicio));
        self::assertIsInt($ate, $fim);

        return substr($texto, $de, $ate - $de);
    }

    private static function arquivo(string $caminho): string
    {
        $conteudo = file_get_contents(self::RAIZ . '/' . $caminho);
        self::assertIsString($conteudo, $caminho);

        return $conteudo;
    }
}
