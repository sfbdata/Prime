<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Support;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Repository\UserTenantRepository;
use App\Tenant\Service\RegraDosPrimarios;
use App\Termo\Entity\AceiteTermo;
use App\Termo\Enum\OrigemDoAceite;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\Service\PassosDaConexaoNaMeta;
use App\Whatsapp\Service\PrimarioNaConexaoDoWhatsapp;
use PHPUnit\Framework\TestCase;

/**
 * Peças dos testes unitários da aba Conexão: escritório com id, primário ou colaborador (o vínculo que o repositório
 * devolve), o cofre com uma chave de teste e as conexões em cada situação. Nada de EntityManager: os repositórios do
 * domínio são mockados.
 *
 * @phpstan-require-extends TestCase
 */
trait MontagemDaConexao
{
    private static function chaveDeTeste(): string
    {
        return str_repeat('ab', 32);
    }

    private static function cofre(): CofreDoWhatsapp
    {
        return new CofreDoWhatsapp(self::chaveDeTeste());
    }

    private static function escritorio(int $id = 7): Tenant
    {
        $tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($tenant, $id);

        return $tenant;
    }

    /** @param list<string> $papeis */
    private static function pessoa(array $papeis = ['ROLE_USER']): User
    {
        $usuario = new User();
        $usuario->setRoles($papeis);

        return $usuario;
    }

    /** A guarda real, com o vínculo que o repositório devolve: perfil de sistema (primário) ou não (colaborador). */
    private function guarda(bool $primario): PrimarioNaConexaoDoWhatsapp
    {
        $vinculos = $this->createStub(UserTenantRepository::class);
        $vinculos->method('findAtivoPorUserETenant')->willReturnCallback(
            static fn (User $u, Tenant $t): UserTenant => (new UserTenant($u, $t))->setTenantRole((new TenantRole())->setTenant($t)->setName('Perfil')->setIsSystem($primario)),
        );

        return new PrimarioNaConexaoDoWhatsapp($vinculos, new RegraDosPrimarios($vinculos));
    }

    private static function passos(ClienteDaMetaFalso $meta, ConexaoWhatsappRepository $conexoes, ?LogEmMemoria $log = null, ?CofreDoWhatsapp $cofre = null): PassosDaConexaoNaMeta
    {
        return new PassosDaConexaoNaMeta($meta, $cofre ?? self::cofre(), $conexoes, $log ?? new LogEmMemoria());
    }

    /** A conexão que o aceite dos termos deixou em Conectando. */
    private static function conexaoConectando(Tenant $tenant): ConexaoWhatsapp
    {
        $aceite = new AceiteTermo(new User(), 'whatsapp-v1', '127.0.0.1', null, $tenant, OrigemDoAceite::Whatsapp);

        return new ConexaoWhatsapp($tenant, OrigemDaConexao::CadastroMeta, $aceite, null);
    }

    /** Conectada ao número 1001 da conta 2002, com o token cifrado pelo cofre de teste. */
    private static function conexaoConectada(Tenant $tenant, string $token = 'token-falso-de-teste'): ConexaoWhatsapp
    {
        $conexao = self::conexaoConectando($tenant);
        $conexao->concluir('+5561900000000', '1001', '2002', self::cofre()->cifrar($token, (int) $tenant->getId(), '1001'), CofreDoWhatsapp::VERSAO, 'Escritório de Teste');

        return $conexao;
    }
}
