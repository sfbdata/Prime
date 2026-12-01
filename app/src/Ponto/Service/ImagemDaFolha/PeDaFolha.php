<?php

declare(strict_types=1);

namespace App\Ponto\Service\ImagemDaFolha;

use App\Ponto\DTO\CarimboDoAceiteNaFolha;
use App\Ponto\DTO\ConteudoDaFolha;
use App\Ponto\DTO\ValidacaoDaFolha;
use App\Ponto\Service\ImagemDoComprovante\QrNaTela;
use App\Ponto\Service\ImagemDoComprovante\SeloHolografico;
use App\Ponto\Service\ImagemDoComprovante\SementeDoDesenho;

/**
 * O pé da folha em PDF (desenho 16 L696 a L703): a declaração com as duas assinaturas e o carimbo do aceite, a faixa de
 * validação (blocos holográficos, QR de 116 com o endereço da validação, "CÓDIGO DE VALIDAÇÃO", o código em vermelho
 * com letras que crescem, o HMAC em duas linhas, as duas frases e o selo holográfico) e a "Base Legal", com o código
 * de barras do código de validação no canto direito (M14.1; L734 do desenho de 01/12, `ponto-assinatura-01-12-26`). O
 * aceite assinado com selfie (M16.1, L726 e L727) muda o carimbo e põe a miniatura da selfie entre as assinaturas.
 *
 * A faixa de validação só entra na folha emitida com código; sem o segredo do HMAC ela sai inteira, com o selo, e a
 * "Base Legal" sobe para o lugar dela (decisão 16 da E16), sem o código de barras. O rótulo do HMAC é "HMAC-SHA256",
 * como no comprovante (decisão 21; o desenho diz "SHA-256").
 */
final class PeDaFolha
{
    private const X = ImagemDaFolha::X;
    private const R = ImagemDaFolha::DIREITA;
    private const VERMELHO = '#a3232b';
    private const VERDE = '#1e7b45';
    private const AZUL_ACINZENTADO = '#243845';
    private const HOLOGRAFICO = ['#7fb4cf', '#d9eef7', '#8fcaa5', '#e8dca8', '#7fb4cf'];
    private const LADO_DO_QR = 116;
    private const X_DO_SELO = 866;
    private const RAIO_DO_SELO = 58;
    private const LARGURA_DO_CODIGO_DE_BARRAS = 352;
    private const ALTURA_DO_CODIGO_DE_BARRAS = 23;
    private const CARIMBO = 10.5;
    private const CARIMBO_COM_SELFIE = 8.6;
    private const LARGURA_DA_SELFIE = 44;
    private const ALTURA_MAXIMA_DA_SELFIE = 36;
    private const CINZA_DA_SELFIE = '#34505f';

    /** @param float $escala a da imagem: o módulo do código de barras é um número inteiro de pixels dela */
    public function __construct(
        private readonly PaginaDaFolha $pagina,
        private readonly SementeDoDesenho $sorteio,
        private readonly float $escala,
    ) {
    }

    /** @param float $y o alto da caixa da declaração */
    public function desenhar(ConteudoDaFolha $conteudo, ?string $enderecoDoQr, string $enderecoDaPagina, float $y): void
    {
        $this->declaracao($conteudo, $y);
        $y += 92;
        $codigo = null;
        if ($conteudo->validacao !== null && $enderecoDoQr !== null) {
            $this->validacao($conteudo->validacao, $enderecoDoQr, $enderecoDaPagina, $y);
            $y += 130;
            $codigo = $conteudo->validacao->codigo;
        }
        $this->baseLegal($y, $codigo);
    }

    /** A caixa de 84 com a declaração, o "Local / Data", as duas assinaturas e o carimbo do aceite (L696 e L697). */
    private function declaracao(ConteudoDaFolha $conteudo, float $y): void
    {
        $this->pagina->quadro(self::X, $y, ImagemDaFolha::LARGURA_UTIL, 84);
        $this->pagina->texto(ConteudoDaFolha::DECLARACAO, 'normal', 11, self::X + 10, $y + 17);
        $this->pagina->texto(sprintf('Local: ______________________________     Data: ____/____/%04d', $conteudo->ano), 'normal', 11, self::X + 10, $y + 34);
        $this->assinatura('Assinatura do Empregado', $conteudo->cabecalho->nome, self::X + 16, self::R - 500 - 10, $y);
        $this->assinatura('Assinatura do Responsável', $conteudo->cabecalho->responsavel, self::R - 430, self::R - 16, $y);
        if ($conteudo->carimbo !== null) {
            $this->carimbo($conteudo->carimbo, (self::X + 16 + self::R - 500 - 10) / 2, $y);
        }
    }

    /**
     * A linha de assinatura em y + 56, o título em negrito embaixo e o nome em 10, centrado; o nome que não cabe na
     * largura da linha encolhe até 8 antes do "..." (decisões 26 e 27; Coordenador, 10/11/2026).
     */
    private function assinatura(string $titulo, string $nome, float $de, float $ate, float $y): void
    {
        $this->pagina->retangulo($de, $y + 56, $ate - $de, .8, PaginaDaFolha::TEXTO);
        $this->pagina->texto($titulo, 'negrito', 11, ($de + $ate) / 2, $y + 68, PaginaDaFolha::TEXTO, true);
        $this->pagina->linhaQueCabe($nome, 'normal', 10, 8, ($de + $ate) / 2, $y + 80, $ate - $de, PaginaDaFolha::TEXTO, true);
    }

    /**
     * "Aceite eletrônico em ..." em verde ou "Aceite com ressalva em ..." em vermelho, e a ressalva cortada em 480. Com
     * selfie (M16.1, L726), o carimbo leva " · selfie e local lat, lng" em 8,6 (sem ela, 10,5) e a miniatura da selfie.
     */
    private function carimbo(CarimboDoAceiteNaFolha $carimbo, float $centro, float $y): void
    {
        $tamanho = $carimbo->comSelfie() ? self::CARIMBO_COM_SELFIE : self::CARIMBO;
        $this->pagina->texto($carimbo->texto(), 'negrito', $tamanho, $centro, $y + 51, $carimbo->concordou() ? self::VERDE : self::VERMELHO, true);
        $ressalva = $carimbo->textoDaRessalva();
        if ($ressalva !== null) {
            $this->pagina->texto($this->pagina->caber(self::umaLinha($ressalva), 'normal', 10, 480), 'normal', 10, self::R - 496, $y + 34, self::VERMELHO);
        }
        if ($carimbo->selfieJpeg !== null) {
            $this->miniaturaDaSelfie($carimbo->selfieJpeg, $y);
        }
    }

    /**
     * A selfie entre as duas linhas de assinatura (L727): 44 de largura e altura proporcional até 36 (esticada nesse
     * retângulo, como o `drawImage` do desenho), centrada entre o fim da linha do empregado e o começo da do
     * responsável (x 466; a borda esquerda cai em 444), com a base em y + 79, fundo branco com folga de 1,5, contorno
     * `#34505f` de 0,7 e o rótulo "SELFIE" em negrito 5,6 logo acima. Foto que o GD não abre: sem miniatura.
     */
    private function miniaturaDaSelfie(string $jpeg, float $y): void
    {
        $medidas = @getimagesizefromstring($jpeg);
        if ($medidas === false || $medidas[0] < 1 || $medidas[1] < 1) {
            return;
        }
        $altura = (float) min(self::ALTURA_MAXIMA_DA_SELFIE, round(self::LARGURA_DA_SELFIE * $medidas[1] / $medidas[0]));
        $x = (self::R - 500 - 10 + self::R - 430) / 2 - self::LARGURA_DA_SELFIE / 2;
        $topo = $y + 79 - $altura;
        $this->pagina->retangulo($x - 1.5, $topo - 1.5, self::LARGURA_DA_SELFIE + 3, $altura + 3, '#ffffff');
        if (!$this->pagina->tela()->imagem($jpeg, $x, $topo, self::LARGURA_DA_SELFIE, $altura)) {
            return;
        }
        $this->pagina->tela()->contorno($x - 1.5, $topo - 1.5, self::LARGURA_DA_SELFIE + 3, $altura + 3, .7, $this->pagina->tela()->cor(self::CINZA_DA_SELFIE));
        $this->pagina->texto('SELFIE', 'negrito', 5.6, $x + self::LARGURA_DA_SELFIE / 2, $topo - 4, self::CINZA_DA_SELFIE, true);
        $this->pagina->marcar('selfie');
    }

    /** A faixa de blocos, o QR, o código, o HMAC, as duas frases e o selo (L698 a L702). */
    private function validacao(ValidacaoDaFolha $validacao, string $enderecoDoQr, string $enderecoDaPagina, float $y): void
    {
        $this->faixaHolografica($y);
        (new QrNaTela($this->pagina->tela()))->desenhar($enderecoDoQr, self::X, $y, self::LADO_DO_QR);
        $this->pagina->marcar('qr');
        $x = self::X + self::LADO_DO_QR + 24;
        $this->pagina->texto(ValidacaoDaFolha::TITULO, 'negrito', 11, $x, $y + 14, '#4a6373');
        $this->codigoCrescente($validacao->codigo, $x, $y + 42);
        $this->pagina->texto(ValidacaoDaFolha::ROTULO_DO_SELO . ' ' . substr($validacao->hmac, 0, 32), 'mono', 10.5, $x, $y + 60, '#34505f');
        $this->pagina->texto(str_repeat(' ', mb_strlen(ValidacaoDaFolha::ROTULO_DO_SELO) + 1) . substr($validacao->hmac, 32), 'mono', 10.5, $x, $y + 73, '#34505f');
        $limite = self::X_DO_SELO - self::RAIO_DO_SELO - 8 - $x;
        $this->pagina->linhaQueCabe('Confira em ' . $enderecoDaPagina . ' ou leia o QR Code.', 'normal', 11, 8, $x, $y + 94, $limite, self::AZUL_ACINZENTADO);
        $this->pagina->linhaQueCabe($validacao->textoDaEmissao(), 'normal', 10, 8, $x, $y + 110, $limite, self::AZUL_ACINZENTADO);
        (new SeloHolografico($this->pagina->tela(), $this->sorteio))->desenhar(self::X_DO_SELO, $y + 60, 1.0, $validacao->codigo);
        $this->pagina->marcar('selo');
    }

    /** Blocos de 86 x 6,5 a cada 92, com "BLUEJUS" em negrito 5,2, logo acima do QR (L698). */
    private function faixaHolografica(float $y): void
    {
        for ($x = self::X; $x + 86 <= self::R + 1; $x += 92) {
            $this->pagina->tela()->degrade($x, $y - 7.5, 86, 6.5, self::HOLOGRAFICO, true);
            $this->pagina->texto('BLUEJUS', 'negrito', 5.2, $x + 43, $y - 2.6, PaginaDaFolha::AZUL_ESCURO, true);
        }
        $this->pagina->marcar('faixa-de-validacao');
    }

    /** Cada letra do código um pouco maior que a anterior, em vermelho, monoespaçada (L699). */
    private function codigoCrescente(string $codigo, float $x, float $y): void
    {
        foreach (str_split($codigo) as $i => $letra) {
            $tamanho = 20 + $i * .85;
            $this->pagina->texto($letra, 'mono-negrito', $tamanho, $x, $y, self::VERMELHO);
            $x += $this->pagina->largura($letra, 'mono-negrito', $tamanho) + 1.5;
        }
    }

    /** "Base Legal:" e as normas numa caixa de 38, com a nota embaixo (L703) e, com o código, o código de barras. */
    private function baseLegal(float $y, ?string $codigo): void
    {
        $this->pagina->quadro(self::X, $y, ImagemDaFolha::LARGURA_UTIL, 38);
        $this->pagina->texto('Base Legal:', 'negrito', 10.5, self::X + 8, $y + 15);
        $depoisDoRotulo = self::X + 8 + $this->pagina->largura('Base Legal: ', 'negrito', 10.5);
        $this->pagina->texto(ConteudoDaFolha::BASE_LEGAL, 'normal', 10.5, max(self::X + 72, $depoisDoRotulo), $y + 15);
        $this->pagina->texto(ConteudoDaFolha::NOTA_DA_BASE_LEGAL, 'normal', 10, self::X + 8, $y + 30);
        if ($codigo !== null) {
            $this->codigoDeBarras($codigo, $y);
        }
    }

    /**
     * O Code 128 B do código (L734 e o `c128` L654 a L662 do desenho de 01/12): borda direita em R - 6, topo em y + 4,
     * até 352 de largura e 23 de altura. O módulo é o maior número inteiro de pixels da imagem que cabe na largura (no
     * mínimo 1), e o começo cai num pixel inteiro, para as barras saírem nítidas; o fundo branco cobre a zona de
     * silêncio. Embaixo, o código em mono 7, centrado em y + 34,5.
     */
    private function codigoDeBarras(string $codigo, float $y): void
    {
        $barras = new CodigoDeBarras128($codigo);
        $pixels = max(1, (int) floor(self::LARGURA_DO_CODIGO_DE_BARRAS * $this->escala / $barras->totalDeModulos()));
        $modulo = $pixels / $this->escala;
        $largura = $barras->totalDeModulos() * $modulo;
        $x = round((self::R - 6 - $largura) * $this->escala) / $this->escala;
        $this->pagina->retangulo($x, $y + 4, $largura, self::ALTURA_DO_CODIGO_DE_BARRAS, '#ffffff');
        $atual = $x + CodigoDeBarras128::ZONA_DE_SILENCIO * $modulo;
        foreach ($barras->larguras() as $i => $modulos) {
            if ($i % 2 === 0) {
                $this->pagina->retangulo($atual, $y + 4, $modulos * $modulo, self::ALTURA_DO_CODIGO_DE_BARRAS, '#000000');
            }
            $atual += $modulos * $modulo;
        }
        $this->pagina->texto($codigo, 'mono', 7, $x + $largura / 2, $y + 34.5, PaginaDaFolha::TEXTO, true);
        $this->pagina->marcar('codigo-de-barras');
    }

    /** A ressalva numa linha só: as quebras viram espaço (o PDF mostra uma linha cortada, decisão 19). */
    private static function umaLinha(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $texto));
    }
}
