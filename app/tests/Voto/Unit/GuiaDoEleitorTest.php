<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Voto\DTO\PautaNoPainel;
use App\Voto\Enum\EstadoDaPauta;
use App\Voto\Enum\TipoDaPauta;
use App\Voto\Service\GuiaDoEleitor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/** O guia "Como votar" anexo ao e-mail do link: qual versão vai em cada assembleia, e o que acontece sem o arquivo. */
#[CoversClass(GuiaDoEleitor::class)]
final class GuiaDoEleitorTest extends TestCase
{
    private const PASTA = __DIR__ . '/../../../resources/voto';

    /** @return iterable<string, array{list<PautaNoPainel>, ?string}> */
    public static function assembleias(): iterable
    {
        yield 'sem pauta' => [[], null];
        yield 'só deliberação' => [[self::pauta(TipoDaPauta::Deliberacao), self::pauta(TipoDaPauta::Deliberacao, 3)], null];
        yield 'eleição de uma vaga' => [[self::pauta(TipoDaPauta::Deliberacao), self::pauta(TipoDaPauta::EleicaoDeCargo)], GuiaDoEleitor::UM_NOME];
        yield 'eleição de três vagas' => [[self::pauta(TipoDaPauta::EleicaoDeCargo, 3)], GuiaDoEleitor::VARIOS_NOMES];
        yield 'uma de várias vagas basta' => [[self::pauta(TipoDaPauta::EleicaoDeCargo, 2), self::pauta(TipoDaPauta::EleicaoDeCargo)], GuiaDoEleitor::VARIOS_NOMES];
        yield 'deliberação de várias vagas não muda a versão' => [[self::pauta(TipoDaPauta::EleicaoDeCargo), self::pauta(TipoDaPauta::Deliberacao, 3)], GuiaDoEleitor::UM_NOME];
        yield 'eleição retirada não conta' => [[self::pauta(TipoDaPauta::EleicaoDeCargo), self::pauta(TipoDaPauta::EleicaoDeCargo, 3, retirada: true)], GuiaDoEleitor::UM_NOME];
        yield 'única eleição cancelada' => [[self::pauta(TipoDaPauta::EleicaoDeCargo, 3, cancelada: true)], null];
    }

    /** @param list<PautaNoPainel> $pautas */
    #[DataProvider('assembleias')]
    #[TestDox('Versão do guia: $_dataName')]
    public function testVersaoDoGuia(array $pautas, ?string $esperado): void
    {
        $pdf = (new GuiaDoEleitor(self::log(), self::PASTA))->pdf($pautas);

        self::assertSame(null === $esperado ? null : file_get_contents(self::PASTA . '/' . $esperado), $pdf);
    }

    #[TestDox('Os dois arquivos do repositório são PDF inteiros e leves (o envio é síncrono, 25 por clique)')]
    public function testArquivosLeves(): void
    {
        foreach ([GuiaDoEleitor::UM_NOME, GuiaDoEleitor::VARIOS_NOMES] as $arquivo) {
            $bytes = (string) file_get_contents(self::PASTA . '/' . $arquivo);
            self::assertStringStartsWith('%PDF-', $bytes, $arquivo);
            self::assertStringEndsWith('%%EOF', rtrim($bytes), $arquivo);
            self::assertLessThanOrEqual(256 * 1024, \strlen($bytes), $arquivo);
        }
    }

    #[TestDox('Um lote lê o arquivo uma vez só')]
    public function testLeUmaVez(): void
    {
        $pasta = sys_get_temp_dir() . '/guia-' . bin2hex(random_bytes(6));
        mkdir($pasta);
        file_put_contents($pasta . '/' . GuiaDoEleitor::UM_NOME, 'conteúdo do guia');
        $guia = new GuiaDoEleitor(self::log(), $pasta);
        $pautas = [self::pauta(TipoDaPauta::EleicaoDeCargo)];
        $primeira = $guia->pdf($pautas);
        unlink($pasta . '/' . GuiaDoEleitor::UM_NOME);
        rmdir($pasta);

        self::assertSame('conteúdo do guia', $primeira);
        self::assertSame($primeira, $guia->pdf($pautas), 'a segunda chamada não volta ao disco');
    }

    #[TestDox('Arquivo ausente: sem exceção, sem guia e um aviso só no log')]
    public function testArquivoAusente(): void
    {
        $log = self::log();
        $guia = new GuiaDoEleitor($log, '/pasta/que/nao/existe');
        $pautas = [self::pauta(TipoDaPauta::EleicaoDeCargo)];

        self::assertNull($guia->pdf($pautas));
        self::assertNull($guia->pdf($pautas));
        self::assertCount(1, $log->linhas);
    }

    /** @return AbstractLogger&object{linhas: list<string>} */
    private static function log(): AbstractLogger
    {
        return new class () extends AbstractLogger {
            /** @var list<string> */
            public array $linhas = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->linhas[] = (string) $message;
            }
        };
    }

    private static function pauta(TipoDaPauta $tipo, int $vagas = 1, bool $retirada = false, bool $cancelada = false): PautaNoPainel
    {
        $quando = new \DateTimeImmutable('2026-12-14 10:00');

        return new PautaNoPainel(
            id: 1,
            ordem: 1,
            titulo: 'Conselho fiscal',
            descricao: null,
            estado: EstadoDaPauta::Aguardando,
            assembleiaPublicada: true,
            convocacao: null,
            quorumExigido: null,
            abertaEm: null,
            abertaPorNome: null,
            prazoAte: null,
            encerradaEm: null,
            encerradaPorNome: null,
            motivoEncerramento: null,
            opcoes: [],
            votantes: 0,
            pesoVotante: '0.000000',
            unidadesAptas: 2,
            pesoApto: '2.000000',
            resultado: null,
            vagas: $vagas,
            tipo: $tipo,
            canceladaEm: $cancelada ? $quando : null,
            retiradaEm: $retirada ? $quando : null,
        );
    }
}
