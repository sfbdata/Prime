<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Ponto\Controller\PontoController;
use App\Ponto\Entity\HomeOfficeConfig;
use App\Ponto\Entity\RedeDaSede;
use App\Ponto\Repository\RedeDaSedeRepository;
use App\Ponto\Service\ChavesDoHmacDoPonto;
use App\Ponto\Service\FuncoesDoPonto;
use App\Ponto\Service\RedeDoPedido;
use App\Ponto\Service\SedePelaRedeDoPedido;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Spec `ponto-sem-gps-rede-do-escritorio.md` §4.2: a batida sem GPS entra pela rede conhecida de uma sede do
 * escritório, com a sede da rede, sem coordenada, a marca, o evento na trilha e a resposta de sucesso de sempre (R3,
 * R7, R8). Fora disso, o 422 de hoje com a recusa `sem_posicao` (R4), e a posição enviada segue a regra da cerca (R1).
 *
 * A sede fica em (-23.55, -46.63) com raio de 100 m, como no {@see RedeDaSedeNaBatidaTest}.
 */
#[CoversClass(PontoController::class)]
#[CoversClass(SedePelaRedeDoPedido::class)]
#[Group('ponto')]
final class BatidaSemGpsPelaRedeTest extends JusPrimeWebTestCase
{
    use CenarioDeJustificativaTrait;

    private const LAT = -23.55;
    private const LNG = -46.63;
    private const FORA = -23.56;
    private const IP = '200.160.2.3';
    private const SEGREDO = 'segredo-de-teste';
    private const RECUSA = ['success' => false, 'message' => 'Geolocalização é obrigatória para registrar o ponto.'];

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
        $this->escritorio = $this->escritorio('Escritório Rede Conhecida');
        $this->sede = $this->sede($this->escritorio, 'Sede Paulista');
        $this->ana = $this->pessoa('ana');
        $this->vincularColaborador($this->ana, $this->escritorio);
    }

    #[TestDox('R3/R6/R7/R8: sem posição, da rede conhecida, entra na sede da rede, sem coordenada, com a marca, o evento na trilha e a resposta de sucesso; sem recusa e sem anotar rede')]
    public function testSemPosicaoDaRedeConhecidaEntra(): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);

        $resposta = $this->bater(['tipo' => 'entrada', 'precisaoGps' => 12.0]);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['success']);
        self::assertStringStartsWith('Ponto registrado com sucesso!', (string) $resposta['message']);
        self::assertSame('Sede Paulista', $resposta['data']['sede'] ?? null);
        self::assertTrue($resposta['data']['pelaRede'] ?? null);
        self::assertArrayNotHasKey('distancia', $resposta['data']);
        self::assertArrayNotHasKey('trabalhoExterno', $resposta['data']);

        $batida = $this->batidasDaAna();
        self::assertCount(1, $batida);
        self::assertSame([
            'sede_id' => $this->sede->getId(), 'sede_nome_snapshot' => 'Sede Paulista', 'latitude' => null, 'longitude' => null,
            'precisao_gps' => null, 'validada_pela_rede' => true, 'home_office' => false, 'trabalho_externo' => false,
        ], $batida[0]);

        $eventos = $this->eventos();
        self::assertSame(['batida_registrada', 'batida_aceita_pela_rede'], array_column($eventos, 'acao'));
        self::assertTrue($eventos[0]['detalhe']['pela_rede'] ?? null);
        self::assertSame([
            'colaborador_id' => $this->ana->getId(), 'colaborador' => $this->ana->getFullName(), 'registro_id' => $eventos[0]['detalhe']['registro_id'],
            'sede_id' => $this->sede->getId(), 'sede' => 'Sede Paulista',
        ], $eventos[1]['detalhe']);
        self::assertStringNotContainsString(self::IP, (string) json_encode($eventos), 'sem IP na trilha');
        self::assertStringNotContainsString($this->rede($this->escritorio), (string) json_encode($eventos), 'sem a rede na trilha');

        self::assertSame([], $this->recusasDaAna());
        self::assertSame(2, $this->contarRedes(), 'R6: a batida aceita pela rede não anota rede');
    }

    #[TestDox('E1: o dia com a batida aceita pela rede mostra só o ícone da rede no espelho, com "Rede do escritório" na dica, na célula da semana')]
    public function testEspelhoMostraOSelo(): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);
        $this->bater(['tipo' => 'entrada']);
        self::assertResponseIsSuccessful();
        $hoje = new \DateTimeImmutable();

        $tela = $this->client->request('GET', '/ponto/?competencia=' . $hoje->format('Y-m'));

        self::assertResponseIsSuccessful();
        $linha = $tela->filter(sprintf('table.pe-tab.pe-resp > tbody > tr.pe-lin[data-chave-dia="%s"]', $hoje->format('Y-m-d')));
        self::assertCount(1, $linha);
        $selo = $linha->filter('td.pe-larga:nth-child(2) > span.pe-rede.pe-dica[role="img"][tabindex="0"][title="Rede do escritório: batida aceita sem leitura de GPS."]');
        self::assertCount(1, $selo);
        self::assertCount(0, $linha->filter('td.pe-larga:nth-child(2) .pe-tag'), 'sem caixa: só o símbolo (17/12/2026)');
        self::assertCount(1, $selo->filter('i.bi.bi-wifi[aria-hidden="true"]'));
        self::assertSame(['', 'Rede do escritório'], [trim($selo->text()), $selo->attr('aria-label')]);
    }

    #[TestDox('R1: sem a longitude (com a latitude), da rede conhecida, também entra pela rede')]
    public function testSemLongitudeEntraPelaRede(): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);

        $resposta = $this->bater(['tipo' => 'entrada', 'latitude' => self::LAT]);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['data']['pelaRede'] ?? null);
        self::assertNull($this->batidasDaAna()[0]['latitude'], 'a coordenada que veio pela metade não é gravada');
    }

    #[TestDox('R4: a rede vista uma vez só, por uma pessoa só, não é conhecida: o 422 de hoje e a recusa sem_posicao')]
    public function testRedeVistaUmaVezRecusa(): void
    {
        $this->anotar($this->sede, $this->ana, $this->rede($this->escritorio), new \DateTimeImmutable());

        $this->assertRecusaDeHoje($this->bater(['tipo' => 'entrada']));
    }

    #[TestDox('R4/R5: da rede conhecida, mas o pedido chega com IP privado: o 422 de hoje e a recusa sem_posicao')]
    public function testIpPrivadoRecusa(): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);

        $this->assertRecusaDeHoje($this->bater(['tipo' => 'entrada'], '172.18.0.4'));
    }

    #[TestDox('C2/R4: a rede conhecida numa sede de outro escritório não vale aqui: o 422 de hoje e a recusa sem_posicao')]
    public function testRedeDeOutroEscritorioRecusa(): void
    {
        $outro = $this->escritorio('Escritório Vizinho');
        $this->redeConhecida($this->sede($outro, 'Sede Vizinha'), $outro);

        $this->assertRecusaDeHoje($this->bater(['tipo' => 'entrada']));
    }

    #[TestDox('R2: a batida guardada sem internet, sem posição, não entra pela rede, mesmo conhecida: o 422 de hoje e a recusa sem_posicao')]
    public function testFilaSemInternetRecusa(): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);

        $this->assertRecusaDeHoje($this->bater([
            'tipo'         => 'entrada',
            'idEnvio'      => '0c0c0c0c-0000-4000-8000-00000000000c',
            'horaAparelho' => (time() - 60) * 1000,
            'semInternet'  => true,
            'usuarioId'    => $this->ana->getId(),
            'escritorioId' => $this->escritorio->getId(),
        ]));
    }

    #[TestDox('R1: com a posição fora do raio, a rede conhecida não muda nada: o 403 de hoje')]
    public function testComPosicaoForaDoRaioContinuaRecusando(): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);

        $resposta = $this->bater(['tipo' => 'entrada', 'latitude' => self::FORA, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($resposta['success']);
        self::assertSame([], $this->batidasDaAna());
    }

    #[TestDox('R1: com a coordenada inválida, a rede conhecida não muda nada: a recusa de hoje')]
    public function testCoordenadaInvalidaContinuaRecusando(): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);

        $resposta = $this->bater(['tipo' => 'entrada', 'latitude' => 'abc', 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['success' => false, 'message' => 'Coordenadas inválidas para registro do ponto.'], $resposta);
        self::assertSame(['posicao_invalida'], array_column($this->recusasDaAna(), 'motivo'));
    }

    #[TestDox('R5: a falha na consulta da rede é "rede não conhecida": o 422 de hoje e a recusa sem_posicao')]
    public function testFalhaNaConsultaRecusa(): void
    {
        static::getContainer()->set(RedeDaSedeRepository::class, new class (static::getContainer()->get(ManagerRegistry::class)) extends RedeDaSedeRepository {
            public function sedeDaRedeConhecida(Tenant $escritorio, string $rede, \DateTimeImmutable $hoje): ?Sede
            {
                throw new \RuntimeException('o banco caiu');
            }
        });
        $this->redeConhecida($this->sede, $this->escritorio);   // a anotação é a de sempre; só a consulta falha

        $this->assertRecusaDeHoje($this->bater(['tipo' => 'entrada']));
    }

    #[TestDox('E4: o comprovante da batida aceita pela rede diz "Rede do escritório" no local, e não "Geolocalização não exigida"')]
    public function testComprovanteDizRedeDoEscritorio(): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);

        $this->bater(['tipo' => 'entrada']);

        self::assertResponseIsSuccessful();
        $selados = $this->emSemFiltro()->getConnection()->fetchFirstColumn('SELECT dados_assinados FROM ponto_comprovante WHERE tenant_id = ?', [$this->escritorio->getId()]);
        self::assertCount(1, $selados);
        self::assertSame('Rede do escritório', json_decode((string) $selados[0], true)['local'] ?? null);
    }

    #[TestDox('R9: sem posição, com "trabalho externo" e da rede conhecida, entra como batida comum pela rede, sem a marca de trabalho externo')]
    public function testTrabalhoExternoSemPosicaoEntraComoBatidaComumPelaRede(): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);

        $resposta = $this->bater(['tipo' => 'entrada', 'trabalhoExterno' => true, 'justificativaExterna' => 'Audiência no fórum']);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['data']['pelaRede'] ?? null);
        $batida = $this->batidasDaAna();
        self::assertCount(1, $batida);
        self::assertTrue($batida[0]['validada_pela_rede']);
        self::assertFalse($batida[0]['trabalho_externo']);
    }

    #[TestDox('R1: em home office a rede não é consultada: a batida sem posição entra como home office, sem a marca da rede e sem o evento')]
    public function testHomeOfficeNaoConsultaARede(): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);
        $config = new HomeOfficeConfig();
        $config->setUser($this->ana);
        $config->setTenant($this->escritorio);
        $config->setDiasSemana([1, 2, 3, 4, 5, 6, 7]);
        $config->setAtivo(true);
        $this->em()->persist($config);
        $this->em()->flush();

        $resposta = $this->bater(['tipo' => 'entrada']);

        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('pelaRede', $resposta['data']);
        $batida = $this->batidasDaAna();
        self::assertCount(1, $batida);
        self::assertFalse($batida[0]['validada_pela_rede']);
        self::assertTrue($batida[0]['home_office']);
        self::assertSame(['batida_registrada'], array_column($this->eventos(), 'acao'));
    }

    #[TestDox('R1: com a geolocalização desligada a rede não é consultada: a batida sem posição entra sem a marca da rede e sem o evento')]
    public function testGeolocalizacaoDesligadaNaoConsultaARede(): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => FuncoesDoPonto::GEO]) ?? new RecursoEstado(FuncoesDoPonto::GEO);
        $estado->desativar(null, null, null, new \DateTimeImmutable());
        $this->em()->persist($estado);
        $this->em()->flush();

        $resposta = $this->bater(['tipo' => 'entrada']);

        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('pelaRede', $resposta['data']);
        $batida = $this->batidasDaAna();
        self::assertCount(1, $batida);
        self::assertFalse($batida[0]['validada_pela_rede']);
        self::assertSame(['batida_registrada'], array_column($this->eventos(), 'acao'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function latitudesQueNaoSaoAusencia(): iterable
    {
        yield 'texto vazio' => [''];
        yield 'zero' => [0];
        yield 'falso' => [false];
        yield 'lista vazia' => [[]];
    }

    #[DataProvider('latitudesQueNaoSaoAusencia')]
    #[TestDox('R1: latitude presente mas estranha ($_dataName), com a longitude, não é "sem posição": a rede conhecida não deixa entrar')]
    public function testLatitudeEstranhaNaoEntraPelaRede(mixed $latitude): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);

        $resposta = $this->bater(['tipo' => 'entrada', 'latitude' => $latitude, 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertFalse($resposta['success'] ?? true);
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 422]);
        self::assertSame([], $this->batidasDaAna());
    }

    #[TestDox('R3: o mesmo envio repetido da batida pela rede responde "já registrada" e não grava outra batida nem outro evento')]
    public function testEnvioRepetidoPelaRedeNaoGravaDeNovo(): void
    {
        $this->redeConhecida($this->sede, $this->escritorio);
        $corpo = ['tipo' => 'entrada', 'idEnvio' => '0d0d0d0d-0000-4000-8000-00000000000d'];

        $this->bater($corpo);
        self::assertResponseIsSuccessful();
        $repetida = $this->bater($corpo);

        self::assertResponseIsSuccessful();
        self::assertTrue($repetida['data']['jaRegistrada'] ?? false, 'o segundo pedido é o mesmo envio');
        self::assertCount(1, $this->batidasDaAna());
        self::assertSame(['batida_registrada', 'batida_aceita_pela_rede'], array_column($this->eventos(), 'acao'));
    }

    /** @param array<string, mixed> $resposta */
    private function assertRecusaDeHoje(array $resposta): void
    {
        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::RECUSA, $resposta);
        self::assertSame(['sem_posicao'], array_column($this->recusasDaAna(), 'motivo'));
        self::assertSame([], $this->batidasDaAna());
        self::assertSame([], $this->eventos());
    }

    /** A rede do IP do pedido vista na sede em dois dias, pela Ana: conhecida (C1). */
    private function redeConhecida(Sede $sede, Tenant $escritorio): void
    {
        $this->anotar($sede, $this->ana, $this->rede($escritorio), new \DateTimeImmutable('-1 day'));
        $this->anotar($sede, $this->ana, $this->rede($escritorio), new \DateTimeImmutable('-1 minute'));
    }

    private function anotar(Sede $sede, User $pessoa, string $rede, \DateTimeImmutable $quando): void
    {
        static::getContainer()->get(RedeDaSedeRepository::class)->anotarEmTransacaoPropria(new RedeDaSede($sede->getTenant(), $sede, $pessoa, $rede, $quando));
    }

    private function rede(Tenant $escritorio): string
    {
        return (string) (new RedeDoPedido(new ChavesDoHmacDoPonto(self::SEGREDO)))->embaralhada(self::IP, (int) $escritorio->getId());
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

    /** @return list<array<string, mixed>> as batidas da Ana, com a sede, a posição e as marcas */
    private function batidasDaAna(): array
    {
        $linhas = $this->emSemFiltro()->getConnection()->fetchAllAssociative(
            'SELECT sede_id, sede_nome_snapshot, latitude, longitude, precisao_gps, validada_pela_rede, home_office, trabalho_externo FROM registro_ponto WHERE user_id = ? ORDER BY id',
            [$this->ana->getId()],
        );

        return array_map(static fn (array $l): array => ['sede_id' => $l['sede_id'] === null ? null : (int) $l['sede_id']] + $l, $linhas);
    }

    /** @return list<array{motivo: string}> */
    private function recusasDaAna(): array
    {
        /** @var list<array{motivo: string}> $linhas */
        $linhas = $this->emSemFiltro()->getConnection()->fetchAllAssociative('SELECT motivo FROM ponto_batida_recusada WHERE user_id = ? ORDER BY id', [$this->ana->getId()]);

        return $linhas;
    }

    private function contarRedes(): int
    {
        return (int) $this->emSemFiltro()->getConnection()->fetchOne('SELECT COUNT(*) FROM ponto_rede_da_sede');
    }

    /** @return list<array{acao: string, detalhe: array<string, mixed>}> os eventos da trilha do escritório, em ordem */
    private function eventos(): array
    {
        $linhas = $this->emSemFiltro()->getConnection()->fetchAllAssociative(
            'SELECT acao, detalhe FROM ponto_auditoria WHERE tenant_id = ? ORDER BY sequencia',
            [$this->escritorio->getId()],
        );

        return array_map(static fn (array $l): array => ['acao' => (string) $l['acao'], 'detalhe' => (array) json_decode((string) $l['detalhe'], true)], $linhas);
    }
}
