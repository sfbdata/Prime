<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\Controller\ConferenciaDoLocalDaBatidaController;
use App\Ponto\Entity\RedeDaSede;
use App\Ponto\Entity\RegistroPonto;
use App\Ponto\Repository\ConferenciaDeLocalRepository;
use App\Ponto\Repository\RedeDaSedeRepository;
use App\Ponto\Service\ChavesDoHmacDoPonto;
use App\Ponto\Service\RedeDoPedido;
use App\Ponto\UseCase\ConferirLocalDaBatidaUseCase;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Spec `ponto-sem-gps-rede-do-escritorio.md` §5: a conferência do local da batida aceita pela rede do escritório
 * (`POST /ponto/batida/{id}/conferencia`). A leitura dentro da sede grava `conferido`, fora grava `divergente` (com o
 * selo "Local divergente" no espelho), a incerta não grava; a batida de outra pessoa, de outro escritório ou que não
 * entrou pela rede é 404; fora do prazo, 422; a segunda conferência, 409.
 *
 * A sede fica em (-23.55, -46.63) com raio de 100 m, como no {@see BatidaSemGpsPelaRedeTest}.
 */
#[CoversClass(ConferenciaDoLocalDaBatidaController::class)]
#[CoversClass(ConferirLocalDaBatidaUseCase::class)]
#[Group('ponto')]
final class ConferenciaDoLocalDaBatidaTest extends JusPrimeWebTestCase
{
    use CenarioDeJustificativaTrait;

    private const LAT = -23.55;
    private const LNG = -46.63;
    private const FORA = -23.56;
    private const IP = '200.160.2.3';
    private const SEGREDO = 'segredo-de-teste';
    private const DENTRO = ['latitude' => self::LAT, 'longitude' => self::LNG, 'precisaoGps' => 12.0];
    private const LONGE = ['latitude' => self::FORA, 'longitude' => self::LNG, 'precisaoGps' => 10.0];
    private const DICA_DO_SELO = 'A localização lida depois da batida ficou fora da área da sede.';

    private KernelBrowser $client;
    private Tenant $escritorio;
    private Sede $sede;
    private User $ana;

    protected function setUp(): void
    {
        if ((int) (new \DateTimeImmutable())->format('Hi') < 15) {
            self::markTestSkipped('Nos primeiros 15 minutos do dia a batida "de hoje" e a de 11 minutos atrás cairiam em ontem.');
        }
        $this->client = static::createClient();
        $this->client->disableReboot();
        static::getContainer()->set(ChavesDoHmacDoPonto::class, new ChavesDoHmacDoPonto(self::SEGREDO));
        $this->instalarCsrfPrevisivel();
        $this->escritorio = $this->escritorio('Escritório Conferência');
        $this->sede = $this->sede($this->escritorio, 'Sede Paulista');
        $this->ana = $this->pessoa('ana');
        $this->vincularColaborador($this->ana, $this->escritorio);
    }

    #[TestDox('K6/V6/V8/V9: a batida pela rede devolve o id; a leitura dentro da sede grava "conferido" com o evento, a batida não muda e o espelho fica sem o selo de local divergente')]
    public function testDentroGravaConferido(): void
    {
        $id = $this->baterPelaRede();
        $antes = $this->batidaNoBanco($id);

        $resposta = $this->conferir($id, self::DENTRO);

        self::assertResponseIsSuccessful();
        self::assertSame(['success' => true, 'data' => ['resultado' => 'conferido']], $resposta);
        self::assertSame([[
            'registro_ponto_id' => $id, 'user_id' => $this->ana->getId(), 'resultado' => 'conferido', 'latitude' => '-23.55000000', 'longitude' => '-46.63000000',
            'precisao_gps' => '12.00', 'distancia_metros' => 0, 'sede_id' => $this->sede->getId(),
        ]], $this->conferencias());
        $eventos = $this->eventos();
        self::assertSame(['batida_registrada', 'batida_aceita_pela_rede', 'local_da_batida_conferido'], array_column($eventos, 'acao'));
        self::assertSame([
            'colaborador_id' => $this->ana->getId(), 'colaborador' => $this->ana->getFullName(), 'registro_id' => $id, 'resultado' => 'conferido',
            'sede_id' => $this->sede->getId(), 'sede' => 'Sede Paulista', 'distancia' => 0,
        ], $eventos[2]['detalhe']);
        self::assertStringNotContainsString(self::IP, (string) json_encode($eventos), 'V8: sem IP na trilha');
        self::assertSame($antes, $this->batidaNoBanco($id), 'V9: a batida não muda');

        $linha = $this->linhaDeHojeNoEspelho();
        self::assertCount(0, $linha->filter(sprintf('td.pe-larga:nth-child(2) > span.pe-tag[title="%s"]', self::DICA_DO_SELO)), 'G3: conferido não tem selo');
        self::assertCount(1, $linha->filter('td.pe-larga:nth-child(2) > span.pe-rede > i.bi.bi-wifi'), 'G3: o dia segue com "Rede do escritório"');
    }

    #[TestDox('V6/V8/G1/G4: a leitura fora da sede grava "divergente" com o evento, e o espelho mostra o selo "Local divergente" na célula da semana, lido junto com as batidas')]
    public function testForaGravaDivergenteComSelo(): void
    {
        $id = $this->baterPelaRede();

        $resposta = $this->conferir($id, self::LONGE);

        self::assertResponseIsSuccessful();
        self::assertSame(['success' => true, 'data' => ['resultado' => 'divergente']], $resposta);
        $conferencia = $this->conferencias();
        self::assertSame(['divergente', $this->sede->getId()], [$conferencia[0]['resultado'], $conferencia[0]['sede_id']]);
        self::assertGreaterThan(1000, $conferencia[0]['distancia_metros']);
        self::assertSame('local_da_batida_divergente', $this->eventos()[2]['acao']);

        $this->client->enableProfiler();
        $linha = $this->linhaDeHojeNoEspelho();
        $selo = $linha->filter(sprintf('td.pe-larga:nth-child(2) > span.pe-tag.pe-tag--info.pe-tag--extra[title="%s"]', self::DICA_DO_SELO));
        self::assertCount(1, $selo);
        self::assertCount(1, $selo->filter('i.bi.bi-geo-alt[aria-hidden="true"]'));
        self::assertSame('Local divergente', trim($selo->text()));
        $this->assertConferenciaSoDentroDasBatidas();
    }

    #[TestDox('V6/K3: a leitura incerta responde 200 "incerta" e não grava; a nova tentativa dentro do prazo é aceita')]
    public function testIncertaNaoGravaENovaTentativaEntra(): void
    {
        $id = $this->baterPelaRede();

        $incerta = $this->conferir($id, ['latitude' => -23.5518, 'longitude' => self::LNG, 'precisaoGps' => 150.0]);

        self::assertResponseIsSuccessful();
        self::assertSame(['success' => true, 'data' => ['resultado' => 'incerta']], $incerta);
        self::assertSame([], $this->conferencias());
        self::assertSame(['batida_registrada', 'batida_aceita_pela_rede'], array_column($this->eventos(), 'acao'));

        self::assertSame(['success' => true, 'data' => ['resultado' => 'conferido']], $this->conferir($id, self::DENTRO));
        self::assertCount(1, $this->conferencias());
    }

    #[TestDox('V7: o pedido que perde a corrida (a checagem não viu a conferência do outro) recebe o 409 pela única do banco, e a transação desfeita não deixa outro evento na trilha')]
    public function testPerdedorDaCorridaNaoGravaEvento(): void
    {
        // Depois de ligada, a checagem de V4 responde "ainda não tem", como no instante em que dois pedidos chegam juntos.
        $cego = new class (static::getContainer()->get(ManagerRegistry::class)) extends ConferenciaDeLocalRepository {
            public bool $naoVe = false;
            public int $vezesSemVer = 0;

            public function existeDaBatida(Tenant $escritorio, int $batidaId): bool
            {
                $this->vezesSemVer += $this->naoVe ? 1 : 0;

                return !$this->naoVe && parent::existeDaBatida($escritorio, $batidaId);
            }
        };
        static::getContainer()->set(ConferenciaDeLocalRepository::class, $cego);
        $id = $this->baterPelaRede();
        $this->conferir($id, self::LONGE);
        self::assertResponseIsSuccessful();
        $cego->naoVe = true;

        $resposta = $this->conferir($id, self::DENTRO);

        self::assertSame(1, $cego->vezesSemVer, 'sanidade: o pedido passou pela checagem cega e foi a única do banco que decidiu');
        self::assertResponseStatusCodeSame(409);
        self::assertSame(['success' => false, 'message' => 'O local desta batida já foi conferido.'], $resposta);
        self::assertSame(['divergente'], array_column($this->conferencias(), 'resultado'));
        self::assertSame(['batida_registrada', 'batida_aceita_pela_rede', 'local_da_batida_divergente'], array_column($this->eventos(), 'acao'));
    }

    #[TestDox('G2: a ficha do colaborador, vista pelo gestor, mostra o selo "Local divergente" no dia da batida')]
    public function testSeloNaFichaDoGestor(): void
    {
        $gestor = $this->pessoa('gestor');
        $this->vincularPrimario($gestor, $this->escritorio);
        $id = $this->baterPelaRede();
        $this->conferir($id, self::LONGE);
        $hoje = new \DateTimeImmutable();

        $this->logarComTenant($this->client, $gestor, $this->escritorio);
        $ficha = $this->client->request('GET', sprintf('/tenant/%d/user/%d/edit-role?tab=ponto&competencia=%s', $this->escritorio->getId(), $this->ana->getId(), $hoje->format('Y-m')));

        self::assertResponseIsSuccessful();
        $linha = $ficha->filter(sprintf('#tab-ponto tr.pe-lin[data-chave-dia="%s"]', $hoje->format('Y-m-d')));
        self::assertCount(1, $linha);
        $selo = $linha->filter(sprintf('td.pe-larga:nth-child(2) > span.pe-tag.pe-tag--info.pe-tag--extra[title="%s"]', self::DICA_DO_SELO));
        self::assertCount(1, $selo);
        self::assertSame('Local divergente', trim($selo->text()));
    }

    #[TestDox('V3: depois de 10 minutos da batida, 422 "O prazo para conferir o local desta batida terminou." e nada gravado')]
    public function testForaDoPrazo(): void
    {
        $id = $this->batidaDireta($this->ana, $this->escritorio, new \DateTime('-11 minutes'));

        $resposta = $this->conferir($id, self::DENTRO);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['success' => false, 'message' => 'O prazo para conferir o local desta batida terminou.'], $resposta);
        self::assertSame([], $this->conferencias());
    }

    #[TestDox('V4: a segunda conferência da mesma batida é 409 "O local desta batida já foi conferido." e não grava outro evento')]
    public function testSegundaTentativa(): void
    {
        $id = $this->baterPelaRede();
        $this->conferir($id, self::LONGE);

        $resposta = $this->conferir($id, self::DENTRO);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(['success' => false, 'message' => 'O local desta batida já foi conferido.'], $resposta);
        self::assertSame(['divergente'], array_column($this->conferencias(), 'resultado'));
        self::assertSame(['batida_registrada', 'batida_aceita_pela_rede', 'local_da_batida_divergente'], array_column($this->eventos(), 'acao'));
    }

    #[TestDox('V1: a batida pela rede de outra pessoa do mesmo escritório é 404, sem dizer que existe')]
    public function testBatidaDeOutraPessoa(): void
    {
        $bia = $this->pessoa('bia');
        $this->vincularColaborador($bia, $this->escritorio);
        $id = $this->batidaDireta($bia, $this->escritorio, new \DateTime('-1 minute'));

        $this->assertNaoEncontrada($this->conferir($id, self::DENTRO));
    }

    #[TestDox('V1: a batida pela rede da própria pessoa em outro escritório é 404 no escritório da sessão')]
    public function testBatidaDeOutroEscritorio(): void
    {
        $outro = $this->escritorio('Escritório Vizinho');
        $this->vincularColaborador($this->ana, $outro);
        $id = $this->batidaDireta($this->ana, $outro, new \DateTime('-1 minute'));

        $this->assertNaoEncontrada($this->conferir($id, self::DENTRO));
    }

    #[TestDox('V2: a batida que entrou pelo GPS, e não pela rede, é 404')]
    public function testBatidaQueNaoFoiPelaRede(): void
    {
        $id = $this->batidaDireta($this->ana, $this->escritorio, new \DateTime('-1 minute'), pelaRede: false);

        $this->assertNaoEncontrada($this->conferir($id, self::DENTRO));
    }

    #[TestDox('V1: o id que não existe (inclusive acima do maior INT) é 404, nunca erro 500')]
    public function testIdQueNaoExiste(): void
    {
        $this->assertNaoEncontrada($this->conferir(2147483647, self::DENTRO));
        $this->assertNaoEncontrada($this->conferir(99999999999, self::DENTRO));
    }

    #[TestDox('V5: a coordenada inválida é 422 com o texto da batida, sem registro')]
    public function testCoordenadaInvalida(): void
    {
        $id = $this->baterPelaRede();

        $resposta = $this->conferir($id, ['latitude' => 'abc', 'longitude' => self::LNG, 'precisaoGps' => 10.0]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['success' => false, 'message' => 'Coordenadas inválidas para registro do ponto.'], $resposta);
        self::assertSame([], $this->conferencias());
    }

    #[TestDox('Sem o token CSRF, a conferência é recusada (403) e nada é gravado')]
    public function testSemCsrf(): void
    {
        $id = $this->baterPelaRede();

        $this->conferir($id, self::DENTRO, csrf: false);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->conferencias());
    }

    #[TestDox('Sem login, 401; sem o módulo do ponto no escritório, 403; nada é gravado')]
    public function testSemLoginESemModulo(): void
    {
        $semModulo = $this->pessoa('sem_modulo');
        $this->vincular($semModulo, $this->escritorio, [], false);
        $id = $this->baterPelaRede();
        $this->client->getCookieJar()->clear();   // sem a sessão
        $this->client->request('POST', '/ponto/batida/' . $id . '/conferencia', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax'], content: (string) json_encode(self::DENTRO));
        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 302]);

        $this->logarComTenant($this->client, $semModulo, $this->escritorio);
        $this->client->request('POST', '/ponto/batida/' . $id . '/conferencia', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax'], content: (string) json_encode(self::DENTRO));
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->conferencias());
    }

    /** @param array<string, mixed> $resposta */
    private function assertNaoEncontrada(array $resposta): void
    {
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['success' => false, 'message' => 'Batida não encontrada.'], $resposta);
        self::assertSame([], $this->conferencias());
    }

    /**
     * G4: o espelho não consulta a conferência por linha. Toda consulta que cita `ponto_conferencia_de_local` é a das
     * batidas efetivas (a conferência vem na mesma consulta).
     */
    private function assertConferenciaSoDentroDasBatidas(): void
    {
        $db = $this->client->getProfile()->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $db);
        $sqls = array_filter(array_column($db->getQueries()['default'] ?? [], 'sql'), static fn (string $sql): bool => str_contains($sql, 'ponto_conferencia_de_local'));
        self::assertNotSame([], $sqls, 'sanidade: o espelho leu a conferência');
        foreach ($sqls as $sql) {
            self::assertStringContainsString('FROM registro_ponto o', $sql, 'a conferência só é lida junto com as batidas');
        }
    }

    /** A batida sem GPS pela rede conhecida do escritório, como a tela envia; devolve o `data.id` da resposta (K6). */
    private function baterPelaRede(): int
    {
        $rede = (string) (new RedeDoPedido(new ChavesDoHmacDoPonto(self::SEGREDO)))->embaralhada(self::IP, (int) $this->escritorio->getId());
        foreach (['-1 day', '-1 minute'] as $quando) {
            static::getContainer()->get(RedeDaSedeRepository::class)->anotarEmTransacaoPropria(new RedeDaSede($this->escritorio, $this->sede, $this->ana, $rede, new \DateTimeImmutable($quando)));
        }
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
        $this->client->request('POST', '/ponto/batida', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax', 'REMOTE_ADDR' => self::IP], content: (string) json_encode(['tipo' => 'entrada']));
        self::assertResponseIsSuccessful();
        $data = (array) (json_decode((string) $this->client->getResponse()->getContent(), true)['data'] ?? []);
        self::assertTrue($data['pelaRede'] ?? null, 'sanidade: entrou pela rede');
        self::assertIsInt($data['id'] ?? null, 'K6: a resposta da batida traz o id');

        return $data['id'];
    }

    /** Uma batida gravada direto, com a hora dada, aceita pela rede (ou não). */
    private function batidaDireta(User $pessoa, Tenant $tenant, \DateTime $quando, bool $pelaRede = true): int
    {
        $batida = (new RegistroPonto())->setUser($pessoa)->setTenant($tenant)->setTipo(RegistroPonto::TIPO_ENTRADA)->setDataHora($quando)->setValidadaPelaRede($pelaRede);
        $this->em()->persist($batida);
        $this->em()->flush();

        return (int) $batida->getId();
    }

    /**
     * Confere como a Ana, no escritório do cenário.
     *
     * @param array<string, mixed> $corpo
     *
     * @return array<string, mixed>
     */
    private function conferir(int $id, array $corpo, bool $csrf = true): array
    {
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
        $cabecalhos = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'] + ($csrf ? ['HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax'] : []);
        $this->client->request('POST', '/ponto/batida/' . $id . '/conferencia', server: $cabecalhos, content: (string) json_encode($corpo));

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function linhaDeHojeNoEspelho(): \Symfony\Component\DomCrawler\Crawler
    {
        $hoje = new \DateTimeImmutable();
        $tela = $this->client->request('GET', '/ponto/?competencia=' . $hoje->format('Y-m'));
        self::assertResponseIsSuccessful();
        $linha = $tela->filter(sprintf('table.pe-tab.pe-resp > tbody > tr.pe-lin[data-chave-dia="%s"]', $hoje->format('Y-m-d')));
        self::assertCount(1, $linha);

        return $linha;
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

    /** @return array<string, mixed> a batida como está no banco */
    private function batidaNoBanco(int $id): array
    {
        return (array) $this->emSemFiltro()->getConnection()->fetchAssociative('SELECT * FROM registro_ponto WHERE id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> as conferências do escritório */
    private function conferencias(): array
    {
        $linhas = $this->emSemFiltro()->getConnection()->fetchAllAssociative(
            'SELECT registro_ponto_id, user_id, resultado, latitude, longitude, precisao_gps, distancia_metros, sede_id FROM ponto_conferencia_de_local WHERE tenant_id = ? ORDER BY id',
            [$this->escritorio->getId()],
        );

        return array_map(static fn (array $l): array => array_map(static fn (mixed $v): mixed => \is_int($v) || $v === null || !is_numeric($v) || str_contains((string) $v, '.') ? $v : (int) $v, $l), $linhas);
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
