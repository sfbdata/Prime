<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\AssinaturaEletronica\Service\CofreDaSelfie;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\ConfiguracaoGlobal;
use App\Master\Entity\RecursoEstado;
use App\Ponto\Controller\PontoController;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Entity\HomeOfficeConfig;
use App\Ponto\Facial\CadastroFacialRecemFeito;
use App\Ponto\Facial\CofreDoTemplateFacial;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Facial\ResultadoFacial;
use App\Ponto\Service\ChavesDoHmacDoPonto;
use App\Ponto\Service\FotoDaBatidaFacial;
use App\Ponto\Service\FuncoesDoPonto;
use App\Shared\Armazenamento\CategoriaDeArquivo;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\Exception\FalhaDeArmazenamento;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Ponto\Support\MotorFacialDeTeste;
use App\Tests\Shared\Doubles\ArmazenamentoEmMemoriaNoContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * A facial na batida (M19.1, PR 4): `POST /ponto/batida` com `facial: {desafio, quadros}` ou `semFacial: {motivo}`, e a
 * prévia do alerta (`GET /ponto/batida/previa`). A pessoa tem home office liberado (a batida passa sem GPS); o motor é um
 * dublê e o template é cifrado com a chave de teste a partir do mesmo vetor que o dublê devolve.
 */
#[CoversClass(PontoController::class)]
#[Group('ponto')]
final class BatidaComFacialControllerTest extends JusPrimeWebTestCase
{
    use CenarioDeJustificativaTrait;

    private const CHAVE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private KernelBrowser $client;
    private Tenant $escritorio;
    private User $ana;
    private MotorFacialDeTeste $motor;

    protected function setUp(): void
    {
        $_ENV['PONTO_FACIAL_CHAVE'] = $_SERVER['PONTO_FACIAL_CHAVE'] = self::CHAVE;
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfPrevisivel();
        $this->motor = MotorFacialDeTeste::aprovando();
        static::getContainer()->set(MotorFacial::class, $this->motor);
        static::getContainer()->set('limiter.ponto_facial_tentativas', new RateLimiterFactory(
            ['id' => 'ponto_facial_tentativas', 'policy' => 'sliding_window', 'limit' => 5, 'interval' => '10 minutes'],
            new InMemoryStorage(),
        ));
        static::getContainer()->set(ChavesDoHmacDoPonto::class, new ChavesDoHmacDoPonto('segredo-de-teste-do-comprovante'));
        $this->escritorio = $this->escritorio('Escritório Batida Facial');
        $this->ana = $this->pessoa('ana');
        $this->vincularColaborador($this->ana, $this->escritorio);
        $this->homeOffice($this->ana, $this->escritorio);
        $this->facialNoMaster();
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
    }

    protected function tearDown(): void
    {
        unset($_ENV['PONTO_FACIAL_CHAVE'], $_SERVER['PONTO_FACIAL_CHAVE']);
        parent::tearDown();
    }

    #[TestDox('Rosto conferido: a batida grava com o método facial na trilha (" · facial") e no comprovante ("Facial"), e soma a tentativa de sucesso')]
    public function testBatidaFacial(): void
    {
        $this->cadastroComTemplate($this->ana, $this->escritorio);

        $resposta = $this->bater(['facial' => $this->facial()]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame('facial', $resposta['data']['metodo']);
        self::assertSame(1, $this->batidas());
        $batida = $this->eventos('batida_registrada')[0];
        self::assertSame('facial', $batida['metodo']);
        self::assertStringContainsString('"metodo":"facial"', (string) $this->emSemFiltro()->getConnection()->fetchOne('SELECT dados_assinados FROM ponto_comprovante WHERE tenant_id = ?', [$this->escritorio->getId()]));
        $linha = $this->linhaDe($this->ana, $this->escritorio);
        self::assertSame([1, 0, 0], [(int) $linha['tentativas'], (int) $linha['falhas'], (int) $linha['falhas_seguidas']]);
        self::assertSame([], $this->eventos('facial_nao_conferida'));
        self::assertTrue($this->facialDaBatida(), 'a coluna da folha: rosto conferido');
    }

    #[TestDox('Rosto diferente: 422 com o motivo e a falha contada, sem batida e sem o "pelo sistema" (a pessoa tenta de novo)')]
    public function testFalhaContaENaoGrava(): void
    {
        $this->cadastroComTemplate($this->ana, $this->escritorio);
        $this->motor->devolver(ResultadoFacial::aprovado(array_map(static fn (float $v): float => -$v, self::rosto())));

        $resposta = $this->bater(['facial' => $this->facial()]);

        self::assertResponseStatusCodeSame(422);
        self::assertFalse($resposta['success']);
        self::assertSame(['rostos_diferentes', 1, false, false], [$resposta['facial']['motivo'], $resposta['facial']['falhasSeguidas'], $resposta['facial']['semFacial'], $resposta['facial']['batidaNormal']]);
        self::assertNotSame('', $resposta['message']);
        self::assertSame(0, $this->batidas());
        $linha = $this->linhaDe($this->ana, $this->escritorio);
        self::assertSame([1, 1, 1], [(int) $linha['tentativas'], (int) $linha['falhas'], (int) $linha['falhas_seguidas']]);
    }

    #[TestDox('PR 5: o limiar que o Master gravou vale na batida (similaridade 0,5: falha com 0,600 e confere com o padrão)')]
    public function testLimiarDoMasterNaBatida(): void
    {
        $this->cadastroComTemplate($this->ana, $this->escritorio);
        $perpendicular = [];
        foreach (array_chunk(self::rosto(), 2) as [$a, $b]) {
            array_push($perpendicular, -$b, $a);
        }
        $this->motor->devolver(ResultadoFacial::aprovado(array_map(static fn (float $r, float $p): float => $r * 0.5 + $p * sqrt(0.75), self::rosto(), $perpendicular)));
        $configuracao = $this->em()->find(ConfiguracaoGlobal::class, ConfiguracaoGlobal::ID_UNICO) ?? new ConfiguracaoGlobal();
        $configuracao->definirValores(['facialLimiar' => '0.600'], null, new \DateTimeImmutable());
        $this->em()->persist($configuracao);
        $this->em()->flush();

        $resposta = $this->bater(['facial' => $this->facial()]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('rostos_diferentes', $resposta['facial']['motivo']);
        self::assertSame(0, $this->batidas());

        $configuracao = $this->em()->find(ConfiguracaoGlobal::class, ConfiguracaoGlobal::ID_UNICO);
        $configuracao?->definirValores([], null, new \DateTimeImmutable());
        $this->em()->flush();

        $this->bater(['facial' => $this->facial()]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(1, $this->batidas());
    }

    #[TestDox('Motor fora do ar: a batida entra pelo sistema, a resposta diz isso e o evento "Facial não conferida" (indisponivel) fica ligado a ela')]
    public function testIndisponivelGravaPeloSistema(): void
    {
        $this->cadastroComTemplate($this->ana, $this->escritorio);
        $this->motor->devolver(ResultadoFacial::indisponivel());

        $resposta = $this->bater(['facial' => $this->facial()]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('O reconhecimento facial não respondeu: o ponto foi registrado pelo sistema.', $resposta['message']);
        self::assertArrayNotHasKey('metodo', $resposta['data']);
        self::assertArrayNotHasKey('metodo', $this->eventos('batida_registrada')[0]);
        self::assertSame([$this->idDaBatida(), 'indisponivel'], $this->ligacao($this->eventos('facial_nao_conferida')[0]));
        self::assertSame(0, (int) $this->linhaDe($this->ana, $this->escritorio)['falhas'], 'a falha do motor não conta');
        self::assertFalse($this->facialDaBatida(), 'a coluna da folha: sem a facial, com o evento gravado');
    }

    #[TestDox('Decisão (c): obrigatória e cadastro feito pela câmera; a batida logo depois entra pelo sistema, sem evento; a seguinte já pede a facial')]
    public function testObrigatoriaLogoDepoisDoCadastro(): void
    {
        $this->obrigatoria();
        $this->autorizadoSemTemplate($this->ana, $this->escritorio);

        $this->cadastrarPelaCamera();
        $resposta = $this->baterComo('entrada', []);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertNotSame('facial', $resposta['data']['metodo'] ?? null);
        self::assertSame(1, $this->batidas());
        self::assertSame([], $this->eventos('facial_nao_conferida'));
        self::assertArrayNotHasKey('metodo', $this->eventos('batida_registrada')[0]);
        self::assertStringContainsString('"metodo":"sistema"', (string) $this->emSemFiltro()->getConnection()->fetchOne('SELECT dados_assinados FROM ponto_comprovante WHERE tenant_id = ?', [$this->escritorio->getId()]), 'o comprovante da 1ª batida depois do cadastro sai como Sistema');
        self::assertNull($this->facialDaBatida(), 'a coluna da folha: a 1ª batida depois do cadastro é sem facial');

        $recusa = $this->baterComo('repouso', []);
        self::assertResponseStatusCodeSame(422);
        self::assertTrue($recusa['facialObrigatoria'], 'a marca é de uso único');
        self::assertSame(1, $this->batidas());
    }

    #[TestDox('Decisão (c): a marca do cadastro não vale vencida (mais de 90 s), nem para outra pessoa, nem em outro escritório da mesma sessão')]
    public function testMarcaDoCadastroNaoValeForaDoCaso(): void
    {
        // O escritório B antes de qualquer requisição (depois dela, as entidades do cenário saem do EntityManager).
        $outro = $this->escritorio('Escritório B Marca');
        $this->vincularColaborador($this->ana, $outro);
        $this->homeOffice($this->ana, $outro);
        $this->cadastroComTemplate($this->ana, $outro);
        $configuracao = new ConfiguracaoDoPonto($outro);
        $configuracao->definirOpcoesDaFacial(true, false, 12, $this->ana, new \DateTimeImmutable());
        $this->em()->persist($configuracao);
        $this->em()->flush();
        $this->obrigatoria();
        $this->autorizadoSemTemplate($this->ana, $this->escritorio);
        $this->cadastrarPelaCamera();

        // Vencida: o mesmo cadastro, 91 s depois.
        $this->mexerNaMarca(static fn (array $marca): array => ['criado' => $marca['criado'] - CadastroFacialRecemFeito::VALIDADE_EM_SEGUNDOS - 1] + $marca);
        self::assertTrue($this->baterComo('entrada', [])['facialObrigatoria'] ?? false);
        self::assertResponseStatusCodeSame(422);

        // Outra pessoa: a marca de outro id na sessão da Ana.
        $this->cadastrarDeNovo();
        $this->mexerNaMarca(static fn (array $marca): array => ['pessoa' => $marca['pessoa'] + 1] + $marca);
        self::assertTrue($this->baterComo('entrada', [])['facialObrigatoria'] ?? false);
        self::assertResponseStatusCodeSame(422);

        // Outro escritório: o cadastro no A não passa a batida no B (obrigatória, com template), na mesma sessão.
        $this->cadastrarDeNovo();
        $sessao = $this->client->getSession();
        self::assertNotNull($sessao);
        $sessao->set('current_tenant_id', $outro->getId());
        $sessao->save();
        self::assertTrue($this->baterComo('entrada', [])['facialObrigatoria'] ?? false);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->batidas());
    }

    #[TestDox('Facial obrigatória: sem facial nem motivo, 422 facialObrigatoria e nada grava; sem câmera, a batida entra com o evento ligado')]
    public function testObrigatoria(): void
    {
        $this->cadastroComTemplate($this->ana, $this->escritorio);
        $this->obrigatoria();

        $recusa = $this->bater([]);
        self::assertResponseStatusCodeSame(422);
        self::assertTrue($recusa['facialObrigatoria']);
        self::assertSame(0, $this->batidas());

        $this->bater(['semFacial' => ['motivo' => 'sem_camera']]);
        self::assertResponseIsSuccessful();
        self::assertSame([$this->idDaBatida(), 'sem_camera'], $this->ligacao($this->eventos('facial_nao_conferida')[0]));
        self::assertFalse($this->facialDaBatida());
    }

    #[TestDox('Facial obrigatória e a batida da fila sem internet: entra pelo sistema como `sem_internet`, mesmo sem o campo')]
    public function testObrigatoriaNaFilaSemInternet(): void
    {
        $this->cadastroComTemplate($this->ana, $this->escritorio);
        $this->obrigatoria();

        $this->bater([
            'idEnvio' => '7c1e2d3f-4a5b-4c6d-8e7f-9a0b1c2d3e4f',
            'horaAparelho' => (new \DateTimeImmutable('-1 minute'))->getTimestamp() * 1000,
            'semInternet' => true,
            'usuarioId' => $this->ana->getId(),
            'escritorioId' => $this->escritorio->getId(),
        ]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([$this->idDaBatida(), 'sem_internet'], $this->ligacao($this->eventos('facial_nao_conferida')[0]));
        self::assertFalse($this->facialDaBatida());
    }

    #[TestDox('Obrigatória não vale para quem não tem template: a batida de sempre, sem evento')]
    public function testObrigatoriaSemTemplate(): void
    {
        $this->obrigatoria();

        $this->bater([]);

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->batidas());
        self::assertSame([], $this->eventos('facial_nao_conferida'));
        self::assertNull($this->facialDaBatida(), 'a batida de sempre: sem facial');
    }

    #[TestDox('Coluna facial_conferida coerente com o evento: sem câmera e sem cadastro, a batida entra com a coluna nula e sem evento')]
    public function testColunaNulaSemCadastro(): void
    {
        $this->bater(['semFacial' => ['motivo' => 'sem_camera']]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(1, $this->batidas());
        self::assertSame([], $this->eventos('facial_nao_conferida'));
        self::assertNull($this->facialDaBatida(), 'sem cadastro, o evento não entra: nunca false sem evento');
    }

    #[TestDox('Coluna facial_conferida coerente com o evento: com a facial desligada no Master, o semFacial é a batida de sempre (coluna nula, sem evento)')]
    public function testColunaNulaComAFacialDesligada(): void
    {
        $this->cadastroComTemplate($this->ana, $this->escritorio);
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => FuncoesDoPonto::FACIAL]);
        self::assertNotNull($estado);
        $estado->desativar(null, null, null, new \DateTimeImmutable());
        $this->em()->flush();

        $this->bater(['semFacial' => ['motivo' => 'recusa']]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(1, $this->batidas());
        self::assertSame([], $this->eventos('facial_nao_conferida'));
        self::assertNull($this->facialDaBatida());
    }

    #[TestDox('"Registrar sem facial" na batida: com menos de 3 falhas, 422 e nada grava; com 3, grava com o evento ligado e zera as falhas seguidas')]
    public function testSemFacialPorFalhas(): void
    {
        $cadastro = $this->cadastroComTemplate($this->ana, $this->escritorio, falhas: 2);

        $recusa = $this->bater(['semFacial' => ['motivo' => 'falhas']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('sem_falhas', $recusa['facial']['motivo']);
        self::assertSame(0, $this->batidas());
        self::assertSame([], $this->eventos('facial_nao_conferida'));

        $this->emSemFiltro()->getConnection()->executeStatement('UPDATE ponto_cadastro_facial SET falhas_seguidas = 3 WHERE id = ?', [$cadastro->getId()]);
        $this->bater(['semFacial' => ['motivo' => 'falhas']]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([$this->idDaBatida(), 'falhas'], $this->ligacao($this->eventos('facial_nao_conferida')[0]));
        self::assertSame(0, (int) $this->linhaDe($this->ana, $this->escritorio)['falhas_seguidas']);
        self::assertFalse($this->facialDaBatida(), 'a coluna da folha: "Registrar sem facial" com o evento gravado');
    }

    #[TestDox('"Registrar sem facial" zera as falhas: um segundo `falhas` logo depois é recusado (422 sem_falhas), e 3 falhas novas o liberam de novo')]
    public function testSemFacialZeraAsFalhasEAsNovasLiberam(): void
    {
        $this->cadastroComTemplate($this->ana, $this->escritorio, falhas: 3);

        $this->baterComo('entrada', ['semFacial' => ['motivo' => 'falhas']]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(0, (int) $this->linhaDe($this->ana, $this->escritorio)['falhas_seguidas']);

        $recusa = $this->baterComo('repouso', ['semFacial' => ['motivo' => 'falhas']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('sem_falhas', $recusa['facial']['motivo']);
        self::assertSame(1, $this->batidas());

        $this->motor->devolver(ResultadoFacial::aprovado(array_map(static fn (float $v): float => -$v, self::rosto())));
        for ($i = 1; $i <= 3; ++$i) {
            $falha = $this->baterComo('repouso', ['facial' => $this->facial()]);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(['rostos_diferentes', $i, $i >= 3], [$falha['facial']['motivo'], $falha['facial']['falhasSeguidas'], $falha['facial']['semFacial']]);
        }

        $this->baterComo('repouso', ['semFacial' => ['motivo' => 'falhas']]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(2, $this->batidas());
        self::assertCount(2, $this->eventos('facial_nao_conferida'));
        self::assertSame(0, (int) $this->linhaDe($this->ana, $this->escritorio)['falhas_seguidas']);
    }

    #[TestDox('Outro escritório: o cadastro com template do escritório B não confere a batida no A (422 com a batida pelo sistema, sem motor)')]
    public function testCadastroDeOutroEscritorioNaoConfere(): void
    {
        $outro = $this->escritorio('Escritório B');
        $this->vincularColaborador($this->ana, $outro);
        $this->cadastroComTemplate($this->ana, $outro);
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);

        $resposta = $this->bater(['facial' => $this->facial()]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['sem_cadastro', true], [$resposta['facial']['motivo'], $resposta['facial']['batidaNormal']]);
        self::assertSame([], $this->motor->chamadas);
        self::assertSame(0, $this->batidas());
        self::assertSame(0, (int) $this->linhaDe($this->ana, $outro)['tentativas']);
    }

    #[TestDox('Prévia do alerta: só leitura (alerta nulo sem nada para avisar, nenhuma batida nem evento); 401 sem login, 403 sem módulo, 422 com tipo inválido')]
    public function testPrevia(): void
    {
        $semModulo = $this->pessoa('sem-modulo');
        $this->vincular($semModulo, $this->escritorio, [], false);
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
        $this->client->request('GET', '/ponto/batida/previa?tipo=entrada', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame(['alerta' => null], $this->json());
        self::assertSame(0, $this->batidas());
        self::assertSame(0, (int) $this->emSemFiltro()->getConnection()->fetchOne('SELECT COUNT(*) FROM ponto_auditoria WHERE tenant_id = ?', [$this->escritorio->getId()]));

        $this->client->request('GET', '/ponto/batida/previa?tipo=almoco', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);

        $this->logarComTenant($this->client, $semModulo, $this->escritorio);
        $this->client->request('GET', '/ponto/batida/previa?tipo=entrada', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/ponto/batida/previa?tipo=entrada', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertTrue($this->client->getResponse()->isRedirection() || \in_array($this->client->getResponse()->getStatusCode(), [401, 403], true), 'sem login não lê nada');
    }

    #[TestDox('Foto da batida (item 6): com a opção marcada, o primeiro quadro sai cifrado em ponto-facial/<escritório>/AAAA-MM-r<batida>.cifrado')]
    public function testFotoGuardadaComAOpcao(): void
    {
        $disco = ArmazenamentoEmMemoriaNoContainer::instalarEm(static::getContainer());
        $cofre = new CofreDaSelfie(str_repeat('ab', 32));
        static::getContainer()->set(CofreDaSelfie::class, $cofre);
        $this->opcoesDaFoto(true);
        $this->cadastroComTemplate($this->ana, $this->escritorio);
        $facial = $this->facial();

        $this->bater(['facial' => $facial]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $fotos = $this->fotosGravadas($disco);
        self::assertCount(1, $fotos);
        self::assertSame((int) $this->escritorio->getId(), $fotos[0]->escopo->tenantIdObrigatorio());
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-r' . $this->idDaBatida() . '\.cifrado$/', $fotos[0]->nome);
        $gravado = $disco->memoria->ler($fotos[0]);
        self::assertStringStartsNotWith("\xFF\xD8\xFF", $gravado, 'a foto não sai em claro');
        self::assertSame(base64_decode($facial['quadros'][0], true), $cofre->decifrarComContexto($gravado, FotoDaBatidaFacial::contexto((int) $this->escritorio->getId(), $this->idDaBatida())));
    }

    #[TestDox('Foto da batida (item 6): sem a opção marcada, a batida facial entra e nada é gravado')]
    public function testSemAOpcaoNenhumaFoto(): void
    {
        $disco = ArmazenamentoEmMemoriaNoContainer::instalarEm(static::getContainer());
        static::getContainer()->set(CofreDaSelfie::class, new CofreDaSelfie(str_repeat('ab', 32)));
        $this->opcoesDaFoto(false);
        $this->cadastroComTemplate($this->ana, $this->escritorio);

        $resposta = $this->bater(['facial' => $this->facial()]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame('facial', $resposta['data']['metodo']);
        self::assertSame([], $this->fotosGravadas($disco));
    }

    #[TestDox('Foto da batida (item 6): o disco falhando ao guardar a foto não perde a batida (200, uma batida facial)')]
    public function testFalhaAoGuardarAFotoNaoPerdeABatida(): void
    {
        $disco = ArmazenamentoEmMemoriaNoContainer::instalarEm(static::getContainer());
        $disco->memoria->falhaAoGravar = new FalhaDeArmazenamento('disco cheio');
        static::getContainer()->set(CofreDaSelfie::class, new CofreDaSelfie(str_repeat('ab', 32)));
        $this->opcoesDaFoto(true);
        $this->cadastroComTemplate($this->ana, $this->escritorio);

        $resposta = $this->bater(['facial' => $this->facial()]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame('facial', $resposta['data']['metodo']);
        self::assertSame(1, $this->batidas());
        self::assertSame([], $this->fotosGravadas($disco));
    }

    /** @return list<ChaveDeArquivo> */
    private function fotosGravadas(ArmazenamentoEmMemoriaNoContainer $disco): array
    {
        return array_values(array_filter($disco->memoria->gravadas, static fn (ChaveDeArquivo $c): bool => $c->categoria === CategoriaDeArquivo::PONTO_FOTO_FACIAL));
    }

    private function opcoesDaFoto(bool $guardaFoto): void
    {
        $configuracao = new ConfiguracaoDoPonto($this->escritorio);
        $configuracao->definirOpcoesDaFacial(false, $guardaFoto, 12, $this->ana, new \DateTimeImmutable());
        $this->em()->persist($configuracao);
        $this->em()->flush();
    }

    /** @return list<float> */
    private static function rosto(): array
    {
        return array_map(static fn (int $i): float => cos($i) / 4, range(0, 127));
    }

    private function cadastroComTemplate(User $pessoa, Tenant $escritorio, int $falhas = 0): CadastroFacialDoPonto
    {
        $cadastro = CadastroFacialDoPonto::autorizado($escritorio, $pessoa, 1, null, null, new \DateTimeImmutable());
        $cadastro->gravarTemplate((new CofreDoTemplateFacial(self::CHAVE))->cifrar(self::rosto(), $escritorio, $pessoa), 1, CadastroFacialDoPonto::MODELO_SFACE);
        for ($i = 0; $i < $falhas; ++$i) {
            $cadastro->registrarTentativa(false);
        }
        $this->em()->persist($cadastro);
        $this->em()->flush();

        return $cadastro;
    }

    private function obrigatoria(): void
    {
        $configuracao = new ConfiguracaoDoPonto($this->escritorio);
        $configuracao->definirOpcoesDaFacial(true, false, 12, $this->ana, new \DateTimeImmutable());
        $this->em()->persist($configuracao);
        $this->em()->flush();
    }

    /** @return array{desafio: string, quadros: list<string>} */
    private function facial(): array
    {
        $this->client->request('POST', '/ponto/facial/desafio', server: $this->ajax());
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return ['desafio' => (string) $this->json()['id'], 'quadros' => array_fill(0, 6, base64_encode("\xFF\xD8\xFF" . str_repeat('a', 100)))];
    }

    /**
     * @param array<string, mixed> $corpo
     *
     * @return array<string, mixed>
     */
    private function bater(array $corpo): array
    {
        $this->client->request('POST', '/ponto/batida', server: $this->ajax(), content: json_encode(['tipo' => 'entrada'] + $corpo, \JSON_THROW_ON_ERROR));

        return $this->json();
    }

    /**
     * @param array<string, mixed> $corpo
     *
     * @return array<string, mixed>
     */
    private function baterComo(string $tipo, array $corpo): array
    {
        $this->client->request('POST', '/ponto/batida', server: $this->ajax(), content: json_encode(['tipo' => $tipo] + $corpo, \JSON_THROW_ON_ERROR));

        return $this->json();
    }

    private function autorizadoSemTemplate(User $pessoa, Tenant $escritorio): void
    {
        $this->em()->persist(CadastroFacialDoPonto::autorizado($escritorio, $pessoa, 1, null, null, new \DateTimeImmutable()));
        $this->em()->flush();
    }

    /** O cadastro pela câmera (`POST /ponto/facial/cadastrar`), com um desafio novo. */
    private function cadastrarPelaCamera(): void
    {
        $facial = $this->facial();
        $this->client->request('POST', '/ponto/facial/cadastrar', server: $this->ajax(), content: json_encode($facial, \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertIsArray($this->client->getSession()?->get(CadastroFacialRecemFeito::CHAVE_DA_SESSAO));
    }

    /** O template já existe: a marca volta só pela sessão, como o cadastro a deixa (o `cadastrar` recusaria `ja_cadastrado`). */
    private function cadastrarDeNovo(): void
    {
        $sessao = $this->client->getSession();
        self::assertNotNull($sessao);
        $sessao->set(CadastroFacialRecemFeito::CHAVE_DA_SESSAO, ['escritorio' => (int) $this->escritorio->getId(), 'pessoa' => (int) $this->ana->getId(), 'criado' => time()]);
        $sessao->save();
    }

    /** @param \Closure(array<string, int>): array<string, int> $mudar */
    private function mexerNaMarca(\Closure $mudar): void
    {
        $sessao = $this->client->getSession();
        self::assertNotNull($sessao);
        $marca = $sessao->get(CadastroFacialRecemFeito::CHAVE_DA_SESSAO);
        self::assertIsArray($marca);
        $sessao->set(CadastroFacialRecemFeito::CHAVE_DA_SESSAO, $mudar($marca));
        $sessao->save();
    }

    private function homeOffice(User $pessoa, Tenant $escritorio): void
    {
        $config = new HomeOfficeConfig();
        $config->setUser($pessoa);
        $config->setTenant($escritorio);
        $config->setDiasSemana([1, 2, 3, 4, 5, 6, 7]);
        $config->setAtivo(true);
        $this->em()->persist($config);
        $this->em()->flush();
    }

    private function facialNoMaster(): void
    {
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => FuncoesDoPonto::FACIAL]) ?? new RecursoEstado(FuncoesDoPonto::FACIAL);
        $estado->reativar(null, new \DateTimeImmutable());
        $this->em()->persist($estado);
        $this->em()->flush();
    }

    /** @return array<string, string> */
    private function ajax(): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax'];
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function batidas(): int
    {
        return (int) $this->emSemFiltro()->getConnection()->fetchOne('SELECT COUNT(*) FROM registro_ponto WHERE tenant_id = ?', [$this->escritorio->getId()]);
    }

    /** A coluna facial_conferida da última batida do escritório (true, false ou null). */
    private function facialDaBatida(): ?bool
    {
        $linha = $this->emSemFiltro()->getConnection()->fetchAssociative('SELECT facial_conferida FROM registro_ponto WHERE tenant_id = ? ORDER BY id DESC LIMIT 1', [$this->escritorio->getId()]);
        self::assertIsArray($linha, 'há batida');

        return $linha['facial_conferida'] === null ? null : (bool) $linha['facial_conferida'];
    }

    private function idDaBatida(): int
    {
        return (int) $this->emSemFiltro()->getConnection()->fetchOne('SELECT id FROM registro_ponto WHERE tenant_id = ? ORDER BY id DESC LIMIT 1', [$this->escritorio->getId()]);
    }

    /** @return list<array<string, mixed>> os detalhes dos eventos da ação, em ordem */
    private function eventos(string $acao): array
    {
        $linhas = $this->emSemFiltro()->getConnection()->fetchFirstColumn('SELECT detalhe FROM ponto_auditoria WHERE tenant_id = ? AND acao = ? ORDER BY sequencia', [$this->escritorio->getId(), $acao]);

        return array_map(static fn (mixed $d): array => (array) json_decode((string) $d, true), $linhas);
    }

    /**
     * @param array<string, mixed> $detalhe
     *
     * @return array{int, string}
     */
    private function ligacao(array $detalhe): array
    {
        return [(int) $detalhe['registro_id'], (string) $detalhe['motivo']];
    }

    /** @return array<string, mixed>|null */
    private function linhaDe(User $pessoa, Tenant $escritorio): ?array
    {
        $linha = $this->emSemFiltro()->getConnection()->fetchAssociative('SELECT * FROM ponto_cadastro_facial WHERE tenant_id = ? AND user_id = ?', [$escritorio->getId(), $pessoa->getId()]);

        return $linha === false ? null : $linha;
    }
}
