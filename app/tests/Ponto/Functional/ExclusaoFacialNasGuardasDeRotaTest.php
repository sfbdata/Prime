<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Master\Service\CatalogoDeRecursos;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Produto\Enum\Produto;
use App\Produto\Service\CatalogoDeProdutos;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Produto\Functional\ComEscritoriosPorProduto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * LGPD (M19.1): "Excluir meu cadastro" facial passa pelas duas guardas de rota, a da tela `ponto` desligada pelo
 * Master (BloqueioDeRecursoDesativado, pelo CatalogoDeRecursos) e a do escritório sem o produto Ponto (GuardaDoProduto,
 * pelo CatalogoDeProdutos). Autorizar e recusar continuam barrados nos dois casos.
 */
#[CoversClass(CatalogoDeRecursos::class)]
#[CoversClass(CatalogoDeProdutos::class)]
#[Group('ponto')]
final class ExclusaoFacialNasGuardasDeRotaTest extends JusPrimeWebTestCase
{
    use Factories;
    use ComEscritoriosPorProduto;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfPrevisivel();
    }

    #[TestDox('Os catálogos: só ponto_facial_excluir fica aberto; autorizar e recusar seguem a tela e o produto Ponto')]
    public function testCatalogos(): void
    {
        self::assertNull(CatalogoDeRecursos::chaveDaRota('ponto_facial_excluir'));
        self::assertFalse(CatalogoDeProdutos::classificar('ponto_facial_excluir')->exigeProduto());
        foreach (['ponto_facial_autorizar', 'ponto_facial_recusar'] as $rota) {
            self::assertSame('ponto', CatalogoDeRecursos::chaveDaRota($rota), $rota);
            self::assertSame([Produto::Ponto], CatalogoDeProdutos::classificar($rota)->produtos, $rota);
        }
    }

    #[TestDox('Tela `ponto` desligada pelo Master: excluir funciona; autorizar e recusar dão 503')]
    public function testTelaDoPontoDesligada(): void
    {
        $escritorio = $this->escritorio();
        $pessoa = $this->primario($escritorio);
        $this->semear($pessoa, $escritorio);
        $this->desligar('ponto');
        $this->logarComTenant($this->client, $pessoa, $escritorio);

        foreach (['autorizar', 'recusar'] as $acao) {
            $this->client->request('POST', '/ponto/facial/' . $acao, server: $this->ajax());
            self::assertResponseStatusCodeSame(503, $acao);
        }
        self::assertSame(1, $this->linhas($pessoa, $escritorio), 'autorizar e recusar não chegaram ao caso de uso');

        $this->client->request('POST', '/ponto/facial/excluir', server: $this->ajax());
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->linhas($pessoa, $escritorio));
    }

    #[TestDox('Escritório sem o produto Ponto (modo bloqueio): excluir funciona; autorizar e recusar dão 404')]
    public function testEscritorioSemOProdutoPonto(): void
    {
        $this->modo('bloqueio');
        $soVoto = $this->escritorio(Produto::Voto);
        $pessoa = $this->primario($soVoto);
        $this->semear($pessoa, $soVoto);
        $this->logarComTenant($this->client, $pessoa, $soVoto);

        foreach (['autorizar', 'recusar'] as $acao) {
            $this->client->request('POST', '/ponto/facial/' . $acao, server: $this->ajax());
            self::assertResponseStatusCodeSame(404, $acao);
        }
        self::assertSame(1, $this->linhas($pessoa, $soVoto));

        $this->client->request('POST', '/ponto/facial/excluir', server: $this->ajax());
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->linhas($pessoa, $soVoto));
    }

    private function semear(User $pessoa, Tenant $escritorio): void
    {
        $cadastro = CadastroFacialDoPonto::autorizado(
            $this->em()->getReference(Tenant::class, $escritorio->getId()),
            $this->em()->getReference(User::class, $pessoa->getId()),
            1,
            null,
            null,
            new \DateTimeImmutable('2026-11-20'),
        );
        $cadastro->gravarTemplate('template-de-teste', 1, CadastroFacialDoPonto::MODELO_SFACE);
        $this->em()->persist($cadastro);
        $this->em()->flush();
    }

    private function desligar(string $chave): void
    {
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => $chave]) ?? new RecursoEstado($chave);
        $estado->desativar(null, null, null, new \DateTimeImmutable());
        $this->em()->persist($estado);
        $this->em()->flush();
    }

    private function linhas(User $pessoa, Tenant $escritorio): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM ponto_cadastro_facial WHERE tenant_id = ? AND user_id = ?', [$escritorio->getId(), $pessoa->getId()]);
    }

    /** @return array<string, string> */
    private function ajax(): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax'];
    }

    /** O token de cada id vira `TOKEN_<id>`: o teste manda o valor sem passar pela tela. */
    private function instalarCsrfPrevisivel(): void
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
