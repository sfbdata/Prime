<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * M19.1, PR 3: o que o `ponto-facial.js` promete e o PHPUnit consegue travar lendo o fonte (a câmera e o giro são smoke
 * do dono): os tempos do desenho, a câmera sem espelho no quadro, o vídeo espelhado na tela, os textos pelo catálogo.
 */
#[Group('ponto')]
final class FacialNaTelaJsTest extends TestCase
{
    private const RAIZ = __DIR__ . '/../../..';

    #[TestDox('Os tempos do desenho (1.200, 2.400, 3.400 e 3.820 ms), a espera de 2.500 ms por vídeo e os 12 quadros de 320 px')]
    public function testTemposEQuadros(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');

        foreach (['PASSO_2_EM_MS = 1200', 'PASSO_3_EM_MS = 2400', 'BORDA_EM_MS = 3400', 'FIM_EM_MS = 3820', 'VIDEO_PRAZO_MS = 2500', 'QUADROS = 12', 'LARGURA_DO_QUADRO = 320'] as $trecho) {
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
        self::assertSame(1, substr_count($facial, 'telaCheia.validar('), 'nenhuma outra validação da câmera');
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

    #[TestDox('O comentário dos quadros diz o que o código manda: 12, e o servidor aceita de 6 a 12')]
    public function testComentarioDosQuadros(): void
    {
        $js = self::arquivo('public/js/ponto-facial.js');

        self::assertStringNotContainsString('de 8 a 12', $js);
        self::assertStringContainsString('12 quadros', $js);
        self::assertStringContainsString('o servidor aceita de 6 a 12', $js);
    }

    private static function arquivo(string $caminho): string
    {
        $conteudo = file_get_contents(self::RAIZ . '/' . $caminho);
        self::assertIsString($conteudo, $caminho);

        return $conteudo;
    }
}
