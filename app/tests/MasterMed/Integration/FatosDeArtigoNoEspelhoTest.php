<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\MasterMed\DTO\AplicacaoDoFato;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Enum\SituacaoDoArtigo;
use App\MasterMed\Repository\MedArtigoRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Service\AplicadorDoFatoDeArtigo;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * P9a: os fatos artigo.enviado e artigo.atualizado entram no espelho: novo cria, existente troca, mais velho é descartado,
 * mesmo instante aplica, conta desconhecida ou divergente não aplica, rascunho é guardado. O aplicador só persiste (o
 * flush é do UseCase), então o teste faz o flush.
 */
#[CoversClass(AplicadorDoFatoDeArtigo::class)]
final class FatosDeArtigoNoEspelhoTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private \DateTimeImmutable $t0;
    private int $idDaConta;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->t0 = new \DateTimeImmutable('2026-12-10 12:00:00');
        $this->idDaConta = random_int(100_000, 2_000_000_000);
        $this->em->persist(new MedConta($this->idDaConta, $this->t0, $this->t0, $this->t0, $this->t0, nomeDoMedico: 'Dra. Espelho'));
        $this->em->flush();
    }

    private function aplicador(): AplicadorDoFatoDeArtigo
    {
        $c = self::getContainer();

        return new AplicadorDoFatoDeArtigo($c->get(MedContaRepository::class), $c->get(MedArtigoRepository::class), $this->em);
    }

    /**
     * @param array<string, mixed> $muda
     *
     * @return array<string, mixed>
     */
    private function dados(array $muda = [], ?int $conta = null): array
    {
        return $muda + ['id' => 71, 'conta' => $conta ?? $this->idDaConta, 'titulo' => 'Primeira consulta', 'autor' => 'Dra. Autora', 'data' => '2026-12-06', 'resultadoDaConferencia' => 'a_revisar', 'motivo' => null, 'situacao' => 'em_conferencia'];
    }

    /** @param array<string, mixed> $dados */
    private function aplicar(string $tipo, array $dados, \DateTimeImmutable $instante): AplicacaoDoFato
    {
        $r = $this->aplicador()->aplicar(new FatoDoMed('m', 1, $tipo, $instante, $dados), $instante, $instante);
        $this->em->flush();
        $this->em->clear();

        return $r;
    }

    private function artigo(): MedArtigo
    {
        $artigo = self::getContainer()->get(MedArtigoRepository::class)->porIdNoMed(71);
        self::assertNotNull($artigo);

        return $artigo;
    }

    private function total(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM med_artigo WHERE id_no_med = 71');
    }

    #[TestDox('artigo.enviado cria; artigo.atualizado troca o retrato; mais velho é descartado; o mesmo instante aplica')]
    public function testArtigoNovoTrocaEDescarta(): void
    {
        self::assertNull($this->aplicar('artigo.enviado', $this->dados(), $this->t0)->motivo);
        self::assertSame([SituacaoDoArtigo::EmConferencia, 'Primeira consulta', 'a_revisar'], [$this->artigo()->getSituacao(), $this->artigo()->getTitulo(), $this->artigo()->getResultadoDaConferencia()]);

        $depois = $this->t0->modify('+1 hour');
        $bloqueado = $this->dados(['situacao' => 'bloqueado', 'motivo' => 'promessa_de_resultado', 'titulo' => 'Título novo']);
        self::assertNull($this->aplicar('artigo.atualizado', $bloqueado, $depois)->motivo);
        self::assertSame([SituacaoDoArtigo::Bloqueado, 'promessa_de_resultado', 'Título novo'], [$this->artigo()->getSituacao(), $this->artigo()->getMotivo(), $this->artigo()->getTitulo()]);

        self::assertSame(AplicacaoDoFato::MAIS_VELHO, $this->aplicar('artigo.atualizado', $this->dados(['situacao' => 'publicado']), $this->t0)->motivo, 'o retrato atrasado não desfaz o estado mais novo');
        self::assertSame(SituacaoDoArtigo::Bloqueado, $this->artigo()->getSituacao());

        self::assertNull($this->aplicar('artigo.atualizado', $this->dados(['situacao' => 'publicado', 'motivo' => null]), $depois)->motivo, 'mesmo instante aplica');
        self::assertSame([SituacaoDoArtigo::Publicado, null], [$this->artigo()->getSituacao(), $this->artigo()->getMotivo()]);
        self::assertSame(1, $this->total());
    }

    #[TestDox('artigo de conta que não está no espelho: conta_desconhecida; de outra conta: conta_divergente e nada muda')]
    public function testContaDesconhecidaEDivergente(): void
    {
        self::assertSame(AplicacaoDoFato::CONTA_DESCONHECIDA, $this->aplicar('artigo.enviado', $this->dados([], 1_999_999_998), $this->t0)->motivo);
        self::assertSame(0, $this->total());

        $this->aplicar('artigo.enviado', $this->dados(), $this->t0);
        $outra = random_int(100_000, 2_000_000_000);
        $this->em->persist(new MedConta($outra, $this->t0, $this->t0, $this->t0, $this->t0, nomeDoMedico: 'Dr. Outro'));
        $this->em->flush();
        $this->em->clear();

        $r = $this->aplicar('artigo.atualizado', $this->dados(['situacao' => 'bloqueado', 'motivo' => 'outro_motivo'], $outra), $this->t0->modify('+1 hour'));
        self::assertSame(AplicacaoDoFato::CONTA_DIVERGENTE, $r->motivo);
        self::assertSame([$this->idDaConta, SituacaoDoArtigo::EmConferencia, null], [$this->artigo()->getConta()->getIdNoMed(), $this->artigo()->getSituacao(), $this->artigo()->getMotivo()]);
    }

    #[TestDox('rascunho que vier é guardado como os outros (a tela é que o esconde)')]
    public function testRascunhoEGuardado(): void
    {
        self::assertNull($this->aplicar('artigo.enviado', $this->dados(['situacao' => 'rascunho', 'resultadoDaConferencia' => null]), $this->t0)->motivo);

        self::assertSame(SituacaoDoArtigo::Rascunho, $this->artigo()->getSituacao());
        self::assertFalse($this->artigo()->getSituacao()->apareceNaTela());
    }
}
