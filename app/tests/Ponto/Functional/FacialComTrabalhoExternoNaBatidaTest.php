<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Ponto\Controller\PontoController;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Entity\RegistroPonto;
use App\Ponto\Facial\CofreDoTemplateFacial;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Service\AlertasAntesDaBatida;
use App\Ponto\Service\ChavesDoHmacDoPonto;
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
 * A facial com o trabalho externo (M19.1, PR 4 + E12): fora do raio da sede, a batida externa (`trabalhoExterno` e o
 * motivo) leva a conferência do rosto ou o `semFacial`, e grava externa com o método ou o evento certo. Sem home office:
 * a cerca vale. A sede fica em (-23.55, -46.63) com raio de 100 m; a batida vem de cerca de 1.112 m.
 */
#[CoversClass(PontoController::class)]
#[Group('ponto')]
final class FacialComTrabalhoExternoNaBatidaTest extends JusPrimeWebTestCase
{
    use CenarioDeJustificativaTrait;

    private const CHAVE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const LAT = -23.55;
    private const LNG = -46.63;
    private const FORA = -23.56;
    private const MOTIVO = 'Audiência no Fórum de Pinheiros';

    private KernelBrowser $client;
    private Tenant $escritorio;
    private User $ana;
    private MotorFacialDeTeste $motor;

    protected function setUp(): void
    {
        if ((int) (new \DateTimeImmutable())->format('Hi') < 5) {
            self::markTestSkipped('Nos primeiros 5 minutos do dia as batidas "de hoje" cairiam em ontem.');
        }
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
        $this->escritorio = $this->escritorio('Escritório Facial Externo');
        $this->sede();
        $this->ana = $this->pessoa('ana');
        $this->vincularColaborador($this->ana, $this->escritorio);
        $this->facialNoMaster();
        $this->cadastroComTemplate();
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
    }

    protected function tearDown(): void
    {
        unset($_ENV['PONTO_FACIAL_CHAVE'], $_SERVER['PONTO_FACIAL_CHAVE']);
        parent::tearDown();
    }

    #[TestDox('Trabalho externo + rosto conferido: 200; a batida externa, sem sede, com o motivo e o método facial; sem o evento "Facial não conferida"')]
    public function testExternoComFacialConferida(): void
    {
        $resposta = $this->bater(['facial' => $this->facial()]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame('facial', $resposta['data']['metodo']);
        $batida = $this->ultimaBatida();
        self::assertSame([true, self::MOTIVO, null], [$batida['trabalho_externo'], $batida['motivo_trabalho_externo'], $batida['sede_id']]);
        $registrada = $this->eventos('batida_registrada')[0];
        self::assertSame(['facial', true], [$registrada['metodo'], $registrada['trabalho_externo']]);
        self::assertSame([], $this->eventos('facial_nao_conferida'));
    }

    #[TestDox('Trabalho externo + semFacial na facial obrigatória (sem câmera): 200; a batida externa pelo sistema, com o evento ligado a ela')]
    public function testExternoComSemFacial(): void
    {
        $this->obrigatoria();

        $semNada = $this->bater([]);
        self::assertResponseStatusCodeSame(422);
        self::assertTrue($semNada['facialObrigatoria'], 'a batida externa também pede a facial obrigatória');

        $resposta = $this->bater(['semFacial' => ['motivo' => 'sem_camera']]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertNotSame('facial', $resposta['data']['metodo'] ?? null);
        $batida = $this->ultimaBatida();
        self::assertSame([true, self::MOTIVO, null], [$batida['trabalho_externo'], $batida['motivo_trabalho_externo'], $batida['sede_id']]);
        self::assertArrayNotHasKey('metodo', $this->eventos('batida_registrada')[0]);
        $evento = $this->eventos('facial_nao_conferida')[0];
        self::assertSame([(int) $batida['id'], 'sem_camera'], [(int) $evento['registro_id'], (string) $evento['motivo']]);
    }

    #[TestDox('Câmera uma vez: obrigatória, fora do raio e no 7º dia; a prévia mostra o alerta e a batida externa com o rosto e a confirmação passa de primeira (um envio, um motor)')]
    public function testExternoComFacialEConfirmacaoPassaDePrimeira(): void
    {
        $this->obrigatoria();
        for ($d = 1; $d <= AlertasAntesDaBatida::DIAS_SEGUIDOS_PARA_AVISAR; ++$d) {
            $this->batidaAntiga(new \DateTimeImmutable(sprintf('-%d days 08:00', $d)));
        }

        $this->client->request('GET', '/ponto/batida/previa?tipo=entrada', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame(sprintf(AlertasAntesDaBatida::ALERTA_DESCANSO_SEMANAL, 7), $this->json()['alerta']);

        $resposta = $this->bater(['facial' => $this->facial(), AlertasAntesDaBatida::CAMPO_DA_CONFIRMACAO => true]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertTrue($resposta['success']);
        self::assertSame('facial', $resposta['data']['metodo']);
        self::assertTrue($resposta['data']['trabalhoExterno']);
        self::assertCount(1, $this->motor->chamadas);
        $batida = $this->ultimaBatida();
        self::assertSame([true, self::MOTIVO, null], [$batida['trabalho_externo'], $batida['motivo_trabalho_externo'], $batida['sede_id']]);
        self::assertSame([], $this->eventos('facial_nao_conferida'));
    }

    /** Uma batida de um dia que passou, gravada direto (sem a tela), para o 7º dia seguido. */
    private function batidaAntiga(\DateTimeImmutable $quando): void
    {
        $registro = new RegistroPonto();
        $registro->setUser($this->ana);
        $registro->setTenant($this->escritorio);
        $registro->setTipo(RegistroPonto::TIPO_ENTRADA);
        $registro->setDataHora(\DateTime::createFromImmutable($quando));
        $this->em()->persist($registro);
        $this->em()->flush();
    }

    /** @return list<float> */
    private static function rosto(): array
    {
        return array_map(static fn (int $i): float => cos($i) / 4, range(0, 127));
    }

    private function cadastroComTemplate(): void
    {
        $cadastro = CadastroFacialDoPonto::autorizado($this->escritorio, $this->ana, 1, null, null, new \DateTimeImmutable());
        $cadastro->gravarTemplate((new CofreDoTemplateFacial(self::CHAVE))->cifrar(self::rosto(), $this->escritorio, $this->ana), 1, CadastroFacialDoPonto::MODELO_SFACE);
        $this->em()->persist($cadastro);
        $this->em()->flush();
    }

    private function obrigatoria(): void
    {
        $em = $this->em();
        $configuracao = $em->getRepository(ConfiguracaoDoPonto::class)->findOneBy(['tenant' => $em->getReference(Tenant::class, $this->escritorio->getId())])
            ?? new ConfiguracaoDoPonto($em->getReference(Tenant::class, $this->escritorio->getId()));
        $configuracao->definirOpcoesDaFacial(true, false, 12, $em->getReference(User::class, $this->ana->getId()), new \DateTimeImmutable());
        $em->persist($configuracao);
        $em->flush();
    }

    private function sede(): void
    {
        $sede = new Sede();
        $sede->setNome('Sede Paulista');
        $sede->setLatitude((string) self::LAT);
        $sede->setLongitude((string) self::LNG);
        $sede->setRaioPermitido(100);
        $sede->setTimezone('America/Sao_Paulo');
        $sede->setTenant($this->escritorio);
        $this->em()->persist($sede);
        $this->em()->flush();
    }

    private function facialNoMaster(): void
    {
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => FuncoesDoPonto::FACIAL]) ?? new RecursoEstado(FuncoesDoPonto::FACIAL);
        $estado->reativar(null, new \DateTimeImmutable());
        $this->em()->persist($estado);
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
     * A batida externa, fora do raio, com o que a facial manda.
     *
     * @param array<string, mixed> $facial
     *
     * @return array<string, mixed>
     */
    private function bater(array $facial): array
    {
        $corpo = ['tipo' => 'entrada', 'latitude' => self::FORA, 'longitude' => self::LNG, 'precisaoGps' => 10.0, 'trabalhoExterno' => true, 'motivoTrabalhoExterno' => self::MOTIVO] + $facial;
        $this->client->request('POST', '/ponto/batida', server: $this->ajax(), content: json_encode($corpo, \JSON_THROW_ON_ERROR));

        return $this->json();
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

    /** @return array<string, mixed> */
    private function ultimaBatida(): array
    {
        return (array) $this->emSemFiltro()->getConnection()->fetchAssociative('SELECT * FROM registro_ponto WHERE user_id = ? AND tenant_id = ? ORDER BY id DESC LIMIT 1', [$this->ana->getId(), $this->escritorio->getId()]);
    }

    /** @return list<array<string, mixed>> os detalhes dos eventos da ação, em ordem */
    private function eventos(string $acao): array
    {
        $linhas = $this->emSemFiltro()->getConnection()->fetchFirstColumn('SELECT detalhe FROM ponto_auditoria WHERE tenant_id = ? AND acao = ? ORDER BY sequencia', [$this->escritorio->getId(), $acao]);

        return array_map(static fn (mixed $d): array => (array) json_decode((string) $d, true), $linhas);
    }
}
