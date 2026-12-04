<?php

declare(strict_types=1);

namespace App\Tests\Tarefa\Functional;

use App\Entity\Auth\User;
use App\Entity\Notificacao;
use App\Entity\Tarefa\Tarefa;
use App\Pasta\EventListener\BarreiraDoCadeadoListener;
use App\Pasta\Entity\Pasta;
use App\Tarefa\Enum\PrioridadeDaMeta;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaFixturesPushDaPastaTrait;
use App\Tests\Pasta\Functional\CriaUsuarioComPermissoesTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * Regra: quem só pode ver a pasta mexe numa meta dela apenas quando cuida da meta (é responsável ou criador).
 * Quem edita a pasta segue como sempre; quem só vê e não cuida da meta é recusado.
 */
#[CoversClass(BarreiraDoCadeadoListener::class)]
#[Group('tarefa')]
final class MetaDeQuemSoVeAPastaTest extends JusPrimeWebTestCase
{
    use CriaFixturesPushDaPastaTrait;
    use CriaUsuarioComPermissoesTrait;

    private const SO_VER = ['resources.pasta.view', 'modules.pastas.view', 'modules.tarefas.view'];

    private function csrfPrevisivel(): void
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

    /** @param list<User> $responsaveis */
    private function criarMeta(Pasta $pasta, User $autor, array $responsaveis): int
    {
        $meta = new Tarefa();
        $meta->setTitulo('Protocolar recurso');
        $meta->setDescricao('Prazo de 15 dias úteis da intimação');
        $meta->setTipoDeDemanda(\App\Tarefa\Enum\TipoDeDemanda::Consultoria);
        $meta->setPrazo(new \DateTimeImmutable('+30 days'));
        $meta->setPrioridade(PrioridadeDaMeta::Urgente);
        $meta->setStatus(Tarefa::STATUS_PENDENTE);
        $pasta->setCriadoPor($autor);
        $meta->setPasta($pasta);
        $meta->setTenant($pasta->getTenant());
        $meta->setCriadoPor($autor);
        foreach ($responsaveis as $responsavel) {
            $meta->addResponsavel($responsavel);
        }
        $this->em()->persist($meta);
        $pasta->getTarefas()->add($meta);
        $this->em()->flush();

        return (int) $meta->getId();
    }

    private function concluir(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, int $metaId): void
    {
        $client->xmlHttpRequest('POST', "/tarefas/{$metaId}/concluir", ['_token' => 'TOKEN_concluir_tarefa_' . $metaId]);
    }

    private function statusDaMeta(int $metaId): string
    {
        return (string) $this->em()->getConnection()->fetchOne('SELECT status FROM tarefa WHERE id = ?', [$metaId]);
    }

    #[TestDox('só ver a pasta e responsável pela meta: conclui a própria meta')]
    public function testResponsavelQueSoVeConclui(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$dono, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $leitor = $this->criarUsuarioComPermissoes($tenant, self::SO_VER);
        $metaId = $this->criarMeta($pasta, $dono, [$leitor]);
        $this->csrfPrevisivel();

        $this->logarComTenant($client, $leitor, $tenant);
        $this->concluir($client, $metaId);

        self::assertNotSame(403, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertSame(Tarefa::STATUS_CONCLUIDA, $this->statusDaMeta($metaId));
    }

    #[TestDox('só ver a pasta e criador da meta: conclui a própria meta')]
    public function testCriadorQueSoVeConclui(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$dono, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $leitor = $this->criarUsuarioComPermissoes($tenant, self::SO_VER);
        $metaId = $this->criarMeta($pasta, $leitor, [$dono]);
        $this->csrfPrevisivel();

        $this->logarComTenant($client, $leitor, $tenant);
        $this->concluir($client, $metaId);

        self::assertNotSame(403, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertSame(Tarefa::STATUS_CONCLUIDA, $this->statusDaMeta($metaId));
    }

    #[TestDox('só ver a pasta sem cuidar da meta: recusado e a meta não muda')]
    public function testQuemSoVeESemCuidarDaMetaERecusado(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$dono, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $leitor = $this->criarUsuarioComPermissoes($tenant, self::SO_VER);
        $metaId = $this->criarMeta($pasta, $dono, [$dono]);
        $this->csrfPrevisivel();

        $this->logarComTenant($client, $leitor, $tenant);
        foreach (['concluir', 'reabrir', 'excluir', 'renomear', 'passar', 'devolver', 'lembrar', 'alertar'] as $acao) {
            $client->xmlHttpRequest('POST', "/tarefas/{$metaId}/{$acao}", ['_token' => "TOKEN_{$acao}_tarefa_{$metaId}"]);
            self::assertSame(403, $client->getResponse()->getStatusCode(), $acao);
        }
        self::assertSame(Tarefa::STATUS_PENDENTE, $this->statusDaMeta($metaId));
    }

    #[TestDox('só ver a pasta: duplica a meta de que cuida, e a de outra pessoa não')]
    public function testDuplicaSoAMetaDeQueCuida(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$dono, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $leitor = $this->criarUsuarioComPermissoes($tenant, self::SO_VER);
        $propria = $this->criarMeta($pasta, $dono, [$leitor]);
        $alheia = $this->criarMeta($pasta, $dono, [$dono]);
        $this->csrfPrevisivel();

        $this->logarComTenant($client, $leitor, $tenant);
        foreach ([[$alheia, 2], [$propria, 3]] as [$metaId, $total]) {
            $client->xmlHttpRequest('POST', "/tarefas/{$metaId}/duplicar", ['_token' => 'TOKEN_duplicar_tarefa_' . $metaId]);
            self::assertSame($total, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM tarefa WHERE pasta_id = ?', [$pasta->getId()]));
        }
    }

    #[TestDox('lista de metas da pasta: renomear e reabrir só aparecem para quem edita a pasta; duplicar segue para quem cuida da meta')]
    public function testListaSoOfereceRenomearEReabrirAQuemEdita(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$dono, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $leitor = $this->criarUsuarioComPermissoes($tenant, self::SO_VER);
        $this->criarMeta($pasta, $dono, [$leitor]);
        $concluida = $this->criarMeta($pasta, $dono, [$leitor]);
        $this->em()->getConnection()->executeStatement('UPDATE tarefa SET status = ? WHERE id = ?', [Tarefa::STATUS_CONCLUIDA, $concluida]);
        $this->em()->clear();

        foreach ([[$leitor, false], [$dono, true]] as [$pessoa, $edita]) {
            $this->logarComTenant($client, $pessoa, $tenant);
            $tela = $client->request('GET', '/pasta/' . $pasta->getId());
            self::assertResponseIsSuccessful();
            self::assertGreaterThan(0, $tela->filter('form[action$="/duplicar"]')->count());
            foreach (['[data-ps-meta-renomear]', 'form.ps-meta-renomear', 'form[action="/tarefas/' . $concluida . '/reabrir"]'] as $seletor) {
                self::assertSame($edita, $tela->filter($seletor)->count() > 0, $seletor);
            }
        }
    }

    #[TestDox('só ver a pasta: a tela da meta só oferece despacho, Lembrar e Alterar responsáveis a quem cuida dela')]
    public function testTelaDaMetaAcompanhaARegra(): void
    {
        $client = static::createClient();
        [$dono, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $leitor = $this->criarUsuarioComPermissoes($tenant, self::SO_VER);
        $propria = $this->criarMeta($pasta, $dono, [$leitor]);
        $alheia = $this->criarMeta($pasta, $dono, [$dono]);

        $this->logarComTenant($client, $leitor, $tenant);
        foreach ([[$propria, 1], [$alheia, 0]] as [$metaId, $n]) {
            $crawler = $client->request('GET', '/tarefas/' . $metaId);
            self::assertResponseIsSuccessful();
            foreach (['#formTarefaMensagem', '.meta-lembrar-form', '[data-md-abrir="modalEditarResponsaveis"]'] as $seletor) {
                self::assertCount($n, $crawler->filter($seletor), $seletor);
            }
        }
        $crawler = $client->request('GET', '/pasta/' . $pasta->getId());
        self::assertCount(1, $crawler->filter('form[action="/tarefas/' . $propria . '/duplicar"]'));
        self::assertCount(0, $crawler->filter('form[action="/tarefas/' . $alheia . '/duplicar"]'));
    }

    #[TestDox('só ver a pasta: marca como lido o próprio aviso de uma meta dela')]
    public function testMarcaComoLidoOProprioAviso(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$dono, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $leitor = $this->criarUsuarioComPermissoes($tenant, self::SO_VER);
        $metaId = $this->criarMeta($pasta, $dono, [$dono]);
        $aviso = (new Notificacao())->setUsuario($leitor)->setTenant($tenant)->setTipo(Notificacao::TIPO_TAREFA_CRIADA)
            ->setTitulo('Meta da pasta')->setTarefa($this->em()->find(Tarefa::class, $metaId));
        $this->em()->persist($aviso);
        $this->em()->flush();
        $this->csrfPrevisivel();

        $this->logarComTenant($client, $leitor, $tenant);
        $client->request('POST', '/notificacoes/' . $aviso->getId() . '/ler', [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax']);

        self::assertResponseIsSuccessful();
        self::assertTrue((bool) $this->em()->getConnection()->fetchOne('SELECT lida FROM notificacao WHERE id = ?', [$aviso->getId()]));
    }

    #[TestDox('quem edita a pasta conclui a meta de outra pessoa, como sempre')]
    public function testQuemEditaSegueComoSempre(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$dono, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $editor = $this->criarUsuarioComPermissoes($tenant, ['resources.pasta.view', 'resources.pasta.edit', 'modules.tarefas.view']);
        $metaId = $this->criarMeta($pasta, $dono, [$dono]);
        $this->csrfPrevisivel();

        $this->logarComTenant($client, $editor, $tenant);
        $this->concluir($client, $metaId);

        // A barreira de só ver não o recusa (a meta de outra pessoa segue com a regra da própria meta).
        self::assertStringNotContainsString('Você só pode ver esta pasta', (string) json_encode(json_decode((string) $client->getResponse()->getContent(), true), \JSON_UNESCAPED_UNICODE));
    }
}
