<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\Entity\Auth\User;
use App\MasterMed\DTO\ConfiguracaoDoMed;
use App\MasterMed\DTO\Painel\LinhaDeAuditoriaDoPainel;
use App\MasterMed\DTO\SalvarConfiguracaoInput;
use App\MasterMed\Entity\MedConfiguracao;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\ModeloDeFabrica;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Exception\ConfiguracaoRecusada;
use App\MasterMed\Repository\MedConfiguracaoRepository;
use App\MasterMed\Service\CofreDasOrdensDoMed;
use App\MasterMed\Service\EnvioDaConfiguracaoAoMed;
use App\MasterMed\UseCase\MontarPainelDoMasterMedUseCase;
use App\MasterMed\UseCase\PedirOrdemAoMedUseCase;
use App\MasterMed\UseCase\SalvarConfiguracaoDoMedUseCase;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Tests\Factory\Auth\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Zenstruck\Foundry\Test\Factories;

/**
 * P7b: a aba Configurações globais (spec master-med 4, regra 8). O histórico de salvamentos, a vigente, o padrão sem
 * linha, as recusas, o "nada mudou", o envio ao Med (desligado e ligado) e a linha da trilha de Auditoria. Datas sempre
 * relativas ao relógio do teste.
 */
#[CoversClass(SalvarConfiguracaoDoMedUseCase::class)]
#[CoversClass(EnvioDaConfiguracaoAoMed::class)]
#[CoversClass(MedConfiguracao::class)]
#[CoversClass(MedConfiguracaoRepository::class)]
final class ConfiguracaoGlobalDoMedTest extends KernelTestCase
{
    use Factories;

    private EntityManagerInterface $em;
    private MockClock $relogio;
    private User $master;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->relogio = new MockClock(new \DateTimeImmutable('today 10:00:00'));
        $this->master = UserFactory::createOne(['fullName' => 'Dra. Master Teste'])->_real();
    }

    private function entrada(string $dominio = 'bluejus.com.br', string $modelo = 'fabrica', string $gb = '2', string $usuarios = '3', string $agenda = 'fechada', bool $questionario = true, bool $crm = true, ?User $por = null): SalvarConfiguracaoInput
    {
        return new SalvarConfiguracaoInput($dominio, $modelo, $gb, $usuarios, $agenda, $questionario, $crm, $por ?? $this->master);
    }

    private function salvar(SalvarConfiguracaoInput $entrada, ?EnvioDaConfiguracaoAoMed $envio = null): bool
    {
        $c = self::getContainer();
        $sut = new SalvarConfiguracaoDoMedUseCase(
            $c->get(MedConfiguracaoRepository::class),
            $c->get(EscopoDeAuditoriaDePlataforma::class),
            $this->em,
            new LockFactory(new InMemoryStore()),
            $this->relogio,
            $envio ?? new EnvioDaConfiguracaoAoMed($c->get(PedirOrdemAoMedUseCase::class), new NullLogger()),
        );

        return $sut->executar($entrada);
    }

    private function linhas(): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM med_configuracao');
    }

    private function ordens(): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM med_ordem WHERE tipo = 'configuracao.definir'");
    }

    private function repositorio(): MedConfiguracaoRepository
    {
        return self::getContainer()->get(MedConfiguracaoRepository::class);
    }

    #[TestDox('sem linha salva a vigente não existe; salvar o que difere do padrão grava quem, quando e os valores')]
    public function testGravaAPrimeira(): void
    {
        self::assertNull($this->repositorio()->vigente());

        self::assertTrue($this->salvar($this->entrada(gb: '5', usuarios: '2', agenda: 'aberta', questionario: false)));

        $vigente = $this->repositorio()->vigente();
        self::assertInstanceOf(MedConfiguracao::class, $vigente);
        self::assertSame('bluejus.com.br', $vigente->getDominio());
        self::assertSame(5 * 1073741824, $vigente->getArmazenamentoPadrao());
        self::assertSame([2, SituacaoDaAgenda::Aberta, false, true], [$vigente->getUsuariosPorConta(), $vigente->getAgendaPadrao(), $vigente->exigeQuestionario(), $vigente->exigeConferenciaDeCrm()]);
        self::assertSame('Dra. Master Teste', $vigente->getSalvaPorNome());
        self::assertSame($this->master->getId(), $vigente->getSalvaPor()?->getId());
        self::assertSame($this->relogio->now()->format('Y-m-d H:i:s'), $vigente->getSalvaEm()->format('Y-m-d H:i:s'));
    }

    #[TestDox('o salvamento cai no audit_log sem escritório ("Plataforma (sem conta)")')]
    public function testAudita(): void
    {
        $this->salvar($this->entrada(gb: '5'));

        // No create o id ainda não existe quando o audit_log é montado (entity_id fica nulo): acha pela classe.
        $linhas = self::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT action, tenant_id FROM audit_log WHERE entity_class = ?',
            [MedConfiguracao::class],
        );
        self::assertCount(1, $linhas);
        self::assertSame(['create', null], [$linhas[0]['action'], $linhas[0]['tenant_id']]);
    }

    #[TestDox('sem linha, salvar o padrão sugerido grava (é o Master confirmando); igual ao vigente não cria linha e devolve falso')]
    public function testNadaMudou(): void
    {
        self::assertTrue($this->salvar($this->entrada()), 'o primeiro salvamento confirma o padrão');
        self::assertSame(1, $this->linhas());

        self::assertFalse($this->salvar($this->entrada()));
        $this->salvar($this->entrada(gb: '5'));
        self::assertFalse($this->salvar($this->entrada(gb: '5')));
        self::assertSame(2, $this->linhas());
    }

    #[TestDox('cada salvamento é uma linha nova e a vigente é a última por (salva_em, id), mesmo no mesmo instante')]
    public function testHistorico(): void
    {
        $this->salvar($this->entrada(gb: '5'));
        $this->salvar($this->entrada(gb: '1'));
        $this->salvar($this->entrada(gb: '2', modelo: 'neutro'));

        self::assertSame(3, $this->linhas());
        $vigente = $this->repositorio()->vigente();
        self::assertSame([ModeloDeFabrica::Neutro, 2], [$vigente?->getModelo(), ConfiguracaoDoMed::daEntidade($vigente)->armazenamentoEmGb]);
    }

    #[TestDox('domínio vazio mantém o vigente; sem linha, o padrão')]
    public function testDominioVazio(): void
    {
        $this->salvar($this->entrada(dominio: 'sites.exemplo.com.br'));
        $this->salvar($this->entrada(dominio: '   ', gb: '5'));

        self::assertSame('sites.exemplo.com.br', $this->repositorio()->vigente()?->getDominio());

        $this->em->createQuery('DELETE FROM ' . MedConfiguracao::class)->execute();
        $this->salvar($this->entrada(dominio: '', gb: '5'));
        self::assertSame('bluejus.com.br', $this->repositorio()->vigente()?->getDominio());
    }

    #[TestDox('domínio com maiúsculas é normalizado para minúsculas')]
    public function testNormalizaDominio(): void
    {
        $this->salvar($this->entrada(dominio: ' Sites.Exemplo.COM.br '));

        self::assertSame('sites.exemplo.com.br', $this->repositorio()->vigente()?->getDominio());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function recusas(): iterable
    {
        yield 'domínio com esquema' => [['dominio' => 'https://bluejus.com.br'], ConfiguracaoRecusada::DOMINIO];
        yield 'domínio com porta' => [['dominio' => 'bluejus.com.br:8080'], ConfiguracaoRecusada::DOMINIO];
        yield 'domínio com caminho' => [['dominio' => 'bluejus.com.br/x'], ConfiguracaoRecusada::DOMINIO];
        yield 'domínio com espaço' => [['dominio' => 'blue jus.com.br'], ConfiguracaoRecusada::DOMINIO];
        yield 'domínio sem ponto' => [['dominio' => 'localhost'], ConfiguracaoRecusada::DOMINIO];
        yield 'domínio com rótulo vazio' => [['dominio' => 'bluejus..com.br'], ConfiguracaoRecusada::DOMINIO];
        yield 'domínio com hífen na ponta' => [['dominio' => '-bluejus.com.br'], ConfiguracaoRecusada::DOMINIO];
        yield 'domínio com sublinhado' => [['dominio' => 'blue_jus.com.br'], ConfiguracaoRecusada::DOMINIO];
        yield 'domínio de endereço IP' => [['dominio' => '10.0.0.1'], ConfiguracaoRecusada::DOMINIO];
        yield 'domínio acima de 253' => [['dominio' => str_repeat('a', 60) . '.' . str_repeat('b', 60) . '.' . str_repeat('c', 60) . '.' . str_repeat('d', 60) . '.' . str_repeat('e', 20) . '.com'], ConfiguracaoRecusada::DOMINIO];
        yield 'modelo fora da lista' => [['modelo' => 'outro'], ConfiguracaoRecusada::MODELO];
        yield 'armazenamento 3' => [['gb' => '3'], ConfiguracaoRecusada::ARMAZENAMENTO];
        yield 'armazenamento texto' => [['gb' => 'dois'], ConfiguracaoRecusada::ARMAZENAMENTO];
        yield 'armazenamento com lixo' => [['gb' => "2\n"], ConfiguracaoRecusada::ARMAZENAMENTO];
        yield 'usuários 4' => [['usuarios' => '4'], ConfiguracaoRecusada::USUARIOS];
        yield 'usuários vazio' => [['usuarios' => ''], ConfiguracaoRecusada::USUARIOS];
        yield 'agenda fora da lista' => [['agenda' => 'semiaberta'], ConfiguracaoRecusada::AGENDA];
    }

    /** @param array<string, mixed> $campos */
    #[\PHPUnit\Framework\Attributes\DataProvider('recusas')]
    #[TestDox('recusa $codigo e nada é gravado nem enviado')]
    public function testRecusa(array $campos, string $codigo): void
    {
        try {
            $this->salvar($this->entrada(...$campos));
            self::fail('esperava a recusa ' . $codigo);
        } catch (ConfiguracaoRecusada $recusa) {
            self::assertSame($codigo, $recusa->codigo);
        }
        self::assertSame(0, $this->linhas());
        self::assertSame(0, $this->ordens());
    }

    #[TestDox('envio desligado (padrão): salvar não cria nenhuma MedOrdem')]
    public function testEnvioDesligado(): void
    {
        $this->salvar($this->entrada(gb: '5'));

        self::assertSame(1, $this->linhas());
        self::assertSame(0, $this->ordens());
    }

    #[TestDox('envio ligado: uma ordem configuracao.definir, sem conta, com as chaves propostas e os valores salvos')]
    public function testEnvioLigado(): void
    {
        $c = self::getContainer();
        $envio = new EnvioDaConfiguracaoAoMed($c->get(PedirOrdemAoMedUseCase::class), new NullLogger(), true);

        $this->salvar($this->entrada(dominio: 'sites.exemplo.com.br', modelo: 'neutro', gb: '5', usuarios: '5', agenda: 'aberta', questionario: false, crm: true), $envio);

        self::assertSame(1, $this->ordens());
        $ordem = $this->em->getRepository(MedOrdem::class)->findOneBy(['tipo' => 'configuracao.definir']);
        self::assertInstanceOf(MedOrdem::class, $ordem);
        self::assertNull($ordem->getConta());
        self::assertSame('Dra. Master Teste', $ordem->getPedidaPorNome());
        $segredo = $c->getParameter('kernel.secret');
        self::assertIsString($segredo);
        $envelope = json_decode((new CofreDasOrdensDoMed($segredo))->decifrar((string) $ordem->getDados()), true, flags: \JSON_THROW_ON_ERROR);
        self::assertNull($envelope['contaNoMed']);
        self::assertSame([
            'dominio' => 'sites.exemplo.com.br',
            'modelo' => 'neutro',
            'armazenamentoPadraoBytes' => 5 * 1073741824,
            'usuariosPorConta' => 5,
            'agendaPadrao' => 'aberta',
            'exigeQuestionario' => false,
            'exigeConferenciaDeCrm' => true,
        ], $envelope['dados']);
    }

    #[TestDox('envio ligado: salvar sem mudar nada não manda ordem')]
    public function testEnvioLigadoSemMudanca(): void
    {
        $envio = new EnvioDaConfiguracaoAoMed(self::getContainer()->get(PedirOrdemAoMedUseCase::class), new NullLogger(), true);

        $this->salvar($this->entrada());
        $this->salvar($this->entrada(), $envio);

        self::assertSame(0, $this->ordens());
    }

    /** @return list<LinhaDeAuditoriaDoPainel> só as linhas das Configurações globais, da mais nova para a mais velha */
    private function trilha(): array
    {
        $this->em->clear();
        $painel = self::getContainer()->get(MontarPainelDoMasterMedUseCase::class)->executar(new \DateTimeImmutable('now'));

        return array_values(array_filter($painel->auditoria, static fn (LinhaDeAuditoriaDoPainel $l): bool => $l->acao === 'Configurações globais'));
    }

    #[TestDox('trilha: "Configurações globais", conta "Todas as contas", responsável e o que mudou (primeira compara com o padrão)')]
    public function testTrilha(): void
    {
        $this->salvar($this->entrada(gb: '5', questionario: false));
        $outra = UserFactory::createOne(['fullName' => 'Dr. Outro Master'])->_real();
        $this->relogio->sleep(60);
        $this->salvar($this->entrada(gb: '1', questionario: false, por: $outra));

        $linhas = $this->trilha();

        self::assertCount(2, $linhas);
        self::assertSame(['Dr. Outro Master', 'Todas as contas', 'Armazenamento padrão: 5 GB → 1 GB'], [$linhas[0]->responsavel, $linhas[0]->conta, $linhas[0]->detalhe]);
        self::assertSame('Dra. Master Teste', $linhas[1]->responsavel);
        self::assertSame('Armazenamento padrão: 2 GB → 5 GB · Exigir questionário completo: ligada → desligada', $linhas[1]->detalhe);
        self::assertFalse($linhas[0]->somenteData);
        self::assertStringNotContainsString('—', (string) $linhas[1]->detalhe);
    }

    #[TestDox('trilha: o primeiro salvamento igual ao padrão aparece como "Padrão sugerido confirmado"')]
    public function testTrilhaDoPadraoConfirmado(): void
    {
        $this->salvar($this->entrada());

        self::assertSame(['Padrão sugerido confirmado'], array_column($this->trilha(), 'detalhe'));
    }

    #[TestDox('trilha: o salvamento mais antigo da janela compara com o anterior fora dela, não com o padrão')]
    public function testTrilhaComAnteriorForaDaJanela(): void
    {
        $this->salvar($this->entrada(gb: '5'));
        // Empurra o primeiro salvamento para 13 meses atrás (fora da janela de 12 meses).
        $this->em->getConnection()->executeStatement("UPDATE med_configuracao SET salva_em = salva_em - INTERVAL '13 months'");
        $this->salvar($this->entrada(gb: '1'));

        $linhas = $this->trilha();

        self::assertCount(1, $linhas);
        self::assertSame('Armazenamento padrão: 5 GB → 1 GB', $linhas[0]->detalhe);
    }
}
