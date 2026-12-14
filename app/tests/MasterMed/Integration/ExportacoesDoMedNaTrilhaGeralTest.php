<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\Master\Repository\PainelMasterRepository;
use App\Master\Service\RotuloDeAuditoria;
use App\MasterMed\Enum\AcaoDeExportacao;
use App\MasterMed\Repository\AuditoriaDasExportacoesDoMedRepository;
use App\Tests\Factory\Auth\UserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * P10: as três exportações do painel do Master Med também aparecem na trilha geral do /master ("Segurança e auditoria"),
 * sem escritório e com rótulo legível. Banco real, DAMA.
 */
#[CoversClass(AuditoriaDasExportacoesDoMedRepository::class)]
#[CoversClass(PainelMasterRepository::class)]
final class ExportacoesDoMedNaTrilhaGeralTest extends KernelTestCase
{
    use Factories;

    #[TestDox('a trilha geral lista as três ações sem escritório, com o autor e o rótulo legível, nunca o código cru')]
    public function testTrilhaGeral(): void
    {
        self::bootKernel();
        $autor = UserFactory::createOne(['fullName' => 'Marina Master'])->_real();
        $agora = new \DateTimeImmutable();
        $registro = self::getContainer()->get(AuditoriaDasExportacoesDoMedRepository::class);
        $registro->registrar(AcaoDeExportacao::Conta, $autor, $agora, idDaConta: 41);
        $registro->registrar(AcaoDeExportacao::Lista, $autor, $agora, linhas: 5);
        $registro->registrar(AcaoDeExportacao::Relatorio, $autor, $agora, linhas: 5);

        $linhas = self::getContainer()->get(PainelMasterRepository::class)->trilhaAdministrativa(50, $agora->modify('-1 hour'));
        $nossas = array_values(array_filter($linhas, static fn (array $l): bool => $l['responsavelId'] === $autor->getId()));

        self::assertCount(3, $nossas);
        self::assertSame([null, null, null], array_column($nossas, 'tenantId'));
        self::assertSame(['Marina Master', 'Marina Master', 'Marina Master'], array_column($nossas, 'responsavel'));
        $rotulos = array_map(static fn (array $l): string => RotuloDeAuditoria::traduzir($l['acao'], $l['entidade'], $l['mudancas'])['acao'], $nossas);
        sort($rotulos);
        self::assertSame(['Dados da conta exportados', 'Lista de contas exportada', 'Relatório de contas gerado'], $rotulos);
    }
}
