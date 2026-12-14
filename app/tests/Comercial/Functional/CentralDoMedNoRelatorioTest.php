<?php

declare(strict_types=1);

namespace App\Tests\Comercial\Functional;

use App\Comercial\DTO\PedidoDoRelatorio;
use App\Comercial\Enum\CentralDaCampanha;
use App\Comercial\Repository\CampanhaDeEmailRepository;
use App\Comercial\Repository\RelatorioDeCampanhasRepository;
use App\Comercial\UseCase\ListarRelatorioDeCampanhasUseCase;
use App\Comercial\UseCase\ResumirComercialUseCase;
use App\Entity\Auth\User;
use App\Tests\Comercial\Support\CriaCampanhas;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * PR 9c: a Central do Med dentro do Comercial. Isolamento nos dois sentidos, com uma campanha de cada Central e uma antiga
 * sem Central (nula): o Relatório de cada seção, as contagens, a busca, o pedido sem Central (conector da I.A.), os KPIs e
 * o que é compartilhado (a fila, a cota e a chave do envio enxergam a campanha do Med).
 */
#[CoversClass(RelatorioDeCampanhasRepository::class)]
#[CoversClass(CampanhaDeEmailRepository::class)]
#[CoversClass(CentralDaCampanha::class)]
#[CoversClass(PedidoDoRelatorio::class)]
final class CentralDoMedNoRelatorioTest extends JusPrimeWebTestCase
{
    use CriaCampanhas;

    /** @var array<string, int> */
    private array $ids = [];

    private function criarAsQuatro(): void
    {
        $this->ids['com'] = $this->campanha(['a@exemplo.com'], ['assunto' => 'Assunto zeta com']);
        $this->ids['ind'] = $this->campanha(['a@exemplo.com'], ['central' => CentralDaCampanha::Indicacoes, 'assunto' => 'Assunto zeta ind']);
        $this->ids['med'] = $this->campanha(['a@exemplo.com'], ['central' => CentralDaCampanha::Med, 'assunto' => 'Assunto zeta med']);
        $this->ids['nula'] = $this->campanha(['a@exemplo.com'], ['assunto' => 'Assunto zeta nula']);
        $this->conexao()->executeStatement('UPDATE comercial_campanha SET central = NULL WHERE id = ?', [$this->ids['nula']]);
    }

    /** @return list<int> */
    private function idsDoRelatorio(?string $secao, string $busca = ''): array
    {
        $pedido = $secao === null ? new PedidoDoRelatorio('env', $busca) : PedidoDoRelatorio::deQuery(['secao' => $secao, 'q' => $busca]);
        $saida = static::getContainer()->get(ListarRelatorioDeCampanhasUseCase::class)->executar($pedido, $this->master()->getId() ?? 0)->paraArray();

        return array_map('intval', array_column($saida['campanhas'], 'id'));
    }

    private function master(): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $u = (new User())->setEmail(uniqid('m9c_') . '@teste.com')->setFullName('Master')->setIsActive(true)->setPassword('x');
        $em->persist($u);
        $em->flush();

        return $u;
    }

    #[TestDox('Cada seção lista só o seu: com e ind levam a nula, med não; sem Central pedida, tudo menos o Med')]
    public function testListasIsoladas(): void
    {
        static::bootKernel();
        $this->criarAsQuatro();
        $i = $this->ids;

        self::assertSame([$i['nula'], $i['com']], $this->idsDoRelatorio('com'));
        self::assertSame([$i['nula'], $i['ind']], $this->idsDoRelatorio('ind'));
        self::assertSame([$i['med']], $this->idsDoRelatorio('med'));
        self::assertSame([$i['nula'], $i['ind'], $i['com']], $this->idsDoRelatorio(null), 'o conector não vê o Med');
        self::assertSame([$i['nula'], $i['com']], $this->idsDoRelatorio('qualquer'), 'seção desconhecida vale como a Comercial');
    }

    #[TestDox('As contagens e a busca respeitam a Central: a busca na seção med só acha o Med, e nas outras nunca acha o Med')]
    public function testContagensEBusca(): void
    {
        static::bootKernel();
        $this->criarAsQuatro();
        $i = $this->ids;
        $relatorio = static::getContainer()->get(RelatorioDeCampanhasRepository::class);
        $mestre = (int) $this->master()->getId();

        self::assertSame(1, $relatorio->contarPorAba($mestre, CentralDaCampanha::Med)['env']);
        self::assertSame(2, $relatorio->contarPorAba($mestre, CentralDaCampanha::Comercial)['env']);
        self::assertSame(3, $relatorio->contarPorAba($mestre, null)['env']);
        self::assertSame([$i['med']], $this->idsDoRelatorio('med', 'zeta'));
        self::assertNotContains($i['med'], $this->idsDoRelatorio('com', 'zeta'));
        self::assertNotContains($i['med'], $this->idsDoRelatorio('ind', 'zeta'));
        self::assertNotContains($i['med'], $this->idsDoRelatorio(null, 'zeta'));
    }

    #[TestDox('Os KPIs do Comercial não contam as campanhas nem os testes do Med; a Central nula continua contando')]
    public function testKpis(): void
    {
        static::bootKernel();
        $this->criarAsQuatro();
        $this->campanha(['a@exemplo.com'], ['estado' => 'teste', 'central' => CentralDaCampanha::Med]);
        $this->campanha(['a@exemplo.com'], ['estado' => 'teste']);

        $resumo = static::getContainer()->get(ResumirComercialUseCase::class)->executar();
        self::assertSame(3, $resumo->campanhas, 'comercial, indicações e a antiga nula');
        self::assertSame(1, $resumo->testes);
    }

    #[TestDox('Compartilhado: a campanha do Med aparece na fila (haAtivas) e espera a chave do envio como as outras')]
    public function testFilaECotaCompartilhadas(): void
    {
        static::bootKernel();
        $campanhas = static::getContainer()->get(CampanhaDeEmailRepository::class);
        self::assertFalse($campanhas->haAtivas());
        $this->campanha(['a@exemplo.com'], ['central' => CentralDaCampanha::Med, 'proxima' => new \DateTimeImmutable('-1 hour'), 'estado' => 'na_fila']);

        self::assertTrue($campanhas->haAtivas());
        self::assertSame(1, $campanhas->contarEsperandoOEnvio(new \DateTimeImmutable()), 'a chave desligada segura a do Med também');
        self::assertSame(0, $campanhas->contarNaoCanceladas(), 'mas ela não entra no KPI do Comercial');
    }

    #[TestDox('Pela tela: GET do Relatório com secao=med, com e ind devolve cada um só o seu')]
    public function testRotaDoRelatorio(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->criarAsQuatro();
        $admin = $this->master()->setRoles(['ROLE_SUPER_ADMIN']);
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($admin);
        $this->marcarTermosAceitos($client);

        self::assertSame([$this->ids['med']], $this->ler($client, 'med'));
        self::assertSame([$this->ids['nula'], $this->ids['ind']], $this->ler($client, 'ind'));
    }

    /** @return list<int> */
    private function ler(KernelBrowser $client, string $secao): array
    {
        $client->request('GET', '/master/comercial/relatorio?secao=' . $secao);
        self::assertResponseIsSuccessful();
        $d = (array) json_decode((string) $client->getResponse()->getContent(), true);

        return array_map('intval', array_column((array) $d['campanhas'], 'id'));
    }

    private function conexao(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
