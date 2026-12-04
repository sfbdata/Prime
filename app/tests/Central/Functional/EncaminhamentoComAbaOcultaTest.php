<?php

declare(strict_types=1);

namespace App\Tests\Central\Functional;

use App\Central\Controller\EncaminhamentoController;
use App\Central\Service\GuardaDoEncaminhamento;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\AbaDaPasta;
use App\Pasta\Entity\AbaOcultaDaPasta;
use App\Pasta\Entity\Pasta;
use App\Tests\Central\Support\CentralHttpTrait;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Inteligencia\Support\CriaFixturesInteligenciaTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * "Encaminhar via Chat I.A" com aba da pasta oculta: o item de uma aba escondida da pessoa não aparece no cartão nem é
 * enviado, e não vai para quem também não vê a aba. Itens de outras abas e a pasta inteira seguem iguais.
 */
#[CoversClass(EncaminhamentoController::class)]
#[CoversClass(GuardaDoEncaminhamento::class)]
final class EncaminhamentoComAbaOcultaTest extends JusPrimeWebTestCase
{
    use CriaFixturesInteligenciaTrait;
    use CentralHttpTrait;

    private const VE_PASTA = ['resources.pasta.view', 'resources.pasta.edit'];
    private const SEGREDO = 'TEXTO-DA-ABA-OCULTA combinar o acordo';

    /** @return array{0: Tenant, 1: User, 2: User, 3: User, 4: Pasta, 5: int} escritório, master, ana, bruno, pasta e o registro */
    private function cenario(AbaDaPasta $abaOculta): array
    {
        [$master, $tenant] = $this->criarAdmin();
        $ana = $this->criarUsuarioComPermissoes($tenant, self::VE_PASTA, 'ana');
        $bruno = $this->criarUsuarioComPermissoes($tenant, self::VE_PASTA, 'bruno');
        $pasta = $this->criarPasta($tenant);
        $registro = $this->criarAnotacao($tenant, $pasta, $master, self::SEGREDO);
        $this->em()->persist(AbaOcultaDaPasta::paraTodaAEquipe($tenant, $pasta, $abaOculta, $master, new \DateTimeImmutable()));
        $this->em()->flush();

        return [$tenant, $master, $ana, $bruno, $pasta, (int) $registro->getId()];
    }

    #[TestDox('Cartão de item de aba oculta dá 404 sem o teor; a pasta inteira e quem configura a aba seguem vendo')]
    public function testCartaoDeItemDeAbaOculta(): void
    {
        $client = $this->cliente();
        [$tenant, $master, $ana, , $pasta, $registroId] = $this->cenario(AbaDaPasta::Dados);
        $url = '/central/encaminhar/item?pasta=' . $pasta->getId() . '&tipo=registro_dados&item=' . $registroId;

        $this->logarComTenant($client, $ana, $tenant);
        $client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString('TEXTO-DA-ABA-OCULTA', (string) $client->getResponse()->getContent());
        $client->request('GET', '/central/encaminhar/item?pasta=' . $pasta->getId() . '&tipo=pasta');
        self::assertResponseIsSuccessful();

        $this->logarComTenant($client, $master, $tenant);
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('TEXTO-DA-ABA-OCULTA', (string) $client->getResponse()->getContent());
    }

    #[TestDox('Item de outra aba, com a aba oculta sendo a do Financeiro, segue sendo mostrado')]
    public function testOutraAbaSegueIgual(): void
    {
        $client = $this->cliente();
        [$tenant, , $ana, , $pasta, $registroId] = $this->cenario(AbaDaPasta::Financeiro);

        $this->logarComTenant($client, $ana, $tenant);
        $client->request('GET', '/central/encaminhar/item?pasta=' . $pasta->getId() . '&tipo=registro_dados&item=' . $registroId);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('TEXTO-DA-ABA-OCULTA', (string) $client->getResponse()->getContent());
    }

    #[TestDox('Enviar item de aba oculta dá 404 e nada é gravado; o primário que vê a aba envia, mas não a quem não a vê')]
    public function testEnvioDeItemDeAbaOculta(): void
    {
        $client = $this->cliente();
        [$tenant, $master, $ana, $bruno, $pasta, $registroId] = $this->cenario(AbaDaPasta::Dados);

        $this->logarComTenant($client, $ana, $tenant);
        $this->post($client, '/central/encaminhar', ['pastaId' => $pasta->getId(), 'tipo' => 'registro_dados', 'itemId' => $registroId, 'usuarioId' => $bruno->getId(), 'prioridade' => 'urgente']);
        self::assertResponseStatusCodeSame(404);

        $this->logarComTenant($client, $master, $tenant);
        $this->post($client, '/central/encaminhar', ['pastaId' => $pasta->getId(), 'tipo' => 'registro_dados', 'itemId' => $registroId, 'usuarioId' => $bruno->getId(), 'prioridade' => 'urgente']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Este colega não vê esta pasta.', $this->json($client)['erro']);
        self::assertSame(0, $this->contar('SELECT COUNT(*) FROM central_mensagem WHERE tenant_id = ?', [$tenant->getId()]));
    }

    /** @param list<mixed> $parametros */
    private function contar(string $sql, array $parametros): int
    {
        return (int) $this->em()->getConnection()->fetchOne($sql, $parametros);
    }
}
