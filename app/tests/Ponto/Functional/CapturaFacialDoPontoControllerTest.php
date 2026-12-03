<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Ponto\Controller\CapturaFacialDoPontoController;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Facial\DesafioDaFacial;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Facial\ResultadoFacial;
use App\Ponto\Service\FuncoesDoPonto;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Ponto\Support\MotorFacialDeTeste;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * O cadastro facial pela câmera (M19.1, PR 3): `POST /ponto/facial/{desafio,pose,cadastrar,nao-conferida}`. Pessoa e
 * escritório são os da sessão; o desafio vale uma vez; o motor é um dublê (nenhum pedido sai).
 */
#[CoversClass(CapturaFacialDoPontoController::class)]
#[Group('ponto')]
final class CapturaFacialDoPontoControllerTest extends JusPrimeWebTestCase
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
        $this->escritorio = $this->escritorio('Escritório Captura');
        $this->ana = $this->pessoa('ana');
        $this->vincularColaborador($this->ana, $this->escritorio);
        $this->facialNoMaster(true);
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
    }

    protected function tearDown(): void
    {
        unset($_ENV['PONTO_FACIAL_CHAVE'], $_SERVER['PONTO_FACIAL_CHAVE']);
        parent::tearDown();
    }

    #[TestDox('Sem login: o desafio e o cadastro não passam')]
    public function testSemLogin(): void
    {
        $this->client->getCookieJar()->clear();

        foreach (['desafio', 'pose', 'cadastrar', 'nao-conferida'] as $rota) {
            $this->client->request('POST', '/ponto/facial/' . $rota, server: $this->ajax());
            self::assertTrue($this->client->getResponse()->isRedirection() || \in_array($this->client->getResponse()->getStatusCode(), [401, 403], true), $rota);
        }
        self::assertSame([], $this->motor->chamadas);
    }

    #[TestDox('Sem o módulo do ponto: 403 antes do CSRF, e o motor não é chamado')]
    public function testSemModulo(): void
    {
        $sem = $this->pessoa('sem_modulo');
        $this->vincular($sem, $this->escritorio, [], false);
        $this->logarComTenant($this->client, $sem, $this->escritorio);

        foreach (['desafio', 'pose', 'cadastrar', 'nao-conferida'] as $rota) {
            $this->client->request('POST', '/ponto/facial/' . $rota, server: $this->ajax('errado'));
            self::assertResponseStatusCodeSame(403, $rota);
        }
        self::assertSame([], $this->motor->chamadas);
    }

    #[TestDox('CSRF inválido: 403 e nada grava')]
    public function testCsrfInvalido(): void
    {
        $this->client->request('POST', '/ponto/facial/desafio', server: $this->ajax('errado'));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/ponto/facial/cadastrar', server: $this->ajax('errado'), content: json_encode(['desafio' => 'x', 'quadros' => $this->quadros()], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(403);
        $this->pose($this->sortear()['id'], token: 'errado');
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->motor->poses);
        self::assertSame(0, $this->linhas());
    }

    #[TestDox('Master desligado: desafio e cadastro recusam e nada grava')]
    public function testMasterDesligado(): void
    {
        $desafio = $this->sortear();
        $this->facialNoMaster(false);
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);

        $this->client->request('POST', '/ponto/facial/desafio', server: $this->ajax());
        self::assertResponseStatusCodeSame(422);
        // O motivo vai à tela: com a facial desligada ela sai da tela e a batida volta a ser a de sempre.
        self::assertSame('desligada', $this->json()['motivo']);
        $this->cadastrar($desafio['id']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('desligada', $this->json()['motivo']);
        self::assertSame(0, $this->linhas());
    }

    #[TestDox('Desafio devolve id e o lado (esquerda ou direita), só na sessão')]
    public function testDesafio(): void
    {
        $desafio = $this->sortear();

        self::assertContains($desafio['lado'], ['esquerda', 'direita']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32,}$/', $desafio['id']);
        self::assertSame(12, $desafio['quadros'], 'sem ajuste do Master, os 12 de sempre');
    }

    #[TestDox('Cadastro com desafio válido: grava o template cifrado, conta a tentativa e entrega o lado ao motor')]
    public function testCadastroGrava(): void
    {
        $this->autorizar();
        $desafio = $this->sortear();

        $this->cadastrar($desafio['id']);

        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['ok']);
        self::assertSame('autorizado', $this->json()['situacao']);
        self::assertSame($desafio['lado'], $this->motor->chamadas[0]['lado']);
        $linha = $this->linhaDe($this->ana, $this->escritorio);
        self::assertNotNull($linha['template_cifrado']);
        self::assertSame(1, (int) $linha['tentativas']);
    }

    #[TestDox('O desafio é de uso único: o segundo uso dá 422 desafio_vencido e o motor não é chamado de novo')]
    public function testDesafioUmaVez(): void
    {
        $this->autorizar();
        $desafio = $this->sortear();
        $this->cadastrar($desafio['id']);
        self::assertResponseIsSuccessful();

        $this->cadastrar($desafio['id']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('desafio', $this->json()['motivo']);
        self::assertCount(1, $this->motor->chamadas);
    }

    #[TestDox('Desafio inexistente ou de outro id: 422 e nada grava')]
    public function testDesafioOutroId(): void
    {
        $this->autorizar();
        $this->sortear();

        $this->cadastrar(str_repeat('0', 32));

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->motor->chamadas);
    }

    #[TestDox('Quem recusou a facial não cadastra: 422 e o motor não é chamado')]
    public function testRecusadoNaoCadastra(): void
    {
        $this->client->request('POST', '/ponto/facial/recusar', server: $this->ajax());
        $desafio = $this->sortear();

        $this->cadastrar($desafio['id']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->motor->chamadas);
        self::assertNull($this->linhaDe($this->ana, $this->escritorio)['template_cifrado']);
    }

    #[TestDox('Quem já tem template não cadastra de novo (PR 3: ponto único)')]
    public function testJaTemTemplate(): void
    {
        $cadastro = CadastroFacialDoPonto::autorizado($this->escritorio, $this->ana, 1, null, null, new \DateTimeImmutable());
        $cadastro->gravarTemplate('x', 1, CadastroFacialDoPonto::MODELO_SFACE);
        $this->em()->persist($cadastro);
        $this->em()->flush();
        $desafio = $this->sortear();

        $this->cadastrar($desafio['id']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('ja_cadastrado', $this->json()['motivo']);
        self::assertSame([], $this->motor->chamadas);
    }

    #[TestDox('Motor fora do ar: 503 com batidaNormal e sem contar falha')]
    public function testMotorForaDoAr(): void
    {
        $this->autorizar();
        $this->motor->devolver(ResultadoFacial::indisponivel());
        $desafio = $this->sortear();

        $this->cadastrar($desafio['id']);

        self::assertResponseStatusCodeSame(503);
        self::assertTrue($this->json()['batidaNormal']);
        self::assertSame(0, (int) $this->linhaDe($this->ana, $this->escritorio)['falhas_seguidas']);
    }

    #[TestDox('Rosto recusado: 422 com título, detalhe, falhas seguidas, e na terceira oferece o registro sem facial')]
    public function testRecusadoContaFalhas(): void
    {
        $this->autorizar();
        $this->motor->devolver(ResultadoFacial::recusado(ResultadoFacial::MOTIVO_DESAFIO_NAO_CUMPRIDO));

        for ($i = 1; $i <= 3; ++$i) {
            $this->cadastrar($this->sortear()['id']);
            self::assertResponseStatusCodeSame(422);
            self::assertSame($i, $this->json()['falhasSeguidas']);
            self::assertSame($i >= 3, $this->json()['semFacial']);
        }

        $this->client->request('POST', '/ponto/facial/nao-conferida', server: $this->ajax());
        self::assertResponseIsSuccessful();
        self::assertNotContains('facial_nao_conferida', array_column($this->trilha(), 'acao'), 'o evento entra na batida (PR 4)');
    }

    #[TestDox('"Registrar sem facial" depois de 3 falhas: o 200 só confere; nada grava e as falhas seguidas ficam (o evento e o zerar vão com a batida, PR 4)')]
    public function testNaoConferidaSoConfere(): void
    {
        $this->autorizar();
        $this->motor->devolver(ResultadoFacial::recusado(ResultadoFacial::MOTIVO_DESAFIO_NAO_CUMPRIDO));
        for ($i = 1; $i <= 3; ++$i) {
            $this->cadastrar($this->sortear()['id']);
        }
        self::assertSame(3, (int) $this->linhaDe($this->ana, $this->escritorio)['falhas_seguidas']);

        foreach ([1, 2] as $vez) {
            $this->client->request('POST', '/ponto/facial/nao-conferida', server: $this->ajax());
            self::assertResponseIsSuccessful();
            self::assertSame('autorizado', $this->json()['situacao']);
        }

        $linha = $this->linhaDe($this->ana, $this->escritorio);
        self::assertSame([3, 3, 3], [(int) $linha['falhas_seguidas'], (int) $linha['falhas'], (int) $linha['tentativas']]);
        self::assertNotContains('facial_nao_conferida', array_column($this->trilha(), 'acao'));
    }

    #[TestDox('"Registrar sem facial" antes das 3 falhas é recusado e a trilha não ganha o evento')]
    public function testNaoConferidaSemFalhas(): void
    {
        $this->autorizar();

        $this->client->request('POST', '/ponto/facial/nao-conferida', server: $this->ajax());

        self::assertResponseStatusCodeSame(422);
        self::assertNotContains('facial_nao_conferida', array_column($this->trilha(), 'acao'));
    }

    #[TestDox('Quadros fora da forma (poucos, não JPEG): 422 e o motor não é chamado')]
    public function testQuadrosInvalidos(): void
    {
        $this->autorizar();
        $desafio = $this->sortear();

        $this->cadastrar($desafio['id'], \array_slice($this->quadros(), 0, 3));
        self::assertResponseStatusCodeSame(422);
        $this->cadastrar($desafio['id'], array_fill(0, 6, base64_encode('nao é jpeg')));
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->motor->chamadas);
    }

    #[TestDox('Sexta tentativa em 10 minutos: 429 com batidaNormal')]
    public function testLimite(): void
    {
        // O armazenamento do pool de teste zera a cada requisição: com o de memória, o limite vale entre elas.
        static::getContainer()->set('limiter.ponto_facial_tentativas', new RateLimiterFactory(
            ['id' => 'ponto_facial_tentativas', 'policy' => 'sliding_window', 'limit' => 5, 'interval' => '10 minutes'],
            new InMemoryStorage(),
        ));
        $this->autorizar();
        $this->motor->devolver(ResultadoFacial::recusado(ResultadoFacial::MOTIVO_DESAFIO_NAO_CUMPRIDO));

        for ($i = 0; $i < 5; ++$i) {
            $this->cadastrar($this->sortear()['id']);
        }
        $this->cadastrar($this->sortear()['id']);

        self::assertResponseStatusCodeSame(429);
        self::assertTrue($this->json()['batidaNormal']);
    }

    #[TestDox('Outro escritório: o cadastro e o contador de quem está em outro escritório não mudam')]
    public function testIsolamentoEntreEscritorios(): void
    {
        $outro = $this->escritorio('Outro Escritório');
        $this->vincularColaborador($this->ana, $outro);
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
        $this->autorizar();

        $this->cadastrar($this->sortear()['id']);

        self::assertNull($this->linhaDe($this->ana, $outro));
        self::assertNotNull($this->linhaDe($this->ana, $this->escritorio)['template_cifrado']);
    }

    #[TestDox('Desafio sorteado num escritório e usado depois de trocar o escritório da sessão: 422 e nada grava em nenhum dos dois')]
    public function testDesafioDeOutroEscritorioDaSessao(): void
    {
        $outro = $this->escritorio('Outro Escritório Captura');
        $this->vincularColaborador($this->ana, $outro);
        $this->autorizar();
        $desafio = $this->sortear();

        // Mesma sessão (o desafio continua nela), só o escritório muda; a pessoa também autoriza no outro.
        $this->trocarEscritorioDaSessao($outro);
        $this->autorizar();
        // O desafio ainda está na sessão: a recusa vem do escritório, não de uma sessão nova.
        self::assertSame($desafio['id'], ((array) $this->client->getSession()?->get('ponto_facial_desafio'))['id'] ?? null);
        $this->cadastrar($desafio['id']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('desafio', $this->json()['motivo']);
        self::assertSame([], $this->motor->chamadas);
        self::assertNull($this->linhaDe($this->ana, $outro)['template_cifrado']);
        self::assertNull($this->linhaDe($this->ana, $this->escritorio)['template_cifrado']);
    }

    #[TestDox('Falhas seguidas de outra pessoa do mesmo escritório não liberam o "Registrar sem facial" nem entram no 422 de quadros inválidos')]
    public function testFalhasDeOutraPessoaNaoLiberam(): void
    {
        $bia = $this->pessoa('bia');
        $this->vincularColaborador($bia, $this->escritorio);
        $daBia = CadastroFacialDoPonto::autorizado($this->escritorio, $bia, 1, null, null, new \DateTimeImmutable());
        foreach ([1, 2, 3] as $falha) {
            $daBia->registrarTentativa(false);
        }
        $this->em()->persist($daBia);
        $this->em()->flush();
        $this->autorizar();

        $this->client->request('POST', '/ponto/facial/nao-conferida', server: $this->ajax());
        self::assertResponseStatusCodeSame(422);
        self::assertNotContains('facial_nao_conferida', array_column($this->trilha(), 'acao'));

        $this->cadastrar($this->sortear()['id'], \array_slice($this->quadros(), 0, 3));
        self::assertResponseStatusCodeSame(422);
        self::assertSame([0, false], [$this->json()['falhasSeguidas'], $this->json()['semFacial']]);
    }

    #[TestDox('Quadros inválidos com 3 falhas seguidas da própria pessoa: o 422 traz as falhas reais e oferece o registro sem facial')]
    public function testQuadrosInvalidosTrazemAsFalhasReais(): void
    {
        $this->autorizar();
        $this->motor->devolver(ResultadoFacial::recusado(ResultadoFacial::MOTIVO_DESAFIO_NAO_CUMPRIDO));
        for ($i = 1; $i <= 3; ++$i) {
            $this->cadastrar($this->sortear()['id']);
        }

        $this->cadastrar($this->sortear()['id'], array_fill(0, 6, base64_encode('nao é jpeg')));

        self::assertResponseStatusCodeSame(422);
        self::assertSame('quadros_invalidos', $this->json()['motivo']);
        self::assertSame([3, true], [$this->json()['falhasSeguidas'], $this->json()['semFacial']]);
    }

    #[TestDox('Pose: devolve a pose do motor com o lado do desafio e não gasta o desafio; a sessão fica aberta até o fim')]
    public function testPose(): void
    {
        $this->autorizar();
        $desafio = $this->sortear();
        $sessaoAberta = null;
        $this->motor->duranteAPose = function () use (&$sessaoAberta): void {
            $sessaoAberta = static::getContainer()->get('request_stack')->getSession()->isStarted();
        };

        foreach (MotorFacial::POSES as $pose) {
            $this->motor->pose = $pose;
            $this->pose($desafio['id']);
            self::assertResponseIsSuccessful();
            self::assertSame(['pose' => $pose], $this->json());
        }

        self::assertTrue($sessaoAberta, 'sessão solta antes do fim: a resposta regravaria o login, e um "Sair" em outra aba poderia ser desfeito');
        self::assertSame(['lado' => $desafio['lado'], 'quadro' => base64_decode($this->quadros()[0])], $this->motor->poses[0]);
        self::assertSame([], $this->motor->chamadas, 'a pose não passa pela análise');
        $this->cadastrar($desafio['id']);
        self::assertResponseIsSuccessful();
    }

    #[TestDox('Pose com um rosto: a posição dele vai junto, para a tela enquadrar')]
    public function testPoseComAPosicaoDoRosto(): void
    {
        $this->motor->pose = 'rosto_pequeno';
        $this->motor->rosto = ['x' => 0.512, 'y' => 0.437, 'largura' => 0.125, 'altura' => 0.2];

        $this->pose($this->sortear()['id']);

        self::assertResponseIsSuccessful();
        self::assertSame(['pose' => 'rosto_pequeno', 'rosto' => $this->motor->rosto], $this->json());
    }

    #[TestDox('Pose com o desafio vencido: 422 desafio, sem chamar o motor')]
    public function testPoseComDesafioVencido(): void
    {
        $desafio = $this->sortear();
        $sessao = $this->client->getSession();
        self::assertNotNull($sessao);
        $sessao->set('ponto_facial_desafio', ['criado' => time() - DesafioDaFacial::VALIDADE_EM_SEGUNDOS - 5] + (array) $sessao->get('ponto_facial_desafio'));
        $sessao->save();

        $this->pose($desafio['id']);

        $this->assertPoseRecusada(422, 'desafio');
    }

    #[TestDox('Pose com outro id ou com o desafio de outro escritório: 422 desafio, e o desafio certo continua valendo')]
    public function testPoseComDesafioDeOutroIdOuEscritorio(): void
    {
        $outro = $this->escritorio('Outro Escritório Pose');
        $this->vincularColaborador($this->ana, $outro);
        $desafio = $this->sortear();

        foreach ([str_repeat('0', 32), '', null] as $id) {
            $this->pose($id);
            $this->assertPoseRecusada(422, 'desafio');
        }
        $this->trocarEscritorioDaSessao($outro);
        $this->pose($desafio['id']);
        $this->assertPoseRecusada(422, 'desafio');

        $this->trocarEscritorioDaSessao($this->escritorio);
        $this->pose($desafio['id']);
        self::assertResponseIsSuccessful();
    }

    #[TestDox('Pose com o quadro inválido: 422 quadros_invalidos, do PHP (sem chamar o motor) ou do serviço')]
    public function testPoseComQuadroInvalido(): void
    {
        $desafio = $this->sortear();

        foreach ([null, '', 'não é base64!', base64_encode('nao e jpeg'), $this->quadros(), base64_encode("\xFF\xD8\xFF" . str_repeat('a', MotorFacial::QUADRO_MAXIMO))] as $quadro) {
            $this->pose($desafio['id'], ['quadro' => $quadro]);
            $this->assertPoseRecusada(422, 'quadros_invalidos');
        }
        $this->motor->pose = ResultadoFacial::MOTIVO_QUADROS_INVALIDOS;
        $this->pose($desafio['id']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['motivo' => 'quadros_invalidos'], $this->json());
    }

    #[TestDox('Pose com o serviço indisponível: 503 indisponivel, e o desafio continua valendo para a captura por tempo')]
    public function testPoseIndisponivel(): void
    {
        $this->autorizar();
        $desafio = $this->sortear();
        $this->motor->pose = ResultadoFacial::MOTIVO_INDISPONIVEL;

        $this->pose($desafio['id']);

        self::assertResponseStatusCodeSame(503);
        self::assertSame(['motivo' => 'indisponivel'], $this->json());
        $this->cadastrar($desafio['id']);
        self::assertResponseIsSuccessful();
    }

    #[TestDox('Pose acima do limite: 429, e as tentativas da captura continuam inteiras (limites separados)')]
    public function testPoseLimite(): void
    {
        foreach (['ponto_facial_pose' => 6, 'ponto_facial_tentativas' => 1] as $id => $limite) {
            static::getContainer()->set('limiter.' . $id, new RateLimiterFactory(
                ['id' => $id, 'policy' => 'sliding_window', 'limit' => $limite, 'interval' => '10 minutes'],
                new InMemoryStorage(),
            ));
        }
        $this->autorizar();
        $desafio = $this->sortear();

        for ($i = 0; $i < 6; ++$i) {
            $this->pose($desafio['id']);
            self::assertResponseIsSuccessful();
        }
        $this->pose($desafio['id']);

        self::assertResponseStatusCodeSame(429);
        self::assertSame(['motivo' => 'limite'], $this->json());
        self::assertCount(6, $this->motor->poses);
        $this->cadastrar($desafio['id']);
        self::assertResponseIsSuccessful();
    }

    private function assertPoseRecusada(int $status, string $motivo): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertSame(['motivo' => $motivo], $this->json());
        self::assertSame([], $this->motor->poses);
    }

    /** @param array{quadro?: mixed} $troca */
    private function pose(?string $desafio, array $troca = [], string $token = 'TOKEN_ajax'): void
    {
        $this->client->request('POST', '/ponto/facial/pose', server: $this->ajax($token), content: json_encode($troca + ['desafio' => $desafio, 'quadro' => $this->quadros()[0]], \JSON_THROW_ON_ERROR));
    }

    private function trocarEscritorioDaSessao(Tenant $escritorio): void
    {
        $sessao = $this->client->getSession();
        self::assertNotNull($sessao);
        $sessao->set('current_tenant_id', $escritorio->getId());
        $sessao->save();
    }

    private function autorizar(): void
    {
        $this->client->request('POST', '/ponto/facial/autorizar', server: $this->ajax());
        self::assertResponseIsSuccessful();
    }

    /** @return array{id: string, lado: string} */
    private function sortear(): array
    {
        $this->client->request('POST', '/ponto/facial/desafio', server: $this->ajax());
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** @param list<string>|null $quadros */
    private function cadastrar(string $desafio, ?array $quadros = null): void
    {
        $this->client->request('POST', '/ponto/facial/cadastrar', server: $this->ajax(), content: json_encode(['desafio' => $desafio, 'quadros' => $quadros ?? $this->quadros()], \JSON_THROW_ON_ERROR));
    }

    /** @return list<string> */
    private function quadros(): array
    {
        return array_fill(0, 6, base64_encode("\xFF\xD8\xFF" . str_repeat('a', 100)));
    }

    private function facialNoMaster(bool $ligada): void
    {
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => FuncoesDoPonto::FACIAL]) ?? new RecursoEstado(FuncoesDoPonto::FACIAL);
        $ligada ? $estado->reativar(null, new \DateTimeImmutable()) : $estado->desativar(null, null, null, new \DateTimeImmutable());
        $this->em()->persist($estado);
        $this->em()->flush();
    }

    /** @return array<string, string> */
    private function ajax(string $token = 'TOKEN_ajax'): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token];
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function linhas(): int
    {
        return (int) $this->emSemFiltro()->getConnection()->fetchOne('SELECT COUNT(*) FROM ponto_cadastro_facial');
    }

    /** @return array<string, mixed>|null */
    private function linhaDe(User $pessoa, Tenant $escritorio): ?array
    {
        $linha = $this->emSemFiltro()->getConnection()->fetchAssociative('SELECT * FROM ponto_cadastro_facial WHERE tenant_id = ? AND user_id = ?', [$escritorio->getId(), $pessoa->getId()]);

        return $linha === false ? null : $linha;
    }

    /** @return list<array<string, mixed>> */
    private function trilha(): array
    {
        return $this->emSemFiltro()->getConnection()->fetchAllAssociative('SELECT acao FROM ponto_auditoria WHERE tenant_id = ? ORDER BY sequencia', [$this->escritorio->getId()]);
    }
}
