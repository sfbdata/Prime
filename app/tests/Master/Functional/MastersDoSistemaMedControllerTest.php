<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\MastersDoSistemaController;
use App\Master\Controller\PainelMasterController;
use App\Master\Repository\PainelMasterRepository;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Master Med pela tela (spec docs/specs/master-med-perfil-e-casca.md §4c, P1 a P8): o produto no POST de promover e
 * remover, a lista "Masters do sistema" com as linhas de quem só é Master Med e o select "Produto".
 *
 * Mesmo armazém de CSRF fixo do MastersDoSistemaControllerTest ('TOKEN_<id>' sempre válido): a recusa vem da regra,
 * não do token. O CSRF inválido tem teste próprio.
 */
#[CoversClass(MastersDoSistemaController::class)]
#[CoversClass(PainelMasterController::class)]
#[CoversClass(PainelMasterRepository::class)]
final class MastersDoSistemaMedControllerTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;
    private User $primario;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->instalarCsrfFixo();

        $this->escritorio = TenantFactory::createOne(['name' => 'Escritório do Master ' . uniqid()])->_real();
        $this->primario   = $this->usuario('Farlei Primário', ['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO']);
        $this->vincular($this->primario, $this->escritorio, sistema: true);
    }

    #[TestDox('o Master primário promove ao Med: ganha só ROLE_MASTER_MED, com flash e auditoria sem escritório')]
    public function testPrimarioPromoveAoMed(): void
    {
        $alvo = $this->usuario('Mara Médica', ['ROLE_USER']);
        $this->vincular($alvo, $this->escritorio, sistema: false);
        $this->entrar($this->primario);

        $this->promover($alvo, 'med');

        self::assertResponseRedirects('/master#aba=perm');
        $papeis = $this->recarregar($alvo)->getRoles();
        self::assertContains('ROLE_MASTER_MED', $papeis);
        self::assertNotContains('ROLE_SUPER_ADMIN', $papeis, 'o Med nunca dá os poderes do sistema BlueJus');
        self::assertNotContains('ROLE_MASTER_PRIMARIO', $papeis);
        $auditoria = $this->auditoriaDeRoles($alvo);
        self::assertCount(1, $auditoria, 'a promoção vai para a auditoria (P8)');
        self::assertNull($auditoria[0]->getTenantId(), 'ato de plataforma grava sem escritório');
        self::assertStringContainsString('ROLE_MASTER_MED', (string) json_encode($auditoria[0]->getChanges()));

        $this->client->followRedirect();
        self::assertStringContainsString('&quot;Mara Médica&quot; agora é Master Med.', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('o Master primário remove o Master Med: só o ROLE_MASTER_MED sai, o vínculo fica, com flash e auditoria sem escritório')]
    public function testPrimarioRemoveOMed(): void
    {
        $alvo = $this->usuario('Mara Médica', ['ROLE_MASTER_MED']);
        $vinculo = $this->vincular($alvo, $this->escritorio, sistema: false);
        $this->entrar($this->primario);

        $this->remover($alvo, 'med');

        self::assertResponseRedirects('/master#aba=perm');
        self::assertSame(['ROLE_USER'], array_values($this->recarregar($alvo)->getRoles()));
        self::assertTrue($this->em->find(UserTenant::class, $vinculo->getId())?->isActive(), 'remover o Med não mexe no vínculo');
        $auditoria = $this->auditoriaDeRoles($alvo);
        self::assertCount(1, $auditoria);
        self::assertNull($auditoria[0]->getTenantId());

        $this->client->followRedirect();
        self::assertStringContainsString('&quot;Mara Médica&quot; deixou de ser Master Med.', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('o Master primário tira o Med de si mesmo: ROLE_SUPER_ADMIN e ROLE_MASTER_PRIMARIO ficam')]
    public function testPrimarioTiraOMedDeSi(): void
    {
        $this->primario->setRoles(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO', 'ROLE_MASTER_MED']);
        $this->em->flush();
        $this->entrar($this->primario);

        $this->remover($this->primario, 'med');

        self::assertResponseRedirects('/master#aba=perm');
        $papeis = $this->recarregar($this->primario)->getRoles();
        self::assertNotContains('ROLE_MASTER_MED', $papeis);
        self::assertContains('ROLE_SUPER_ADMIN', $papeis);
        self::assertContains('ROLE_MASTER_PRIMARIO', $papeis);
    }

    #[TestDox('promover ao Med quem já é Master do BlueJus é recusado; nada muda')]
    public function testRecusaPromoverMasterDoBlueJusAoMed(): void
    {
        $master = $this->usuario('Bruno Master', ['ROLE_SUPER_ADMIN']);
        $this->vincular($master, $this->escritorio, sistema: false);
        $this->entrar($this->primario);

        $this->promover($master, 'med');

        self::assertResponseRedirects('/master#aba=perm');
        self::assertNotContains('ROLE_MASTER_MED', $this->recarregar($master)->getRoles());
        $this->client->followRedirect();
        self::assertStringContainsString('Este usuário já é Master do BlueJus e já administra o Med BlueJus.', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('Med: usuário de OUTRO escritório não é promovido, mesmo com o id forjado')]
    public function testNaoPromoveDeOutroEscritorioAoMed(): void
    {
        $alvo = $this->usuario('Carla de Fora', ['ROLE_USER']);
        $this->vincular($alvo, TenantFactory::createOne(['name' => 'Outro escritório ' . uniqid()])->_real(), sistema: false);
        $this->entrar($this->primario);

        $this->promover($alvo, 'med');

        self::assertResponseRedirects('/master#aba=perm');
        self::assertNotContains('ROLE_MASTER_MED', $this->recarregar($alvo)->getRoles());
        $this->client->followRedirect();
        self::assertStringContainsString('Só usuários ativos desta conta podem ser promovidos a Master.', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('Master secundário recebe a recusa ao promover e ao remover no Med; nada muda')]
    public function testSecundarioRecebeRecusaNoMed(): void
    {
        $secundario = $this->usuario('Master Secundário', ['ROLE_SUPER_ADMIN']);
        $this->vincular($secundario, $this->escritorio, sistema: false);
        $alvo = $this->usuario('Ana Secundária', ['ROLE_USER']);
        $this->vincular($alvo, $this->escritorio, sistema: false);
        $masterMed = $this->usuario('Mara Médica', ['ROLE_MASTER_MED']);
        $this->entrar($secundario);

        $this->promover($alvo, 'med');
        self::assertResponseRedirects('/master#aba=perm');
        $this->client->followRedirect();
        self::assertStringContainsString('Só o Master primário pode promover ou remover Masters.', (string) $this->client->getResponse()->getContent());

        $this->remover($masterMed, 'med');
        self::assertResponseRedirects('/master#aba=perm');
        $this->client->followRedirect();
        self::assertStringContainsString('Só o Master primário pode promover ou remover Masters.', (string) $this->client->getResponse()->getContent());

        self::assertNotContains('ROLE_MASTER_MED', $this->recarregar($alvo)->getRoles());
        self::assertContains('ROLE_MASTER_MED', $this->recarregar($masterMed)->getRoles());
    }

    #[TestDox('usuário comum e quem só é Master Med recebem 403 nos dois POST com o produto Med')]
    public function testComumEMasterMedRecebem403(): void
    {
        $comum = $this->usuario('Primário do Escritório', ['ROLE_USER']);
        $this->vincular($comum, $this->escritorio, sistema: true);
        $masterMed = $this->usuario('Mara Médica', ['ROLE_MASTER_MED']);
        $this->vincular($masterMed, $this->escritorio, sistema: false);

        foreach ([$comum, $masterMed] as $ator) {
            $this->entrar($ator);

            $this->promover($comum, 'med');
            self::assertResponseStatusCodeSame(403);

            $this->remover($masterMed, 'med');
            self::assertResponseStatusCodeSame(403);
        }

        self::assertNotContains('ROLE_MASTER_MED', $this->recarregar($comum)->getRoles());
        self::assertContains('ROLE_MASTER_MED', $this->recarregar($masterMed)->getRoles());
    }

    #[TestDox('Med: CSRF inválido dá 403 e nada muda')]
    public function testCsrfInvalidoNoMed(): void
    {
        $alvo = $this->usuario('Ana Secundária', ['ROLE_USER']);
        $this->vincular($alvo, $this->escritorio, sistema: false);
        $masterMed = $this->usuario('Mara Médica', ['ROLE_MASTER_MED']);
        $this->entrar($this->primario);

        $this->client->request('POST', '/master/masters/promover', ['_token' => 'errado', 'usuario' => $alvo->getId(), 'produto' => 'med']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/master/masters/' . $masterMed->getId() . '/remover', ['_token' => 'TOKEN_master_remover_' . $alvo->getId(), 'produto' => 'med']);
        self::assertResponseStatusCodeSame(403);

        self::assertNotContains('ROLE_MASTER_MED', $this->recarregar($alvo)->getRoles());
        self::assertContains('ROLE_MASTER_MED', $this->recarregar($masterMed)->getRoles());
    }

    #[TestDox('produto desconhecido (ou vazio) é recusado nos dois POST, sem gravar e sem virar BlueJus')]
    public function testProdutoDesconhecidoRecusado(): void
    {
        $alvo = $this->usuario('Ana Secundária', ['ROLE_USER']);
        $this->vincular($alvo, $this->escritorio, sistema: false);
        $master = $this->usuario('Bruno Master', ['ROLE_SUPER_ADMIN', 'ROLE_MASTER_MED']);
        $this->entrar($this->primario);

        foreach (['medico', 'BLUEJUS', ''] as $produto) {
            $this->promover($alvo, $produto);
            self::assertResponseRedirects('/master#aba=perm');
            $this->client->followRedirect();
            self::assertStringContainsString('Escolha um produto da lista.', (string) $this->client->getResponse()->getContent(), 'promover: "' . $produto . '"');

            $this->remover($master, $produto);
            self::assertResponseRedirects('/master#aba=perm');
            $this->client->followRedirect();
            self::assertStringContainsString('Escolha um produto da lista.', (string) $this->client->getResponse()->getContent(), 'remover: "' . $produto . '"');
        }

        self::assertSame(['ROLE_USER'], array_values($this->recarregar($alvo)->getRoles()));
        self::assertEqualsCanonicalizing(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_MED', 'ROLE_USER'], $this->recarregar($master)->getRoles());
        self::assertSame([], $this->auditoriaDeRoles($alvo));
        self::assertSame([], $this->auditoriaDeRoles($master));
    }

    #[TestDox('Produto enviado como lista é pedido inválido (400) e não muda papel nenhum')]
    public function testProdutoComoListaRecusado(): void
    {
        $alvo = $this->usuario('Ana Secundária', ['ROLE_USER']);
        $this->vincular($alvo, $this->escritorio, sistema: false);
        $soMed = $this->usuario('Mara Médica', ['ROLE_MASTER_MED']);
        $this->entrar($this->primario);

        $this->client->request('POST', '/master/masters/promover', ['_token' => 'TOKEN_master_promover', 'usuario' => $alvo->getId(), 'produto' => ['med']]);
        self::assertResponseStatusCodeSame(400);

        $this->client->request('POST', '/master/masters/' . $soMed->getId() . '/remover', ['_token' => 'TOKEN_master_remover_' . $soMed->getId(), 'produto' => ['med']]);
        self::assertResponseStatusCodeSame(400);

        self::assertSame(['ROLE_USER'], array_values($this->recarregar($alvo)->getRoles()));
        self::assertContains('ROLE_MASTER_MED', $this->recarregar($soMed)->getRoles());
        self::assertSame([], $this->auditoriaDeRoles($alvo));
        self::assertSame([], $this->auditoriaDeRoles($soMed));
    }

    #[TestDox('POST sem produto faz o que fazia: promover dá ROLE_SUPER_ADMIN; remover tira só ele e recusa quem só é Master Med')]
    public function testSemProdutoIgualAAntes(): void
    {
        $alvo = $this->usuario('Ana Secundária', ['ROLE_MASTER_MED']);
        $this->vincular($alvo, $this->escritorio, sistema: false);
        $soMed = $this->usuario('Mara Médica', ['ROLE_MASTER_MED']);
        $this->entrar($this->primario);

        $this->promover($alvo, null);
        self::assertResponseRedirects('/master#aba=perm');
        self::assertEqualsCanonicalizing(['ROLE_MASTER_MED', 'ROLE_SUPER_ADMIN', 'ROLE_USER'], $this->recarregar($alvo)->getRoles());
        $this->client->followRedirect();
        self::assertStringContainsString('&quot;Ana Secundária&quot; agora é Master secundário.', (string) $this->client->getResponse()->getContent());

        $this->remover($alvo, null);
        self::assertResponseRedirects('/master#aba=perm');
        self::assertEqualsCanonicalizing(['ROLE_MASTER_MED', 'ROLE_USER'], $this->recarregar($alvo)->getRoles(), 'remover o Master deixa o Master Med (P5)');

        $this->remover($soMed, null);
        self::assertResponseRedirects('/master#aba=perm');
        self::assertContains('ROLE_MASTER_MED', $this->recarregar($soMed)->getRoles());
        $this->client->followRedirect();
        self::assertStringContainsString('Este usuário não é Master.', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('quem foi promovido ao Med abre a central do Med (200) e recebe 403 no /master')]
    public function testPromovidoAbreOMedENaoOMaster(): void
    {
        $alvo = $this->usuario('Mara Médica', ['ROLE_USER']);
        $this->vincular($alvo, $this->escritorio, sistema: false);
        $this->entrar($this->primario);
        $this->promover($alvo, 'med');
        self::assertResponseRedirects('/master#aba=perm');

        $this->entrar($this->recarregar($alvo));

        $this->client->request('GET', '/master/med');
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/master');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('HTML do primário: select Produto na grade, linha do Master Med com selo, sufixo e lixeira depois dos Masters; contagem somada')]
    public function testHtmlDoPrimario(): void
    {
        $this->usuario('Aaron Master', ['ROLE_SUPER_ADMIN']);
        $comOsDois = $this->usuario('Beto Dois Papéis', ['ROLE_SUPER_ADMIN', 'ROLE_MASTER_MED']);
        $soMed = $this->usuario('Aaa Médica', ['ROLE_MASTER_MED']);
        $candidatoMed = $this->usuario('Ana Já Med', ['ROLE_MASTER_MED']);
        $this->vincular($candidatoMed, $this->escritorio, sistema: false);
        $candidato = $this->usuario('Bia Candidata', ['ROLE_USER']);
        $this->vincular($candidato, $this->escritorio, sistema: false);
        $this->entrar($this->primario);

        $crawler = $this->client->request('GET', '/master');

        self::assertResponseIsSuccessful();
        $linhas = $crawler->filter('.mp-masters > .mp-master');
        $classes = $linhas->each(fn (Crawler $l): string => (string) $l->attr('class'));
        $primeiraMed = $this->primeiroIndice($classes, 'mp-master-med');
        self::assertNotNull($primeiraMed);
        foreach ($classes as $i => $classe) {
            self::assertSame($i >= $primeiraMed, str_contains($classe, 'mp-master-med'), 'as linhas do Med vêm depois das dos Masters');
        }
        self::assertMatchesRegularExpression('/^' . $linhas->count() . ' Master\(s\)$/', trim($crawler->filter('.mp-masters > .mp-cab-roxo > span')->first()->text()), 'a contagem soma as linhas do Med');

        $linhaMed = $this->linhaDe($crawler, '.mp-masters > .mp-master.mp-master-med', 'Aaa Médica');
        self::assertSame('MASTER MED', $linhaMed->filter('.mp-tag-med')->text());
        self::assertCount(1, $linhaMed->filter('.mp-avatar.mp-avatar-med'));
        self::assertStringEndsWith(' · Med BlueJus', trim($linhaMed->filter('.mp-master-id > span')->text()));
        self::assertSame('/master/masters/' . $soMed->getId() . '/remover', $linhaMed->filter('form.mp-form-remover')->attr('action'));
        self::assertSame('med', $linhaMed->filter('form.mp-form-remover > input[name="produto"]')->attr('value'));
        self::assertSame('med', $linhaMed->filter('[data-mp-remover-master]')->attr('data-produto'));
        self::assertSame('Remover este Master Med', $linhaMed->filter('[data-mp-remover-master]')->attr('title'));

        // Quem tem os dois papéis aparece uma vez, como Master do BlueJus (P5).
        self::assertCount(0, $crawler->filter('.mp-master-med')->reduce(fn (Crawler $l) => str_contains($l->text(), 'Beto Dois Papéis')));
        $linhaDois = $this->linhaDe($crawler, '.mp-masters > .mp-master.mp-master-secundario', 'Beto Dois Papéis');
        self::assertStringEndsWith(' · BlueJus e Med BlueJus', trim($linhaDois->filter('.mp-master-id > span')->text()));
        self::assertSame('/master/masters/' . $comOsDois->getId() . '/remover', $linhaDois->filter('form')->attr('action'));
        self::assertCount(0, $linhaDois->filter('input[name="produto"]'), 'a lixeira do Master do BlueJus continua sem produto');
        self::assertStringEndsWith(' · BlueJus e Med BlueJus', trim($linhas->first()->filter('.mp-master-id > span')->text()));

        $produto = $crawler->filter('form[data-mp-form-promover] > .mp-promover-grade > select[name="produto"]');
        self::assertCount(1, $produto, 'o select Produto é filho direto da grade do Promover');
        self::assertSame('Produto', $produto->attr('aria-label'));
        self::assertSame(['bluejus' => 'BlueJus', 'med' => 'Med BlueJus'], array_combine(
            $produto->filter('option')->each(fn (Crawler $o): string => (string) $o->attr('value')),
            $produto->filter('option')->each(fn (Crawler $o): string => $o->text()),
        ));
        self::assertSame('bluejus', $produto->filter('option[selected]')->attr('value'), 'BlueJus vem marcado');
        $grade = $crawler->filter('form[data-mp-form-promover] > .mp-promover-grade > *')->each(fn (Crawler $c): string => $c->nodeName() . '.' . $c->attr('name'));
        self::assertSame(['select.usuario', 'select.produto'], array_slice($grade, 0, 2), 'o Produto fica ao lado do select do usuário');

        $usuarios = $crawler->filter('form[data-mp-form-promover] select[name="usuario"]');
        self::assertSame('1', $usuarios->filter('option[value="' . $candidatoMed->getId() . '"]')->attr('data-master-med'));
        self::assertSame('0', $usuarios->filter('option[value="' . $candidato->getId() . '"]')->attr('data-master-med'));
    }

    #[TestDox('HTML do Master secundário: vê a linha do Master Med, sem lixeira e sem select Produto')]
    public function testHtmlDoSecundario(): void
    {
        $secundario = $this->usuario('Master Secundário', ['ROLE_SUPER_ADMIN']);
        $this->vincular($secundario, $this->escritorio, sistema: false);
        $this->usuario('Aaa Médica', ['ROLE_MASTER_MED']);
        $this->entrar($secundario);

        $crawler = $this->client->request('GET', '/master');

        self::assertResponseIsSuccessful();
        $linhaMed = $this->linhaDe($crawler, '.mp-masters > .mp-master.mp-master-med', 'Aaa Médica');
        self::assertSame('MASTER MED', $linhaMed->filter('.mp-tag-med')->text());
        self::assertCount(0, $crawler->filter('.mp-masters [data-mp-remover-master]'));
        self::assertCount(0, $crawler->filter('select[name="produto"]'));
        self::assertCount(0, $crawler->filter('form[data-mp-form-promover]'));
    }

    /** @param list<string> $classes */
    private function primeiroIndice(array $classes, string $classe): ?int
    {
        foreach ($classes as $i => $c) {
            if (str_contains($c, $classe)) {
                return $i;
            }
        }

        return null;
    }

    private function linhaDe(Crawler $crawler, string $seletor, string $nome): Crawler
    {
        $linha = $crawler->filter($seletor)->reduce(fn (Crawler $l): bool => str_contains($l->text(), $nome));
        self::assertCount(1, $linha, $nome);

        return $linha;
    }

    private function promover(User $alvo, ?string $produto): void
    {
        $dados = ['_token' => 'TOKEN_master_promover', 'usuario' => $alvo->getId()];
        if ($produto !== null) {
            $dados['produto'] = $produto;
        }
        $this->client->request('POST', '/master/masters/promover', $dados);
    }

    private function remover(User $alvo, ?string $produto): void
    {
        $dados = ['_token' => 'TOKEN_master_remover_' . $alvo->getId()];
        if ($produto !== null) {
            $dados['produto'] = $produto;
        }
        $this->client->request('POST', '/master/masters/' . $alvo->getId() . '/remover', $dados);
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }

    /** @param list<string> $papeis */
    private function usuario(string $nome, array $papeis): User
    {
        return UserFactory::createOne(['fullName' => $nome, 'roles' => $papeis, 'isActive' => true])->_real();
    }

    private function vincular(User $user, Tenant $tenant, bool $sistema): UserTenant
    {
        $perfil = (new TenantRole())->setTenant($tenant)->setName($sistema ? 'Administrador do Escritório' : 'Advogado (a)')->setIsSystem($sistema);
        $this->em->persist($perfil);
        $vinculo = (new UserTenant($user, $tenant))->setTenantRole($perfil);
        $this->em->persist($vinculo);
        $this->em->flush();

        return $vinculo;
    }

    private function recarregar(User $user): User
    {
        $this->em->clear();
        $recarregado = $this->em->find(User::class, $user->getId());
        self::assertNotNull($recarregado);

        return $recarregado;
    }

    /** @return list<AuditLog> */
    private function auditoriaDeRoles(User $alvo): array
    {
        return array_values(array_filter(
            $this->em->getRepository(AuditLog::class)->findBy(['entityClass' => User::class, 'entityId' => (string) $alvo->getId(), 'action' => 'update']),
            static fn (AuditLog $a): bool => str_contains((string) json_encode($a->getChanges()), 'roles'),
        ));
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
