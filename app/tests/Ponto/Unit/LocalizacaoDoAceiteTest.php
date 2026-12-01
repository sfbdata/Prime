<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Ponto\DTO\LocalizacaoDoAceite;
use App\Ponto\Exception\AssinaturaDaFolhaRecusadaException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A localização da assinatura da folha com selfie (spec ponto-folha-code128-e-selfie, M16.1, §4): os limites da
 * Assinatura de documentos e o horário da leitura entre 30 min antes e 2 min depois do recebimento.
 */
#[CoversClass(LocalizacaoDoAceite::class)]
#[Group('ponto')]
final class LocalizacaoDoAceiteTest extends TestCase
{
    private const FUSO = 'America/Sao_Paulo';

    #[TestDox('Números em texto com 8, 8 e 2 casas; o horário vai ao fuso do servidor, cortado no segundo; o texto tem 5 casas')]
    public function testAceita(): void
    {
        $local = LocalizacaoDoAceite::doEnvio('{"latitude":-23.5505199,"longitude":-46.6333094,"precisao":12.5,"em":"2026-11-02T21:29:40.765Z"}', $this->recebidoEm());

        self::assertSame(['-23.55051990', '-46.63330940', '12.50'], [$local->latitude, $local->longitude, $local->precisao]);
        self::assertSame('2026-11-02T18:29:40-03:00', $local->lidaEm->format(\DATE_ATOM));
        self::assertSame('-23.55052, -46.63331', $local->texto());
    }

    #[TestDox('Latitude e longitude zero sem sinal ("-0.00000000" vira "0.00000000", como o banco devolve)')]
    public function testZeroSemSinal(): void
    {
        $local = LocalizacaoDoAceite::doEnvio('{"latitude":-0.0,"longitude":-0.000000001,"precisao":0,"em":"2026-11-02T18:30:00-03:00"}', $this->recebidoEm());

        self::assertSame(['0.00000000', '0.00000000', '0.00'], [$local->latitude, $local->longitude, $local->precisao]);
    }

    #[TestDox('Limites do horário: 2 min no futuro e 30 min no passado ainda valem')]
    public function testLimitesDoHorario(): void
    {
        $futuro = LocalizacaoDoAceite::doEnvio($this->json('2026-11-02T18:32:00-03:00'), $this->recebidoEm());
        $passado = LocalizacaoDoAceite::doEnvio($this->json('2026-11-02T18:00:00-03:00'), $this->recebidoEm());

        self::assertSame(['18:32:00', '18:00:00'], [$futuro->lidaEm->format('H:i:s'), $passado->lidaEm->format('H:i:s')]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function recusadas(): iterable
    {
        $invalida = AssinaturaDaFolhaRecusadaException::LOCALIZACAO_INVALIDA;
        $velha = AssinaturaDaFolhaRecusadaException::LOCALIZACAO_DESATUALIZADA;

        yield 'não é JSON' => ['xyz', $invalida];
        yield 'texto vazio' => ['', $invalida];
        yield 'latitude acima de 90' => ['{"latitude":90.1,"longitude":0,"precisao":5,"em":"2026-11-02T18:30:00-03:00"}', $invalida];
        yield 'longitude abaixo de -180' => ['{"latitude":0,"longitude":-180.1,"precisao":5,"em":"2026-11-02T18:30:00-03:00"}', $invalida];
        yield 'precisão negativa' => ['{"latitude":0,"longitude":0,"precisao":-1,"em":"2026-11-02T18:30:00-03:00"}', $invalida];
        yield 'latitude em texto' => ['{"latitude":"0","longitude":0,"precisao":5,"em":"2026-11-02T18:30:00-03:00"}', $invalida];
        yield 'sem horário' => ['{"latitude":0,"longitude":0,"precisao":5}', $invalida];
        yield 'horário sem fuso' => ['{"latitude":0,"longitude":0,"precisao":5,"em":"2026-11-02T18:30:00"}', $invalida];
        yield 'horário em número' => ['{"latitude":0,"longitude":0,"precisao":5,"em":1793655000000}', $invalida];
        yield 'horário 2 min e 1 s no futuro' => ['{"latitude":0,"longitude":0,"precisao":5,"em":"2026-11-02T18:32:01-03:00"}', $velha];
        yield 'horário 30 min e 1 s antes' => ['{"latitude":0,"longitude":0,"precisao":5,"em":"2026-11-02T17:59:59-03:00"}', $velha];
        yield 'horário de outro dia' => ['{"latitude":0,"longitude":0,"precisao":5,"em":"2026-11-01T18:30:00-03:00"}', $velha];
    }

    #[DataProvider('recusadas')]
    #[TestDox('Recusada: $_dataName')]
    public function testRecusa(string $json, string $motivo): void
    {
        try {
            LocalizacaoDoAceite::doEnvio($json, $this->recebidoEm());
            self::fail('deveria recusar');
        } catch (AssinaturaDaFolhaRecusadaException $recusa) {
            self::assertSame($motivo, $recusa->motivo);
        }
    }

    private function json(string $em): string
    {
        return '{"latitude":-23.55,"longitude":-46.63,"precisao":10,"em":"' . $em . '"}';
    }

    private function recebidoEm(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-02 18:30:00', new \DateTimeZone(self::FUSO));
    }
}
