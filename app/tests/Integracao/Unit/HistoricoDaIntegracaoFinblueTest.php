<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Unit;

use App\Integracao\Service\HistoricoDaIntegracaoFinblue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Histórico da integração montado a partir das linhas da auditoria (spec 4: até 8 linhas, frases em português). */
#[CoversClass(HistoricoDaIntegracaoFinblue::class)]
final class HistoricoDaIntegracaoFinblueTest extends TestCase
{
    private HistoricoDaIntegracaoFinblue $historico;

    protected function setUp(): void
    {
        $tradutor = $this->createStub(TranslatorInterface::class);
        $tradutor->method('trans')->willReturnCallback(static function (string $chave, array $params = []): string {
            $curta = substr($chave, strrpos($chave, '.') + 1);

            return isset($params['quem']) ? $curta . '(' . $params['quem'] . ')' : $curta;
        });
        $this->historico = new HistoricoDaIntegracaoFinblue($tradutor);
    }

    #[TestDox('cada linha vira data e frase, da mais nova para a mais antiga; sem pessoa, quem agiu foi o FinBlue')]
    public function testFrasesEQuem(): void
    {
        $linhas = [
            $this->linha('vinculado', '2026-12-02T10:05:00-03:00', null, alteracao: true),
            $this->linha('codigo_gerado', '2026-12-02T10:00:00-03:00', 'Ana'),
        ];

        $h = $this->historico->montar($linhas, new \DateTimeImmutable('2026-12-02 11:00:00'));

        self::assertSame([
            ['em' => '02/12/2026, 10:05', 'texto' => 'vinculado(finblue)'],
            ['em' => '02/12/2026, 10:00', 'texto' => 'codigo_gerado(Ana)'],
        ], $h);
    }

    #[TestDox('código que venceu sem uso ganha a linha "expirou" na hora do vencimento, sem pessoa')]
    public function testCodigoExpirou(): void
    {
        $linhas = [
            $this->linha('codigo_gerado', '2026-12-02T10:30:00-03:00', 'Ana', alteracao: true),
            $this->linha('codigo_gerado', '2026-12-02T10:00:00-03:00', 'Ana'),
        ];

        $h = $this->historico->montar($linhas, new \DateTimeImmutable('2026-12-02T10:45:00-03:00'));

        self::assertSame(['expirou', 'codigo_gerado(Ana)', 'expirou', 'codigo_gerado(Ana)'], array_map(
            static fn (array $l): string => str_replace('codigo_expirou', 'expirou', $l['texto']),
            $h,
        ));
        self::assertSame('02/12/2026, 10:40', $h[0]['em']);
        self::assertSame('02/12/2026, 10:10', $h[2]['em']);
    }

    #[TestDox('linha sem evento (só consulta, por exemplo) fica fora; no máximo 8 linhas')]
    public function testSemEventoEMaximo(): void
    {
        $linhas = [['changes' => '{"diff":{"changes":{"organizacaoNome":{"from":"A","to":"B"}}}}', 'created_at' => '2026-12-02 10:00:00', 'actor' => null]];
        for ($i = 0; $i < 12; ++$i) {
            $linhas[] = $this->linha('sincronizacao_pedida', sprintf('2026-12-02T09:%02d:00-03:00', 50 - $i), 'Ana', alteracao: true);
        }

        $h = $this->historico->montar($linhas, new \DateTimeImmutable('2026-12-02 11:00:00'));

        self::assertCount(8, $h);
        self::assertSame('02/12/2026, 09:50', $h[0]['em']);
    }

    /** @return array{changes: string, created_at: string, actor: ?string} */
    private function linha(string $evento, string $em, ?string $quem, bool $alteracao = false): array
    {
        $diff = $alteracao
            ? ['changes' => ['ultimoEvento' => ['from' => null, 'to' => $evento], 'ultimoEventoEm' => ['from' => null, 'to' => $em]]]
            : ['after' => ['ultimoEvento' => $evento, 'ultimoEventoEm' => $em]];

        return ['changes' => json_encode(['diff' => $diff], JSON_THROW_ON_ERROR), 'created_at' => '2026-12-02 00:00:00', 'actor' => $quem];
    }
}
