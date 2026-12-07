<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Ponto\Controller\PontoController;
use App\Ponto\Entity\HomeOfficeConfig;
use App\Ponto\Entity\RegistroPonto;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * A batida guardada sem internet com a hora ancorada no servidor (spec `docs/specs/ponto-gps-melhor-leitura.md` §4.2 e
 * §4.3): grava no momento escolhido (H1 pela maior entre a corrigida e a ancorada, H2 pela ancorada, H3 pela hora do
 * aparelho) e, quando as horas divergem, registra uma linha própria na trilha do Ponto, na mesma transação da batida.
 * A divergência nunca recusa e não muda a resposta ao aparelho. Campos inválidos são ignorados: a batida segue a regra
 * de hoje.
 *
 * A pessoa bate em home office liberado todos os dias: a cerca não entra na conta.
 */
#[Group('ponto')]
#[CoversClass(PontoController::class)]
final class BatidaSemInternetComHoraAncoradaTest extends JusPrimeWebTestCase
{
    private const ID = '5c1d2e3f-4a5b-4c6d-8e7f-9a0b1c2d3e4f';
    private const ACAO = 'hora_da_batida_divergente';

    private KernelBrowser $client;
    private Tenant $tenant;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfStorage();
        $this->tenant = $this->criarTenant();
        $this->user = $this->criarUsuario();
        $this->em()->persist(new UserTenant($this->user, $this->tenant));
        $this->liberarHomeOfficeTodosOsDias();
    }

    #[TestDox('Relógio do aparelho 10 min adiantado desde a abertura: grava pela ancorada e registra a divergência (H1) na trilha')]
    public function testH1ComDivergenciaGravaPelaAncoradaERegistra(): void
    {
        $ancorada = $this->agoraMs() - 3600000;
        $aparelho = $ancorada + 600000;

        $resposta = $this->postarDaFila($aparelho, ['horaAncorada' => $ancorada, 'deslocamentoDoServidor' => -600000]);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['success'], (string) ($resposta['message'] ?? ''));
        $registro = $this->unicaBatida();
        self::assertSame($this->segundos($ancorada), $registro->getDataHora()?->getTimestamp(), 'vale a hora ancorada');
        self::assertSame($this->segundos($aparelho), $registro->getHoraAparelho()?->getTimestamp(), 'a hora do aparelho fica guardada como veio');
        self::assertTrue($registro->isEnviadaSemInternet());

        $divergencias = $this->divergencias();
        self::assertCount(1, $divergencias, 'uma linha na trilha para a batida gravada');
        $detalhe = $divergencias[0]['detalhe'];
        self::assertSame((int) $registro->getId(), $detalhe['registro_id']);
        self::assertSame('H1', $detalhe['caso']);
        self::assertSame('ancorada', $detalhe['valeu']);
        self::assertSame(-600000, $detalhe['deslocamento_ms']);
        self::assertSame(600, $detalhe['diferenca_do_aparelho_segundos']);
        self::assertSame((int) $this->user->getId(), $divergencias[0]['autor_id']);
        self::assertContains('batida_registrada', array_column($this->eventos(), 'acao'), 'o evento da batida continua');
    }

    #[TestDox('H2 (relógio atrasado depois da abertura): grava pela ancorada e registra a divergência')]
    public function testH2GravaPelaAncorada(): void
    {
        $ancorada = $this->agoraMs() - 3600000;

        $this->postarDaFila($ancorada - 900000, ['horaAncorada' => $ancorada, 'deslocamentoDoServidor' => 0]);

        self::assertResponseIsSuccessful();
        self::assertSame($this->segundos($ancorada), $this->unicaBatida()->getDataHora()?->getTimestamp());
        self::assertSame(['H2'], array_map(static fn (array $l): mixed => $l['detalhe']['caso'], $this->divergencias()));
    }

    #[TestDox('H3 (ancorada atrasada): grava pela hora do aparelho, como hoje, e registra a divergência')]
    public function testH3GravaPelaHoraDoAparelho(): void
    {
        $aparelho = $this->agoraMs() - 3600000;

        $this->postarDaFila($aparelho, ['horaAncorada' => $aparelho - 1800000, 'deslocamentoDoServidor' => 0]);

        self::assertResponseIsSuccessful();
        self::assertSame($this->segundos($aparelho), $this->unicaBatida()->getDataHora()?->getTimestamp());
        $divergencias = $this->divergencias();
        self::assertSame(['H3'], array_map(static fn (array $l): mixed => $l['detalhe']['caso'], $divergencias));
        self::assertSame('aparelho', $divergencias[0]['detalhe']['valeu']);
    }

    #[TestDox('Sem divergência: grava pela maior entre a corrigida e a ancorada e nenhuma linha nova na trilha')]
    public function testSemDivergenciaNenhumaLinha(): void
    {
        $ancorada = $this->agoraMs() - 3600000;

        $this->postarDaFila($ancorada + 20000, ['horaAncorada' => $ancorada, 'deslocamentoDoServidor' => 0]);

        self::assertResponseIsSuccessful();
        self::assertSame($this->segundos($ancorada + 20000), $this->unicaBatida()->getDataHora()?->getTimestamp(), 'a corrigida, 20 s à frente da ancorada');
        self::assertSame([], $this->divergencias());
    }

    #[TestDox('Aparelho dormiu 90 s: a corrigida 90 s à frente da ancorada; grava pela corrigida, sem linha na trilha')]
    public function testAparelhoDormiuGravaPelaCorrigida(): void
    {
        $ancorada = $this->agoraMs() - 3600000;

        $this->postarDaFila($ancorada + 90000 - 4000, ['horaAncorada' => $ancorada, 'deslocamentoDoServidor' => 4000]);

        self::assertResponseIsSuccessful();
        self::assertSame($this->segundos($ancorada + 90000), $this->unicaBatida()->getDataHora()?->getTimestamp(), 'não 90 s antes do real');
        self::assertSame([], $this->divergencias());
    }

    #[TestDox('Campos inválidos não recusam: a batida segue a regra de hoje, pela hora do aparelho, sem linha na trilha')]
    public function testCamposInvalidosNaoRecusam(): void
    {
        $aparelho = $this->agoraMs() - 3600000;

        $resposta = $this->postarDaFila($aparelho, ['horaAncorada' => 'agora', 'deslocamentoDoServidor' => 0.5]);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['success']);
        self::assertSame($this->segundos($aparelho), $this->unicaBatida()->getDataHora()?->getTimestamp());
        self::assertSame([], $this->divergencias());
    }

    #[TestDox('A resposta ao aparelho é a de hoje: as mesmas chaves e a mesma mensagem, com ou sem divergência')]
    public function testRespostaAoAparelhoEADeHoje(): void
    {
        $ancorada = $this->agoraMs() - 7200000;
        $semCampos = $this->postarDaFila($ancorada, [], '1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d', 'entrada');
        $comDivergencia = $this->postarDaFila($ancorada + 3600000 + 600000, ['horaAncorada' => $ancorada + 3600000, 'deslocamentoDoServidor' => -600000], self::ID, 'saida');

        self::assertSame(array_keys($semCampos), array_keys($comDivergencia));
        self::assertSame($semCampos['message'], $comDivergencia['message']);
        self::assertSame(array_keys($semCampos['data']), array_keys($comDivergencia['data']));
        $texto = (string) json_encode($comDivergencia);
        foreach (['diverg', 'ancorad', 'deslocamento'] as $proibido) {
            self::assertStringNotContainsStringIgnoringCase($proibido, $texto, 'a divergência não vai ao aparelho');
        }
        self::assertCount(1, $this->divergencias());
    }

    #[TestDox('A batida recusada (ancorada além do teto) não grava e não deixa linha de divergência')]
    public function testRecusadaNaoRegistraDivergencia(): void
    {
        $ancorada = $this->agoraMs() - (73 * 3600000);

        $this->postarDaFila($ancorada - 600000, ['horaAncorada' => $ancorada, 'deslocamentoDoServidor' => 0]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->batidasDoUsuario());
        self::assertSame([], $this->divergencias());
    }

    // ----------------------------------------------------------------- apoio

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function postarDaFila(int $horaAparelho, array $extra, string $idEnvio = self::ID, string $tipo = 'entrada'): array
    {
        $this->logarComTenant($this->client, $this->user, $this->tenant);
        $payload = array_merge([
            'tipo' => $tipo,
            'idEnvio' => $idEnvio,
            'horaAparelho' => $horaAparelho,
            'semInternet' => true,
            'usuarioId' => $this->user->getId(),
            'escritorioId' => $this->tenant->getId(),
        ], $extra);
        $this->client->request(
            'POST',
            '/ponto/batida',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax'],
            (string) json_encode($payload),
        );

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function agoraMs(): int
    {
        return (new \DateTimeImmutable())->getTimestamp() * 1000;
    }

    /** Os segundos da hora em milissegundos (a coluna da batida guarda segundos). */
    private function segundos(int $ms): int
    {
        return intdiv($ms, 1000);
    }

    private function unicaBatida(): RegistroPonto
    {
        $batidas = $this->batidasDoUsuario();
        self::assertCount(1, $batidas);

        return $batidas[0];
    }

    /** @return list<RegistroPonto> */
    private function batidasDoUsuario(): array
    {
        $this->em()->clear();

        return array_values($this->em()->getRepository(RegistroPonto::class)->findBy(['user' => $this->user->getId(), 'tenant' => $this->tenant->getId()]));
    }

    /** @return list<array{acao: string, autor_id: ?int, detalhe: array<string, mixed>}> */
    private function eventos(): array
    {
        $linhas = $this->em()->getConnection()->fetchAllAssociative(
            'SELECT acao, autor_id, detalhe FROM ponto_auditoria WHERE tenant_id = ? ORDER BY sequencia',
            [$this->tenant->getId()],
        );

        return array_map(static fn (array $l): array => [
            'acao'     => (string) $l['acao'],
            'autor_id' => $l['autor_id'] === null ? null : (int) $l['autor_id'],
            'detalhe'  => json_decode((string) $l['detalhe'], true),
        ], $linhas);
    }

    /** @return list<array{acao: string, autor_id: ?int, detalhe: array<string, mixed>}> */
    private function divergencias(): array
    {
        return array_values(array_filter($this->eventos(), static fn (array $e): bool => $e['acao'] === self::ACAO));
    }

    private function instalarCsrfStorage(): void
    {
        $storage = new class () implements ClearableTokenStorageInterface {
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
        };

        static::getContainer()->set('security.csrf.token_storage', $storage);
    }

    private function criarTenant(): Tenant
    {
        $tenant = new Tenant();
        $tenant->setName('Hora ancorada ' . uniqid());
        $this->em()->persist($tenant);
        $this->em()->flush();

        return $tenant;
    }

    private function criarUsuario(): User
    {
        $user = new User();
        $user->setEmail('hora_ancorada_' . uniqid() . '@test.com');
        $user->setFullName('Hora ancorada');
        $user->setRoles(['ROLE_SUPER_ADMIN']);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function liberarHomeOfficeTodosOsDias(): void
    {
        $config = new HomeOfficeConfig();
        $config->setUser($this->user);
        $config->setTenant($this->tenant);
        $config->setDiasSemana([1, 2, 3, 4, 5, 6, 7]);
        $config->setAtivo(true);
        $this->em()->persist($config);
        $this->em()->flush();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
