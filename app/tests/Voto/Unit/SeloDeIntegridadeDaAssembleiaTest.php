<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Service\ComprovanteDoVoto;
use App\Voto\Service\SeloDeIntegridadeDaAssembleia;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O selo de integridade do Excluir histórico (spec voto-excluir-historico-0912, §4): SHA-256 de uma fotografia
 * canônica. O mesmo dado dá o mesmo selo; mudar um total ou um código BJV muda o selo; a ordem de chegada das
 * participações não muda. O que vai à trilha não leva código BJV nem unidade.
 */
#[CoversClass(SeloDeIntegridadeDaAssembleia::class)]
final class SeloDeIntegridadeDaAssembleiaTest extends TestCase
{
    private Assembleia $assembleia;
    private OpcaoDaPauta $sim;

    protected function setUp(): void
    {
        $tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($tenant, 5);
        $this->assembleia = new Assembleia($tenant, 'AGO 2026', PesoDoVoto::Unidade, 'Gestora');
        (new \ReflectionProperty(Assembleia::class, 'id'))->setValue($this->assembleia, 9);
        $pauta = new PautaDaAssembleia($this->assembleia, 1, 'Contas');
        (new \ReflectionProperty(PautaDaAssembleia::class, 'id'))->setValue($pauta, 30);
        $this->sim = new OpcaoDaPauta($pauta, 1, 'Sim');
        $nao = new OpcaoDaPauta($pauta, 2, 'Não');
        (new \ReflectionProperty(OpcaoDaPauta::class, 'id'))->setValue($this->sim, 301);
        (new \ReflectionProperty(OpcaoDaPauta::class, 'id'))->setValue($nao, 302);
        $this->totais($this->sim, 2, '2');
        $this->totais($nao, 1, '1');
    }

    #[TestDox('O mesmo dado dá o mesmo selo duas vezes, em qualquer ordem de chegada das participações')]
    public function testReproduzivel(): void
    {
        $participacoes = $this->participacoes();

        $primeiro = $this->servico()->selar($this->assembleia, $participacoes);
        $segundo = $this->servico()->selar($this->assembleia, $participacoes);
        $invertido = $this->servico()->selar($this->assembleia, array_reverse($participacoes));

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $primeiro->selo);
        self::assertSame(hash('sha256', $primeiro->json), $primeiro->selo);
        self::assertSame($primeiro->selo, $segundo->selo);
        self::assertSame($primeiro->selo, $invertido->selo);
    }

    #[TestDox('Mudar um total de opção ou um código BJV (outra participação) muda o selo')]
    public function testMudarDadoMudaOSelo(): void
    {
        $participacoes = $this->participacoes();
        $antes = $this->servico()->selar($this->assembleia, $participacoes)->selo;

        $outraParticipacao = $participacoes;
        $outraParticipacao[0]['registradaEm'] = new \DateTimeImmutable('2026-12-09 10:00:01');
        self::assertNotSame($antes, $this->servico()->selar($this->assembleia, $outraParticipacao)->selo, 'outro código BJV');

        $this->totais($this->sim, 3, '3');
        self::assertNotSame($antes, $this->servico()->selar($this->assembleia, $participacoes)->selo, 'outro total');
    }

    #[TestDox('A trilha leva os totais por pauta, sem código BJV nem unidade')]
    public function testTrilhaSemCodigo(): void
    {
        $selo = $this->servico()->selar($this->assembleia, $this->participacoes());
        $codigo = (new ComprovanteDoVoto('segredo-de-teste'))->codigo(101, 30, new \DateTimeImmutable('2026-12-09 10:00:00'));

        self::assertStringContainsString($codigo, $selo->json, 'o código entra no hash');
        self::assertStringNotContainsString($codigo, json_encode($selo->pautas, \JSON_THROW_ON_ERROR));
        self::assertSame([
            ['id' => 30, 'participacoes' => 3, 'nulos' => ['unidades' => 0, 'peso' => '0.000000'], 'opcoes' => [
                ['id' => 301, 'rotulo' => 'Sim', 'unidades' => 2, 'peso' => '2.000000'],
                ['id' => 302, 'rotulo' => 'Não', 'unidades' => 1, 'peso' => '1.000000'],
            ]],
        ], $selo->pautas);
    }

    /** @return list<array{unidadeId: int, pautaId: int, registradaEm: \DateTimeImmutable}> */
    private function participacoes(): array
    {
        return [
            ['unidadeId' => 101, 'pautaId' => 30, 'registradaEm' => new \DateTimeImmutable('2026-12-09 10:00:00')],
            ['unidadeId' => 102, 'pautaId' => 30, 'registradaEm' => new \DateTimeImmutable('2026-12-09 10:05:00')],
            ['unidadeId' => 103, 'pautaId' => 30, 'registradaEm' => new \DateTimeImmutable('2026-12-09 10:07:00')],
        ];
    }

    private function totais(OpcaoDaPauta $opcao, int $unidades, string $peso): void
    {
        (new \ReflectionProperty(OpcaoDaPauta::class, 'totalUnidades'))->setValue($opcao, $unidades);
        (new \ReflectionProperty(OpcaoDaPauta::class, 'totalPeso'))->setValue($opcao, $peso);
    }

    private function servico(): SeloDeIntegridadeDaAssembleia
    {
        return new SeloDeIntegridadeDaAssembleia(new ComprovanteDoVoto('segredo-de-teste'));
    }
}
