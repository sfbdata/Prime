<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\ConfiguracoesGlobaisController;
use App\Master\Controller\FacialDoPontoNoMasterController;
use App\Master\Entity\ConfiguracaoGlobal;
use App\Master\Entity\RecursoEstado;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Facial\AjustesDaFacial;
use App\Ponto\Service\FuncoesDoPonto;
use App\Ponto\UseCase\ZerarMedicaoDaFacialUseCase;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * A facial do Ponto em "Configurações globais" do Master (M19.1, PR 5): o limiar e o número de quadros (faixa no
 * servidor, trilha e o valor que o Ponto passa a ler) e o quadro da taxa de falha, com a zeragem. Só o Master.
 */
#[CoversClass(FacialDoPontoNoMasterController::class)]
#[CoversClass(ZerarMedicaoDaFacialUseCase::class)]
final class FacialDoPontoNoMasterControllerTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->instalarCsrfFixo();
    }

    #[TestDox('O quadro soma por escritório e lista por pessoa, de todos os escritórios, só com nomes e contadores')]
    public function testQuadro(): void
    {
        [$alfa, $beta] = [$this->escritorio('Facial Alfa'), $this->escritorio('Facial Beta')];
        $this->medido($alfa, 'Ana', acertos: 3, falhas: 1);
        $this->medido($alfa, 'Bia', acertos: 0, falhas: 2);
        $this->medido($beta, 'Caio', acertos: 2, falhas: 1);
        $this->medido($beta, 'Sem tentativa', acertos: 0, falhas: 0);
        $this->entrarComoMaster();

        $this->client->request('GET', '/master/ponto-facial');

        self::assertResponseIsSuccessful();
        self::assertSame(['escritorios' => [
            ['nome' => 'Facial Alfa', 'tentativas' => 6, 'falhas' => 3, 'taxa' => 50, 'pessoas' => [
                ['nome' => 'Ana', 'tentativas' => 4, 'falhas' => 1, 'taxa' => 25],
                ['nome' => 'Bia', 'tentativas' => 2, 'falhas' => 2, 'taxa' => 100],
            ]],
            ['nome' => 'Facial Beta', 'tentativas' => 3, 'falhas' => 1, 'taxa' => 33.3, 'pessoas' => [
                ['nome' => 'Caio', 'tentativas' => 3, 'falhas' => 1, 'taxa' => 33.3],
            ]],
        ]], $this->json());
    }

    #[TestDox('Zerar: tentativas e falhas de todos a zero, com a trilha de quem zerou; template, autorização e falhas seguidas ficam')]
    public function testZerar(): void
    {
        $ana = $this->medido($this->escritorio('Facial Alfa'), 'Ana', acertos: 1, falhas: 2);
        $caio = $this->medido($this->escritorio('Facial Beta'), 'Caio', acertos: 1, falhas: 0);
        $master = $this->entrarComoMaster();

        $this->zerar();

        self::assertResponseIsSuccessful();
        self::assertSame(['escritorios' => []], $this->json());
        self::assertSame([0, 0, 2, 'autorizado', true], $this->linha($ana));
        self::assertSame([0, 0, 0, 'autorizado', true], $this->linha($caio));
        $trilha = $this->trilhaDaZeragem();
        self::assertCount(1, $trilha);
        self::assertSame([$master->getId(), null], [$trilha[0]['actor_user_id'], $trilha[0]['tenant_id']]);
        self::assertSame(['cadastros' => 2], json_decode((string) $trilha[0]['changes'], true));

        $this->zerar();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->trilhaDaZeragem(), 'nada a zerar: nada na trilha');
    }

    #[TestDox('Quem não é Master (primário do escritório) recebe 403 no quadro e na zeragem, e nada muda')]
    public function testNaoMaster(): void
    {
        $escritorio = $this->escritorio('Facial Alfa');
        $ana = $this->medido($escritorio, 'Ana', acertos: 1, falhas: 2);
        $this->entrarComoPrimario($escritorio);

        $this->client->request('GET', '/master/ponto-facial');
        self::assertResponseStatusCodeSame(403);
        $this->zerar();
        self::assertResponseStatusCodeSame(403);

        self::assertSame([3, 2, 2, 'autorizado', true], $this->linha($ana));
        self::assertSame([], $this->trilhaDaZeragem());
    }

    #[TestDox('Zerar com o token errado: 403 com a mensagem, e nada muda')]
    public function testCsrf(): void
    {
        $ana = $this->medido($this->escritorio('Facial Alfa'), 'Ana', acertos: 1, falhas: 2);
        $this->entrarComoMaster();

        $this->zerar('errado');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('A página expirou. Recarregue e tente de novo.', $this->json()['erro']);
        self::assertSame([3, 2, 2, 'autorizado', true], $this->linha($ana));
    }

    #[TestDox('Limiar e quadros: gravam na configuração global, com a mudança na trilha, e o Ponto passa a ler os valores novos')]
    public function testAjustes(): void
    {
        $master = $this->entrarComoMaster();
        $ajustes = new AjustesDaFacial(static::getContainer()->get(\App\Shared\Contract\ConfiguracaoDaPlataforma::class));
        self::assertSame([0.363, 12], [$ajustes->limiar(), $ajustes->quadros()]);

        $this->ajustar(['facialLimiar' => '0,42', 'facialQuadros' => '10']);

        self::assertResponseIsSuccessful();
        self::assertSame(['0.420', '10'], [$this->json()['valores']['facialLimiar'], $this->json()['valores']['facialQuadros']]);
        self::assertSame([0.42, 10], [$ajustes->limiar(), $ajustes->quadros()]);
        $trilha = $this->em->getConnection()->fetchAllAssociative('SELECT actor_user_id, tenant_id, changes FROM audit_log WHERE entity_class = ?', [ConfiguracaoGlobal::class]);
        self::assertCount(1, $trilha);
        self::assertSame([$master->getId(), null], [$trilha[0]['actor_user_id'], $trilha[0]['tenant_id']]);
        self::assertStringContainsString('facialLimiar', (string) $trilha[0]['changes']);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function foraDaFaixa(): iterable
    {
        yield 'limiar baixo' => [['facialLimiar' => '0.362'], 'Informe um número de 0,363 a 0,700 em "Similaridade mínima do rosto".'];
        yield 'limiar alto' => [['facialLimiar' => '0.9'], 'Informe um número de 0,363 a 0,700 em "Similaridade mínima do rosto".'];
        yield 'quadros de menos' => [['facialQuadros' => '9'], 'Informe um número de 10 a 12 em "Quadros capturados pela câmera".'];
        yield 'quadros demais' => [['facialQuadros' => '20'], 'Informe um número de 10 a 12 em "Quadros capturados pela câmera".'];
        yield 'campo vizinho, com a mensagem de sempre' => [['tentativas' => '0'], 'Informe um número de 1 a 50 em "tentativas".'];
    }

    /** @param array<string, string> $valores */
    #[DataProvider('foraDaFaixa')]
    #[TestDox('Fora da faixa ($_dataName): 422 com o nome do campo na tela, e nada é gravado')]
    public function testForaDaFaixa(array $valores, string $erro): void
    {
        $this->entrarComoMaster();

        $this->ajustar($valores);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($erro, $this->json()['erro']);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM configuracao_global'));
    }

    #[TestDox('Tela: o quadro fica em Configurações globais, com o token e os endereços; a chave `ponto-facial` segue desligada e diz o limite')]
    public function testTela(): void
    {
        $this->entrarComoMaster();

        $crawler = $this->client->request('GET', '/master');

        $quadro = $crawler->filter('div.mp-secao-externa[data-sec-externa="config"] > div.mcg[data-mcg] > div.mcg-grade[data-mcg-facial]');
        self::assertCount(1, $quadro);
        self::assertSame(['/master/ponto-facial', '/master/ponto-facial/zerar'], [$quadro->attr('data-url-dados'), $quadro->attr('data-url-zerar')]);
        self::assertStringContainsString('Reconhecimento facial do Ponto: taxa de falha', $quadro->text());
        self::assertCount(1, $quadro->filter('section.mcg-grupo > div.mcg-campos > div.mcg-link-botoes > button[data-mcg-facial-zerar][disabled]'));
        self::assertCount(1, $crawler->filter('script[src*="js/master/configuracoes-facial.js"]'));

        $recursos = json_decode((string) $crawler->filter('[data-mp-recursos]')->attr('data-recursos'), true);
        $facial = array_values(array_filter($recursos, static fn (array $l): bool => $l['chave'] === FuncoesDoPonto::FACIAL))[0];
        self::assertFalse($facial['ativo'], 'a camada Global continua desligada até a medição');
        self::assertStringContainsString('não resiste a vídeo de boa qualidade, máscara, deepfake ou câmera virtual', $facial['d']);
        self::assertFalse($this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => FuncoesDoPonto::FACIAL])?->isAtivo());

        $this->zerar((string) $quadro->attr('data-token'));
        self::assertResponseIsSuccessful('o token da tela é o que a rota aceita');
    }

    private function escritorio(string $nome): Tenant
    {
        $tenant = (new Tenant())->setName($nome);
        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }

    private function medido(Tenant $escritorio, string $nome, int $acertos, int $falhas): int
    {
        $cadastro = CadastroFacialDoPonto::autorizado($escritorio, $this->usuario($nome, ['ROLE_USER']), 1, null, null, new \DateTimeImmutable());
        $cadastro->gravarTemplate('template-de-teste', 1, CadastroFacialDoPonto::MODELO_SFACE);
        for ($i = 0; $i < $acertos; ++$i) {
            $cadastro->registrarTentativa(true);
        }
        for ($i = 0; $i < $falhas; ++$i) {
            $cadastro->registrarTentativa(false);
        }
        $this->em->persist($cadastro);
        $this->em->flush();

        return (int) $cadastro->getId();
    }

    /** @return array{int, int, int, string, bool} */
    private function linha(int $id): array
    {
        $l = $this->em->getConnection()->fetchAssociative('SELECT tentativas, falhas, falhas_seguidas, situacao, template_cifrado IS NOT NULL AS tem FROM ponto_cadastro_facial WHERE id = ?', [$id]);
        self::assertIsArray($l);

        return [(int) $l['tentativas'], (int) $l['falhas'], (int) $l['falhas_seguidas'], (string) $l['situacao'], (bool) $l['tem']];
    }

    /** @return list<array<string, mixed>> */
    private function trilhaDaZeragem(): array
    {
        return $this->em->getConnection()->fetchAllAssociative('SELECT actor_user_id, tenant_id, changes FROM audit_log WHERE action = ?', [ZerarMedicaoDaFacialUseCase::ACAO]);
    }

    private function zerar(string $token = 'TOKEN_' . FacialDoPontoNoMasterController::CSRF): void
    {
        $this->client->request('POST', '/master/ponto-facial/zerar', server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token]);
    }

    /** @param array<string, string> $valores */
    private function ajustar(array $valores): void
    {
        $this->client->request('POST', '/master/configuracoes', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => 'TOKEN_' . ConfiguracoesGlobaisController::CSRF,
        ], content: (string) json_encode(['valores' => $valores]));
    }

    private function entrarComoMaster(): User
    {
        $master = $this->usuario('Master da Facial', ['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO']);
        $this->client->loginUser($master);
        $this->marcarTermosAceitos($this->client);

        return $master;
    }

    private function entrarComoPrimario(Tenant $escritorio): void
    {
        $papel = (new TenantRole())->setTenant($escritorio)->setName('Administrador do Escritório')->setIsSystem(true);
        $this->em->persist($papel);
        $user = $this->usuario('Primário', ['ROLE_USER']);
        $this->em->persist((new UserTenant($user, $escritorio))->setTenantRole($papel));
        $escritorio->setCriadoPor($user);
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $escritorio);
    }

    /** @param list<string> $papeis */
    private function usuario(string $nome, array $papeis): User
    {
        $u = (new User())->setEmail('facial_' . uniqid() . '@teste.com')->setFullName($nome)->setPassword('x')->setRoles($papeis)->setIsActive(true);
        $this->em->persist($u);
        $this->em->flush();

        return $u;
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 8, \JSON_THROW_ON_ERROR);
    }

    private function instalarCsrfFixo(): void
    {
        static::getContainer()->set('security.csrf.token_storage', new class () implements ClearableTokenStorageInterface {
            public function getToken(string $tokenId): string
            {
                return 'TOKEN_' . $tokenId;
            }

            public function setToken(string $tokenId, string $token): void
            {
            }

            public function removeToken(string $tokenId): ?string
            {
                return null;
            }

            public function hasToken(string $tokenId): bool
            {
                return true;
            }

            public function clear(): void
            {
            }
        });
    }
}
