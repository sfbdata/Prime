<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\Entity\Auth\User;
use App\MasterMed\DTO\CadastroDePatrocinioInput;
use App\MasterMed\Enum\RecompensaDoMed;
use App\MasterMed\Exception\CadastroDePatrocinioRecusado;
use App\MasterMed\Service\LeitorDosDadosDoPatrocinio;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** P8b: o que o Master digita em "Novo patrocínio" vira dados limpos ou recusa com código. */
#[CoversClass(LeitorDosDadosDoPatrocinio::class)]
#[CoversClass(RecompensaDoMed::class)]
final class LeitorDosDadosDoPatrocinioTest extends TestCase
{
    private const HOJE = '2026-12-14';

    private function input(string $patrocinador = 'Lab Vida', string $segmento = 'Laboratório', string $peca = 'Banner da home', string $valor = '1.500,00', string $inicio = '2026-12-14', string $fim = '', string $ufs = ''): CadastroDePatrocinioInput
    {
        return new CadastroDePatrocinioInput($patrocinador, $segmento, $peca, $valor, $inicio, $fim, $ufs, new User());
    }

    #[TestDox('cadastro válido: normaliza texto, valor em centavos, fim opcional e UFs em maiúscula')]
    public function testValido(): void
    {
        $d = (new LeitorDosDadosDoPatrocinio())->ler($this->input(' Lab Vida ', 'Hospital', ' Banner ', 'R$ 1.500,50', '2026-12-14', '2026-12-14', 'df, go;sp'), new \DateTimeImmutable(self::HOJE));

        self::assertSame(['Lab Vida', 'Hospital', 'Banner', 150050], [$d['patrocinador'], $d['segmento'], $d['peca'], $d['valorMensalCentavos']]);
        self::assertSame('2026-12-14', $d['fim']?->format('Y-m-d'));
        self::assertSame(['DF', 'GO', 'SP'], $d['ufs']);
    }

    #[TestDox('sem fim e sem UFs: fim nulo e UFs nulo (todas as contas)')]
    public function testOpcionaisVazios(): void
    {
        $d = (new LeitorDosDadosDoPatrocinio())->ler($this->input(), new \DateTimeImmutable(self::HOJE));

        self::assertNull($d['fim']);
        self::assertNull($d['ufs']);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function ruins(): iterable
    {
        yield 'patrocinador vazio' => [['patrocinador' => '  '], CadastroDePatrocinioRecusado::PATROCINADOR_INVALIDO];
        yield 'patrocinador com 81' => [['patrocinador' => str_repeat('a', 81)], CadastroDePatrocinioRecusado::PATROCINADOR_INVALIDO];
        yield 'patrocinador com controle' => [['patrocinador' => "Lab\x00X"], CadastroDePatrocinioRecusado::PATROCINADOR_INVALIDO];
        yield 'segmento fora da lista' => [['segmento' => 'Banco'], CadastroDePatrocinioRecusado::SEGMENTO_INVALIDO];
        yield 'peça vazia' => [['peca' => ''], CadastroDePatrocinioRecusado::PECA_INVALIDA];
        yield 'peça com 161' => [['peca' => str_repeat('a', 161)], CadastroDePatrocinioRecusado::PECA_INVALIDA];
        yield 'valor zero' => [['valor' => '0'], CadastroDePatrocinioRecusado::VALOR_INVALIDO];
        yield 'valor vazio' => [['valor' => ''], CadastroDePatrocinioRecusado::VALOR_INVALIDO];
        yield 'valor acima do teto' => [['valor' => '1.000.000,01'], CadastroDePatrocinioRecusado::VALOR_INVALIDO];
        yield 'início inválido' => [['inicio' => '14/12/2026'], CadastroDePatrocinioRecusado::INICIO_INVALIDO];
        yield 'fim inválido' => [['fim' => 'amanhã'], CadastroDePatrocinioRecusado::FIM_INVALIDO];
        yield 'fim antes do início' => [['inicio' => '2026-12-20', 'fim' => '2026-12-19'], CadastroDePatrocinioRecusado::FIM_ANTES_DO_INICIO];
        yield 'fim no passado' => [['inicio' => '2026-11-01', 'fim' => '2026-12-13'], CadastroDePatrocinioRecusado::FIM_NO_PASSADO];
        yield 'UF inexistente' => [['ufs' => 'DF, XX'], CadastroDePatrocinioRecusado::UFS_INVALIDAS];
        yield 'UF repetida' => [['ufs' => 'DF, df'], CadastroDePatrocinioRecusado::UFS_INVALIDAS];
    }

    /** @param array<string, string> $campos */
    #[DataProvider('ruins')]
    #[TestDox('campo fora do que se aceita: recusa com o código do campo')]
    public function testRecusas(array $campos, string $codigo): void
    {
        try {
            (new LeitorDosDadosDoPatrocinio())->ler($this->input(...$campos), new \DateTimeImmutable(self::HOJE));
        } catch (CadastroDePatrocinioRecusado $recusa) {
            self::assertSame($codigo, $recusa->codigo);

            return;
        }
        self::fail('esperava recusa ' . $codigo);
    }

    #[TestDox('valor no teto exato (R$ 1.000.000,00) passa')]
    public function testTetoExato(): void
    {
        $d = (new LeitorDosDadosDoPatrocinio())->ler($this->input(valor: '1.000.000,00'), new \DateTimeImmutable(self::HOJE));

        self::assertSame(100_000_000, $d['valorMensalCentavos']);
    }

    #[TestDox('recompensa por posição: 1, 3 e 5; as outras posições não dão prêmio')]
    public function testRecompensaPorPosicao(): void
    {
        self::assertSame(RecompensaDoMed::DestaqueNaVitrine, RecompensaDoMed::daPosicao(1));
        self::assertSame(RecompensaDoMed::FilaPrioritaria, RecompensaDoMed::daPosicao(3));
        self::assertSame(RecompensaDoMed::IdentidadeVisualRevisada, RecompensaDoMed::daPosicao(5));
        foreach ([0, 2, 4, 6] as $n) {
            self::assertNull(RecompensaDoMed::daPosicao($n));
        }
    }
}
