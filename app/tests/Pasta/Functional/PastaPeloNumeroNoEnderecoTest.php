<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Functional;

use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Pasta\EventListener\NumeroDaPastaNoEnderecoListener;
use App\Pasta\Entity\Pasta;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * O endereço pelo número da pasta (pedido M2, 17/12/2026): `/pasta/numero/{numero}` tem de ser a MESMA tela de
 * `/pasta/{id}`, com as mesmas barreiras. Cada teste compara as duas respostas.
 */
#[CoversClass(NumeroDaPastaNoEnderecoListener::class)]
final class PastaPeloNumeroNoEnderecoTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCliente();
    }

    private function comNumero(Pasta $pasta, string $nup): Pasta
    {
        $pasta->setNup($nup);
        $this->em()->flush();

        return $pasta;
    }

    /** @return array{0: int, 1: string, 2: string} status, Location e corpo */
    private function pegar(string $url): array
    {
        $this->client->request('GET', $url);
        $r = $this->client->getResponse();

        return [$r->getStatusCode(), (string) $r->headers->get('Location'), (string) $r->getContent()];
    }

    #[TestDox('abre a mesma tela da pasta pelo número e mostra o número no título da aba')]
    public function testAbrePeloNumero(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $this->comNumero($this->criarPasta($tenant), '7001');
        $this->entrar($primario, $tenant);

        $c = $this->client->request('GET', '/pasta/numero/7001');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Pasta 7001', $c->filter('title')->text());
        self::assertStringContainsString('MARIA DA SILVA', $c->filter('h1.ps-cab-titulo')->text());
    }

    #[TestDox('aceita número com letra, em qualquer caixa (10A)')]
    public function testNumeroComLetra(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $this->comNumero($this->criarPasta($tenant), '10A');
        $this->entrar($primario, $tenant);

        $this->client->request('GET', '/pasta/numero/10a');

        self::assertResponseIsSuccessful();
    }

    #[TestDox('a tela por id passa a levar o script que troca o endereço para o número, e a tela pelo número também')]
    public function testScriptDoEndereco(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $pasta = $this->comNumero($this->criarPasta($tenant), '7002');
        $this->entrar($primario, $tenant);

        [, , $porId] = $this->pegar('/pasta/' . $pasta->getId());
        [, , $porNumero] = $this->pegar('/pasta/numero/7002');

        foreach ([$porId, $porNumero] as $html) {
            self::assertStringContainsString('src="/js/pasta-endereco-pelo-numero.js" data-endereco="/pasta/numero/7002"', $html);
        }
    }

    #[TestDox('número repetido entre pastas vivas: pelo número é 404 (não escolhe calado), por id abre e o endereço NÃO troca')]
    public function testNumeroRepetido(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $a = $this->comNumero($this->criarPasta($tenant), '7003');
        $this->comNumero($this->criarPasta($tenant, 'OUTRA PESSOA'), '7003');
        $this->entrar($primario, $tenant);

        [$status] = $this->pegar('/pasta/numero/7003');
        self::assertSame(404, $status);

        [$statusId, , $html] = $this->pegar('/pasta/' . $a->getId());
        self::assertSame(200, $statusId);
        self::assertStringNotContainsString('pasta-endereco-pelo-numero.js', $html);
    }

    #[TestDox('número que não existe: 404')]
    public function testNumeroInexistente(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $this->entrar($primario, $tenant);

        [$status] = $this->pegar('/pasta/numero/NAOEXISTE');

        self::assertSame(404, $status);
    }

    #[TestDox('número de pasta de OUTRO escritório: 404, igual a quem não tem a pasta')]
    public function testOutroEscritorio(): void
    {
        [, $tenantA] = $this->criarEscritorio();
        [$primarioB, $tenantB] = $this->criarEscritorio();
        $this->comNumero($this->criarPasta($tenantA), '7004');
        $this->entrar($primarioB, $tenantB);

        [$status, , $html] = $this->pegar('/pasta/numero/7004');

        self::assertSame(404, $status);
        self::assertStringNotContainsString('MARIA DA SILVA', $html);
    }

    #[TestDox('mesmo número em dois escritórios: cada um abre a SUA pasta')]
    public function testMesmoNumeroEmDoisEscritorios(): void
    {
        [$primarioA, $tenantA] = $this->criarEscritorio();
        [, $tenantB] = $this->criarEscritorio();
        $this->comNumero($this->criarPasta($tenantA, 'CLIENTE DO A'), '7005');
        $this->comNumero($this->criarPasta($tenantB, 'CLIENTE DO B'), '7005');
        $this->entrar($primarioA, $tenantA);

        [$status, , $html] = $this->pegar('/pasta/numero/7005');

        self::assertSame(200, $status);
        self::assertStringContainsString('CLIENTE DO A', $html);
        self::assertStringNotContainsString('CLIENTE DO B', $html);
    }

    #[TestDox('sem login: não abre (vai para o login), não vaza a pasta')]
    public function testSemLogin(): void
    {
        [, $tenant] = $this->criarEscritorio();
        $this->comNumero($this->criarPasta($tenant), '7006');

        [$status, $location, $html] = $this->pegar('/pasta/numero/7006');

        self::assertContains($status, [301, 302, 401, 403]);
        self::assertStringNotContainsString('MARIA DA SILVA', $html);
        self::assertStringNotContainsString('/pasta/numero/7006/', $location);
    }

    #[TestDox('pasta trancada (Oculto): a tela "Pasta trancada" é a mesma, sem vazar o que o cadeado esconde')]
    public function testTrancadaOculto(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana   = $this->criarColaborador($tenant);
        $pasta = $this->comNumero($this->criarPasta($tenant, 'JOANA SIGILOSA'), '7007');
        $pasta->setNomeAcao('ACAO SIGILOSA DA PASTA');
        $this->em()->flush();
        $this->trancar($pasta, $primario);
        $this->entrar($ana, $tenant);

        [$statusId, , $porId]         = $this->pegar('/pasta/' . $pasta->getId());
        [$statusNumero, , $porNumero] = $this->pegar('/pasta/numero/7007');

        self::assertSame($statusId, $statusNumero);
        self::assertStringContainsString('Pasta trancada', $porNumero);
        self::assertStringNotContainsString('ACAO SIGILOSA', $porNumero);
        self::assertStringContainsString('JOANA SIGILOSA', $porNumero);
    }

    #[TestDox('pasta trancada em Visualizar: a mesma faixa de somente leitura pelo número')]
    public function testTrancadaVisualizar(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana   = $this->criarColaborador($tenant);
        $pasta = $this->comNumero($this->criarPasta($tenant), '7008');
        $this->trancar($pasta, $primario, [[$ana, \App\Pasta\Entity\NivelDeAcesso::Visualizar]]);
        $this->entrar($ana, $tenant);

        [$statusId]                   = $this->pegar('/pasta/' . $pasta->getId());
        [$statusNumero, , $porNumero] = $this->pegar('/pasta/numero/7008');

        self::assertSame($statusId, $statusNumero);
        self::assertStringContainsString('Pasta trancada pelo usuário primário: você pode visualizar, mas não alterar.', $porNumero);
    }

    #[TestDox('sem permissão de ver a pasta: o mesmo redirecionamento do pedido de acesso que a rota por id')]
    public function testSemPermissao(): void
    {
        [, $tenant] = $this->criarEscritorio();
        $semPerfil = $this->criarColaborador($tenant, 'Sem Perfil', ['modules.expediente.view']);
        $pasta = $this->comNumero($this->criarPasta($tenant), '7009');
        $this->entrar($semPerfil, $tenant);

        [$statusId, $locId]   = $this->pegar('/pasta/' . $pasta->getId());
        [$statusNum, $locNum] = $this->pegar('/pasta/numero/7009');

        self::assertSame($statusId, $statusNum);
        self::assertSame($locId, $locNum);
        self::assertStringContainsString('requestAccess=1', $locNum);
    }

    #[TestDox('pasta arquivada (situação) abre pelo número como pelo id')]
    public function testArquivada(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $pasta = $this->comNumero($this->criarPasta($tenant), '7010');
        $pasta->setSituacao(Pasta::SITUACAO_ARQUIVADA);
        $this->em()->flush();
        $this->entrar($primario, $tenant);

        [$statusId]  = $this->pegar('/pasta/' . $pasta->getId());
        [$statusNum] = $this->pegar('/pasta/numero/7010');

        self::assertSame($statusId, $statusNum);
        self::assertSame(200, $statusNum);
    }

    #[TestDox('pasta excluída (lápide): pelo número abre a mesma lápide, em leitura; se o número foi reocupado por pasta viva, o número é da viva')]
    public function testExcluida(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $lapide = $this->comNumero($this->criarPasta($tenant, 'CLIENTE DA LAPIDE'), '7011');
        $lapide->marcarExcluida($primario, new \DateTimeImmutable());
        $this->em()->flush();
        $this->entrar($primario, $tenant);

        [$statusId, , $porId]       = $this->pegar('/pasta/' . $lapide->getId());
        [$statusNum, , $porNumero]  = $this->pegar('/pasta/numero/7011');

        self::assertSame($statusId, $statusNum);
        self::assertStringContainsString('CLIENTE DA LAPIDE', $porNumero);
        self::assertSame(substr_count($porId, 'Pasta excluída'), substr_count($porNumero, 'Pasta excluída'));

        // As requisições reiniciam o EntityManager: o escritório volta do banco antes da pasta nova.
        $viva = $this->comNumero($this->criarPasta($this->em()->find(Tenant::class, $tenant->getId()), 'CLIENTE VIVO'), '7011');
        [, , $depois] = $this->pegar('/pasta/numero/7011');
        self::assertStringContainsString('CLIENTE VIVO', $depois);
        self::assertNotNull($viva->getId());
    }

    #[TestDox('a escrita na lápide segue recusada: o POST continua só por id e a leitura pelo número não abre escrita')]
    public function testNumeroSoLe(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $this->comNumero($this->criarPasta($tenant), '7012');
        $this->entrar($primario, $tenant);

        $this->client->request('POST', '/pasta/numero/7012');

        self::assertContains($this->client->getResponse()->getStatusCode(), [404, 405]);
    }

    #[TestDox('Peticionar pelo número: a mesma página, com o número no começo do título')]
    public function testPeticionarPeloNumero(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $pasta = $this->comNumero($this->criarPasta($tenant), '7013');
        $this->entrar($primario, $tenant);

        [$statusId] = $this->pegar('/pasta/' . $pasta->getId() . '/peticionar');
        $c = $this->client->request('GET', '/pasta/numero/7013/peticionar');

        self::assertSame(200, $statusId);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('7013 | Peticionar', trim($c->filter('title')->text()));
        self::assertStringContainsString('data-endereco="/pasta/numero/7013/peticionar"', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('Peticionar pelo número de pasta de outro escritório: 404')]
    public function testPeticionarOutroEscritorio(): void
    {
        [, $tenantA] = $this->criarEscritorio();
        [$primarioB, $tenantB] = $this->criarEscritorio();
        $this->comNumero($this->criarPasta($tenantA), '7014');
        $this->entrar($primarioB, $tenantB);

        [$status] = $this->pegar('/pasta/numero/7014/peticionar');

        self::assertSame(404, $status);
    }

    #[TestDox('Peticionar de pasta Oculta: recusado pelo número como pelo id')]
    public function testPeticionarOculto(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana   = $this->criarColaborador($tenant);
        $pasta = $this->comNumero($this->criarPasta($tenant), '7015');
        $this->trancar($pasta, $primario);
        $this->entrar($ana, $tenant);

        [$statusId, $locId]   = $this->pegar('/pasta/' . $pasta->getId() . '/peticionar');
        [$statusNum, $locNum] = $this->pegar('/pasta/numero/7015/peticionar');

        self::assertNotSame(200, $statusId);
        self::assertSame($statusId, $statusNum);
        self::assertSame($locId, $locNum);
    }

    #[TestDox('folha do resumo pelo número: abre a página e o título começa pelo número; o pedaço (fragmento) não traz o script')]
    public function testResumoPeloNumero(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $pasta = $this->comNumero($this->criarPasta($tenant), '7016');
        $this->entrar($primario, $tenant);

        [$statusId] = $this->pegar('/pasta/' . $pasta->getId() . '/resumo/imprimir?secao=resumo');
        [$statusNum, , $html] = $this->pegar('/pasta/numero/7016/resumo/imprimir?secao=resumo');
        [, , $fragmento] = $this->pegar('/pasta/' . $pasta->getId() . '/resumo/imprimir?secao=resumo&fragmento=1');

        self::assertSame($statusId, $statusNum);
        self::assertSame(200, $statusNum);
        self::assertStringContainsString('<title>7016 | ', $html);
        self::assertStringContainsString('data-endereco="/pasta/numero/7016/resumo/imprimir"', $html);
        self::assertStringNotContainsString('pasta-endereco-pelo-numero.js', $fragmento);
    }

    #[TestDox('número com barra (12/2020): as 3 telas abrem normalmente por id, sem 500 e sem o endereço pelo número')]
    public function testNumeroComBarraNuncaDerrubaATela(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $pasta = $this->comNumero($this->criarPasta($tenant), '12/2020');
        $this->entrar($primario, $tenant);

        foreach (['', '/peticionar', '/resumo/imprimir?secao=resumo'] as $sufixo) {
            [$status, , $html] = $this->pegar('/pasta/' . $pasta->getId() . $sufixo);

            self::assertSame(200, $status, 'tela ' . $sufixo);
            self::assertStringNotContainsString('pasta-endereco-pelo-numero.js', $html, 'tela ' . $sufixo);
        }
    }

    #[TestDox('número em branco ou só com espaços também não vira endereço')]
    public function testNumeroEmBranco(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $pasta = $this->comNumero($this->criarPasta($tenant), '   ');
        $this->entrar($primario, $tenant);

        [$status, , $html] = $this->pegar('/pasta/' . $pasta->getId());

        self::assertSame(200, $status);
        self::assertStringNotContainsString('pasta-endereco-pelo-numero.js', $html);
    }

    #[TestDox('módulo desligado: número que existe e número que não existe dão a MESMA resposta (não revela o número)')]
    public function testModuloDesligadoNaoRevelaONumero(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $this->comNumero($this->criarPasta($tenant), '7020');
        $estado = new RecursoEstado('expedientes');
        $estado->desativar('Revisão', null, null, new \DateTimeImmutable());
        $this->em()->persist($estado);
        $this->em()->flush();
        $this->entrar($primario, $tenant);

        [$statusExiste, , $htmlExiste]   = $this->pegar('/pasta/numero/7020');
        [$statusNao, , $htmlNao]         = $this->pegar('/pasta/numero/7999');

        self::assertSame(503, $statusExiste);
        self::assertSame($statusExiste, $statusNao);
        self::assertSame($htmlExiste, $htmlNao);
    }

    #[TestDox('sem pasta única o 404 é o do id inexistente (id 0 passa pelos mesmos portões, sem erro)')]
    public function testSemPastaUnicaDaOMesmo404DoIdInexistente(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $this->entrar($primario, $tenant);

        [$statusNumero] = $this->pegar('/pasta/numero/NAOEXISTE');
        [$statusId]     = $this->pegar('/pasta/999999999');

        self::assertSame(404, $statusNumero);
        self::assertSame($statusId, $statusNumero);
    }

    #[TestDox('a volta do painel do Expediente reconhece a pasta pelos dois endereços e só eles')]
    public function testVoltaDoExpedienteReconheceOsDoisEnderecos(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $this->entrar($primario, $tenant);

        $this->client->request('GET', '/expediente');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertSame(1, preg_match('#function voltouDePastaShow\(\).*?return /(.*?)/\.test\(ref\.pathname\);#s', $html, $m), 'o teste do referrer está na página');
        $regex = '#' . str_replace('\\/', '/', $m[1]) . '#';

        foreach (['/pasta/7', '/pasta/numero/1465', '/pasta/numero/10A'] as $aceita) {
            self::assertSame(1, preg_match($regex, $aceita), $aceita);
        }
        foreach (['/pasta', '/pasta/7/peticionar', '/pasta/numero/1465/peticionar', '/pasta/numero/1465/resumo/imprimir', '/pasta/numero/'] as $recusa) {
            self::assertSame(0, preg_match($regex, $recusa), $recusa);
        }
    }

    #[TestDox('a timeline recebe os dois caminhos da pasta quando o número vale como endereço, e só o do id quando não vale')]
    public function testTimelineRecebeOsCaminhos(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $unica = $this->comNumero($this->criarPasta($tenant), '7030');
        $barra = $this->comNumero($this->criarPasta($tenant), '12/2030');
        $this->entrar($primario, $tenant);

        [, , $html] = $this->pegar('/pasta/' . $unica->getId());
        self::assertStringContainsString('data-caminhos-da-pasta="[&quot;\/pasta\/' . $unica->getId() . '&quot;,&quot;\/pasta\/numero\/7030&quot;]"', $html);

        [, , $html] = $this->pegar('/pasta/' . $barra->getId());
        self::assertStringContainsString('data-caminhos-da-pasta="[&quot;\/pasta\/' . $barra->getId() . '&quot;]"', $html);
    }

    #[TestDox('o nome da rota não pode furar proteção: nenhuma rota `*_por_numero` existe fora das três declaradas')]
    public function testSoTresRotasPorNumero(): void
    {
        $rotas = array_keys(static::getContainer()->get('router')->getRouteCollection()->all());
        $porNumero = array_values(array_filter($rotas, static fn (string $n): bool => str_ends_with($n, '_por_numero')));
        sort($porNumero);

        self::assertSame(['pasta_peticionar_por_numero', 'pasta_resumo_imprimir_por_numero', 'pasta_show_por_numero'], $porNumero);
    }
}
