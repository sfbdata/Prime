<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Functional;

use App\Controller\PastaController;
use App\Expediente\Controller\ExpedienteController;
use App\Pasta\Entity\PrioridadePasta;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * M4.1, etapa 2 (H10 e H11): a prioridade da linha é um botão que abre o menu e grava pela rota de sempre
 * (`pasta_alterar_prioridade`). O botão com seta, a URL e o token só vão a quem EDITA a pasta; quem só vê recebe
 * o botão sem seta e sem clique. A rota continua exigindo editar, o token e um escritório só.
 */
#[CoversClass(ExpedienteController::class)]
#[CoversClass(PastaController::class)]
final class PrioridadeNaLinhaDoExpedienteTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private const SO_VE = ['modules.expediente.view', 'modules.pastas.view', 'resources.pasta.view'];
    private const EDITA = ['modules.expediente.view', 'modules.pastas.view', 'resources.pasta.view', 'resources.pasta.edit'];

    #[TestDox('quem edita recebe o botão da prioridade com seta, URL e token; quem só vê, o botão sem seta, sem URL e sem token')]
    public function testListaEntregaOBotaoConformeAPermissao(): void
    {
        $this->prepararCliente();
        [, $tenant] = $this->criarEscritorio();
        $leitor = $this->criarColaborador($tenant, 'Lia Leitora', self::SO_VE);
        $editor = $this->criarColaborador($tenant, 'Edu Editor', self::EDITA);
        $pasta = $this->criarPasta($tenant);
        $pasta->setPrioridade(PrioridadePasta::Prioridade);
        $this->em()->flush();
        $celula = sprintf('td[data-col="prio"][data-sort="2"] > button.exp-prio-btn[data-pasta-id="%d"]', $pasta->getId());

        $this->entrar($editor, $tenant);
        $crawler = $this->client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral');
        self::assertResponseIsSuccessful();
        $botao = $crawler->filter($celula);
        self::assertCount(1, $botao);
        self::assertSame('prioridade', $botao->attr('data-prio'));
        self::assertSame('Alta', trim($botao->filter('span.exp-prio-rot')->text()));
        self::assertCount(1, $botao->filter('i.bi-flag-fill'));
        self::assertCount(1, $botao->filter('i.bi-chevron-down'));
        self::assertCount(1, $crawler->filter($celula . '.js-prio-pop'));
        self::assertSame('menu', $botao->attr('aria-haspopup'));
        self::assertSame(sprintf('/pasta/%d/prioridade', $pasta->getId()), $botao->attr('data-url'));
        self::assertNotEmpty($botao->attr('data-csrf-token'));

        $this->entrar($leitor, $tenant);
        $crawler = $this->client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral');
        self::assertResponseIsSuccessful();
        $botao = $crawler->filter($celula);
        self::assertCount(1, $botao, 'a pasta aparece, com a prioridade visível');
        self::assertSame('Alta', trim($botao->filter('span.exp-prio-rot')->text()));
        self::assertCount(0, $botao->filter('i.bi-chevron-down'), 'sem permissão: sem seta');
        self::assertCount(0, $crawler->filter($celula . '.js-prio-pop'), 'sem permissão: sem clique');
        self::assertNull($botao->attr('data-url'));
        self::assertNull($botao->attr('data-csrf-token'));
    }

    #[TestDox('Minhas Demandas (desenho 15) não ganha o botão: a prioridade segue o selo estático')]
    public function testDemandasSemBotao(): void
    {
        $this->prepararCliente();
        [, $tenant] = $this->criarEscritorio();
        $editor = $this->criarColaborador($tenant, 'Edu Editor', self::EDITA);
        $pasta = $this->criarPasta($tenant);
        $pasta->setResponsavel($editor);
        $this->em()->flush();
        $this->entrar($editor, $tenant);

        $crawler = $this->client->request('GET', '/demandas');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(sprintf('tr[data-pasta-id="%d"]', $pasta->getId())), 'a pasta aparece nas Demandas');
        self::assertCount(0, $crawler->filter('button.exp-prio-btn'));
        self::assertCount(0, $crawler->filter('.js-prio-pop'));
        self::assertCount(1, $crawler->filter(sprintf('tr[data-pasta-id="%d"] td[data-col="prio"] > span.badge.exp-prio', $pasta->getId())));
    }

    #[TestDox('a rota grava a prioridade para quem edita e devolve JSON; o rótulo novo aparece na Lista')]
    public function testEditorGrava(): void
    {
        $this->prepararCliente();
        [, $tenant] = $this->criarEscritorio();
        $editor = $this->criarColaborador($tenant, 'Edu Editor', self::EDITA);
        $pasta = $this->criarPasta($tenant);
        $this->entrar($editor, $tenant);

        $this->enviar($pasta->getId(), 'urgente');

        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($json);
        self::assertArrayHasKey('label', $json);
        self::assertArrayHasKey('badgeClass', $json);
        $this->em()->clear();
        self::assertSame('urgente', $this->prioridadeGravada($pasta->getId()));

        $crawler = $this->client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral');
        self::assertCount(1, $crawler->filter(sprintf('td[data-col="prio"][data-sort="3"] > button.exp-prio-btn[data-pasta-id="%d"][data-prio="urgente"]', $pasta->getId())));
    }

    #[TestDox('quem só vê recebe 403 em JSON e a prioridade fica igual')]
    public function testLeitorRecebe403(): void
    {
        $this->prepararCliente();
        [, $tenant] = $this->criarEscritorio();
        $leitor = $this->criarColaborador($tenant, 'Lia Leitora', self::SO_VE);
        $pasta = $this->criarPasta($tenant);
        $this->entrar($leitor, $tenant);

        $this->enviar($pasta->getId(), 'urgente');

        self::assertResponseStatusCodeSame(403);
        self::assertArrayHasKey('erro', json_decode((string) $this->client->getResponse()->getContent(), true));
        $this->em()->clear();
        self::assertSame('normal', $this->prioridadeGravada($pasta->getId()));
    }

    #[TestDox('valor inválido devolve 422 com a mensagem e não grava')]
    public function testValorInvalido(): void
    {
        $this->prepararCliente();
        [, $tenant] = $this->criarEscritorio();
        $editor = $this->criarColaborador($tenant, 'Edu Editor', self::EDITA);
        $pasta = $this->criarPasta($tenant);
        $this->entrar($editor, $tenant);

        $this->enviar($pasta->getId(), 'qualquer');

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Prioridade inválida.', json_decode((string) $this->client->getResponse()->getContent(), true)['erro']);
        $this->em()->clear();
        self::assertSame('normal', $this->prioridadeGravada($pasta->getId()));
    }

    #[TestDox('token de segurança errado devolve 403 em JSON e não grava')]
    public function testTokenInvalido(): void
    {
        $this->prepararCliente();
        [, $tenant] = $this->criarEscritorio();
        $editor = $this->criarColaborador($tenant, 'Edu Editor', self::EDITA);
        $pasta = $this->criarPasta($tenant);
        $this->entrar($editor, $tenant);

        $this->enviar($pasta->getId(), 'urgente', 'TOKEN_errado');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('Token de segurança inválido.', json_decode((string) $this->client->getResponse()->getContent(), true)['erro']);
        $this->em()->clear();
        self::assertSame('normal', $this->prioridadeGravada($pasta->getId()));
    }

    #[TestDox('pasta de outro escritório continua 404 e não grava (multi-tenant)')]
    public function testOutroEscritorio404(): void
    {
        $this->prepararCliente();
        [$primario, $tenant] = $this->criarEscritorio();
        [, $outro] = $this->criarEscritorio();
        $alheia = $this->criarPasta($outro);
        $this->entrar($primario, $tenant);
        // O clear() não é ritual: sem ele a pasta criada acima fica no cache de objetos do Doctrine e o TenantFilter
        // não tem o que filtrar (falso verde). Em produção cada request começa sem cache.
        $this->em()->clear();

        $this->enviar($alheia->getId(), 'urgente');

        self::assertResponseStatusCodeSame(404);
        $this->em()->clear();
        self::assertSame('normal', $this->prioridadeGravada($alheia->getId()));
    }

    // ----------------------------------------------------------------- apoio

    private function enviar(int $pastaId, string $prioridade, ?string $token = null): void
    {
        $this->client->xmlHttpRequest('POST', sprintf('/pasta/%d/prioridade', $pastaId), [
            '_token'     => $token ?? 'TOKEN_pasta_prioridade_' . $pastaId,
            'prioridade' => $prioridade,
        ]);
    }

    private function prioridadeGravada(int $pastaId): string
    {
        return (string) $this->em()->getConnection()->fetchOne('SELECT prioridade FROM pasta WHERE id = ?', [$pastaId]);
    }
}
