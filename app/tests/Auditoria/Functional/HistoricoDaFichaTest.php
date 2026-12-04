<?php

declare(strict_types=1);

namespace App\Tests\Auditoria\Functional;

use App\Controller\AuditLogController;
use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Profile\Entity\UserProfile;
use App\Profile\UseCase\EditarDadosPessoaisPelaFichaUseCase;
use App\Tenant\Controller\TenantUserProfileController;
use App\Tenant\Service\HistoricoDaFicha;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Quem gerencia usuários edita os dados de qualquer pessoa do escritório, inclusive do primário titular. O que se exige é
 * o registro: quem alterou, de quem, quando e quais campos, legível na trilha do escritório da ficha.
 */
#[CoversClass(HistoricoDaFicha::class)]
#[CoversClass(EditarDadosPessoaisPelaFichaUseCase::class)]
#[CoversClass(TenantUserProfileController::class)]
#[CoversClass(AuditLogController::class)]
final class HistoricoDaFichaTest extends JusPrimeWebTestCase
{
    use ApoioDoDesfazer;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $tenant;
    private User $titular;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em     = static::getContainer()->get(EntityManagerInterface::class);
        $this->tenant = $this->escritorio();
        $this->titular = $this->pessoa('Titular');

        $primario = (new TenantRole())->setTenant($this->tenant)->setName('Administrador do Escritório')->setIsSystem(true);
        $this->em->persist($primario);
        $this->em->getRepository(UserTenant::class)->findOneBy(['user' => $this->titular])?->setTenantRole($primario);
        $this->tenant->setCriadoPor($this->titular);
        $this->em->flush();
    }

    #[TestDox('Os dados pessoais do titular mudam e ficam registrados com autor e campos, sem os valores; salvar sem mudar não registra')]
    public function testDadosPessoais(): void
    {
        $gestor = $this->entrarCom(['admin.users.manage', 'admin.audit.view']);

        $this->salvarDados(['nomeCompleto' => 'Titular da Silva', 'cpf' => '529.982.247-25', 'ctps' => '7654321']);
        $this->salvarDados(['cpf' => '52998224725']);

        self::assertSame('7654321', $this->em->getRepository(UserProfile::class)->findOneBy(['user' => $this->titular->getId()])?->getCtps());
        $linhas = $this->linhas(HistoricoDaFicha::DADOS_PESSOAIS);
        self::assertCount(1, $linhas);
        self::assertSame([$gestor->getId(), $gestor->getEmail(), $this->tenant->getId()], [$linhas[0]->getActorUserId(), $linhas[0]->getActorEmail(), $linhas[0]->getTenantId()]);
        self::assertSame(['diff' => ['changes' => ['nomeCompleto' => [], 'cpf' => [], 'ctps' => []]]], $linhas[0]->getChanges());
    }

    #[TestDox('A troca do nome fica no escritório da ficha, com o autor, mesmo com outro escritório na sessão')]
    public function testNome(): void
    {
        $gestor = $this->entrarCom(['admin.users.manage']);
        $this->trocarNome('Primeiro Nome');

        $outro = $this->escritorio();
        $gestor = $this->em->find(User::class, $gestor->getId()) ?? $gestor;
        $this->em->persist(new UserTenant($gestor, $outro));
        $this->em->flush();
        $this->logarComTenant($this->client, $gestor, $outro);
        $this->trocarNome('Segundo Nome');

        $nomes = array_map(static fn (AuditLog $l): array => [
            $l->getActorUserId(), $l->getTenantId(), $l->getChanges()['diff']['changes']['fullName']['to'] ?? null,
        ], $this->linhas('update'));
        self::assertSame([
            [$gestor->getId(), $this->tenant->getId(), 'Primeiro Nome'],
            [$gestor->getId(), $this->tenant->getId(), 'Segundo Nome'],
        ], $nomes);
    }

    #[TestDox('A trilha mostra senha, dados pessoais e nome com rótulo, data, autor e pessoa, nos dois filtros e sem "desfazer"')]
    public function testTelaDaTrilha(): void
    {
        $gestor = $this->entrarCom(['admin.users.manage', 'admin.audit.view']);
        $this->salvarDados(['nomeCompleto' => 'Titular da Silva', 'cpf' => '529.982.247-25']);
        $this->trocarNome('Titular Novo');
        $this->registrarSenha($gestor);

        foreach ([['entity' => User::class], ['user' => (string) $gestor->getId()]] as $filtro) {
            $tela = $this->client->request('GET', '/auditoria', $filtro);
            self::assertResponseIsSuccessful();
            foreach (['Senha alterada' => 'Campos alterados: Senha', 'Dados pessoais alterados' => 'Campos alterados: Nome completo, CPF', 'Nome alterado' => '1 campo(s) alterado(s)'] as $acao => $resumo) {
                $linha = $tela->filter('tbody > tr:not(.collapse)')->reduce(static fn ($tr): bool => $tr->filter('.badge')->count() > 0 && trim($tr->filter('.badge')->text()) === $acao);
                self::assertCount(1, $linha, $acao);
                $texto = $linha->text();
                self::assertStringContainsString($resumo, $texto);
                self::assertStringContainsString((string) $gestor->getEmail(), $texto);
                self::assertStringContainsString((string) $this->titular->getEmail(), $texto);
                self::assertMatchesRegularExpression('#\d{2}/\d{2}/\d{4} \d{2}:\d{2}:\d{2}#', $texto);
                self::assertCount(0, $linha->filter('form[action*="/desfazer"]'));
            }
            self::assertStringNotContainsString('529.982.247-25', $tela->filter('tbody')->text());
        }
    }

    /** @param array<string, string> $campos */
    private function salvarDados(array $campos): void
    {
        $form = $this->client->request('GET', $this->url('edit-role'))->filter('form[action$="/dados-pessoais"]')->form();
        $form->setValues(array_combine(array_map(static fn (string $c): string => "dados_pessoais[$c]", array_keys($campos)), $campos));
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->em->clear();
    }

    private function trocarNome(string $nome): void
    {
        $form = $this->client->request('GET', $this->url('edit-role'))->filter('form[action$="/edit-name"]')->form(['fullName' => $nome]);
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->em->clear();
    }

    private function registrarSenha(User $gestor): void
    {
        // O container muda a cada requisição: o histórico e o EntityManager precisam vir do mesmo.
        $em = static::getContainer()->get(EntityManagerInterface::class);
        [$ator, $alvo, $tenant] = [$em->find(User::class, $gestor->getId()), $em->find(User::class, $this->titular->getId()), $em->find(Tenant::class, $this->tenant->getId())];
        self::assertTrue($ator instanceof User && $alvo instanceof User && $tenant instanceof Tenant);
        static::getContainer()->get(HistoricoDaFicha::class)->registrar(HistoricoDaFicha::SENHA, $ator, $alvo, $tenant, ['password']);
        $em->flush();
    }

    /** @return list<AuditLog> */
    private function linhas(string $acao): array
    {
        return $this->em->getRepository(AuditLog::class)->findBy(['action' => $acao, 'entityId' => (string) $this->titular->getId(), 'route' => ['app_tenant_user_dados_pessoais', 'app_tenant_user_edit_name']], ['id' => 'ASC']);
    }

    private function url(string $fim): string
    {
        return sprintf('/tenant/%d/user/%d/%s', $this->tenant->getId(), $this->titular->getId(), $fim);
    }

    private function escritorio(): Tenant
    {
        $tenant = (new Tenant())->setName('Histórico ' . uniqid());
        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }
}
