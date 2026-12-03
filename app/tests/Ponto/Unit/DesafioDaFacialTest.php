<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Ponto\Facial\DesafioDaFacial;
use App\Ponto\Facial\MotorFacial;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * O desafio do giro do rosto (M19.1): lado sorteado só entre esquerda e direita, validade de 120 s, uso único e preso à
 * sessão e ao escritório.
 */
#[CoversClass(DesafioDaFacial::class)]
#[Group('ponto')]
final class DesafioDaFacialTest extends TestCase
{
    private MockClock $relogio;
    private Session $sessao;
    private DesafioDaFacial $desafios;

    protected function setUp(): void
    {
        $this->relogio = new MockClock('2026-12-01 09:00:00');
        $this->sessao = new Session(new MockArraySessionStorage());
        $this->desafios = new DesafioDaFacial($this->relogio);
    }

    #[TestDox('O lado é só esquerda ou direita, o id é aleatório e os dois lados saem no sorteio')]
    public function testLadoSoEsquerdaOuDireita(): void
    {
        $lados = [];
        $ids = [];
        for ($i = 0; $i < 60; ++$i) {
            $desafio = $this->desafios->sortear($this->sessao, 7);
            $lados[$desafio['lado']] = true;
            $ids[$desafio['id']] = true;
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $desafio['id']);
        }

        self::assertEqualsCanonicalizing(MotorFacial::LADOS, array_keys($lados));
        self::assertCount(60, $ids, 'ids repetidos');
    }

    #[TestDox('Consumir devolve o lado sorteado, e só uma vez: a segunda tentativa com o mesmo id é recusada')]
    public function testUsoUnico(): void
    {
        $desafio = $this->desafios->sortear($this->sessao, 7);

        self::assertSame($desafio['lado'], $this->desafios->consumir($this->sessao, $desafio['id'], 7));
        self::assertNull($this->desafios->consumir($this->sessao, $desafio['id'], 7));
    }

    #[TestDox('Vence em 120 s: com 120 s ainda vale, com 121 s não')]
    public function testVence(): void
    {
        $dentro = $this->desafios->sortear($this->sessao, 7);
        $this->relogio->sleep(120);
        self::assertSame($dentro['lado'], $this->desafios->consumir($this->sessao, $dentro['id'], 7));

        $vencido = $this->desafios->sortear($this->sessao, 7);
        $this->relogio->sleep(121);
        self::assertNull($this->desafios->consumir($this->sessao, $vencido['id'], 7));
    }

    #[TestDox('Conferir (consulta de pose) devolve o lado quantas vezes for preciso e não gasta nem renova o desafio')]
    public function testConferirNaoGastaNemRenova(): void
    {
        $desafio = $this->desafios->sortear($this->sessao, 7);
        $guardado = $this->sessao->get('ponto_facial_desafio');

        foreach ([0, 60, 60] as $espera) {
            $this->relogio->sleep($espera);
            self::assertSame($desafio['lado'], $this->desafios->conferir($this->sessao, $desafio['id'], 7));
        }
        self::assertNull($this->desafios->conferir($this->sessao, 'outro-id', 7));
        self::assertNull($this->desafios->conferir($this->sessao, $desafio['id'], 8));
        self::assertSame($guardado, $this->sessao->get('ponto_facial_desafio'), 'nem a conferência recusada mexe no desafio');

        $this->relogio->sleep(1);
        self::assertNull($this->desafios->conferir($this->sessao, $desafio['id'], 7), 'as conferências não esticam os 120 s');
    }

    #[TestDox('A captura guiada (até 75 s) cabe com folga: depois de 75 s de conferências, o envio ainda consome o desafio')]
    public function testCapturaGuiadaCabeNoPrazo(): void
    {
        $desafio = $this->desafios->sortear($this->sessao, 7);
        $this->relogio->sleep(75);
        self::assertNotNull($this->desafios->conferir($this->sessao, $desafio['id'], 7));
        $this->relogio->sleep(40);

        self::assertSame($desafio['lado'], $this->desafios->consumir($this->sessao, $desafio['id'], 7));
    }

    #[TestDox('Id errado ou vazio recusa e queima o desafio: o id certo depois também não vale')]
    public function testIdErradoQueimaODesafio(): void
    {
        $desafio = $this->desafios->sortear($this->sessao, 7);

        self::assertNull($this->desafios->consumir($this->sessao, 'outro-id', 7));
        self::assertNull($this->desafios->consumir($this->sessao, $desafio['id'], 7));

        $outro = $this->desafios->sortear($this->sessao, 7);
        self::assertNull($this->desafios->consumir($this->sessao, '', 7));
        self::assertNull($this->desafios->consumir($this->sessao, $outro['id'], 7));
    }

    #[TestDox('O desafio de um escritório não vale em outro, e um desafio novo substitui o anterior')]
    public function testOutroEscritorioESubstituicao(): void
    {
        $desafio = $this->desafios->sortear($this->sessao, 7);
        self::assertNull($this->desafios->consumir($this->sessao, $desafio['id'], 8));

        $velho = $this->desafios->sortear($this->sessao, 7);
        $novo = $this->desafios->sortear($this->sessao, 7);
        self::assertNull($this->desafios->consumir($this->sessao, $velho['id'], 7));
        self::assertNull($this->desafios->consumir($this->sessao, $novo['id'], 7), 'a tentativa com o id velho queimou o desafio');
    }

    #[TestDox('Outra sessão nunca consome o desafio desta')]
    public function testOutraSessao(): void
    {
        $desafio = $this->desafios->sortear($this->sessao, 7);

        self::assertNull($this->desafios->consumir(new Session(new MockArraySessionStorage()), $desafio['id'], 7));
    }

    #[TestDox('Valor estranho na sessão (lixo, lado fora da lista) é recusado sem erro')]
    public function testLixoNaSessao(): void
    {
        $this->sessao->set('ponto_facial_desafio', 'lixo');
        self::assertNull($this->desafios->consumir($this->sessao, 'x', 7));

        $this->sessao->set('ponto_facial_desafio', ['id' => 'a', 'lado' => 'cima', 'criado' => $this->relogio->now()->getTimestamp(), 'escritorio' => 7]);
        self::assertNull($this->desafios->consumir($this->sessao, 'a', 7));
    }
}
