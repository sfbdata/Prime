<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\MasterMed\DTO\AplicacaoDoFato;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedIndicacao;
use App\MasterMed\Enum\SituacaoDaIndicacao;
use App\MasterMed\Enum\SituacaoDoChamado;
use App\MasterMed\Repository\MedChamadoRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedIndicacaoRepository;
use App\MasterMed\Service\AplicadorDoFatoDeChamado;
use App\MasterMed\Service\AplicadorDoFatoDeIndicacao;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * P8a: os fatos chamado.aberto, chamado.atualizado, orcamento.respondido, indicacao.criada e indicacao.atualizada
 * entram no espelho: novo cria, existente troca, mais velho é descartado, mesmo instante aplica, conta desconhecida ou
 * divergente não aplica. Os aplicadores só persistem (o flush é do UseCase), então o teste faz o flush.
 */
#[CoversClass(AplicadorDoFatoDeChamado::class)]
#[CoversClass(AplicadorDoFatoDeIndicacao::class)]
final class FatosDeChamadoEIndicacaoNoEspelhoTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private \DateTimeImmutable $t0;
    private int $idDaConta;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = self::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->t0 = new \DateTimeImmutable('2026-12-10 12:00:00');
        $this->idDaConta = random_int(100_000, 2_000_000_000);
        $this->em->persist(new MedConta($this->idDaConta, $this->t0, $this->t0, $this->t0, $this->t0, nomeDoMedico: 'Dra. Espelho'));
        $this->em->flush();
    }

    private function chamados(): AplicadorDoFatoDeChamado
    {
        $c = self::getContainer();

        return new AplicadorDoFatoDeChamado($c->get(MedContaRepository::class), $c->get(MedChamadoRepository::class), $this->em);
    }

    private function indicacoes(): AplicadorDoFatoDeIndicacao
    {
        $c = self::getContainer();

        return new AplicadorDoFatoDeIndicacao($c->get(MedContaRepository::class), $c->get(MedIndicacaoRepository::class), $this->em);
    }

    /**
     * @param array<string, mixed> $muda
     *
     * @return array<string, mixed>
     */
    private function dadosDoChamado(array $muda = [], ?int $conta = null): array
    {
        return $muda + ['id' => 41, 'conta' => $conta ?? $this->idDaConta, 'tipo' => 'ajuste_personalizado', 'assunto' => 'Trocar a foto', 'abertoEm' => '2026-12-10T12:00:00Z', 'situacao' => 'aguardando_orcamento', 'minutos' => null, 'valorDaHoraCentavos' => null, 'aprovadoEm' => null];
    }

    private function aplicarChamado(string $tipo, array $dados, \DateTimeImmutable $instante): AplicacaoDoFato
    {
        $r = $this->chamados()->aplicar(new FatoDoMed('m', 1, $tipo, $instante, $dados), $instante, $instante);
        $this->em->flush();
        $this->em->clear();

        return $r;
    }

    private function chamado(): MedChamado
    {
        $chamado = self::getContainer()->get(MedChamadoRepository::class)->porIdNoMed(41);
        self::assertNotNull($chamado);

        return $chamado;
    }

    #[TestDox('chamado.aberto cria; chamado.atualizado troca o retrato; mais velho é descartado; o mesmo instante aplica')]
    public function testChamadoNovoTrocaEDescarta(): void
    {
        self::assertNull($this->aplicarChamado('chamado.aberto', $this->dadosDoChamado(), $this->t0)->motivo);
        self::assertSame([SituacaoDoChamado::AguardandoOrcamento, 'Trocar a foto'], [$this->chamado()->getSituacao(), $this->chamado()->getAssunto()]);

        $depois = $this->t0->modify('+1 hour');
        $enviado = $this->dadosDoChamado(['situacao' => 'orcamento_enviado', 'minutos' => 90, 'valorDaHoraCentavos' => 18000]);
        self::assertNull($this->aplicarChamado('chamado.atualizado', $enviado, $depois)->motivo);
        self::assertSame([SituacaoDoChamado::OrcamentoEnviado, 90, 18000], [$this->chamado()->getSituacao(), $this->chamado()->getMinutos(), $this->chamado()->getValorDaHoraCentavos()]);

        self::assertSame(AplicacaoDoFato::MAIS_VELHO, $this->aplicarChamado('chamado.atualizado', $this->dadosDoChamado(['situacao' => 'concluido']), $this->t0)->motivo);
        self::assertSame(SituacaoDoChamado::OrcamentoEnviado, $this->chamado()->getSituacao());

        self::assertNull($this->aplicarChamado('chamado.atualizado', $this->dadosDoChamado(['situacao' => 'concluido']), $depois)->motivo, 'mesmo instante aplica');
        self::assertSame(SituacaoDoChamado::Concluido, $this->chamado()->getSituacao());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM med_chamado WHERE id_no_med = 41'));
    }

    #[TestDox('chamado de conta que não está no espelho: conta_desconhecida; de outra conta: conta_divergente e nada muda')]
    public function testChamadoContaDesconhecidaEDivergente(): void
    {
        self::assertSame(AplicacaoDoFato::CONTA_DESCONHECIDA, $this->aplicarChamado('chamado.aberto', $this->dadosDoChamado([], 1_999_999_998), $this->t0)->motivo);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM med_chamado'));

        $this->aplicarChamado('chamado.aberto', $this->dadosDoChamado(), $this->t0);
        $outra = random_int(100_000, 2_000_000_000);
        $this->em->persist(new MedConta($outra, $this->t0, $this->t0, $this->t0, $this->t0, nomeDoMedico: 'Dr. Outro'));
        $this->em->flush();
        $this->em->clear();

        $r = $this->aplicarChamado('chamado.atualizado', $this->dadosDoChamado(['situacao' => 'concluido'], $outra), $this->t0->modify('+1 hour'));
        self::assertSame(AplicacaoDoFato::CONTA_DIVERGENTE, $r->motivo);
        self::assertSame([$this->idDaConta, SituacaoDoChamado::AguardandoOrcamento], [$this->chamado()->getConta()->getIdNoMed(), $this->chamado()->getSituacao()]);
    }

    #[TestDox('orcamento.respondido: aceito grava a aprovação, não aceito zera, chamado desconhecido não aplica; chega antes ou depois do chamado.atualizado e o resultado é o mesmo')]
    public function testOrcamentoRespondidoEmQualquerOrdem(): void
    {
        $this->aplicarChamado('chamado.aberto', $this->dadosDoChamado(['situacao' => 'orcamento_enviado', 'minutos' => 60, 'valorDaHoraCentavos' => 10000]), $this->t0);
        $resposta = ['chamado' => 41, 'aceito' => true, 'respondidoEm' => '2026-12-10T13:30:00Z'];
        $quando = $this->t0->modify('+90 minutes');

        // Cenário 1: o orçamento chega ANTES do retrato completo.
        self::assertNull($this->aplicarChamado('orcamento.respondido', $resposta, $quando)->motivo);
        self::assertSame('2026-12-10T13:30:00Z', MedChamado::noFormatoDoContrato($this->chamado()->getAprovadoEm()));
        $completo = $this->dadosDoChamado(['situacao' => 'concluido', 'minutos' => 60, 'valorDaHoraCentavos' => 10000, 'aprovadoEm' => '2026-12-10T13:30:00Z']);
        self::assertNull($this->aplicarChamado('chamado.atualizado', $completo, $quando)->motivo, 'o retrato do mesmo instante ainda aplica');
        self::assertSame([SituacaoDoChamado::Concluido, '2026-12-10T13:30:00Z'], [$this->chamado()->getSituacao(), MedChamado::noFormatoDoContrato($this->chamado()->getAprovadoEm())]);

        // Cenário 2: o orçamento chega DEPOIS (o retrato mais novo já está lá): mais velho é descartado.
        $velho = ['chamado' => 41, 'aceito' => false, 'respondidoEm' => '2026-12-10T12:10:00Z'];
        self::assertSame(AplicacaoDoFato::MAIS_VELHO, $this->aplicarChamado('orcamento.respondido', $velho, $this->t0->modify('+10 minutes'))->motivo);
        self::assertNotNull($this->chamado()->getAprovadoEm());

        // Não aceito, mais novo: zera.
        self::assertNull($this->aplicarChamado('orcamento.respondido', ['chamado' => 41, 'aceito' => false, 'respondidoEm' => '2026-12-10T14:00:00Z'], $this->t0->modify('+2 hours'))->motivo);
        self::assertNull($this->chamado()->getAprovadoEm());

        self::assertSame(AplicacaoDoFato::CHAMADO_DESCONHECIDO, $this->aplicarChamado('orcamento.respondido', ['chamado' => 777, 'aceito' => true, 'respondidoEm' => '2026-12-10T14:00:00Z'], $this->t0)->motivo);
    }

    #[TestDox('retrato anterior à resposta do orçamento que chega atrasado é descartado e não apaga a aprovação; o retrato final aplica')]
    public function testRetratoAtrasadoNaoApagaAAprovacao(): void
    {
        $orcado = $this->dadosDoChamado(['situacao' => 'orcamento_enviado', 'minutos' => 60, 'valorDaHoraCentavos' => 10000]);
        $this->aplicarChamado('chamado.aberto', $this->dadosDoChamado(), $this->t0);
        $daResposta = $this->t0->modify('+90 minutes');
        $this->aplicarChamado('orcamento.respondido', ['chamado' => 41, 'aceito' => true, 'respondidoEm' => '2026-12-10T13:30:00Z'], $daResposta);

        self::assertSame(AplicacaoDoFato::MAIS_VELHO, $this->aplicarChamado('chamado.atualizado', $orcado, $this->t0->modify('+30 minutes'))->motivo);
        self::assertSame('2026-12-10T13:30:00Z', MedChamado::noFormatoDoContrato($this->chamado()->getAprovadoEm()));

        self::assertNull($this->aplicarChamado('chamado.atualizado', ['aprovadoEm' => '2026-12-10T13:30:00Z'] + $orcado, $daResposta)->motivo);
        self::assertSame([60, '2026-12-10T13:30:00Z'], [$this->chamado()->getMinutos(), MedChamado::noFormatoDoContrato($this->chamado()->getAprovadoEm())]);
    }

    #[TestDox('indicação: criada cria, atualizada troca a situação, mais velha é descartada, conta desconhecida ou divergente não aplica')]
    public function testIndicacao(): void
    {
        $dados = ['id' => 61, 'conta' => $this->idDaConta, 'nomeDoIndicado' => 'Fulano de Tal', 'data' => '2026-12-01', 'situacao' => 'convite_enviado'];
        $aplicar = function (string $tipo, array $d, \DateTimeImmutable $t): AplicacaoDoFato {
            $r = $this->indicacoes()->aplicar(new FatoDoMed('m', 1, $tipo, $t, $d), $t, $t);
            $this->em->flush();
            $this->em->clear();

            return $r;
        };
        $lida = function (): MedIndicacao {
            $i = self::getContainer()->get(MedIndicacaoRepository::class)->porIdNoMed(61);
            self::assertNotNull($i);

            return $i;
        };

        self::assertNull($aplicar('indicacao.criada', $dados, $this->t0)->motivo);
        self::assertSame(SituacaoDaIndicacao::ConviteEnviado, $lida()->getSituacao());
        self::assertNull($aplicar('indicacao.atualizada', ['situacao' => 'conta_criada'] + $dados, $this->t0->modify('+1 day'))->motivo);
        self::assertSame(SituacaoDaIndicacao::ContaCriada, $lida()->getSituacao());
        self::assertSame(AplicacaoDoFato::MAIS_VELHO, $aplicar('indicacao.atualizada', $dados, $this->t0)->motivo);
        self::assertSame(SituacaoDaIndicacao::ContaCriada, $lida()->getSituacao());
        self::assertSame(AplicacaoDoFato::CONTA_DESCONHECIDA, $aplicar('indicacao.criada', ['id' => 62, 'conta' => 1_999_999_997] + $dados, $this->t0)->motivo);
        $outra = random_int(100_000, 2_000_000_000);
        $this->em->persist(new MedConta($outra, $this->t0, $this->t0, $this->t0, $this->t0, nomeDoMedico: 'Dr. Outro'));
        $this->em->flush();
        self::assertSame(AplicacaoDoFato::CONTA_DIVERGENTE, $aplicar('indicacao.atualizada', ['conta' => $outra] + $dados, $this->t0->modify('+2 days'))->motivo);
    }
}
