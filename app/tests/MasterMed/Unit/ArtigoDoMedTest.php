<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\RetratoDoArtigo;
use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\AcaoSobreOArtigo;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\MotivoDoBloqueioDoArtigo;
use App\MasterMed\Enum\ResultadoDaConferenciaDoArtigo;
use App\MasterMed\Enum\SituacaoDoArtigo;
use App\MasterMed\Enum\ViaDoResultado;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** P9a: regras do artigo no espelho (retrato, ações permitidas, análise) e quando um pedido segura o artigo. */
#[CoversClass(MedArtigo::class)]
#[CoversClass(AcaoSobreOArtigo::class)]
#[CoversClass(SituacaoDoArtigo::class)]
#[CoversClass(ResultadoDaConferenciaDoArtigo::class)]
#[CoversClass(MotivoDoBloqueioDoArtigo::class)]
final class ArtigoDoMedTest extends TestCase
{
    private \DateTimeImmutable $t0;

    protected function setUp(): void
    {
        $this->t0 = new \DateTimeImmutable('2026-12-10 12:00:00');
    }

    /**
     * @param array<string, mixed> $muda
     *
     * @return array<string, mixed>
     */
    private function dados(array $muda = []): array
    {
        return $muda + ['id' => 5, 'conta' => 1, 'titulo' => 'O que levar à primeira consulta', 'autor' => 'Dra. Autora', 'data' => '2026-12-06', 'resultadoDaConferencia' => 'aprovado', 'motivo' => null, 'situacao' => 'publicado'];
    }

    private function retrato(array $muda = []): RetratoDoArtigo
    {
        return RetratoDoArtigo::doFato(new FatoDoMed('', 1, 'artigo.atualizado', $this->t0, $this->dados($muda)));
    }

    /** @param array<string, mixed> $muda */
    private function artigo(array $muda = [], ?\DateTimeImmutable $instante = null): MedArtigo
    {
        $conta = new MedConta(1, $this->t0, $this->t0, $this->t0, $this->t0, nomeDoMedico: 'Dra. Teste');

        return MedArtigo::doRetrato($conta, $this->retrato($muda), $instante ?? $this->t0, $this->t0);
    }

    #[TestDox('retrato mais velho é descartado e não desfaz o estado mais novo; igual ou mais novo troca tudo')]
    public function testRetratoMaisVelhoDescartado(): void
    {
        $artigo = $this->artigo(['situacao' => 'bloqueado', 'motivo' => 'superlativo'], $this->t0->modify('+1 hour'));
        $atrasado = $this->retrato(['situacao' => 'publicado', 'titulo' => 'Título velho']);

        self::assertFalse($artigo->aplicarRetrato($atrasado, $this->t0, $this->t0), 'o retrato atrasado não vale');
        self::assertSame([SituacaoDoArtigo::Bloqueado, 'superlativo', 'O que levar à primeira consulta'], [$artigo->getSituacao(), $artigo->getMotivo(), $artigo->getTitulo()]);

        self::assertTrue($artigo->aplicarRetrato($atrasado, $this->t0->modify('+1 hour'), $this->t0), 'o mesmo instante aplica');
        self::assertSame([SituacaoDoArtigo::Publicado, null, 'Título velho'], [$artigo->getSituacao(), $artigo->getMotivo(), $artigo->getTitulo()]);
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function regrasDaSituacao(): iterable
    {
        yield 'publicado' => ['publicado', false, true];
        yield 'bloqueado' => ['bloqueado', true, false];
        yield 'em conferência' => ['em_conferencia', true, true];
        yield 'rascunho' => ['rascunho', false, false];
    }

    #[DataProvider('regrasDaSituacao')]
    #[TestDox('as ações que cabem em cada situação: publicado só bloqueia, bloqueado só libera, em conferência as duas, rascunho nenhuma')]
    public function testAcoesQueCabem(string $situacao, bool $liberar, bool $bloquear): void
    {
        $artigo = $this->artigo(['situacao' => $situacao]);

        self::assertSame($liberar, AcaoSobreOArtigo::Liberar->cabeEm($artigo));
        self::assertSame($bloquear, AcaoSobreOArtigo::Bloquear->cabeEm($artigo));
        self::assertSame($situacao !== 'rascunho', $artigo->getSituacao()->apareceNaTela());
    }

    #[TestDox('o tipo da ordem de cada ação e a volta do tipo para a ação; tipo de outra família não é ação de artigo')]
    public function testTipoDaOrdem(): void
    {
        self::assertSame('artigo.liberar', AcaoSobreOArtigo::Liberar->tipoDaOrdem());
        self::assertSame('artigo.bloquear', AcaoSobreOArtigo::Bloquear->tipoDaOrdem());
        self::assertSame(AcaoSobreOArtigo::Bloquear, AcaoSobreOArtigo::doTipoDaOrdem('artigo.bloquear'));
        self::assertNull(AcaoSobreOArtigo::doTipoDaOrdem('chamado.concluir'));
        self::assertNull(AcaoSobreOArtigo::doTipoDaOrdem('artigo.outra'));
    }

    #[TestDox('resultado da conferência: os três códigos do Med são conhecidos; código desconhecido ou ausente devolve nulo, nunca o código cru')]
    public function testResultadoDaConferencia(): void
    {
        self::assertSame(ResultadoDaConferenciaDoArtigo::Aprovado, $this->artigo(['resultadoDaConferencia' => 'aprovado'])->resultado());
        self::assertSame(ResultadoDaConferenciaDoArtigo::ARevisar, $this->artigo(['resultadoDaConferencia' => 'a_revisar'])->resultado());
        self::assertSame(ResultadoDaConferenciaDoArtigo::Reprovado, $this->artigo(['resultadoDaConferencia' => 'reprovado'])->resultado());
        self::assertNull($this->artigo(['resultadoDaConferencia' => 'codigo_novo'])->resultado());
        self::assertSame('codigo_novo', $this->artigo(['resultadoDaConferencia' => 'codigo_novo'])->getResultadoDaConferencia(), 'o espelho guarda como veio');
        self::assertNull($this->artigo(['resultadoDaConferencia' => null])->resultado());
        self::assertFalse(ResultadoDaConferenciaDoArtigo::Aprovado->pedeAvisoAoLiberar());
        self::assertTrue(ResultadoDaConferenciaDoArtigo::ARevisar->pedeAvisoAoLiberar());
        self::assertTrue(ResultadoDaConferenciaDoArtigo::Reprovado->pedeAvisoAoLiberar());
    }

    #[TestDox('os motivos do bloqueio: os quatro da conferência do Med mais imagem que identifica paciente e outro motivo')]
    public function testMotivosDoBloqueio(): void
    {
        self::assertSame(
            ['promessa_de_resultado', 'superlativo', 'sensacionalismo', 'autopromocao_comercial', 'imagem_que_identifica_paciente', 'outro_motivo'],
            array_map(static fn (MotivoDoBloqueioDoArtigo $m): string => $m->value, MotivoDoBloqueioDoArtigo::cases()),
        );
    }

    #[TestDox('pedido segura o artigo: aberto até o prazo; confirmado até chegar fato mais novo; recusado ou vencido solta')]
    public function testPedidoSeguraOArtigo(): void
    {
        $artigo = $this->artigo();
        $agora = $this->t0->modify('+1 minute');
        $ordem = new MedOrdem('o1', 'artigo.bloquear', 'Master', $this->t0, $this->t0->modify('+24 hours'));

        self::assertTrue($ordem->seguraOArtigo($artigo, $agora), 'aberta segura');
        self::assertFalse($ordem->seguraOArtigo($artigo, $this->t0->modify('+25 hours')), 'prazo vencido solta');

        $ordem->registrarResposta(true, $this->t0->modify('+2 minutes'), null, ViaDoResultado::Resposta);
        self::assertSame(EstadoDaOrdem::Confirmada, $ordem->getEstado());
        self::assertTrue($ordem->seguraOArtigo($artigo, $agora), 'confirmada, o espelho ainda não mudou');

        $artigo->aplicarRetrato($this->retrato(['situacao' => 'bloqueado', 'motivo' => 'superlativo']), $this->t0->modify('+3 minutes'), $agora);
        self::assertFalse($ordem->seguraOArtigo($artigo, $agora), 'o fato do Med chegou depois da resposta');

        $recusada = new MedOrdem('o2', 'artigo.liberar', 'Master', $this->t0, $this->t0->modify('+24 hours'));
        $recusada->registrarResposta(false, $agora, 'nao_encontrado', ViaDoResultado::Resposta);
        self::assertFalse($recusada->seguraOArtigo($artigo, $agora));
    }

    #[TestDox('resposta atrasada de uma ordem antiga: só muda aquela ordem, o artigo e a ordem que o liga (a última) ficam como estão')]
    public function testRespostaAtrasadaDeOrdemAntigaNaoMudaNada(): void
    {
        $artigo = $this->artigo();
        $antiga = new MedOrdem('o1', 'artigo.bloquear', 'Master', $this->t0, $this->t0->modify('+24 hours'));
        $nova = new MedOrdem('o2', 'artigo.bloquear', 'Master', $this->t0->modify('+25 hours'), $this->t0->modify('+49 hours'));
        $artigo->ligarAOrdem($antiga);
        $antiga->expirar();
        $artigo->ligarAOrdem($nova);
        $antes = [$artigo->getSituacao(), $artigo->getMotivo(), $artigo->getInstanteDoUltimoFato()->format('c'), $artigo->getUltimaOrdem()];

        $antiga->registrarResposta(true, $this->t0->modify('+26 hours'), null, ViaDoResultado::Fato);

        self::assertSame($antes, [$artigo->getSituacao(), $artigo->getMotivo(), $artigo->getInstanteDoUltimoFato()->format('c'), $artigo->getUltimaOrdem()]);
        self::assertSame($nova, $artigo->getUltimaOrdem());
        self::assertTrue($nova->seguraOArtigo($artigo, $this->t0->modify('+27 hours')), 'a ordem nova continua segurando');
    }
}
