<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\Entity\MedConsumoDoMes;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Entity\MedUsuario;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\PapelDoUsuario;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoSite;
use App\MasterMed\Enum\SituacaoDoUsuario;
use App\MasterMed\Enum\ViaDoResultado;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A regra de ordem do espelho (spec master-med 7.1): fato mais velho que o último aplicado é descartado; igual ou mais
 * novo aplica o retrato inteiro. E a resposta de ordem só muda ordem aberta.
 */
#[CoversClass(MedConta::class)]
#[CoversClass(MedUsuario::class)]
#[CoversClass(MedConsumoDoMes::class)]
#[CoversClass(MedOrdem::class)]
final class RegraDeOrdemDoEspelhoTest extends TestCase
{
    #[TestDox('conta: mais velho descarta, igual e mais novo aplicam tudo e movem o instante')]
    public function testConta(): void
    {
        $t0 = new \DateTimeImmutable('2026-12-08 12:00:00');
        $conta = MedConta::doRetrato($this->retrato('Primeiro'), $t0, $t0);

        self::assertFalse($conta->aplicarRetrato($this->retrato('Velho'), $t0->modify('-1 second'), $t0));
        self::assertSame('Primeiro', $conta->getNomeDoMedico());
        self::assertTrue($conta->aplicarRetrato($this->retrato('Igual'), $t0, $t0));
        self::assertSame('Igual', $conta->getNomeDoMedico());
        self::assertTrue($conta->aplicarRetrato($this->retrato('Novo', null), $t0->modify('+1 minute'), $t0->modify('+2 minutes')));
        self::assertSame(['Novo', null], [$conta->getNomeDoMedico(), $conta->getEspecialidade()]);
        self::assertEquals($t0->modify('+1 minute'), $conta->getInstanteDoUltimoFato());
        self::assertEquals($t0->modify('+2 minutes'), $conta->getAtualizadoEm());
    }

    #[TestDox('usuário e consumo seguem a mesma regra')]
    public function testUsuarioEConsumo(): void
    {
        $t0 = new \DateTimeImmutable('2026-12-08 12:00:00');
        $conta = MedConta::doRetrato($this->retrato('A'), $t0, $t0);
        $usuario = new MedUsuario($conta, 1, 'Ana', PapelDoUsuario::Titular, SituacaoDoUsuario::Ativo, $t0, $t0, $t0);
        $consumo = new MedConsumoDoMes($conta, '2026-11', $t0, $t0, $t0, 1, 1, 1, 1);

        self::assertFalse($usuario->aplicarRetrato('Velha', PapelDoUsuario::Secretaria, SituacaoDoUsuario::Inativo, $t0->modify('-1 second'), $t0));
        self::assertTrue($usuario->aplicarRetrato('Ana', PapelDoUsuario::Titular, SituacaoDoUsuario::Removido, $t0->modify('+1 second'), $t0));
        self::assertSame(SituacaoDoUsuario::Removido, $usuario->getSituacao());
        self::assertFalse($consumo->aplicarRetrato(9, 9, 9, 9, $t0->modify('-1 second'), $t0));
        self::assertTrue($consumo->aplicarRetrato(5, 6, 7, 8, $t0, $t0));
        self::assertSame([5, 6, 7, 8], [$consumo->getAtendimentos(), $consumo->getDocumentos(), $consumo->getArmazenamentoUsado(), $consumo->getUsuarios()]);
    }

    #[TestDox('ordem aberta recebe a resposta; ordem encerrada não muda')]
    public function testOrdem(): void
    {
        $t0 = new \DateTimeImmutable('2026-12-08 12:00:00');
        $ordem = new MedOrdem('0b7c2e9a-1f3d-4c5e-8a6b-9d0e1f2a3b4c', 'site.liberar', 'Master', $t0, $t0->modify('+1 day'));

        self::assertTrue($ordem->registrarResposta(false, $t0, 'crm_pendente', ViaDoResultado::Fato));
        self::assertSame([EstadoDaOrdem::Recusada, 'crm_pendente', ViaDoResultado::Fato], [$ordem->getEstado(), $ordem->getMotivoDaRecusa(), $ordem->getResultadoVia()]);
        self::assertFalse($ordem->registrarResposta(true, $t0, null, ViaDoResultado::Fato));
        self::assertSame(EstadoDaOrdem::Recusada, $ordem->getEstado());
    }

    private function retrato(string $nome, ?string $especialidade = 'Clínica'): RetratoDaConta
    {
        return new RetratoDaConta(
            7,
            $nome,
            $especialidade,
            null,
            'AL',
            null,
            null,
            null,
            SituacaoDoSite::Publicado,
            [],
            SituacaoDaConta::Ativa,
            80,
            new \DateTimeImmutable('2026-12-01'),
            null,
        );
    }
}
