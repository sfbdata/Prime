<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Master\Entity\RecursoEstado;
use App\Termo\Entity\AceiteTermo;
use App\Termo\Enum\OrigemDoAceite;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Meta\ClienteDaMetaHttp;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\Service\ConfiguracaoDoCadastroNaMeta;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * Peças dos testes funcionais da aba Conexão e do plano B do Master: a chave `whatsapp` do catálogo ligada, o cliente
 * da Meta falso no lugar do HTTP (a suíte nunca fala com a Meta), o cofre com uma chave de teste, o CSRF fixo
 * ('TOKEN_<id>' sempre válido) e escritórios com primário e colaborador.
 *
 * Toda resposta lida por {@see json()} é conferida: o token que o falso concede nunca aparece nela.
 *
 * @phpstan-require-extends JusPrimeWebTestCase
 */
trait MontagemFuncionalDoWhatsapp
{
    private const TOKEN_DA_META = 'token-falso-de-teste';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private ClienteDaMetaFalso $meta;
    private CofreDoWhatsapp $cofre;

    private function montar(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->instalarCsrfFixo();
        $this->meta = new ClienteDaMetaFalso();
        $this->cofre = new CofreDoWhatsapp(str_repeat('ab', 32));
        static::getContainer()->set(ClienteDaMetaHttp::class, $this->meta);
        static::getContainer()->set(CofreDoWhatsapp::class, $this->cofre);
        static::getContainer()->set(ConfiguracaoDoCadastroNaMeta::class, new ConfiguracaoDoCadastroNaMeta('1234567890', '9876543210'));
        $this->chaveDoMaster(true);
    }

    private function chaveDoMaster(bool $ligada): void
    {
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']) ?? new RecursoEstado('whatsapp');
        if ($ligada) {
            $estado->reativar(null, new \DateTimeImmutable());
        } else {
            $estado->desativar(null, null, null, new \DateTimeImmutable());
        }
        $this->em->persist($estado);
        $this->em->flush();
    }

    private function escritorio(bool $liberado = true): Tenant
    {
        $tenant = (new Tenant())->setName('Escritório do WhatsApp ' . uniqid());
        $this->em->persist($tenant);
        $configuracao = new ConfiguracaoDoWhatsapp($tenant);
        if ($liberado) {
            $configuracao->liberarPeloMaster();
        }
        $this->em->persist($configuracao);
        $this->em->flush();

        return $tenant;
    }

    /** Primário (perfil de sistema) do escritório, já logado nele. */
    private function entrarComoPrimario(Tenant $tenant): User
    {
        $papel = (new TenantRole())->setTenant($tenant)->setName('Administrador do Escritório')->setIsSystem(true);
        $this->em->persist($papel);
        $user = $this->usuario(['ROLE_USER']);
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($papel));
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $tenant);

        return $user;
    }

    /** Colaborador com o módulo WhatsApp (perfil que não é de sistema), já logado no escritório. */
    private function entrarComoColaborador(Tenant $tenant): User
    {
        $papel = (new TenantRole())->setTenant($tenant)->setName('Perfil ' . uniqid())->setIsSystem(false);
        $this->em->persist($papel);
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.whatsapp.view']);
        if (null === $permissao) {
            $permissao = (new Permission())->setCode('modules.whatsapp.view')->setDescription('Acesso ao módulo WhatsApp')->setGroup('modules');
            $this->em->persist($permissao);
        }
        $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
        $this->em->persist($concessao);
        $papel->getTenantRolePermissions()->add($concessao);
        $user = $this->usuario(['ROLE_USER']);
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($papel));
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $tenant);

        return $user;
    }

    private function entrarComoMaster(): User
    {
        $master = $this->usuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO']);
        $this->client->loginUser($master);
        $this->marcarTermosAceitos($this->client);

        return $master;
    }

    /** @param list<string> $papeis */
    private function usuario(array $papeis): User
    {
        $u = new User();
        $u->setEmail('whatsapp_conexao_' . uniqid() . '@teste.com');
        $u->setFullName('Pessoa do WhatsApp');
        $u->setPassword('x');
        $u->setRoles($papeis);
        $u->setIsActive(true);
        $this->em->persist($u);
        $this->em->flush();

        return $u;
    }

    /** A linha que a etapa da tela deixa: aceite do termo dado, cadastro na Meta por fazer. */
    private function conexaoConectando(Tenant $tenant, User $quem): ConexaoWhatsapp
    {
        $aceite = new AceiteTermo($quem, 'whatsapp-v1', '127.0.0.1', null, $tenant, OrigemDoAceite::Whatsapp);
        $this->em->persist($aceite);
        $conexao = new ConexaoWhatsapp($tenant, OrigemDaConexao::CadastroMeta, $aceite, $quem);
        $this->em->persist($conexao);
        $this->em->flush();

        return $conexao;
    }

    private function conexaoConectada(Tenant $tenant, string $phoneNumberId = '1001', string $wabaId = '2002'): ConexaoWhatsapp
    {
        $conexao = new ConexaoWhatsapp($tenant, OrigemDaConexao::CadastroMeta, null, null);
        $cifrado = $this->cofre->cifrar(self::TOKEN_DA_META, (int) $tenant->getId(), $phoneNumberId);
        $conexao->concluir('+5561900000000', $phoneNumberId, $wabaId, $cifrado, CofreDoWhatsapp::VERSAO, 'Escritório de Teste');
        $this->em->persist($conexao);
        $this->em->flush();

        return $conexao;
    }

    private function conexaoDo(Tenant $tenant): ?ConexaoWhatsapp
    {
        $this->em->clear();

        return $this->em->getRepository(ConexaoWhatsapp::class)->doEscritorioParaOMaster($this->em->getRepository(Tenant::class)->find($tenant->getId()));
    }

    /** @param array<string, mixed>|string $corpo */
    private function postar(string $url, array|string $corpo = [], string $token = 'TOKEN_whatsapp_conexao'): void
    {
        $this->client->request('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $token,
        ], content: \is_string($corpo) ? $corpo : (string) json_encode($corpo));
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        $conteudo = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString(self::TOKEN_DA_META, $conteudo, 'O token da Meta nunca sai numa resposta.');

        return json_decode($conteudo, true, 8, \JSON_THROW_ON_ERROR);
    }

    /** Nenhuma linha da trilha de auditoria guarda o token, em qualquer coluna. */
    private function trilhaSemToken(): void
    {
        $linhas = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log a WHERE a::text LIKE ?', ['%' . self::TOKEN_DA_META . '%']);
        self::assertSame(0, $linhas, 'O token da Meta nunca vai para a trilha.');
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
