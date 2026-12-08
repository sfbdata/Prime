<?php

declare(strict_types=1);

namespace App\Tests\Tenant\Functional;

use App\Entity\Tenant\Tenant;
use App\Tenant\Exception\PurgaRecusada;
use App\Tenant\UseCase\PurgarEscritorioUseCase;
use App\Tests\Factory\Auth\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Testa a etapa mais perigosa do job: o HARD DELETE de um escritório em quarentena.
 * Semeia um grafo completo de dados tenant-scoped via DBAL (para não depender de dezenas
 * de factories) e prova: purga completa, ISOLAMENTO cross-tenant (inegociável),
 * preservação do User compartilhado, guarda de elegibilidade, guard anti-drift e limpeza
 * de disco. Roda em KernelTestCase → TenantFilter DESLIGADO, igual ao CLI.
 */
#[CoversClass(PurgarEscritorioUseCase::class)]
final class PurgarEscritorioUseCaseTest extends KernelTestCase
{
    use Factories;

    private EntityManagerInterface $em;
    private Connection $conn;
    private PurgarEscritorioUseCase $sut;

    protected function setUp(): void
    {
        self::bootKernel();
        $c          = static::getContainer();
        $this->em   = $c->get(EntityManagerInterface::class);
        $this->conn = $this->em->getConnection();
        $this->sut  = $c->get(PurgarEscritorioUseCase::class);
    }

    #[TestDox('Purga apaga TODAS as linhas tenant-scoped do escritório e o próprio tenant')]
    public function testPurgaCompletaRemoveTudoDoTenant(): void
    {
        $tenant = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $userId = UserFactory::createOne()->getId();
        $this->semear((int) $tenant->getId(), $userId);

        self::assertGreaterThan(0, array_sum($this->contarPorTenant((int) $tenant->getId())), 'sanidade: seed populou dados');
        self::assertSame(1, $this->contarPorTenant((int) $tenant->getId())['voto.liberacao'], 'sanidade: a contagem enxerga o schema voto');

        $resultado = $this->sut->executar($tenant, dryRun: false);

        self::assertSame(0, $this->existeTenant((int) $tenant->getId()), 'o tenant deve ser apagado');
        self::assertSame(0, array_sum($this->contarPorTenant((int) $tenant->getId())), 'nenhuma linha tenant-scoped pode sobrar');
        self::assertSame(1, $resultado->linhasPorTabela['voto.liberacao'] ?? 0, 'a liberação do Voto sai pela ordem de deleção, não pela cascata');
        self::assertSame(1, $resultado->linhasPorTabela['ponto_auditoria'] ?? 0, 'a trilha do Ponto (E9) sai pela ordem de deleção');
        self::assertSame(1, $resultado->linhasPorTabela['ponto_cadastro_facial'] ?? 0, 'o cadastro facial (M19.1) sai pela ordem de deleção, com o template');
        self::assertSame(1, $resultado->linhasPorTabela['ponto_batida_recusada'] ?? 0, 'a batida recusada por GPS sai pela ordem de deleção');
        self::assertSame(1, $resultado->linhasPorTabela['ponto_rede_da_sede'] ?? 0, 'a rede vista na sede sai pela ordem de deleção');
        self::assertSame(1, $resultado->linhasPorTabela['ponto_conferencia_de_local'] ?? 0, 'a conferência do local sai pela ordem de deleção, antes da batida');
        self::assertSame(5, $resultado->linhasPorTabela['ponto_ajuste'] ?? 0, 'os ajustes de batida (E10) saem antes da justificativa e da batida');
        self::assertSame(1, $resultado->linhasPorTabela['registro_ponto'] ?? 0, 'a batida gravada sai com o escape da purga');
        self::assertSame(1, $resultado->linhasPorTabela['justificativa_ponto'] ?? 0);
        self::assertSame('', $this->escapeDaPurga(), 'o escape da purga volta a vazio depois do laço');
        foreach (['voto.assembleia', 'voto.assembleia_pauta', 'voto.assembleia_opcao', 'voto.assembleia_unidade', 'voto.assembleia_participacao'] as $tabelaDaAssembleia) {
            self::assertSame(1, $resultado->linhasPorTabela[$tabelaDaAssembleia] ?? 0, "$tabelaDaAssembleia sai pela ordem de deleção, não pela cascata");
        }
        self::assertSame([1, 1], [$resultado->linhasPorTabela['ponto_folha_aceite'] ?? 0, $resultado->linhasPorTabela['ponto_folha_emitida'] ?? 0], 'aceite e folha emitida (E16) saem pela ordem, o aceite antes');
        self::assertGreaterThan(0, $resultado->totalLinhas());
        self::assertFalse($resultado->simulado);
    }

    #[TestDox('Purgar um escritório NÃO toca nos dados de outro (isolamento inegociável)')]
    public function testIsolamentoNaoTocaOutroTenant(): void
    {
        $userId = UserFactory::createOne()->getId();

        $tenantA = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $tenantB = $this->criarTenant(ativo: true);
        $this->semear((int) $tenantA->getId(), $userId);
        $this->semear((int) $tenantB->getId(), $userId);

        $antesB   = $this->contarPorTenant((int) $tenantB->getId());
        $permsB   = (int) $this->conn->fetchOne('SELECT COUNT(*) FROM permission');
        self::assertGreaterThan(0, array_sum($antesB));
        self::assertSame(1, $antesB['voto.liberacao'], 'sanidade: B tem a liberação do Voto');

        $this->sut->executar($tenantA, dryRun: false);

        self::assertSame(1, $this->existeTenant((int) $tenantB->getId()), 'tenant B intacto');
        self::assertSame($antesB, $this->contarPorTenant((int) $tenantB->getId()), 'nenhuma linha de B pode mudar');
        self::assertSame(1, $antesB['ponto_auditoria'], 'a trilha do Ponto de B fica inteira');
        self::assertSame(1, $antesB['ponto_cadastro_facial'], 'o cadastro facial de B fica');
        self::assertSame(1, $antesB['ponto_batida_recusada'], 'a batida recusada por GPS de B fica');
        self::assertSame(1, $antesB['ponto_rede_da_sede'], 'a rede vista na sede de B fica');
        self::assertSame(1, $antesB['ponto_conferencia_de_local'], 'a conferência do local de B fica');
        self::assertSame(5, $antesB['ponto_ajuste'], 'os ajustes de batida de B ficam inteiros');
        self::assertSame(1, $antesB['registro_ponto'], 'a batida gravada de B fica');
        self::assertSame([1, 1], [$antesB['ponto_folha_aceite'], $antesB['ponto_folha_emitida']], 'sanidade: B tem folha emitida e aceite (E16)');
        self::assertSame($permsB, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM permission'), 'catálogo global permission preservado');
    }

    #[TestDox('E10: o escape da purga vale só para o escritório purgado e só durante a purga: depois dela, a batida de outro escritório continua sem poder ser apagada')]
    public function testEscapeDaPurgaSoDoProprioEscritorio(): void
    {
        $userId  = UserFactory::createOne()->getId();
        $tenantA = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $tenantB = $this->criarTenant(ativo: true);
        $this->semear((int) $tenantA->getId(), $userId);
        $this->semear((int) $tenantB->getId(), $userId);

        $this->sut->executar($tenantA, dryRun: false);

        self::assertSame('', $this->escapeDaPurga(), 'nada do escape sobra na transação de quem chamou a purga');
        $this->conn->beginTransaction();
        try {
            $this->conn->executeStatement('DELETE FROM registro_ponto WHERE tenant_id = ?', [$tenantB->getId()]);
            $erro = null;
        } catch (DriverException $e) {
            $erro = $e->getMessage();
        } finally {
            $this->conn->rollBack();
        }
        self::assertNotNull($erro, 'o banco aceitou apagar a batida de outro escritório depois da purga');
        self::assertStringContainsString('A batida gravada do ponto não pode ser apagada', $erro);
        self::assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM registro_ponto WHERE tenant_id = ?', [$tenantB->getId()]));
    }

    #[TestDox('User compartilhado sobrevive à purga; só o vínculo com o escritório purgado some')]
    public function testUserCompartilhadoSobrevive(): void
    {
        $userId = UserFactory::createOne()->getId();

        $tenantA = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $tenantB = $this->criarTenant(ativo: true);
        $this->semear((int) $tenantA->getId(), $userId);
        $this->semear((int) $tenantB->getId(), $userId);

        $this->sut->executar($tenantA, dryRun: false);

        self::assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM "user" WHERE id = :u', ['u' => $userId]), 'User preservado');
        self::assertSame(0, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM user_tenant WHERE user_id = :u AND tenant_id = :t', ['u' => $userId, 't' => $tenantA->getId()]), 'vínculo com A removido');
        self::assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM user_tenant WHERE user_id = :u AND tenant_id = :t', ['u' => $userId, 't' => $tenantB->getId()]), 'vínculo com B preservado');
    }

    #[TestDox('Indicações sobrevivem à purga do escritório de origem: a origem vira nula e a atribuição pelo link fica')]
    public function testIndicacaoSobreviveAPurga(): void
    {
        $quemIndicou = UserFactory::createOne()->getId();
        $contaNova = UserFactory::createOne()->getId();
        $tenant = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $this->semear((int) $tenant->getId(), $quemIndicou);
        $sql = 'INSERT INTO indicacao (canal, criada_em, email, nome, indicado_por_id, tenant_origem_id, indicado_user_id, por_cadastro)'
            . ' VALUES (:canal, :em, :email, NULL, :por, :origem, :indicado, :cadastro) RETURNING id';
        $envio = (int) $this->conn->fetchOne($sql, ['canal' => 'email', 'em' => '2026-10-20 10:00:00', 'email' => 'ana@exemplo.com', 'por' => $quemIndicou, 'origem' => $tenant->getId(), 'indicado' => null, 'cadastro' => 'false']);
        $atribuicao = (int) $this->conn->fetchOne($sql, ['canal' => 'link', 'em' => '2026-10-20 11:00:00', 'email' => null, 'por' => $quemIndicou, 'origem' => $tenant->getId(), 'indicado' => $contaNova, 'cadastro' => 'true']);

        $this->sut->executar($tenant, dryRun: false);

        $linhas = $this->conn->fetchAllAssociativeIndexed('SELECT id, tenant_origem_id, indicado_user_id, por_cadastro FROM indicacao WHERE id IN (:a, :b)', ['a' => $envio, 'b' => $atribuicao]);
        self::assertCount(2, $linhas, 'a purga do escritório não apaga indicação');
        self::assertNull($linhas[$envio]['tenant_origem_id']);
        self::assertNull($linhas[$atribuicao]['tenant_origem_id']);
        self::assertSame($contaNova, (int) $linhas[$atribuicao]['indicado_user_id'], 'a atribuição pelo link continua ligada à conta nova');
        self::assertTrue((bool) $linhas[$atribuicao]['por_cadastro']);
    }

    #[TestDox('Dry-run relata o que seria apagado sem apagar nada')]
    public function testDryRunNaoApaga(): void
    {
        $tenant = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $userId = UserFactory::createOne()->getId();
        $this->semear((int) $tenant->getId(), $userId);

        $resultado = $this->sut->executar($tenant, dryRun: true);

        self::assertTrue($resultado->simulado);
        self::assertNotSame([], $resultado->linhasPorTabela);
        self::assertSame(1, $resultado->linhasPorTabela['voto.liberacao'] ?? 0, 'o dry-run conta a liberação do Voto');
        self::assertSame(1, $this->existeTenant((int) $tenant->getId()), 'dry-run não pode apagar o tenant');
        self::assertGreaterThan(0, array_sum($this->contarPorTenant((int) $tenant->getId())), 'dry-run não pode apagar linhas');
    }

    #[TestDox('Não purga escritório ATIVO')]
    public function testNaoPurgaEscritorioAtivo(): void
    {
        $tenant = $this->criarTenant(ativo: true);

        $this->expectException(\LogicException::class);
        $this->sut->executar($tenant, dryRun: false);
    }

    #[TestDox('Não purga escritório ainda dentro da carência de quarentena')]
    public function testNaoPurgaDentroDaCarencia(): void
    {
        $tenant = $this->criarTenant(ativo: false, excluidoEm: '-10 days');

        $this->expectException(\LogicException::class);
        $this->sut->executar($tenant, dryRun: false);
    }

    #[TestDox('Corrida: conta recuperada da quarentena DEPOIS de entrar na lista não é purgada (guarda relida após o FOR UPDATE)')]
    public function testContaRecuperadaDepoisDaCargaNaoEhPurgada(): void
    {
        $tenant   = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $tenantId = (int) $tenant->getId();
        $this->semear($tenantId, (int) UserFactory::createOne()->_real()->getId());
        $antes = array_sum($this->contarPorTenant($tenantId));

        // A entidade (a "lista do job") ainda diz quarentena vencida; o banco já foi recuperado pelo Master.
        $this->conn->executeStatement('UPDATE tenant SET is_active = TRUE, excluido_em = NULL WHERE id = :t', ['t' => $tenantId]);

        $this->assertPurgaRecusada($tenant, 'Só é possível purgar escritório inativo');
        self::assertSame(1, $this->existeTenant($tenantId));
        self::assertSame($antes, array_sum($this->contarPorTenant($tenantId)), 'nada foi apagado');
    }

    #[TestDox('Corrida: criador trocado no banco depois da carga adia a purga')]
    public function testCriadorTrocadoAdiaAPurga(): void
    {
        $tenant   = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $tenantId = (int) $tenant->getId();
        $outro    = UserFactory::createOne()->_real();
        $this->conn->executeStatement('UPDATE tenant SET criado_por_id = :u WHERE id = :t', ['u' => $outro->getId(), 't' => $tenantId]);

        $this->assertPurgaRecusada($tenant, 'O criador do escritório mudou');
        self::assertSame(1, $this->existeTenant($tenantId));
    }

    #[TestDox('A purga nunca apaga a conta do Master: pelo criador e, sem criador, pelo Master com vínculo ativo (C5)')]
    public function testNaoPurgaContaDoMaster(): void
    {
        $master = UserFactory::createOne(['roles' => ['ROLE_SUPER_ADMIN']])->_real();

        $doCriador = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $doCriador->setCriadoPor($master);
        $this->em->flush();
        $this->assertPurgaRecusada($doCriador, 'A conta do Master nunca é purgada.');

        $semCriador = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $this->ins('user_tenant', ['user_id' => $master->getId(), 'tenant_id' => $semCriador->getId(), 'is_active' => true, 'created_at' => '2020-01-01 00:00:00']);
        $this->assertPurgaRecusada($semCriador, 'A conta do Master nunca é purgada.');

        self::assertSame(1, $this->existeTenant((int) $doCriador->getId()));
        self::assertSame(1, $this->existeTenant((int) $semCriador->getId()));
    }

    #[TestDox('Criador comum promovido a Master no banco depois da carga: não purga (roles relidos após o FOR UPDATE)')]
    public function testCriadorPromovidoAMasterDepoisDaCargaNaoPurga(): void
    {
        $criador = UserFactory::createOne(['roles' => ['ROLE_USER']])->_real();
        $tenant  = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $tenant->setCriadoPor($criador);
        $this->em->flush();

        // Em memória o criador continua comum; no banco, virou Master.
        $this->conn->executeStatement('UPDATE "user" SET roles = :r WHERE id = :u', ['r' => '["ROLE_SUPER_ADMIN"]', 'u' => $criador->getId()]);

        $this->assertPurgaRecusada($tenant, 'A conta do Master nunca é purgada.');
        self::assertSame(1, $this->existeTenant((int) $tenant->getId()));
    }

    private function assertPurgaRecusada(Tenant $tenant, string $trecho): void
    {
        try {
            $this->sut->executar($tenant, dryRun: false);
            self::fail('a purga deveria ser recusada');
        } catch (PurgaRecusada $e) {
            self::assertStringContainsString($trecho, $e->getMessage());
        }
    }

    #[TestDox('Guard anti-drift: tabela tenant-scoped fora da ordem aborta a purga (tenant preservado)')]
    public function testGuardAntiDriftAborta(): void
    {
        $tenant   = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $tenantId = (int) $tenant->getId();

        // Simula uma tabela tenant-scoped NOVA que ninguém adicionou à ordem de deleção.
        $this->conn->executeStatement('CREATE TABLE _drift_teste (id serial PRIMARY KEY, tenant_id integer NOT NULL)');
        $this->conn->executeStatement('INSERT INTO _drift_teste (tenant_id) VALUES (:t)', ['t' => $tenantId]);

        // A exceção fica guardada e as asserções vêm depois: um `self::fail()` dentro do `try` seria pego pelo próprio
        // catch (o AssertionFailedError do PHPUnit estende RuntimeException) e a falha não diria que a purga passou.
        $erro = null;
        try {
            $this->sut->executar($tenant, dryRun: false);
        } catch (\RuntimeException $e) {
            $erro = $e;
        } finally {
            $this->conn->executeStatement('DROP TABLE IF EXISTS _drift_teste');
        }

        self::assertNotNull($erro, 'a purga não abortou com a tabela _drift_teste fora da ordem');
        self::assertStringContainsString('_drift_teste', $erro->getMessage());
        self::assertSame(1, $this->existeTenant($tenantId), 'rollback: o tenant não pode ter sido apagado');
    }

    /**
     * Prova 2 da spec voto-redes-do-schema. Sem FK para tenant (como as tabelas do Voto da M3 em diante) o banco não
     * barra a purga: só a conferência, olhando o schema `voto`, impede apagar o escritório deixando a linha órfã.
     */
    #[TestDox('Guard anti-drift: tabela do schema voto fora da ordem aborta a purga (tenant preservado)')]
    public function testGuardAntiDriftAbortaComTabelaNoSchemaVoto(): void
    {
        $tenant   = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $tenantId = (int) $tenant->getId();

        $this->conn->executeStatement('CREATE TABLE voto._drift_teste (id serial PRIMARY KEY, tenant_id int NOT NULL)');
        $this->conn->executeStatement('INSERT INTO voto._drift_teste (tenant_id) VALUES (:t)', ['t' => $tenantId]);

        $erro = null;
        try {
            $this->sut->executar($tenant, dryRun: false);
        } catch (\RuntimeException $e) {
            $erro = $e;
        } finally {
            $this->conn->executeStatement('DROP TABLE IF EXISTS voto._drift_teste');
        }

        self::assertNotNull($erro, 'a purga não abortou com a tabela voto._drift_teste fora da ordem');
        self::assertStringContainsString('voto._drift_teste', $erro->getMessage());
        self::assertSame(1, $this->existeTenant($tenantId), 'rollback: o tenant não pode ter sido apagado');
    }

    #[TestDox('Purga remove os arquivos em disco (anexos e diretório de peças do tenant)')]
    public function testDiscoRemoveArquivos(): void
    {
        $clientesDir = (string) static::getContainer()->getParameter('clientes_uploads_dir');
        $pastasDir   = (string) static::getContainer()->getParameter('uploads_dir');

        $tenant   = $this->criarTenant(ativo: false, excluidoEm: '-400 days');
        $tenantId = (int) $tenant->getId();
        $userId   = UserFactory::createOne()->getId();

        // Anexo flat (cliente_documento) num arquivo real em disco.
        @mkdir($clientesDir, 0o777, true);
        $nomeAnexo = bin2hex(random_bytes(8)) . '.pdf';
        file_put_contents($clientesDir . '/' . $nomeAnexo, 'x');
        $clienteId = $this->ins('cliente', $this->dadosCliente($tenantId));
        $this->ins('cliente_documento', [
            'titulo' => 'Doc', 'categoria' => 'geral', 'caminho_arquivo' => $nomeAnexo,
            'nome_original' => 'd.pdf', 'mime_type' => 'application/pdf', 'tamanho_bytes' => 1,
            'uploaded_at' => '2020-01-01 00:00:00', 'cliente_id' => $clienteId, 'tenant_id' => $tenantId,
        ]);

        // Diretório de peças keyed por tenant.
        $pecaDir = $pastasDir . '/' . $tenantId;
        @mkdir($pecaDir, 0o777, true);
        file_put_contents($pecaDir . '/' . bin2hex(random_bytes(8)) . '.jpg', 'y');

        $resultado = $this->sut->executar($tenant, dryRun: false);

        self::assertFileDoesNotExist($clientesDir . '/' . $nomeAnexo, 'anexo flat removido');
        self::assertDirectoryDoesNotExist($pecaDir, 'diretório de peças do tenant removido');
        self::assertGreaterThanOrEqual(2, $resultado->arquivosRemovidos);
    }

    // ----------------------------------------------------------------- helpers

    private function criarTenant(bool $ativo, ?string $excluidoEm = null): Tenant
    {
        $tenant = new Tenant();
        $tenant->setName('Tenant ' . uniqid());
        $tenant->setIsActive($ativo);

        if ($excluidoEm !== null) {
            $tenant->setExcluidoEm(new \DateTimeImmutable($excluidoEm));
        }

        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }

    /** O valor do escape do gatilho de `registro_ponto` na transação (vazio quando nunca foi posto nem foi limpo). */
    private function escapeDaPurga(): string
    {
        return (string) $this->conn->fetchOne("SELECT COALESCE(current_setting('bluejus.purga_do_escritorio', true), '')");
    }

    private function existeTenant(int $tenantId): int
    {
        return (int) $this->conn->fetchOne('SELECT COUNT(*) FROM tenant WHERE id = :t', ['t' => $tenantId]);
    }

    /**
     * A mesma descoberta da purga (todos os schemas da aplicação): o "nada sobra" não fica cego ao `voto`.
     *
     * @return list<string>
     */
    private function tabelasTenant(): array
    {
        $tabelas = $this->conn->fetchFirstColumn(PurgarEscritorioUseCase::SQL_TABELAS_COM_TENANT_ID);

        return array_values(array_diff($tabelas, ['audit_log']));
    }

    /** @return array<string,int> */
    private function contarPorTenant(int $tenantId): array
    {
        $contagens = [];

        foreach ($this->tabelasTenant() as $tabela) {
            $citada = implode('.', array_map($this->conn->quoteSingleIdentifier(...), explode('.', $tabela)));
            $contagens[$tabela] = (int) $this->conn->fetchOne(
                sprintf('SELECT COUNT(*) FROM %s WHERE tenant_id = :t', $citada),
                ['t' => $tenantId],
            );
        }

        return $contagens;
    }

    /**
     * @param array<string,mixed> $dados
     */
    private function ins(string $tabela, array $dados): int
    {
        $cols = implode(', ', array_map(static fn (string $c): string => '"' . $c . '"', array_keys($dados)));
        $ph   = implode(', ', array_map(static fn (string $c): string => ':' . $c, array_keys($dados)));

        $tipos = [];
        foreach ($dados as $col => $valor) {
            if (is_bool($valor)) {
                $tipos[$col] = ParameterType::BOOLEAN;
            }
        }

        return (int) $this->conn->fetchOne(
            sprintf('INSERT INTO %s (%s) VALUES (%s) RETURNING id', $tabela, $cols, $ph),
            $dados,
            $tipos,
        );
    }

    /**
     * Ajustes de batida do Ponto (E10): a linhagem do registro (alteração, desconsideração ligada à justificativa,
     * restauração) e a inclusão do esquecimento ligada à justificativa, desconsiderada ao voltar para análise. Todas as
     * FKs (registro, justificativa, inclusão, anterior, desfaz) são NO ACTION: a purga tem de apagar os ajustes antes da
     * justificativa e da batida, e a batida só sai com o escape da purga do próprio escritório (gatilho).
     *
     * @return int quantas linhas de `ponto_ajuste` foram semeadas
     */
    private function semearAjustesDoPonto(int $t, int $u, int $registro, int $justificativa): int
    {
        $base = ['autor_nome' => 'Autor', 'autor_id' => $u, 'criado_em' => '2020-01-02 00:00:00', 'tenant_id' => $t, 'user_id' => $u];
        $a = '2020-01-01 08:00:00';
        $b = '2020-01-01 08:30:00';

        $alteracao = $this->ins('ponto_ajuste', $base + ['tipo' => 'alteracao', 'motivo' => 'Hora errada', 'registro_ponto_id' => $registro, 'tipo_marcacao_anterior' => 'entrada', 'data_hora_anterior' => $a, 'tipo_marcacao_nova' => 'entrada', 'data_hora_nova' => $b]);
        $fora      = $this->ins('ponto_ajuste', $base + ['tipo' => 'desconsideracao', 'motivo' => 'Análise', 'registro_ponto_id' => $registro, 'anterior_id' => $alteracao, 'justificativa_id' => $justificativa, 'tipo_marcacao_anterior' => 'entrada', 'data_hora_anterior' => $b]);
        $this->ins('ponto_ajuste', $base + ['tipo' => 'restauracao', 'motivo' => 'Volta', 'registro_ponto_id' => $registro, 'anterior_id' => $fora, 'desfaz_id' => $fora, 'tipo_marcacao_nova' => 'entrada', 'data_hora_nova' => $b]);
        $inclusao  = $this->ins('ponto_ajuste', $base + ['tipo' => 'inclusao', 'motivo' => 'Esquecimento', 'justificativa_id' => $justificativa, 'tipo_marcacao_nova' => 'saida', 'data_hora_nova' => '2020-01-01 18:00:00']);
        $this->ins('ponto_ajuste', $base + ['tipo' => 'desconsideracao', 'motivo' => 'Voltou para análise', 'inclusao_id' => $inclusao, 'anterior_id' => $inclusao, 'desfaz_id' => $inclusao, 'justificativa_id' => $justificativa, 'tipo_marcacao_anterior' => 'saida', 'data_hora_anterior' => '2020-01-01 18:00:00']);

        return 5;
    }

    /** @return array<string,mixed> */
    private function dadosCliente(int $t): array
    {
        return [
            'email' => 'cli' . uniqid() . '@x.com', 'cep' => '00000-000', 'endereco' => 'Rua',
            'cidade' => 'Cidade', 'estado' => 'SP', 'criado_at' => '2020-01-01 00:00:00',
            'tipo' => 'PF', 'tenant_id' => $t,
        ];
    }

    /** Semeia uma linha em cada tabela tenant-scoped (e filhos por cascata) do tenant. */
    private function semear(int $t, int $u): void
    {
        $ts  = '2020-01-01 00:00:00';
        $d   = '2020-01-01';
        $uid = uniqid();
        $hex = static fn (): string => bin2hex(random_bytes(8)) . '.pdf';

        // Permissões / papéis / vínculo
        $permId = $this->ins('permission', ['code' => 'perm_' . $uid, 'description' => 'Perm', 'group' => 'geral']);
        $roleId = $this->ins('tenant_role', ['name' => 'Admin ' . $uid, 'is_system' => true, 'created_at' => $ts, 'tenant_id' => $t]);
        $this->ins('tenant_role_permission', ['granted_at' => $ts, 'tenant_role_id' => $roleId, 'permission_id' => $permId]);
        $this->ins('user_tenant', ['is_active' => true, 'created_at' => $ts, 'user_id' => $u, 'tenant_id' => $t, 'tenant_role_id' => $roleId]);

        // Estruturais
        $sedeDoPonto = $this->ins('sede', ['nome' => 'Sede', 'latitude' => 0, 'longitude' => 0, 'raio_permitido' => 100, 'timezone' => 'America/Sao_Paulo', 'tenant_id' => $t]);
        $this->ins('cargo', ['nome' => 'Cargo', 'tenant_id' => $t]);
        $lot = $this->ins('lotacao', ['nome' => 'Lotacao', 'tenant_id' => $t]);

        // Jornada + bloco (bloqueador intermediário)
        $jt = $this->ins('jornada_tenant', ['carga_horaria_semanal' => 40, 'alerta_habilitado' => true, 'tenant_id' => $t, 'validacao_repouso_habilitada' => false, 'minimo_minutos_repouso' => 0, 'validacao_interjornada_habilitada' => false, 'minimo_minutos_interjornada' => 0]);
        $this->ins('bloco_jornada', ['dias_semana' => '[1,2,3,4,5]', 'entrada' => '08:00', 'saida' => '17:00', 'minutos_bloco' => 480, 'jornada_tenant_id' => $jt, 'tenant_id' => $t]);
        // Jornada da pessoa + bloco: o bloco tem escritório próprio (fatia 6) e sai antes da jornada
        $jc = $this->ins('jornada_colaborador', ['alerta_habilitado' => true, 'carga_horaria_diaria' => 480, 'dias_semana' => '[1,2,3,4,5]', 'vale_a_partir_de' => '2026-01-01', 'user_id' => $u, 'tenant_id' => $t]);
        $this->ins('bloco_jornada_colaborador', ['dias_semana' => '[1,2,3,4,5]', 'entrada' => '08:00', 'saida' => '17:00', 'minutos_bloco' => 480, 'jornada_colaborador_id' => $jc, 'tenant_id' => $t]);

        // Cliente + documento (bloqueador intermediário)
        $cli = $this->ins('cliente', $this->dadosCliente($t));
        $this->ins('cliente_documento', ['titulo' => 'Doc', 'categoria' => 'geral', 'caminho_arquivo' => $hex(), 'nome_original' => 'd.pdf', 'mime_type' => 'application/pdf', 'tamanho_bytes' => 1, 'uploaded_at' => $ts, 'cliente_id' => $cli, 'tenant_id' => $t]);
        // Histórico do cadastro (E12 3d): cai com o cliente, mas a FK de tenant é NO ACTION.
        $this->ins('cliente_historico', ['em' => $ts, 'texto' => 'Fulano alterou nome', 'tenant_id' => $t, 'cliente_id' => $cli, 'autor_id' => $u]);

        // Cobranças (Etapa 1): carteira→cliente, objeto→carteira, vínculo→pessoa+objeto. Exercita a
        // ordem FK-safe da purga (carteira apagada antes de cliente) e o isolamento entre escritórios.
        $carteira = $this->ins('cobranca_carteira', ['nome' => 'Carteira', 'modo' => 'unico', 'forma_honorarios' => 'sem_percentual', 'tolerancia_atraso_dias' => 0, 'criado_em' => $ts, 'tenant_id' => $t, 'cliente_id' => $cli]);
        $pessoa   = $this->ins('cobranca_pessoa', ['nome' => 'Pessoa', 'criado_em' => $ts, 'tenant_id' => $t]);
        $objeto   = $this->ins('cobranca_objeto', ['identificacao' => 'Objeto', 'criado_em' => $ts, 'tenant_id' => $t, 'carteira_id' => $carteira]);
        $this->ins('cobranca_vinculo_pessoa_objeto', ['tipo_vinculo' => 'proprietario', 'data_inicio' => $d, 'criado_em' => $ts, 'tenant_id' => $t, 'pessoa_id' => $pessoa, 'objeto_id' => $objeto]);

        // Cobranças (Etapa 2): caso→objeto+pessoa, obrigação→caso, evento→caso. Exercita a ordem
        // FK-safe (evento/obrigação antes do caso; caso antes de objeto/pessoa).
        $caso = $this->ins('cobranca_caso', ['status' => 'ativo', 'forma_honorarios' => 'sem_percentual', 'criado_em' => $ts, 'tenant_id' => $t, 'objeto_id' => $objeto, 'pessoa_cobrada_atual_id' => $pessoa]);
        $obrigacao = $this->ins('cobranca_obrigacao', ['descricao' => 'Competência', 'valor_original' => 10000, 'vencimento_original' => $d, 'encargos_reconhecidos' => 0, 'criado_em' => $ts, 'tenant_id' => $t, 'caso_id' => $caso]);
        $this->ins('cobranca_evento_historico', ['tipo' => 'caso_aberto', 'ocorrido_em' => $ts, 'descricao' => 'Caso aberto', 'tenant_id' => $t, 'caso_id' => $caso]);

        // Cobranças (Etapa 3): pagamento→caso, alocação→pagamento+obrigação, liquidação→caso. Exercita
        // a ordem FK-safe (alocação antes de pagamento/obrigação; pagamento/liquidação antes do caso).
        $pagamento = $this->ins('cobranca_pagamento', ['data' => $d, 'valor_divida' => 6000, 'valor_encargos' => 0, 'valor_honorarios' => 0, 'criado_em' => $ts, 'tenant_id' => $t, 'caso_id' => $caso]);
        $this->ins('cobranca_alocacao_pagamento', ['valor' => 6000, 'tenant_id' => $t, 'pagamento_id' => $pagamento, 'obrigacao_id' => $obrigacao]);
        $this->ins('cobranca_liquidacao', ['tipo' => 'bem_movel', 'descricao_bem' => 'Bem', 'valor_atribuido_bem' => 5000, 'valor_reconhecido' => 4000, 'data' => $d, 'criado_em' => $ts, 'tenant_id' => $t, 'caso_id' => $caso]);

        // Cobranças (Etapa 4): acordo→caso; parcela aponta acordo_origem_id. Exercita a ordem FK-safe
        // (obrigação apagada antes do acordo; acordo antes do caso).
        $acordo = $this->ins('cobranca_acordo', ['status' => 'ativo', 'data_acordo' => $d, 'criado_em' => $ts, 'tenant_id' => $t, 'caso_id' => $caso]);
        $this->ins('cobranca_obrigacao', ['descricao' => 'Parcela de acordo', 'valor_original' => 5000, 'vencimento_original' => $d, 'encargos_reconhecidos' => 0, 'criado_em' => $ts, 'tenant_id' => $t, 'caso_id' => $caso, 'acordo_origem_id' => $acordo]);

        // Documentos da Carteira e do Acordo (Ajustes #4/#5): exercita a ordem FK-safe adicionada
        // à ORDEM_DELECAO (documento apagado ANTES do dono) e a limpeza do mesmo diretório flat
        // de disco (sem subdiretório novo).
        $this->ins('cobranca_carteira_documento', ['titulo' => 'Ata', 'categoria' => 'outro', 'caminho_arquivo' => $hex(), 'nome_original' => 'ata.pdf', 'mime_type' => 'application/pdf', 'tamanho_bytes' => 1, 'uploaded_at' => $ts, 'tenant_id' => $t, 'carteira_id' => $carteira]);
        $this->ins('cobranca_acordo_documento', ['titulo' => 'Termo', 'categoria' => 'outro', 'caminho_arquivo' => $hex(), 'nome_original' => 'termo.pdf', 'mime_type' => 'application/pdf', 'tamanho_bytes' => 1, 'uploaded_at' => $ts, 'tenant_id' => $t, 'acordo_id' => $acordo]);

        // Cobranças (Etapa 5): próxima ação aponta o caso (NO ACTION). Exercita a ordem FK-safe
        // (apagada antes do caso).
        $this->ins('cobranca_proxima_acao', ['descricao' => 'Verificar pagamento', 'status' => 'pendente', 'criado_em' => $ts, 'tenant_id' => $t, 'caso_id' => $caso]);

        // Cobranças (Etapa 6): seção→caso; documento→caso+seção. Exercita a ordem FK-safe (documento
        // antes de seção; ambos antes do caso) e a limpeza do diretório de disco por tenant.
        $secaoCobr = $this->ins('cobranca_secao', ['nome' => 'Acordos', 'ordem' => 0, 'criada_em' => $ts, 'tenant_id' => $t, 'caso_id' => $caso]);
        $this->ins('cobranca_documento', ['titulo' => 'TERMO', 'categoria' => 'termo_acordo', 'caminho_arquivo' => $hex(), 'nome_original' => 'termo.pdf', 'mime_type' => 'application/pdf', 'tamanho_bytes' => 1, 'uploaded_at' => $ts, 'ordem' => 0, 'tenant_id' => $t, 'caso_id' => $caso, 'secao_id' => $secaoCobr]);

        // Pasta + seção + documento (bloqueador intermediário)
        $pasta = $this->ins('pasta', ['nup' => 'NUP-' . $uid, 'data_abertura' => $ts, 'created_at' => $ts, 'tenant_id' => $t]);
        $this->ins('pasta_secao', ['nome' => 'Secao', 'criada_em' => $ts, 'pasta_id' => $pasta, 'tenant_id' => $t]);
        // Fatia C: o documento aponta para um arquivo_armazenado real (FK RESTRICT): a ordem da purga tem que apagar o documento antes.
        $chaveFisica = $hex();
        $arquivoId   = $this->ins('arquivo_armazenado', ['codigo' => 'DOC-TEST-TEST-' . substr($uid, 0, 4), 'tamanho_bytes' => 1, 'chave_fisica' => $chaveFisica, 'criado_em' => $ts, 'tenant_id' => $t]);
        $this->ins('pasta_documento', ['arquivo_id' => $arquivoId, 'titulo' => 'PDoc', 'categoria' => 'geral', 'caminho_arquivo' => $chaveFisica, 'nome_original' => 'p.pdf', 'mime_type' => 'application/pdf', 'tamanho_bytes' => 1, 'uploaded_at' => $ts, 'pasta_id' => $pasta, 'tenant_id' => $t]);

        // Processo + movimentação + parte + documento (bloqueadores intermediários)
        $proc = $this->ins('processo', ['numero_processo' => 'PROC-' . $uid, 'orgao_julgador' => 'OJ', 'sigla_tribunal' => 'TJSP', 'classe_processual' => 'CLS', 'assunto_processual' => 'ASS', 'situacao_processo' => 'ativo', 'instancia' => '1', 'tenant_id' => $t]);
        $this->ins('movimentacao_processo', ['processo_id' => $proc, 'descricao' => 'Mov', 'tenant_id' => $t]);
        $this->ins('parte_processo', ['processo_id' => $proc, 'tipo' => 'autor', 'nome' => 'Parte', 'tenant_id' => $t]);
        $this->ins('assunto_processo', ['processo_id' => $proc, 'nome' => 'Assunto', 'codigo' => 123, 'tenant_id' => $t]);
        $this->ins('documento_processo', ['processo_id' => $proc, 'tipo' => 'peticao', 'nome_original' => 'dp.pdf', 'caminho_arquivo' => $hex(), 'criado_em' => $ts, 'tenant_id' => $t]);

        // Tarefa + mensagem + notificação
        $tarefa = $this->ins('tarefa', ['pasta_id' => $pasta, 'titulo' => 'Tarefa', 'descricao' => 'desc', 'status' => 'pendente', 'data_criacao' => $ts, 'tenant_id' => $t]);
        $this->ins('tarefa_mensagem', ['tarefa_id' => $tarefa, 'usuario_id' => $u, 'mensagem' => 'msg', 'criado_em' => $ts, 'tenant_id' => $t, 'arquivo_anexo' => $hex()]);
        $this->ins('notificacao', ['usuario_id' => $u, 'tipo' => 'info', 'titulo' => 'N', 'lida' => false, 'criada_em' => $ts, 'tenant_id' => $t]);

        // Chamado + anexo
        $cham = $this->ins('chamado', ['solicitante_id' => $u, 'titulo' => 'C', 'descricao' => 'd', 'categoria' => 'geral', 'prioridade' => 'baixa', 'status' => 'aberto', 'criado_em' => $ts, 'tenant_id' => $t]);
        $this->ins('chamado_anexo', ['chamado_id' => $cham, 'nome_original' => 'a.pdf', 'nome_arquivo' => $hex(), 'mime_type' => 'application/pdf', 'tamanho' => 1, 'criado_em' => $ts, 'enviado_por_id' => $u]);

        // Evento
        $this->ins('evento', ['criador_id' => $u, 'titulo' => 'E', 'data_inicio' => $ts, 'data_fim' => $ts, 'status' => 'ativo', 'cor' => '#fff', 'dia_inteiro' => false, 'recorrente' => false, 'criado_em' => $ts, 'visibilidade' => 'privado', 'tenant_id' => $t]);

        // Kanban (board → coluna → card → anexo)
        $board = $this->ins('kanban_board', ['nome' => 'B', 'criado_em' => $ts, 'tenant_id' => $t, 'criado_por_id' => $u]);
        // tenant_id nas filhas: denormalizado do pai desde a fatia 2 da spec de isolamento
        // multi-tenant. Aqui vai explícito porque a inserção é SQL cru e não passa pelos
        // construtores, que são quem deriva o tenant do pai no código de produção.
        $col   = $this->ins('kanban_coluna', ['nome' => 'Col', 'tipo' => 'todo', 'posicao' => 0, 'board_id' => $board, 'tenant_id' => $t]);
        $card  = $this->ins('kanban_card', ['titulo' => 'Card', 'posicao' => 0, 'criado_em' => $ts, 'coluna_id' => $col, 'board_id' => $board, 'criado_por_id' => $u, 'tenant_id' => $t]);
        $this->ins('kanban_anexo', ['nome_original' => 'k.pdf', 'caminho' => $hex(), 'tamanho' => 1, 'mime_type' => 'application/pdf', 'criado_em' => $ts, 'card_id' => $card, 'criado_por_id' => $u, 'tenant_id' => $t]);

        // Diversos tenant-scoped
        $this->ins('marcador', ['nome' => 'M', 'ordem' => 0, 'criado_at' => $ts, 'tenant_id' => $t, 'criado_por_id' => $u]);
        $this->ins('legenda_cor', ['nome' => 'L', 'cor' => '#000', 'criado_at' => $ts, 'tenant_id' => $t]);
        $this->ins('feriado', ['nome' => 'F', 'data' => $d, 'recorrente' => false, 'tenant_id' => $t]);
        // E6 do Ponto: o feriado da lotação segura a lotação (chave NO ACTION) e sai antes dela; a versão do histórico também.
        $this->ins('feriado', ['nome' => 'FL', 'data' => $d, 'recorrente' => false, 'tenant_id' => $t, 'lotacao_id' => $lot]);
        $this->ins('lotacao_vigencia', ['user_id' => $u, 'tenant_id' => $t, 'lotacao_id' => $lot]);
        $registro      = $this->ins('registro_ponto', ['data_hora' => $ts, 'tipo' => 'entrada', 'user_id' => $u, 'tenant_id' => $t]);
        $justificativa = $this->ins('justificativa_ponto', ['data' => $d, 'status' => 'pendente', 'user_id' => $u, 'abono_parcial' => false, 'tenant_id' => $t, 'anexo_path' => $hex()]);
        $this->semearAjustesDoPonto($t, $u, $registro, $justificativa);
        // Configuração do Ponto do escritório (E7): a camada Escritório das chaves e os ajustes.
        $this->ins('ponto_config_escritorio', ['chaves' => '{"ponto-geo":false}', 'atualizado_em' => $ts, 'atualizado_por_id' => $u, 'tenant_id' => $t]);
        // Trilha de auditoria do Ponto (E9): a cadeia do escritório sai com ele, e a do outro fica (isolamento).
        $this->ins('ponto_auditoria', ['sequencia' => 1, 'em' => $ts, 'autor_id' => $u, 'autor_nome' => 'Autor', 'acao' => 'batida_registrada', 'detalhe' => '{}', 'tenant_id' => $t]);
        // Cadastro facial do Ponto (M19.1): o template biométrico sai pela ordem de deleção, e o do outro fica.
        $this->ins('ponto_cadastro_facial', ['template_cifrado' => 'template-de-teste', 'versao_chave' => 1, 'versao_modelo' => 'sface_2021dec', 'situacao' => 'autorizado', 'versao_texto_aceite' => 1, 'decidido_em' => $ts, 'user_id' => $u, 'tenant_id' => $t]);
        // Batida recusada por GPS do Ponto (spec ponto-recusas-de-gps): sai com o escritório, e a do outro fica.
        $this->ins('ponto_batida_recusada', ['ocorrida_em' => $ts, 'motivo' => 'fora_do_raio', 'precisao_gps' => '12.50', 'user_id' => $u, 'tenant_id' => $t]);
        // Rede vista na sede do Ponto (spec ponto-sem-gps-rede-do-escritorio): sai com o escritório, e a do outro fica.
        $this->ins('ponto_rede_da_sede', ['rede' => str_repeat('a', 64), 'dia' => $d, 'vista_em' => $ts, 'sede_id' => $sedeDoPonto, 'user_id' => $u, 'tenant_id' => $t]);
        // Conferência do local da batida pela rede (spec ponto-sem-gps-rede-do-escritorio F3): aponta para a batida (NO
        // ACTION), então a ordem da purga tem que apagá-la antes de registro_ponto; a do outro escritório fica.
        $this->ins('ponto_conferencia_de_local', ['resultado' => 'divergente', 'latitude' => '-23.55000000', 'longitude' => '-46.63000000', 'precisao_gps' => '10.00', 'distancia_metros' => 1500, 'lida_em' => $ts, 'sede_id' => $sedeDoPonto, 'registro_ponto_id' => $registro, 'user_id' => $u, 'tenant_id' => $t]);
        // Folha emitida e aceite da folha (E16): o aceite aponta para a folha vista (NO ACTION), então a ordem da purga
        // tem que apagar o aceite antes da folha.
        $folha = $this->ins('ponto_folha_emitida', ['ano' => 2020, 'mes' => 1, 'codigo' => 'BJF-' . strtoupper(substr(md5($uid . $t), 0, 14)), 'hmac' => str_repeat('f', 64), 'versao_chave' => 1, 'emitida_em' => $ts, 'impressao_registros' => str_repeat('a', 64), 'dados_assinados' => '{}', 'user_id' => $u, 'emitida_por_id' => $u, 'tenant_id' => $t]);
        $this->ins('ponto_folha_aceite', ['ano' => 2020, 'mes' => 1, 'numero' => 1, 'situacao' => 'concordo', 'aceito_em' => $ts, 'hmac' => str_repeat('e', 64), 'versao_chave' => 1, 'dados_assinados' => '{}', 'user_id' => $u, 'folha_emitida_id' => $folha, 'tenant_id' => $t]);
        $this->ins('aceite_termo', ['versao' => 'v-' . $uid, 'aceito_em' => $ts, 'ip' => '127.0.0.1', 'user_id' => $u, 'tenant_id' => $t]);
        $this->ins('invitation', ['email' => 'inv' . $uid . '@x.com', 'token_hash' => hash('sha256', 'tok-' . $uid), 'type' => 'office', 'status' => 'pending', 'created_at' => $ts, 'expires_at' => $ts, 'tenant_id' => $t]);
        $this->ins('access_request', ['resource_type' => 'pasta', 'resource_id' => $pasta, 'action' => 'view', 'requested_at' => $ts, 'user_id' => $u, 'tenant_id' => $t]);
        $this->ins('resource_access', ['resource_type' => 'pasta', 'resource_id' => $pasta, 'granted_at' => $ts, 'user_id' => $u, 'tenant_id' => $t]);

        // BlueJus Voto: a liberação do escritório, no schema `voto` (spec voto-redes-do-schema).
        $this->ins('voto.liberacao', ['liberado' => true, 'criada_em' => $ts, 'atualizada_em' => $ts, 'tenant_id' => $t]);

        // Assembleia de condomínio (spec voto-assembleia-condominio, seção 3): as 5 tabelas, com um voto registrado.
        $assembleia = $this->ins('voto.assembleia', ['codigo_publico' => bin2hex(random_bytes(16)), 'titulo' => 'AGO', 'peso' => 'unidade', 'estado' => 'publicada', 'criada_por_nome' => 'Gestor', 'criada_em' => $ts, 'tenant_id' => $t]);
        $pautaVoto = $this->ins('voto.assembleia_pauta', ['assembleia_id' => $assembleia, 'ordem' => 1, 'titulo' => 'Contas', 'estado' => 'aberta', 'tenant_id' => $t]);
        $this->ins('voto.assembleia_opcao', ['pauta_id' => $pautaVoto, 'numero' => 1, 'rotulo' => 'Sim', 'abstencao' => false, 'total_unidades' => 1, 'total_peso' => '1', 'tenant_id' => $t]);
        $unidade = $this->ins('voto.assembleia_unidade', ['assembleia_id' => $assembleia, 'identificacao' => '101', 'bloco' => 'A', 'apta' => true, 'semente' => bin2hex(random_bytes(16)), 'token_hash' => hash('sha256', 'voto-' . $uid), 'tenant_id' => $t]);
        $this->ins('voto.assembleia_participacao', ['unidade_id' => $unidade, 'pauta_id' => $pautaVoto, 'registrada_em' => $ts, 'tenant_id' => $t]);
    }
}
