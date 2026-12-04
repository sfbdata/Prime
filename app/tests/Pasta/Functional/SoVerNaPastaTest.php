<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Functional;

use App\Djen\Entity\PublicacaoDjen;
use App\Pasta\EventListener\BarreiraDoCadeadoListener;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Regra: quem só pode ver a pasta (a permissão de ver sem a de editar) não altera nada nela, nem pela tela nem pela
 * rota. Continuam abertas as preferências da própria pessoa (favoritar, acompanhar). Quem edita segue com tudo.
 */
#[CoversClass(BarreiraDoCadeadoListener::class)]
#[Group('pasta')]
final class SoVerNaPastaTest extends JusPrimeWebTestCase
{
    use CriaFixturesPushDaPastaTrait;
    use CriaUsuarioComPermissoesTrait;

    private const NUMERO = '07011345720258070007';

    /** O corpo da resposta com os acentos de volta (o JSON do servidor escapa o unicode). */
    private function conteudo(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client): string
    {
        $corpo = (string) $client->getResponse()->getContent();

        return (string) json_encode(json_decode($corpo, true) ?? $corpo, \JSON_UNESCAPED_UNICODE);
    }

    /** @return iterable<string, array{string}> */
    public static function escritasDaPasta(): iterable
    {
        yield 'anotar' => ['/pasta/{id}/mensagem'];
        yield 'gerar link externo do Push' => ['/pasta/{id}/push/links'];
        yield 'revogar link externo do Push' => ['/pasta/{id}/push/links/1/revogar'];
        yield 'renovar link externo do Push' => ['/pasta/{id}/push/links/1/renovar'];
        yield 'excluir análise de IA' => ['/pasta/{id}/ia/analises/1/excluir'];
        yield 'marcar análise de IA como interna' => ['/pasta/{id}/ia/analises/1/interna'];
        yield 'criar meta pela pasta' => ['/tarefas/pasta/{id}/criar'];
        yield 'criar seção' => ['/pasta/{id}/secao'];
        yield 'excluir documentos em lote' => ['/pasta/{id}/documentos/excluir-lote'];
        yield 'mover documentos em lote' => ['/pasta/{id}/documentos/mover-lote'];
        yield 'duplicar a pasta' => ['/pasta/{id}/duplicar'];
        yield 'buscar movimentações agora' => ['/pasta/{id}/push/buscar'];
        yield 'marcar publicação como lida para o escritório' => ['/pasta/{id}/push/1/lida'];
        yield 'pedir análise do Push à I.A.' => ['/pasta/{id}/ia/push/analises'];
        yield 'pedir análise de agente' => ['/pasta/{id}/ia/agentes/gestor/analises'];
        yield 'pedir análise de comando' => ['/pasta/{id}/ia/comandos/analise/analises'];
        yield 'marcar análise de I.A. como lida' => ['/pasta/{id}/ia/analises/1/lida'];
        yield 'marcar análise de I.A. como não lida' => ['/pasta/{id}/ia/analises/1/nao-lida'];
    }

    #[DataProvider('escritasDaPasta')]
    #[TestDox('só ver: a escrita da pasta é recusada com o aviso de só visualização')]
    public function testQuemSoVeNaoEscreve(string $caminho): void
    {
        $client = static::createClient();
        [, $tenant] = $this->criarAdmin();
        $pasta  = $this->criarPasta($tenant);
        $leitor = $this->criarUsuarioComPermissoes($tenant, ['resources.pasta.view', 'modules.pastas.view']);

        $this->logarComTenant($client, $leitor, $tenant);
        $client->request('POST', str_replace('{id}', (string) $pasta->getId(), $caminho), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('Você só pode ver esta pasta', $this->conteudo($client));
    }

    #[DataProvider('escritasDaPasta')]
    #[TestDox('quem edita: a barreira de só ver deixa passar (a ação responde pela própria regra)')]
    public function testQuemEditaNaoEBarrado(string $caminho): void
    {
        $client = static::createClient();
        [, $tenant] = $this->criarAdmin();
        $pasta  = $this->criarPasta($tenant);
        $editor = $this->criarUsuarioComPermissoes($tenant, ['resources.pasta.view', 'resources.pasta.edit', 'modules.pastas.view']);

        $this->logarComTenant($client, $editor, $tenant);
        $client->request('POST', str_replace('{id}', (string) $pasta->getId(), $caminho), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        self::assertStringNotContainsString('Você só pode ver esta pasta', $this->conteudo($client));
    }

    #[TestDox('só ver: favoritar e acompanhar continuam, são preferências da própria pessoa')]
    public function testPreferenciasPessoaisContinuam(): void
    {
        $client = static::createClient();
        [, $tenant] = $this->criarAdmin();
        $pasta  = $this->criarPasta($tenant);
        $leitor = $this->criarUsuarioComPermissoes($tenant, ['resources.pasta.view', 'modules.pastas.view']);

        $this->logarComTenant($client, $leitor, $tenant);
        foreach (['/pasta/{id}/favorito', '/pasta/{id}/acompanhar', '/pasta/{id}/timeline/visita'] as $caminho) {
            $client->request('POST', str_replace('{id}', (string) $pasta->getId(), $caminho), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
            self::assertStringNotContainsString('Você só pode ver esta pasta', $this->conteudo($client), $caminho);
        }
    }

    #[TestDox('só ver: a tela não oferece o formulário de anotar nem o link externo do Push; quem edita vê os dois')]
    public function testTelaAcompanhaARegra(): void
    {
        $client = static::createClient();
        [, $tenant] = $this->criarAdmin();
        $pasta  = $this->criarPasta($tenant);
        $leitor = $this->criarUsuarioComPermissoes($tenant, ['resources.pasta.view', 'modules.pastas.view']);
        $editor = $this->criarUsuarioComPermissoes($tenant, ['resources.pasta.view', 'resources.pasta.edit', 'modules.pastas.view']);

        $this->logarComTenant($client, $leitor, $tenant);
        $crawler = $client->request('GET', '/pasta/' . $pasta->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#formTimelineMensagem'), 'sem o formulário de anotar');
        self::assertCount(1, $crawler->filter('#timelineSomenteLeitura'), 'com o aviso de só ver');
        self::assertCount(0, $crawler->filter('#modalLinkExternoPush'), 'sem o link externo do Push');
        self::assertCount(0, $crawler->filter('.js-ppl-abrir'), 'sem o item do menu do link externo');

        $this->em()->clear();
        $client->restart();
        $this->logarComTenant($client, $editor, $tenant);
        $crawler = $client->request('GET', '/pasta/' . $pasta->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#formTimelineMensagem'));
        self::assertCount(0, $crawler->filter('#timelineSomenteLeitura'));
    }

    #[TestDox('abrir o teor de uma publicação só marca como lida para quem edita a pasta')]
    public function testAbrirOTeorSoMarcaLidaQuemEdita(): void
    {
        $client = static::createClient();
        [, $tenant] = $this->criarAdmin();
        $pasta    = $this->criarPasta($tenant);
        $processo = $this->criarProcesso($tenant, self::NUMERO);
        $this->vincular($pasta, $processo);
        $pubDoLeitor = $this->criarPublicacao($tenant, '40000001', self::NUMERO, '2026-08-20', $processo);
        $leitor = $this->criarUsuarioComPermissoes($tenant, ['resources.pasta.view', 'modules.pastas.view']);
        $editor = $this->criarUsuarioComPermissoes($tenant, ['resources.pasta.view', 'resources.pasta.edit', 'modules.pastas.view']);
        $idDoLeitor = (int) $pubDoLeitor->getId();

        $this->logarComTenant($client, $leitor, $tenant);
        $client->request('GET', "/pasta/{$pasta->getId()}/push/{$idDoLeitor}");
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertFalse($this->em()->getRepository(PublicacaoDjen::class)->find($idDoLeitor)?->isLida(), 'só ver lê sem gravar');

        $client->restart();
        $this->logarComTenant($client, $editor, $tenant);
        $client->request('GET', "/pasta/{$pasta->getId()}/push/{$idDoLeitor}");
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertTrue($this->em()->getRepository(PublicacaoDjen::class)->find($idDoLeitor)?->isLida(), 'quem edita marca como lida ao abrir');
    }

    #[TestDox('pasta de outro escritório não é alcançada pela barreira de só ver: responde 404 pela própria ação')]
    public function testOutroEscritorioNaoViraRecusaDeSoVer(): void
    {
        $client = static::createClient();
        [, $tenantA] = $this->criarAdmin();
        [, $tenantB] = $this->criarAdmin();
        $pastaB = $this->criarPasta($tenantB);
        $leitor = $this->criarUsuarioComPermissoes($tenantA, ['resources.pasta.view', 'modules.pastas.view']);

        $this->logarComTenant($client, $leitor, $tenantA);
        $client->request('POST', "/pasta/{$pastaB->getId()}/mensagem", [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        self::assertStringNotContainsString('Você só pode ver esta pasta', $this->conteudo($client));
    }
}
