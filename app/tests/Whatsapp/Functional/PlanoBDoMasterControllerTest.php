<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Tests\Functional\JusPrimeWebTestCase;
use App\Whatsapp\Controller\PlanoBDoMasterController;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\UseCase\ConectarManualmenteUseCase;
use App\Whatsapp\UseCase\VerConexaoParaOMasterUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Plano B do Master (spec whatsapp-api-oficial-1812, B5 e §11): ligar com o token gerado à mão na Meta, ligar de novo e
 * desconectar. Só ROLE_SUPER_ADMIN. O Master vê estado, número e datas: nunca o token, o nome, a qualidade nem conteúdo
 * de conversa.
 */
#[CoversClass(PlanoBDoMasterController::class)]
#[CoversClass(ConectarManualmenteUseCase::class)]
#[CoversClass(VerConexaoParaOMasterUseCase::class)]
final class PlanoBDoMasterControllerTest extends JusPrimeWebTestCase
{
    use MontagemFuncionalDoWhatsapp;

    private const TOKEN_CSRF = 'TOKEN_' . PlanoBDoMasterController::TOKEN;
    /** O token que o Master cola: contém o do falso, então a conferência do json() também o pega. */
    private const TOKEN_MANUAL = self::TOKEN_DA_META . '-gerado-no-painel-da-meta';
    private const CHAVES_DO_MASTER = ['situacao', 'origem', 'numero', 'phoneNumberId', 'wabaId', 'conectadaEm', 'desconectadaEm', 'atualizadaEm'];

    protected function setUp(): void
    {
        $this->montar();
    }

    #[TestDox('liga: escritório sem conexão fica conectado pela origem manual, sem registro de PIN; o Master só vê o estado')]
    public function testLiga(): void
    {
        $master = $this->entrarComoMaster();
        $tenant = $this->escritorio();

        $this->postar($this->url($tenant->getId(), 'conexao-manual'), ['token' => self::TOKEN_MANUAL, 'waba_id' => '2002', 'phone_number_id' => '1001'], self::TOKEN_CSRF);

        self::assertResponseIsSuccessful();
        $d = $this->json();
        self::assertSame(self::CHAVES_DO_MASTER, array_keys($d['conexao']));
        self::assertSame('conectada', $d['conexao']['situacao']);
        self::assertSame('manual', $d['conexao']['origem']);
        self::assertSame(['lerNumero', 'assinarWebhooks'], array_column($this->meta->chamadas, 0));
        $conexao = $this->conexaoDo($tenant);
        self::assertSame(OrigemDaConexao::Manual, $conexao?->getOrigem());
        self::assertNull($conexao->getAceite());
        self::assertSame($master->getId(), $conexao->getConectadaPor()?->getId());
        self::assertSame(self::TOKEN_MANUAL, $this->cofre->acessoDe($conexao)->token);
        $this->trilhaSemToken();
    }

    #[TestDox('liga de novo: a conexão desconectada do escritório volta, agora manual')]
    public function testLigaDeNovo(): void
    {
        $this->entrarComoMaster();
        $tenant = $this->escritorio();
        $conexao = $this->conexaoConectada($tenant);
        $conexao->desconectar(null);
        $this->em->flush();

        $this->postar($this->url($tenant->getId(), 'conexao-manual'), ['token' => self::TOKEN_MANUAL, 'waba_id' => '2002', 'phone_number_id' => '1001'], self::TOKEN_CSRF);

        self::assertResponseIsSuccessful();
        $depois = $this->conexaoDo($tenant);
        self::assertSame($conexao->getId(), $depois?->getId());
        self::assertSame(SituacaoDaConexao::Conectada, $depois->getSituacao());
        self::assertSame(OrigemDaConexao::Manual, $depois->getOrigem());
    }

    #[TestDox('número ou conta já conectados em outro escritório: 409 sem chamar a Meta')]
    public function testNumeroOuContaDeOutroEscritorio(): void
    {
        $this->entrarComoMaster();
        $outro = $this->escritorio();
        $this->conexaoConectada($outro, '1001', '2002');
        $tenant = $this->escritorio();

        $this->postar($this->url($tenant->getId(), 'conexao-manual'), ['token' => self::TOKEN_MANUAL, 'waba_id' => '9009', 'phone_number_id' => '1001'], self::TOKEN_CSRF);
        self::assertResponseStatusCodeSame(409);
        $this->postar($this->url($tenant->getId(), 'conexao-manual'), ['token' => self::TOKEN_MANUAL, 'waba_id' => '2002', 'phone_number_id' => '8008'], self::TOKEN_CSRF);
        self::assertResponseStatusCodeSame(409);

        self::assertSame([], $this->meta->chamadas);
        self::assertNull($this->conexaoDo($tenant));
    }

    #[TestDox('Meta recusa o token: 502 e nada é gravado')]
    public function testMetaRecusa(): void
    {
        $this->entrarComoMaster();
        $tenant = $this->escritorio();
        $this->meta->falhaEm['lerNumero'] = new FalhaNaMeta(FalhaNaMeta::TOKEN_INVALIDO, 'token inválido', 401);

        $this->postar($this->url($tenant->getId(), 'conexao-manual'), ['token' => self::TOKEN_MANUAL, 'waba_id' => '2002', 'phone_number_id' => '1001'], self::TOKEN_CSRF);

        self::assertResponseStatusCodeSame(502);
        self::assertNull($this->conexaoDo($tenant));
    }

    #[TestDox('ver e desconectar: o Master vê só o estado; desconectar apaga o token e guarda o número')]
    public function testVerEDesconectar(): void
    {
        $this->entrarComoMaster();
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);

        $this->client->request('GET', $this->url($tenant->getId(), 'conexao'), server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $visto = $this->json()['conexao'];
        self::assertSame(self::CHAVES_DO_MASTER, array_keys($visto));
        self::assertStringNotContainsString('Escritório de Teste', (string) $this->client->getResponse()->getContent(), 'nem o nome do perfil');

        $this->postar($this->url($tenant->getId(), 'conexao/desconectar'), [], self::TOKEN_CSRF);
        self::assertResponseIsSuccessful();
        self::assertSame('desconectada', $this->json()['conexao']['situacao']);
        $conexao = $this->conexaoDo($tenant);
        self::assertNull($conexao?->getTokenCifrado());
        self::assertSame('+5561900000000', $conexao->getNumeroE164());
    }

    #[TestDox('ver um escritório sem conexão: conexao nula')]
    public function testVerSemConexao(): void
    {
        $this->entrarComoMaster();

        $this->client->request('GET', $this->url($this->escritorio()->getId(), 'conexao'), server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        self::assertSame(['conexao' => null], $this->json());
    }

    #[TestDox('escritório que não existe: 404')]
    public function testEscritorioInexistente(): void
    {
        $this->entrarComoMaster();

        $this->postar($this->url(999999999, 'conexao-manual'), ['token' => self::TOKEN_MANUAL, 'waba_id' => '2002', 'phone_number_id' => '1001'], self::TOKEN_CSRF);

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->meta->chamadas);
    }

    /** @return iterable<string, array{string, string}> */
    public static function rotas(): iterable
    {
        yield 'ver' => ['GET', 'conexao'];
        yield 'ligar' => ['POST', 'conexao-manual'];
        yield 'desconectar' => ['POST', 'conexao/desconectar'];
    }

    #[DataProvider('rotas')]
    #[TestDox('primário de escritório (não Master): 403 em $_dataName, nada muda')]
    public function testSoOMaster(string $metodo, string $fim): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoPrimario($tenant);

        $this->requisitar($metodo, $this->url($tenant->getId(), $fim));

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->meta->chamadas);
        self::assertSame(SituacaoDaConexao::Conectada, $this->conexaoDo($tenant)?->getSituacao());
    }

    #[TestDox('POST sem o token CSRF certo: 403, nada muda')]
    public function testCsrf(): void
    {
        $this->entrarComoMaster();
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);

        $this->postar($this->url($tenant->getId(), 'conexao/desconectar'), [], 'TOKEN_errado');

        self::assertResponseStatusCodeSame(403);
        self::assertSame(SituacaoDaConexao::Conectada, $this->conexaoDo($tenant)?->getSituacao());
    }

    private function url(?int $tenantId, string $fim): string
    {
        return '/master/whatsapp/escritorios/' . $tenantId . '/' . $fim;
    }

    private function requisitar(string $metodo, string $url): void
    {
        if ('GET' === $metodo) {
            $this->client->request('GET', $url, server: ['HTTP_ACCEPT' => 'application/json']);

            return;
        }
        $this->postar($url, ['token' => self::TOKEN_MANUAL, 'waba_id' => '2002', 'phone_number_id' => '1001'], self::TOKEN_CSRF);
    }
}
