<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Ponto\Controller\OpcoesDaFacialDoPontoController;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Exception\FuncaoDoPontoRecusadaException;
use App\Ponto\Exception\OpcoesDaFacialRecusadasException;
use App\Ponto\Service\FuncoesDoPonto;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * `POST /ponto/configuracoes/facial` (M19.1): as opções da facial do escritório da sessão, só para quem administra o
 * ponto, travadas quando o Master desliga a facial. A mudança vai para o audit_log e NÃO para a trilha do Ponto (D5).
 */
#[CoversClass(OpcoesDaFacialDoPontoController::class)]
#[Group('ponto')]
final class OpcoesDaFacialDoPontoControllerTest extends JusPrimeWebTestCase
{
    use CenarioDeJustificativaTrait;

    private const ROTA = '/ponto/configuracoes/facial';

    private KernelBrowser $client;
    private Tenant $escritorio;
    private User $primario;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfPrevisivel();
        $this->escritorio = $this->escritorio('Escritório Opções');
        $this->primario = $this->pessoa('primario');
        $this->vincularPrimario($this->primario, $this->escritorio);
        $this->facialNoMaster(true);
    }

    #[TestDox('Colaborador sem admin.ponto.manage: 403 antes do CSRF, e nada grava')]
    public function testSemPermissao(): void
    {
        $colaborador = $this->pessoa('colaborador');
        $this->vincularColaborador($colaborador, $this->escritorio);
        $this->logarComTenant($this->client, $colaborador, $this->escritorio);

        $this->client->request('POST', self::ROTA, server: $this->ajax('errado'), content: '{"obrigatoria":true}');

        self::assertResponseStatusCodeSame(403);
        self::assertSame(['erro' => FuncaoDoPontoRecusadaException::RECUSA_SEM_PERMISSAO], $this->json());
        self::assertNull($this->chaves($this->escritorio));
    }

    #[TestDox('CSRF inválido (403), corpo inválido (422), meses fora das opções (422): nada grava')]
    public function testRecusasDoPedido(): void
    {
        $this->entrar();

        $this->client->request('POST', self::ROTA, server: $this->ajax('errado'), content: '{"obrigatoria":true}');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', self::ROTA, server: $this->ajax(), content: '{"obrigatoria":"sim"}');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['erro' => 'Escolha uma das opções do reconhecimento facial.'], $this->json());
        $this->client->request('POST', self::ROTA, server: $this->ajax(), content: '{"fotoMeses":18}');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['erro' => OpcoesDaFacialRecusadasException::RECUSA_MESES_DA_FOTO], $this->json());
        self::assertNull($this->chaves($this->escritorio));
    }

    #[TestDox('Facial desligada pelo Master: 422 com `global: false`, e nada grava')]
    public function testTravadaPeloMaster(): void
    {
        $this->facialNoMaster(false);
        $this->entrar();

        $this->client->request('POST', self::ROTA, server: $this->ajax(), content: '{"obrigatoria":true}');

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['erro' => 'Desativado pelo Master para todos os escritórios.', 'global' => false], $this->json());
        self::assertNull($this->chaves($this->escritorio));
    }

    #[TestDox('O primário grava as opções no escritório da sessão (nunca no do corpo): vai para o audit_log e não para a trilha do Ponto')]
    public function testGravaNoAuditLogSemTrilha(): void
    {
        $outro = $this->escritorio('Outro');
        $this->entrar();

        $this->client->request('POST', self::ROTA, server: $this->ajax(), content: '{"obrigatoria":true,"foto":true,"fotoMeses":6,"tenant":' . $outro->getId() . '}');

        self::assertResponseIsSuccessful();
        self::assertSame(['obrigatoria' => true, 'foto' => true, 'fotoMeses' => 6], $this->json());
        self::assertSame(['ponto-facial-obrigatoria' => true, 'ponto-facial-foto' => true, 'ponto-facial-foto-meses' => 6], $this->chaves($this->escritorio));
        self::assertNull($this->chaves($outro), 'o escritório do corpo não muda');
        self::assertCount(1, $this->emSemFiltro()->getRepository(AuditLog::class)->findBy(['entityClass' => ConfiguracaoDoPonto::class, 'tenantId' => $this->escritorio->getId()]));
        self::assertSame(0, (int) $this->emSemFiltro()->getConnection()->fetchOne('SELECT COUNT(*) FROM ponto_auditoria WHERE tenant_id = ?', [$this->escritorio->getId()]), 'D5: sem evento na trilha do Ponto');

        $this->client->request('POST', self::ROTA, server: $this->ajax(), content: '{"foto":false}');
        self::assertResponseIsSuccessful();
        self::assertSame(['obrigatoria' => true, 'foto' => false, 'fotoMeses' => 6], $this->json(), 'o que não veio fica');
    }

    private function facialNoMaster(bool $ligada): void
    {
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => FuncoesDoPonto::FACIAL]) ?? new RecursoEstado(FuncoesDoPonto::FACIAL);
        $ligada ? $estado->reativar(null, new \DateTimeImmutable()) : $estado->desativar(null, null, null, new \DateTimeImmutable());
        $this->em()->persist($estado);
        $this->em()->flush();
    }

    private function entrar(): void
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);
    }

    /** @return array<string, string> */
    private function ajax(string $token = 'TOKEN_ajax'): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token];
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** @return array<string, mixed>|null */
    private function chaves(Tenant $tenant): ?array
    {
        $chaves = $this->emSemFiltro()->getConnection()->fetchOne('SELECT chaves FROM ponto_config_escritorio WHERE tenant_id = ?', [$tenant->getId()]);

        return $chaves === false ? null : (array) json_decode((string) $chaves, true);
    }
}
