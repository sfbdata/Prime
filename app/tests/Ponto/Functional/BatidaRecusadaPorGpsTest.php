<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\Controller\PontoController;
use App\Ponto\Entity\BatidaRecusada;
use App\Ponto\Repository\BatidaRecusadaRepository;
use App\Ponto\Service\CercaDoPonto;
use App\Ponto\UseCase\RegistrarBatidaRecusadaUseCase;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Spec `ponto-recusas-de-gps.md`: cada recusa de GPS do POST /ponto/batida grava uma linha com o motivo, a hora da
 * chegada e a precisão, e a resposta continua idêntica à de hoje (R3). As outras recusas, a batida aceita e o trabalho
 * externo válido não gravam (R1, R2).
 *
 * A sede fica em (-23.55, -46.63) com raio de 100 m, como no {@see TrabalhoExternoNaBatidaTest}: a 0,01 grau de
 * latitude (cerca de 1.112 m) está fora; a 0,0012 grau (cerca de 133 m) com 60 m de precisão é GPS impreciso.
 */
#[CoversClass(PontoController::class)]
#[CoversClass(RegistrarBatidaRecusadaUseCase::class)]
#[Group('ponto')]
final class BatidaRecusadaPorGpsTest extends JusPrimeWebTestCase
{
    use CenarioDeJustificativaTrait;

    private const LAT = -23.55;
    private const LNG = -46.63;
    private const FORA = -23.56;
    private const NA_BORDA = -23.5512;
    private const MOTIVO = 'Audiência no Fórum de Pinheiros';

    private KernelBrowser $client;
    private Tenant $escritorio;
    private User $ana;

    protected function setUp(): void
    {
        if ((int) (new \DateTimeImmutable())->format('Hi') < 5) {
            self::markTestSkipped('Nos primeiros 5 minutos do dia as batidas "de hoje" cairiam em ontem.');
        }
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfPrevisivel();
        $this->escritorio = $this->escritorio('Escritório Recusas');
        $this->sede($this->escritorio, 'Sede Paulista');
        $this->ana = $this->pessoa('ana');
        $this->vincularColaborador($this->ana, $this->escritorio);
    }

    #[TestDox('Sem latitude ou longitude: 422 de sempre e uma linha "sem_posicao", com a hora da chegada e a precisão que veio')]
    public function testSemPosicao(): void
    {
        $antes = $this->agoraEmSegundos();
        $resposta = $this->bater(['tipo' => 'entrada', 'longitude' => self::LNG, 'precisaoGps' => 12.345]);
        $depois = $this->agoraEmSegundos();

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['success' => false, 'message' => 'Geolocalização é obrigatória para registrar o ponto.'], $resposta);
        $linhas = $this->recusasDaAna();
        self::assertCount(1, $linhas);
        self::assertSame([$this->escritorio->getId(), 'sem_posicao', '12.35'], [$linhas[0]['tenant_id'], $linhas[0]['motivo'], $linhas[0]['precisao_gps']]);
        self::assertGreaterThanOrEqual($antes, $linhas[0]['ocorrida_em']);
        self::assertLessThanOrEqual($depois, $linhas[0]['ocorrida_em']);
        self::assertSame(0, $this->contar('registro_ponto'));
    }

    /** @return iterable<string, array{array<string, mixed>, string, ?string}> */
    public static function posicoesInvalidas(): iterable
    {
        yield 'coordenada que não é número' => [['latitude' => 'abc', 'longitude' => self::LNG, 'precisaoGps' => 8], 'Coordenadas inválidas para registro do ponto.', '8.00'];
        yield 'coordenada fora da faixa' => [['latitude' => 91, 'longitude' => self::LNG, 'precisaoGps' => 8], 'Coordenadas fora da faixa válida.', '8.00'];
        yield 'precisão que não é número' => [['latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => 'muita'], 'Precisão do GPS inválida.', null];
        yield 'precisão ausente' => [['latitude' => self::LAT, 'longitude' => self::LNG], 'Precisão do GPS inválida.', null];
        yield 'precisão zero' => [['latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => 0], 'Precisão do GPS inválida.', null];
        yield 'precisão negativa' => [['latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => -5], 'Precisão do GPS inválida.', null];
    }

    /** @param array<string, mixed> $posicao */
    #[DataProvider('posicoesInvalidas')]
    #[TestDox('Posição inválida ($_dataName): 422 de sempre e uma linha "posicao_invalida" com a precisão certa')]
    public function testPosicaoInvalida(array $posicao, string $mensagem, ?string $precisao): void
    {
        $resposta = $this->bater(['tipo' => 'entrada'] + $posicao);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['success' => false, 'message' => $mensagem], $resposta);
        self::assertSame([['tenant_id' => $this->escritorio->getId(), 'motivo' => 'posicao_invalida', 'precisao_gps' => $precisao]], $this->semHora($this->recusasDaAna()));
    }

    #[TestDox('Fora do raio: 403 de sempre e uma linha "fora_do_raio" com a precisão')]
    public function testForaDoRaio(): void
    {
        $resposta = $this->bater(['tipo' => 'entrada', 'latitude' => self::FORA, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($this->respostaForaDoRaio(), $resposta);
        self::assertSame([['tenant_id' => $this->escritorio->getId(), 'motivo' => 'fora_do_raio', 'precisao_gps' => '10.00']], $this->semHora($this->recusasDaAna()));
    }

    #[TestDox('GPS impreciso: 422 de sempre e uma linha "gps_impreciso" com a precisão')]
    public function testGpsImpreciso(): void
    {
        // 300 m: acima do teto da margem da cerca, com qualquer teto (50 m ou o de 100 m da spec ponto-cerca-gps-incerto).
        $resposta = $this->bater(['tipo' => 'entrada', 'latitude' => self::NA_BORDA, 'longitude' => self::LNG, 'precisaoGps' => 300.0]);

        self::assertResponseStatusCodeSame(422);
        $detalhe = 'A precisão do GPS (300 m) não basta para confirmar que você está no raio da sede. Atualize a localização e tente de novo. Se está fora da sede, informe o trabalho externo.';
        self::assertSame(['success' => false, 'message' => 'GPS impreciso. ' . $detalhe, 'foraDoRaio' => ['titulo' => 'GPS impreciso', 'detalhe' => $detalhe, 'trabalhoExterno' => true]], $resposta);
        self::assertSame([['tenant_id' => $this->escritorio->getId(), 'motivo' => 'gps_impreciso', 'precisao_gps' => '300.00']], $this->semHora($this->recusasDaAna()));
    }

    #[TestDox('R2: a tentativa recusada fora do raio grava; a batida de trabalho externo válida que vem depois não grava')]
    public function testTrabalhoExternoValidoNaoGrava(): void
    {
        $this->bater(['tipo' => 'entrada', 'latitude' => self::FORA, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);
        self::assertResponseStatusCodeSame(403);

        $resposta = $this->bater(['tipo' => 'entrada', 'latitude' => self::FORA, 'longitude' => self::LNG, 'precisaoGps' => 10.0, 'trabalhoExterno' => true, 'motivoTrabalhoExterno' => self::MOTIVO]);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['data']['trabalhoExterno']);
        self::assertSame(['fora_do_raio'], array_column($this->recusasDaAna(), 'motivo'));
    }

    #[TestDox('A batida aceita na sede não grava recusa')]
    public function testBatidaAceitaNaoGrava(): void
    {
        $this->bater(['tipo' => 'entrada', 'latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseIsSuccessful();
        self::assertSame([1, []], [$this->contar('registro_ponto'), $this->recusasDaAna()]);
    }

    #[TestDox('R1: as outras recusas (CSRF, tipo inválido, motivo do trabalho externo vazio) não gravam, mesmo com a posição fora do raio')]
    public function testOutrasRecusasNaoGravam(): void
    {
        $fora = ['latitude' => self::FORA, 'longitude' => self::LNG, 'precisaoGps' => 10.0];
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
        $this->client->request('POST', '/ponto/batida', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: (string) json_encode(['tipo' => 'entrada'] + $fora));
        self::assertResponseStatusCodeSame(403);

        $this->bater(['tipo' => 'almoco'] + $fora);
        self::assertResponseStatusCodeSame(422);

        $resposta = $this->bater(['tipo' => 'entrada', 'trabalhoExterno' => true, 'motivoTrabalhoExterno' => '   '] + $fora);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('recusaDoMotivo', $resposta);

        self::assertSame([], $this->recusasDaAna());
    }

    #[TestDox('R5: a linha vai para o escritório da sessão; o outro escritório da pessoa não recebe nada')]
    public function testEscritorioDaSessao(): void
    {
        $outro = $this->escritorio('Escritório Vizinho');
        $this->sede($outro, 'Sede Vizinha');
        $this->vincularColaborador($this->ana, $outro);

        $this->logarComTenant($this->client, $this->ana, $outro);
        $this->postar(['tipo' => 'entrada', 'latitude' => self::FORA, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([$outro->getId()], array_column($this->recusasDaAna(), 'tenant_id'));
    }

    #[TestDox('§10.2: o escritório sem nenhuma sede válida responde o 403 de sempre e grava uma linha "sem_sede"')]
    public function testEscritorioSemSede(): void
    {
        $semSede = $this->escritorio('Escritório Sem Sede');
        $this->vincularColaborador($this->ana, $semSede);

        $this->logarComTenant($this->client, $this->ana, $semSede);
        $resposta = $this->postar(['tipo' => 'entrada', 'latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseStatusCodeSame(403);
        $detalhe = 'O registro exige estar dentro do raio de uma sede do escritório. Aproxime-se ou informe o trabalho externo.';
        self::assertSame(['success' => false, 'message' => 'Você está fora do raio permitido. ' . $detalhe, 'foraDoRaio' => ['titulo' => 'Você está fora do raio permitido', 'detalhe' => $detalhe, 'trabalhoExterno' => true]], $resposta);
        self::assertSame([['tenant_id' => $semSede->getId(), 'motivo' => 'sem_sede', 'precisao_gps' => '10.00']], $this->semHora($this->recusasDaAna()));
    }

    #[TestDox('§10.3: a 31ª recusa em 10 minutos responde igual e não grava; a batida aceita depois disso entra normalmente')]
    public function testLimiteDeGravacao(): void
    {
        // O pool do limitador zera a cada requisição no teste; este soma as 31, com a mesma regra do ponto_recusas.yaml.
        static::getContainer()->set('limiter.ponto_batida_recusada', new RateLimiterFactory(
            ['id' => 'ponto_batida_recusada', 'policy' => 'sliding_window', 'limit' => 30, 'interval' => '10 minutes'],
            new InMemoryStorage(),
        ));
        $fora = ['tipo' => 'entrada', 'latitude' => self::FORA, 'longitude' => self::LNG, 'precisaoGps' => 10.0];

        for ($i = 1; $i <= 30; ++$i) {
            $this->bater($fora);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertCount(30, $this->recusasDaAna());

        $resposta = $this->bater($fora);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($this->respostaForaDoRaio(), $resposta);
        self::assertCount(30, $this->recusasDaAna(), 'a 31ª recusa não vira linha');

        $this->bater(['tipo' => 'entrada', 'latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->contar('registro_ponto'), 'F1: o limite é da linha da recusa, nunca da batida');
    }

    #[TestDox('R3: a gravação falha e a resposta é a mesma de sempre (403 fora do raio), sem nada gravado')]
    public function testFalhaNaGravacaoNaoMudaAResposta(): void
    {
        static::getContainer()->set(BatidaRecusadaRepository::class, new class (static::getContainer()->get(ManagerRegistry::class)) extends BatidaRecusadaRepository {
            public function gravarEmTransacaoPropria(BatidaRecusada $recusa): void
            {
                throw new \RuntimeException('o banco recusou a linha');
            }
        });

        $resposta = $this->bater(['tipo' => 'entrada', 'latitude' => self::FORA, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($this->respostaForaDoRaio(), $resposta);
        self::assertSame([], $this->recusasDaAna());
    }

    /** @return array<string, mixed> a resposta de hoje para a Ana a 0,01 grau da sede, com a função de trabalho externo (padrão) */
    private function respostaForaDoRaio(): array
    {
        $distancia = number_format(round(CercaDoPonto::distanciaEmMetros(self::FORA, self::LNG, self::LAT, self::LNG)), 0, ',', '.');
        $detalhe = 'A sede mais próxima é Sede Paulista, a ' . $distancia . ' m. O raio permitido é de 100 m. Aproxime-se ou informe o trabalho externo.';

        return [
            'success'    => false,
            'message'    => 'Você está fora do raio permitido. ' . $detalhe,
            'foraDoRaio' => ['titulo' => 'Você está fora do raio permitido', 'detalhe' => $detalhe, 'trabalhoExterno' => true],
        ];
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
     * Bate como a Ana, no escritório do cenário.
     *
     * @param array<string, mixed> $corpo
     *
     * @return array<string, mixed>
     */
    private function bater(array $corpo): array
    {
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);

        return $this->postar($corpo);
    }

    /**
     * @param array<string, mixed> $corpo
     *
     * @return array<string, mixed>
     */
    private function postar(array $corpo): array
    {
        $this->client->request('POST', '/ponto/batida', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax'], content: (string) json_encode($corpo));

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** @return list<array{tenant_id: int, motivo: string, precisao_gps: ?string, ocorrida_em: string}> as recusas da Ana, em ordem */
    private function recusasDaAna(): array
    {
        $linhas = $this->emSemFiltro()->getConnection()->fetchAllAssociative('SELECT tenant_id, motivo, precisao_gps, ocorrida_em FROM ponto_batida_recusada WHERE user_id = ? ORDER BY id', [$this->ana->getId()]);

        return array_map(static fn (array $l): array => [
            'tenant_id'    => (int) $l['tenant_id'],
            'motivo'       => (string) $l['motivo'],
            'precisao_gps' => $l['precisao_gps'] === null ? null : (string) $l['precisao_gps'],
            'ocorrida_em'  => (string) $l['ocorrida_em'],
        ], $linhas);
    }

    /**
     * @param list<array{tenant_id: int, motivo: string, precisao_gps: ?string, ocorrida_em: string}> $linhas
     *
     * @return list<array{tenant_id: int, motivo: string, precisao_gps: ?string}>
     */
    private function semHora(array $linhas): array
    {
        return array_map(static fn (array $l): array => ['tenant_id' => $l['tenant_id'], 'motivo' => $l['motivo'], 'precisao_gps' => $l['precisao_gps']], $linhas);
    }

    /** O agora como o banco guarda (TIMESTAMP(0)): sem fração de segundo. */
    private function agoraEmSegundos(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s');
    }

    private function contar(string $tabela): int
    {
        return (int) $this->emSemFiltro()->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . $tabela . ' WHERE user_id = ?', [$this->ana->getId()]);
    }
}
