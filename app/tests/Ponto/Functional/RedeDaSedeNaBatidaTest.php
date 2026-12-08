<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\Controller\PontoController;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Entity\HomeOfficeConfig;
use App\Ponto\Entity\RedeDaSede;
use App\Ponto\Repository\RedeDaSedeRepository;
use App\Ponto\Service\ChavesDoHmacDoPonto;
use App\Ponto\Service\FuncoesDoPonto;
use App\Ponto\Service\RedeDoPedido;
use App\Ponto\UseCase\RegistrarRedeDaSedeUseCase;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Spec `ponto-sem-gps-rede-do-escritorio.md` §3.3: a batida aceita pelo GPS dentro da sede anota a rede do pedido,
 * embaralhada; as outras não anotam; a resposta da batida não muda em nenhum caso (A4, A5).
 *
 * A sede fica em (-23.55, -46.63) com raio de 100 m, como no {@see BatidaRecusadaPorGpsTest}.
 */
#[CoversClass(PontoController::class)]
#[CoversClass(RegistrarRedeDaSedeUseCase::class)]
#[Group('ponto')]
final class RedeDaSedeNaBatidaTest extends JusPrimeWebTestCase
{
    use CenarioDeJustificativaTrait;

    private const LAT = -23.55;
    private const LNG = -46.63;
    private const FORA = -23.56;
    private const NA_MARGEM = -23.5512;   // cerca de 133 m: com 60 m de precisão, entra só pela margem
    private const IP = '200.160.2.3';
    private const SEGREDO = 'segredo-de-teste';

    private KernelBrowser $client;
    private Tenant $escritorio;
    private Sede $sede;
    private User $ana;

    protected function setUp(): void
    {
        if ((int) (new \DateTimeImmutable())->format('Hi') < 5) {
            self::markTestSkipped('Nos primeiros 5 minutos do dia as batidas "de hoje" cairiam em ontem.');
        }
        $this->client = static::createClient();
        $this->client->disableReboot();
        static::getContainer()->set(ChavesDoHmacDoPonto::class, new ChavesDoHmacDoPonto(self::SEGREDO));
        $this->instalarCsrfPrevisivel();
        $this->escritorio = $this->escritorio('Escritório Redes');
        $this->sede = $this->sede($this->escritorio, 'Sede Paulista');
        $this->ana = $this->pessoa('ana');
        $this->vincularColaborador($this->ana, $this->escritorio);
    }

    #[TestDox('A1/A3: a batida aceita na sede anota uma linha com a sede, a pessoa, o dia e a rede embaralhada; a segunda do dia não cria outra')]
    public function testBatidaAceitaAnotaARede(): void
    {
        $resposta = $this->bater(['tipo' => 'entrada', 'latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['success']);
        $esperada = (new RedeDoPedido(new ChavesDoHmacDoPonto(self::SEGREDO)))->embaralhada(self::IP, (int) $this->escritorio->getId());
        self::assertSame([[
            'tenant_id' => $this->escritorio->getId(),
            'sede_id'   => $this->sede->getId(),
            'user_id'   => $this->ana->getId(),
            'rede'      => $esperada,
            'dia'       => (new \DateTimeImmutable())->format('Y-m-d'),
        ]], $this->redes());
        self::assertStringNotContainsString(self::IP, (string) json_encode($this->redes()), 'o IP puro nunca é gravado');

        $this->bater(['tipo' => 'repouso', 'latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->redes());
    }

    #[TestDox('N1: o pedido que chega com IP privado (proxy mal configurado) é aceito como sempre e não anota rede')]
    public function testIpPrivadoNaoAnota(): void
    {
        $this->bater(['tipo' => 'entrada', 'latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => 10.0], '172.18.0.4');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->redes());
    }

    #[TestDox('A1: a batida que só entrou pela margem da precisão é aceita e não anota rede')]
    public function testAceitaPelaMargemNaoAnota(): void
    {
        $this->bater(['tipo' => 'entrada', 'latitude' => self::NA_MARGEM, 'longitude' => self::LNG, 'precisaoGps' => 60.0]);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->redes());
    }

    #[TestDox('A2: a recusa fora do raio e a batida de trabalho externo não anotam rede')]
    public function testForaDoRaioETrabalhoExternoNaoAnotam(): void
    {
        $fora = ['tipo' => 'entrada', 'latitude' => self::FORA, 'longitude' => self::LNG, 'precisaoGps' => 10.0];
        $this->bater($fora);
        self::assertResponseStatusCodeSame(403);

        $this->bater($fora + ['trabalhoExterno' => true, 'motivoTrabalhoExterno' => 'Audiência no Fórum de Pinheiros']);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->redes());
    }

    #[TestDox('A2: a batida de home office entra sem posição e não anota rede')]
    public function testHomeOfficeNaoAnota(): void
    {
        $config = new HomeOfficeConfig();
        $config->setUser($this->ana);
        $config->setTenant($this->escritorio);
        $config->setDiasSemana([1, 2, 3, 4, 5, 6, 7]);
        $config->setAtivo(true);
        $this->em()->persist($config);
        $this->em()->flush();

        $resposta = $this->bater(['tipo' => 'entrada']);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['success']);
        self::assertSame([], $this->redes());
    }

    #[TestDox('A2: com a geolocalização desligada no escritório, a batida entra sem sede e não anota rede, mesmo com a posição dentro do raio')]
    public function testGeolocalizacaoDesligadaNaoAnota(): void
    {
        $configuracao = new ConfiguracaoDoPonto($this->escritorio);
        $configuracao->definir(FuncoesDoPonto::GEO, false, $this->ana, new \DateTimeImmutable('2026-11-01'));
        $this->em()->persist($configuracao);
        $this->em()->flush();

        $resposta = $this->bater(['tipo' => 'entrada', 'latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['success']);
        self::assertSame([], $this->redes());
    }

    #[TestDox('A2: a batida guardada sem internet entra, dentro da sede, e não anota rede (a rede da chegada não é a de onde a pessoa bateu)')]
    public function testFilaSemInternetNaoAnota(): void
    {
        $resposta = $this->bater([
            'tipo'         => 'entrada',
            'latitude'     => self::LAT,
            'longitude'    => self::LNG,
            'precisaoGps'  => 10.0,
            'idEnvio'      => '0a0a0a0a-0000-4000-8000-00000000000a',
            'horaAparelho' => (time() - 60) * 1000,
            'semInternet'  => true,
            'usuarioId'    => $this->ana->getId(),
            'escritorioId' => $this->escritorio->getId(),
        ]);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['success']);
        self::assertSame(1, (int) $this->emSemFiltro()->getConnection()->fetchOne('SELECT COUNT(*) FROM registro_ponto WHERE user_id = ? AND enviada_sem_internet', [$this->ana->getId()]));
        self::assertSame([], $this->redes());
    }

    #[TestDox('A2: o mesmo envio repetido não grava outra batida nem anota a rede de novo')]
    public function testEnvioRepetidoNaoAnotaDeNovo(): void
    {
        $espia = new class (static::getContainer()->get(ManagerRegistry::class)) extends RedeDaSedeRepository {
            public int $anotacoes = 0;

            public function anotarEmTransacaoPropria(RedeDaSede $observacao): void
            {
                ++$this->anotacoes;
                parent::anotarEmTransacaoPropria($observacao);
            }
        };
        static::getContainer()->set(RedeDaSedeRepository::class, $espia);
        $corpo = ['tipo' => 'entrada', 'latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => 10.0, 'idEnvio' => '0b0b0b0b-0000-4000-8000-00000000000b'];

        $this->bater($corpo);
        self::assertResponseIsSuccessful();
        $repetida = $this->bater($corpo);

        self::assertTrue($repetida['data']['jaRegistrada'] ?? false, 'o segundo pedido é o mesmo envio');
        self::assertSame(1, $espia->anotacoes);
        self::assertCount(1, $this->redes());
    }

    #[TestDox('A4: a gravação da rede falha e a batida entra com a resposta de sempre')]
    public function testFalhaNaGravacaoNaoMudaAResposta(): void
    {
        static::getContainer()->set(RedeDaSedeRepository::class, new class (static::getContainer()->get(ManagerRegistry::class)) extends RedeDaSedeRepository {
            public function anotarEmTransacaoPropria(RedeDaSede $observacao): void
            {
                throw new \RuntimeException('o banco recusou a linha');
            }
        });

        $resposta = $this->bater(['tipo' => 'entrada', 'latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['success']);
        self::assertSame('Sede Paulista', $resposta['data']['sede'] ?? null);
        self::assertSame(1, (int) $this->emSemFiltro()->getConnection()->fetchOne('SELECT COUNT(*) FROM registro_ponto WHERE user_id = ?', [$this->ana->getId()]));
        self::assertSame([], $this->redes());
    }

    private function sede(Tenant $tenant, string $nome): Sede
    {
        $sede = new Sede();
        $sede->setNome($nome);
        $sede->setLatitude((string) self::LAT);
        $sede->setLongitude((string) self::LNG);
        $sede->setRaioPermitido(100);
        $sede->setTimezone('America/Sao_Paulo');
        $sede->setTenant($tenant);
        $this->em()->persist($sede);
        $this->em()->flush();

        return $sede;
    }

    /**
     * Bate como a Ana, no escritório do cenário, com o pedido vindo do IP dado.
     *
     * @param array<string, mixed> $corpo
     *
     * @return array<string, mixed>
     */
    private function bater(array $corpo, string $ip = self::IP): array
    {
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
        $this->client->request('POST', '/ponto/batida', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax', 'REMOTE_ADDR' => $ip], content: (string) json_encode($corpo));

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** @return list<array{tenant_id: int, sede_id: int, user_id: int, rede: string, dia: string}> as redes anotadas, em ordem */
    private function redes(): array
    {
        $linhas = $this->emSemFiltro()->getConnection()->fetchAllAssociative('SELECT tenant_id, sede_id, user_id, rede, dia FROM ponto_rede_da_sede ORDER BY id');

        return array_map(static fn (array $l): array => [
            'tenant_id' => (int) $l['tenant_id'],
            'sede_id'   => (int) $l['sede_id'],
            'user_id'   => (int) $l['user_id'],
            'rede'      => (string) $l['rede'],
            'dia'       => (string) $l['dia'],
        ], $linhas);
    }
}
