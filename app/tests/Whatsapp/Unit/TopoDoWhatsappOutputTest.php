<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\TopoDoWhatsappOutput;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Enum\DiasDeAtendimento;
use App\Whatsapp\Enum\OrigemDaConexao;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Os selos do topo (desenho 22, linhas 271 e 272): número no formato da tela, conta verificada e expediente. */
#[CoversClass(TopoDoWhatsappOutput::class)]
final class TopoDoWhatsappOutputTest extends TestCase
{
    #[TestDox('número formatado, conta pendente e expediente aberto numa quarta às 10h de Brasília')]
    public function testAbertoEPendente(): void
    {
        $escritorio = new Tenant();
        $configuracao = new ConfiguracaoDoWhatsapp($escritorio);

        $topo = TopoDoWhatsappOutput::de($this->conexao($escritorio, false), $configuracao, new \DateTimeImmutable('2026-12-16 10:00', new \DateTimeZone('America/Sao_Paulo')));

        self::assertSame('+55 61 3000-0000', $topo->numero);
        self::assertFalse($topo->verificada);
        self::assertTrue($topo->abertoAgora);
        self::assertSame(['seg_sex', '09:00', '18:00'], [$topo->dias, $topo->inicio, $topo->fim]);
    }

    #[TestDox('conta verificada e fora do horário num sábado, com os dias e as horas que o escritório gravou')]
    public function testFechadoEVerificada(): void
    {
        $escritorio = new Tenant();
        $configuracao = new ConfiguracaoDoWhatsapp($escritorio);
        $configuracao->definirHorario(DiasDeAtendimento::SegundaASexta, new \DateTimeImmutable('08:30'), new \DateTimeImmutable('17:00'), null);

        $topo = TopoDoWhatsappOutput::de($this->conexao($escritorio, true), $configuracao, new \DateTimeImmutable('2026-12-19 10:00', new \DateTimeZone('America/Sao_Paulo')));

        self::assertTrue($topo->verificada);
        self::assertFalse($topo->abertoAgora);
        self::assertSame(['seg_sex', '08:30', '17:00'], [$topo->dias, $topo->inicio, $topo->fim]);
    }

    private function conexao(Tenant $escritorio, bool $verificada): ConexaoWhatsapp
    {
        $conexao = new ConexaoWhatsapp($escritorio, OrigemDaConexao::Manual, null, null);
        $conexao->concluir('+556130000000', 'PN-1', 'WABA-1', 'cifrado', 1, 'Escritório');
        $conexao->atualizarDaMeta('Escritório', null, null, $verificada);

        return $conexao;
    }
}
