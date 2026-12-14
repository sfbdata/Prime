<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\RetratoDoChamado;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\AcaoSobreOChamado;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\SituacaoDoChamado;
use App\MasterMed\Enum\ViaDoResultado;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** P8a: regras do chamado no espelho (retrato, resposta do orçamento, ações permitidas) e quando um pedido segura o chamado. */
#[CoversClass(MedChamado::class)]
#[CoversClass(AcaoSobreOChamado::class)]
#[CoversClass(SituacaoDoChamado::class)]
final class ChamadoDoMedTest extends TestCase
{
    private \DateTimeImmutable $t0;

    protected function setUp(): void
    {
        $this->t0 = new \DateTimeImmutable('2026-12-10 12:00:00');
    }

    /** @param array<string, mixed> $muda */
    private function chamado(array $muda = [], ?\DateTimeImmutable $instante = null): MedChamado
    {
        $conta = new MedConta(1, $this->t0, $this->t0, $this->t0, $this->t0, nomeDoMedico: 'Dra. Teste');
        $dados = $muda + ['id' => 5, 'conta' => 1, 'tipo' => 'ajuste_personalizado', 'assunto' => 'Trocar a foto', 'abertoEm' => '2026-12-10T12:00:00Z', 'situacao' => 'aguardando_orcamento', 'minutos' => null, 'valorDaHoraCentavos' => null, 'aprovadoEm' => null];

        return MedChamado::doRetrato($conta, RetratoDoChamado::doFato(new FatoDoMed('', 1, 'chamado.aberto', $this->t0, $dados)), $instante ?? $this->t0, $this->t0);
    }

    #[TestDox('retrato mais velho é descartado; igual ou mais novo troca tudo')]
    public function testRetratoMaisVelhoDescartado(): void
    {
        $chamado = $this->chamado();
        $novo = RetratoDoChamado::doFato(new FatoDoMed('', 1, 'chamado.atualizado', $this->t0, ['id' => 5, 'conta' => 1, 'tipo' => 'duvida', 'assunto' => 'Outro', 'abertoEm' => '2026-12-10T12:00:00Z', 'situacao' => 'respondido', 'minutos' => null, 'valorDaHoraCentavos' => null, 'aprovadoEm' => null]));

        self::assertFalse($chamado->aplicarRetrato($novo, $this->t0->modify('-1 second'), $this->t0));
        self::assertSame('Trocar a foto', $chamado->getAssunto());
        self::assertTrue($chamado->aplicarRetrato($novo, $this->t0, $this->t0), 'o mesmo instante aplica');
        self::assertSame([SituacaoDoChamado::Respondido, 'Outro'], [$chamado->getSituacao(), $chamado->getAssunto()]);
    }

    #[TestDox('orçamento respondido: aceito grava a data, não aceito zera, mais velho é descartado; não adianta o instante do retrato')]
    public function testRespostaDoOrcamento(): void
    {
        $chamado = $this->chamado();
        $resposta = $this->t0->modify('+5 minutes');

        self::assertTrue($chamado->aplicarRespostaDoOrcamento(true, $resposta, $resposta, $resposta));
        self::assertEquals($resposta, $chamado->getAprovadoEm());
        self::assertEquals($this->t0, $chamado->getInstanteDoUltimoFato(), 'o retrato completo que vem depois ainda vale');
        self::assertTrue($chamado->aplicarRespostaDoOrcamento(false, $resposta, $resposta, $resposta));
        self::assertNull($chamado->getAprovadoEm());
        self::assertFalse($chamado->aplicarRespostaDoOrcamento(true, $resposta, $this->t0->modify('-1 second'), $resposta), 'fato mais velho que o retrato é descartado');
        self::assertNull($chamado->getAprovadoEm());
    }

    #[TestDox('valor do orçamento: minutos x valor da hora / 60 em centavos, nulo sem orçamento')]
    public function testValorDoOrcamento(): void
    {
        self::assertNull($this->chamado()->valorDoOrcamentoEmCentavos());
        $comOrcamento = $this->chamado(['situacao' => 'orcamento_enviado', 'minutos' => 90, 'valorDaHoraCentavos' => 18000]);
        self::assertTrue($comOrcamento->temOrcamento());
        self::assertEqualsWithDelta(27000.0, $comOrcamento->valorDoOrcamentoEmCentavos(), 0.001);
    }

    #[TestDox('orçar só em ajuste personalizado ainda aberto; concluir em qualquer um que não esteja concluído')]
    public function testAcoesQueCabem(): void
    {
        $ajuste = $this->chamado();
        $duvida = $this->chamado(['tipo' => 'duvida', 'situacao' => 'em_analise']);
        $concluido = $this->chamado(['situacao' => 'concluido']);

        self::assertTrue(AcaoSobreOChamado::Orcar->cabeEm($ajuste));
        self::assertFalse(AcaoSobreOChamado::Orcar->cabeEm($duvida));
        self::assertFalse(AcaoSobreOChamado::Orcar->cabeEm($concluido));
        self::assertTrue(AcaoSobreOChamado::Concluir->cabeEm($duvida));
        self::assertFalse(AcaoSobreOChamado::Concluir->cabeEm($concluido));
        self::assertSame('chamado.orcar', AcaoSobreOChamado::Orcar->tipoDaOrdem());
        self::assertSame('chamado.concluir', AcaoSobreOChamado::Concluir->tipoDaOrdem());
    }

    #[TestDox('pedido segura o chamado: aberto até o prazo; confirmado até chegar fato mais novo; recusado ou vencido solta')]
    public function testPedidoSeguraOChamado(): void
    {
        $chamado = $this->chamado();
        $agora = $this->t0->modify('+1 minute');
        $ordem = new MedOrdem('o1', 'chamado.orcar', 'Master', $this->t0, $this->t0->modify('+24 hours'));

        self::assertTrue($ordem->seguraOChamado($chamado, $agora), 'aberta segura');
        self::assertFalse($ordem->seguraOChamado($chamado, $this->t0->modify('+25 hours')), 'prazo vencido solta');

        $ordem->registrarResposta(true, $this->t0->modify('+2 minutes'), null, ViaDoResultado::Resposta);
        self::assertSame(EstadoDaOrdem::Confirmada, $ordem->getEstado());
        self::assertTrue($ordem->seguraOChamado($chamado, $agora), 'confirmada, o espelho ainda não mudou');

        $chamado->aplicarRetrato(RetratoDoChamado::doFato(new FatoDoMed('', 1, 'chamado.atualizado', $this->t0, ['id' => 5, 'conta' => 1, 'tipo' => 'ajuste_personalizado', 'assunto' => 'Trocar a foto', 'abertoEm' => '2026-12-10T12:00:00Z', 'situacao' => 'orcamento_enviado', 'minutos' => 60, 'valorDaHoraCentavos' => 100, 'aprovadoEm' => null])), $this->t0->modify('+3 minutes'), $agora);
        self::assertFalse($ordem->seguraOChamado($chamado, $agora), 'o fato do Med chegou depois da resposta');

        $recusada = new MedOrdem('o2', 'chamado.concluir', 'Master', $this->t0, $this->t0->modify('+24 hours'));
        $recusada->registrarResposta(false, $agora, 'nao_encontrado', ViaDoResultado::Resposta);
        self::assertFalse($recusada->seguraOChamado($chamado, $agora));
    }
}
