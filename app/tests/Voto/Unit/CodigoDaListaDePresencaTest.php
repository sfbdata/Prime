<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Voto\DTO\DadosDoCodigoDaLista;
use App\Voto\DTO\PresencaPorPauta;
use App\Voto\DTO\PresenteNaLista;
use App\Voto\Service\CodigoDaListaDePresenca;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** O código BJL da lista de presença: os dados vão dentro dele, assinados com o segredo da aplicação. */
#[CoversClass(CodigoDaListaDePresenca::class)]
final class CodigoDaListaDePresencaTest extends TestCase
{
    private function dados(bool $parcial = true, int $participantes = 3000): DadosDoCodigoDaLista
    {
        return new DadosDoCodigoDaLista(4_000_000_000, new \DateTimeImmutable('2026-12-15 11:05:42'), $parcial, $participantes, 'a1b2c3');
    }

    #[TestDox('Ida e volta com todos os dados, e aceita minúsculas, espaços e O, I, L no lugar de 0 e 1')]
    public function testIdaEVolta(): void
    {
        $servico = new CodigoDaListaDePresenca('um');
        $codigo = $servico->emitir($this->dados());

        self::assertMatchesRegularExpression('/^BJL(-[0-9A-HJKMNP-TV-Z]{4}){8}$/', $codigo);
        self::assertEquals($this->dados(), $servico->abrir($codigo));
        self::assertEquals($this->dados(false, 0), $servico->abrir($servico->emitir($this->dados(false, 0))));
        $digitado = ' ' . strtolower('BJL' . strtr(substr(str_replace('-', ' ', $codigo), 3), '01', 'OL')) . ' ';
        self::assertEquals($this->dados(), $servico->abrir($digitado));
    }

    #[TestDox('Qualquer caractere trocado, outro segredo ou forma errada: não abre')]
    public function testNaoAbre(): void
    {
        $servico = new CodigoDaListaDePresenca('um');
        $codigo = $servico->emitir($this->dados());
        for ($i = 4; $i < \strlen($codigo); ++$i) {
            if ('-' !== $codigo[$i]) {
                $trocado = $codigo;
                $trocado[$i] = '7' === $codigo[$i] ? '8' : '7';
                self::assertNull($servico->abrir($trocado), "posição {$i}");
            }
        }
        self::assertNull((new CodigoDaListaDePresenca('outro'))->abrir($codigo));
        foreach (['', 'BJL', substr($codigo, 0, -1), $codigo . '0', 'BJV' . substr($codigo, 3), str_replace('-', '_', $codigo), 'BJL' . str_repeat('U', 32)] as $errado) {
            self::assertNull($servico->abrir($errado), $errado);
        }
    }

    #[TestDox('O resumo muda com nome, unidade, CPF, ordem, título, entidade ou abertura, e depende do segredo')]
    public function testResumo(): void
    {
        $servico = new CodigoDaListaDePresenca('um');
        $inicio = new \DateTimeImmutable('2026-12-15 08:30');
        $ana = new PresenteNaLista('1', 'Ana', '');
        $beto = new PresenteNaLista('2', 'Beto', '');
        $base = $servico->resumir('AGO', 'Cond', $inicio, [$ana, $beto]);

        self::assertMatchesRegularExpression('/^[0-9a-f]{6}$/', $base);
        self::assertSame($base, $servico->resumir('AGO', 'Cond', $inicio, [$ana, $beto]));
        self::assertCount(8, array_unique([
            $base,
            (new CodigoDaListaDePresenca('outro'))->resumir('AGO', 'Cond', $inicio, [$ana, $beto]),
            $servico->resumir('AGE', 'Cond', $inicio, [$ana, $beto]),
            $servico->resumir('AGO', 'Outra', $inicio, [$ana, $beto]),
            $servico->resumir('AGO', 'Cond', null, [$ana, $beto]),
            $servico->resumir('AGO', 'Cond', $inicio, [$beto, $ana]),
            $servico->resumir('AGO', 'Cond', $inicio, [$ana]),
            $servico->resumir('AGO', 'Cond', $inicio, [new PresenteNaLista('1', 'Ana', '529.982.247-25'), $beto]),
        ]));
    }

    #[TestDox('Sem "Votaram em cada pauta" o resumo é o de sempre (código BJL já impresso segue valendo); com ele, muda com os números')]
    public function testResumoComOsNumerosPorPauta(): void
    {
        $servico = new CodigoDaListaDePresenca('um');
        $inicio = new \DateTimeImmutable('2026-12-15 08:30');
        $ana = new PresenteNaLista('1', 'Ana', '');
        $resumir = static fn (array $porPauta): string => $servico->resumir('AGO', 'Cond', $inicio, [$ana], $porPauta);
        $antes = json_encode(['AGO', 'Cond', $inicio->getTimestamp(), [['1', 'Ana', '']]], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        self::assertSame(substr(hash_hmac('sha256', 'voto-lista-de-presenca-resumo:' . $antes, 'um'), 0, 6), $resumir([]));
        self::assertCount(5, array_unique([
            $resumir([]),
            $resumir([new PresencaPorPauta(1, 'Contas', 1, 2)]),
            $resumir([new PresencaPorPauta(1, 'Contas', 2, 2)]),
            $resumir([new PresencaPorPauta(1, 'Contas', 1, 3)]),
            $resumir([new PresencaPorPauta(1, 'Obras', 1, 2)]),
        ]));
    }
}
