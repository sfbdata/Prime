<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\AcoesDeArtigoDoPainelMasterMedController;
use App\Master\Controller\PainelMasterMedController;
use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Enum\ModalidadeDoAtendimento;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoArtigo;
use App\MasterMed\Enum\SituacaoDoSite;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * P9a: aba Artigos e conteúdo (desenho 21, V.blog L527-536, grade .gh), a janela Liberar ou bloquear e os POSTs que
 * pedem ao Med. Arranjo por filho direto; datas sempre relativas a agora.
 */
#[CoversClass(PainelMasterMedController::class)]
#[CoversClass(AcoesDeArtigoDoPainelMasterMedController::class)]
final class ArtigosDoPainelMasterMedTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private \DateTimeImmutable $agora;
    private int $proximoId = 700;

    /** @var array<string, mixed> */
    private array $ambienteAntes = [];

    protected function setUp(): void
    {
        $this->agora = new \DateTimeImmutable();
        $this->ambienteAntes = ['_SERVER' => $_SERVER['MED_API_URL'] ?? null, '_ENV' => $_ENV['MED_API_URL'] ?? null];
    }

    protected function tearDown(): void
    {
        foreach (['_SERVER' => &$_SERVER, '_ENV' => &$_ENV] as $nome => &$tabela) {
            if ($this->ambienteAntes[$nome] === null) {
                unset($tabela['MED_API_URL']);
            } else {
                $tabela['MED_API_URL'] = $this->ambienteAntes[$nome];
            }
        }
        parent::tearDown();
    }

    /** @param list<string> $papeis */
    private function iniciar(bool $medConectado = true, array $papeis = ['ROLE_MASTER_MED'], string $idioma = 'pt_BR'): void
    {
        static::ensureKernelShutdown();
        $_SERVER['MED_API_URL'] = $_ENV['MED_API_URL'] = $medConectado ? 'http://127.0.0.1:9' : '';
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant();
        $tenant->setName('Escritório Artigos Med ' . uniqid());
        $this->em->persist($tenant);
        $perfil = new TenantRole();
        $perfil->setTenant($tenant);
        $perfil->setName('Advogado (a)');
        $perfil->setIsSystem(false);
        $this->em->persist($perfil);
        $user = new User();
        $user->setEmail(uniqid('artigos_med_') . '@test.com');
        $user->setFullName('Master Med Teste');
        $user->setRoles($papeis);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);
        $vinculo = new UserTenant($user, $tenant);
        $vinculo->setTenantRole($perfil);
        $this->em->persist($vinculo);
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $tenant);
        if ($idioma !== 'pt_BR') {
            $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', $idioma);
        }
    }

    private function conta(string $nome, SituacaoDaConta $situacao = SituacaoDaConta::Ativa): MedConta
    {
        $id = ++$this->proximoId;
        $conta = MedConta::doRetrato(new RetratoDaConta($id, $nome, 'Cardiologia', 'Brasília', 'DF', ModalidadeDoAtendimento::AsDuas, SituacaoDaAgenda::Aberta, 'medico' . $id . '.bluejus.com.br', SituacaoDoSite::Publicado, [], $situacao, 100, new \DateTimeImmutable('2026-10-10'), null), $this->agora, $this->agora);
        $this->em->persist($conta);
        $this->em->flush();

        return $conta;
    }

    private function artigo(MedConta $conta, string $titulo, SituacaoDoArtigo $situacao = SituacaoDoArtigo::Publicado, string $data = '-3 days', ?string $resultado = 'aprovado', ?string $motivo = null, string $autor = 'Dra. Ana Lima'): MedArtigo
    {
        $artigo = new MedArtigo($conta, ++$this->proximoId, $titulo, $autor, $this->agora->modify($data)->setTime(0, 0), $situacao, $this->agora, $this->agora, $this->agora, $resultado, $motivo);
        $this->em->persist($artigo);
        $this->em->flush();

        return $artigo;
    }

    private function abrir(): Crawler
    {
        $tela = $this->client->request('GET', '/master/med');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    private function totalDeOrdens(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM med_ordem');
    }

    /** @return array<string, Crawler> */
    private function linhasPorTitulo(Crawler $tela): array
    {
        $por = [];
        foreach ($tela->filter('section[data-mmed-secao="blog"] > .mmed-card > .mmed-tr.mmed-gh') as $no) {
            $linha = new Crawler($no);
            $por[trim($linha->filter(':scope > span:nth-child(1) > b')->text())] = $linha;
        }

        return $por;
    }

    #[TestDox('Grade .gh com as 6 colunas do desenho, uma linha por artigo de conta viva (sem rascunho), do mais novo ao mais antigo; data dd/mm/aaaa; contador na aba')]
    public function testGradeDeArtigos(): void
    {
        $this->iniciar();
        $ana = $this->conta('Ana Lima');
        $morta = $this->conta('Zeca Excluído', SituacaoDaConta::ExcluidaEmQuarentena);
        $this->artigo($ana, 'Antigo', data: '-9 days');
        $this->artigo($ana, 'Recente', data: '-1 days');
        $this->artigo($ana, 'Guardado', SituacaoDoArtigo::Rascunho, '-2 days');
        $this->artigo($morta, 'De conta excluída');

        $tela = $this->abrir();

        $cartao = $tela->filter('section[data-mmed-secao="blog"] > .mmed-card');
        self::assertSame(['TÍTULO', 'AUTOR', 'DATA', 'ANÁLISE', '', 'SITUAÇÃO'], $cartao->filter(':scope > .mmed-th.mmed-gh > span')->each(fn (Crawler $c): string => trim($c->text())));
        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gh');
        self::assertSame(['Recente', 'Antigo'], $linhas->each(fn (Crawler $l): string => trim($l->filter(':scope > span:nth-child(1) > b')->text())));
        self::assertSame($this->agora->modify('-1 days')->format('d/m/Y'), trim($linhas->eq(0)->filter(':scope > span:nth-child(3) > b')->text()));
        self::assertSame('Dra. Ana Lima', trim($linhas->eq(0)->filter(':scope > span:nth-child(2) > .mmed-sub')->text()));
        self::assertSame('2', trim($tela->filter('#mmed-aba-blog > .mmed-qt')->text()));
        self::assertCount(1, $cartao->filter('[data-mmed-vazio-filtro]'));
        self::assertCount(1, $cartao->filter('[data-mmed-busca-campo]'));
    }

    #[TestDox('Análise: motivo do bloqueio manda; senão Conforme, A revisar, Não conforme ou "-"; código desconhecido vira texto neutro, nunca o código')]
    public function testAnalise(): void
    {
        $this->iniciar();
        $ana = $this->conta('Ana Lima');
        $this->artigo($ana, 'A1', resultado: 'aprovado');
        $this->artigo($ana, 'A2', resultado: 'a_revisar');
        $this->artigo($ana, 'A3', resultado: 'reprovado');
        $this->artigo($ana, 'A4', resultado: null);
        $this->artigo($ana, 'A5', resultado: 'coisa_estranha');
        $this->artigo($ana, 'A6', SituacaoDoArtigo::Bloqueado, resultado: 'reprovado', motivo: 'promessa_de_resultado');
        $this->artigo($ana, 'A7', SituacaoDoArtigo::Bloqueado, resultado: 'reprovado', motivo: 'codigo_novo_do_med');

        $tela = $this->abrir();
        $por = $this->linhasPorTitulo($tela);
        $analise = fn (string $t): string => trim($por[$t]->filter(':scope > span:nth-child(4)')->text());

        self::assertSame('Conforme', $analise('A1'));
        self::assertSame('A revisar', $analise('A2'));
        self::assertSame('Não conforme', $analise('A3'));
        self::assertSame('-', $analise('A4'));
        self::assertSame('Análise não reconhecida', $analise('A5'));
        self::assertSame('Promessa de resultado', $analise('A6'));
        self::assertSame('Motivo não informado', $analise('A7'));
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('coisa_estranha', $html);
        self::assertStringNotContainsString('codigo_novo_do_med', $html);
    }

    #[TestDox('Selos (publicado ok, bloqueado no, em conferência az) e ações do botão por situação')]
    public function testSelosEAcoes(): void
    {
        $this->iniciar();
        $ana = $this->conta('Ana Lima');
        $this->artigo($ana, 'Pub');
        $this->artigo($ana, 'Blo', SituacaoDoArtigo::Bloqueado);
        $this->artigo($ana, 'Conf', SituacaoDoArtigo::EmConferencia, resultado: 'a_revisar');

        $por = $this->linhasPorTitulo($this->abrir());
        $botao = fn (string $t): Crawler => $por[$t]->filter(':scope > span:nth-child(6) > .mmed-ac > button[data-mmed-art-abrir]');

        self::assertCount(1, $por['Pub']->filter(':scope > span:nth-child(6) > .mmed-ac > .mmed-et.mmed-et-ok'));
        self::assertCount(1, $por['Blo']->filter(':scope > span:nth-child(6) > .mmed-ac > .mmed-et.mmed-et-no'));
        self::assertCount(1, $por['Conf']->filter(':scope > span:nth-child(6) > .mmed-ac > .mmed-et.mmed-et-az'));
        self::assertSame('Liberar ou bloquear', $botao('Pub')->attr('title'));
        self::assertNull($botao('Pub')->attr('data-mmed-art-liberar-url'));
        self::assertNotNull($botao('Pub')->attr('data-mmed-art-bloquear-url'));
        self::assertNotNull($botao('Blo')->attr('data-mmed-art-liberar-url'));
        self::assertNull($botao('Blo')->attr('data-mmed-art-bloquear-url'));
        self::assertNotNull($botao('Conf')->attr('data-mmed-art-liberar-url'));
        self::assertNotNull($botao('Conf')->attr('data-mmed-art-bloquear-url'));
        self::assertNotSame('', (string) $botao('Conf')->attr('data-mmed-art-aviso'), 'liberar com "A revisar" avisa antes');
        self::assertSame('', (string) $botao('Pub')->attr('data-mmed-art-aviso'));
    }

    #[TestDox('HTML do título e do autor, que vêm do Med, é escapado')]
    public function testEscape(): void
    {
        $this->iniciar();
        $this->artigo($this->conta('Ana Lima'), '<img src=x onerror=alert(1)>', autor: '<script>alert(2)</script>');

        $tela = $this->abrir();

        self::assertCount(0, $tela->filter('img[onerror]'));
        self::assertCount(0, $tela->filter('section[data-mmed-secao="blog"] script'));
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        self::assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $html);
    }

    #[TestDox('Sem artigo, a casca da aba continua: subtítulo, regra do CFM e estado vazio; sem contador cheio')]
    public function testSemArtigo(): void
    {
        $this->iniciar();
        $this->conta('Ana Lima');

        $tela = $this->abrir();

        $secao = $tela->filter('section[data-mmed-secao="blog"]');
        self::assertStringContainsString('conferência de publicidade médica', $secao->text());
        self::assertStringContainsString('Resolução CFM', $secao->text());
        self::assertCount(1, $secao->filter('.mmed-vz'));
        self::assertCount(0, $secao->filter('.mmed-tr'));
    }

    #[TestDox('Med desconectado: botão desligado e aviso; com pedido aguardando, o botão do artigo também se desliga e mostra o estado')]
    public function testDesligado(): void
    {
        $this->iniciar(false);
        $this->artigo($this->conta('Ana Lima'), 'Pub');
        $tela = $this->abrir();
        self::assertCount(0, $tela->filter('section[data-mmed-secao="blog"] button[data-mmed-art-abrir]'));
        self::assertStringContainsString('O Med ainda não está conectado.', $tela->filter('section[data-mmed-secao="blog"]')->text());

        $this->iniciar();
        $artigo = $this->artigo($this->conta('Bia Souza'), 'Outro');
        $tela = $this->abrir();
        $botao = $tela->filter('[data-mmed-artigo="' . $artigo->getIdNoMed() . '"] button[data-mmed-art-abrir]');
        $this->client->request('POST', (string) $botao->attr('data-mmed-art-bloquear-url'), ['_token' => $botao->attr('data-mmed-art-bloquear-token'), 'motivo' => 'superlativo']);
        self::assertResponseStatusCodeSame(303);

        $linha = $this->abrir()->filter('[data-mmed-artigo="' . $artigo->getIdNoMed() . '"]');
        self::assertSame('aguardando', $linha->filter('[data-mmed-pedido]')->attr('data-mmed-pedido'));
        self::assertCount(0, $linha->filter('button[data-mmed-art-abrir]'));
    }

    #[TestDox('Bloquear: POST com o token do HTML grava uma ordem, 303 para #sec=blog, toast; motivo fora da lista recusa sem ordem; o artigo não muda')]
    public function testBloquearFluxo(): void
    {
        $this->iniciar();
        $artigo = $this->artigo($this->conta('Ana Lima'), 'Titulo Secreto');
        $botao = $this->abrir()->filter('button[data-mmed-art-abrir]')->eq(0);
        $url = (string) $botao->attr('data-mmed-art-bloquear-url');
        $token = (string) $botao->attr('data-mmed-art-bloquear-token');
        self::assertSame('/master/med/artigos/' . $artigo->getIdNoMed() . '/bloquear', $url);

        $this->client->request('POST', $url, ['_token' => $token, 'motivo' => 'qualquer_coisa']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->totalDeOrdens());
        self::assertCount(1, $this->abrir()->filter('.mmed-toast.mmed-toast-erro'));

        $this->client->request('POST', $url, ['_token' => $token, 'motivo' => 'superlativo']);

        self::assertResponseStatusCodeSame(303);
        self::assertSame('/master/med#sec=blog', $this->client->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->totalDeOrdens());
        $tela = $this->abrir();
        self::assertStringContainsString('Pedido para bloquear o artigo', $tela->filter('.mmed-toast.mmed-toast-ok')->text());
        self::assertSame(SituacaoDoArtigo::Publicado, $this->em->find(MedArtigo::class, $artigo->getId())?->getSituacao(), 'só o Med muda a situação');
        $audit = $tela->filter('section[data-mmed-secao="audit"]')->text();
        self::assertStringContainsString('Bloqueio de artigo pedido', $audit);
        self::assertStringNotContainsString('Titulo Secreto', $audit, 'o título do artigo não vai à trilha');
    }

    #[TestDox('Liberar: pedido grava ordem; o pedido do artigo não aparece na aba Contas')]
    public function testLiberarNaoApareceEmContas(): void
    {
        $this->iniciar();
        $this->artigo($this->conta('Ana Lima'), 'Retido', SituacaoDoArtigo::Bloqueado, motivo: 'superlativo', resultado: 'reprovado');
        $botao = $this->abrir()->filter('button[data-mmed-art-abrir]')->eq(0);

        $this->client->request('POST', (string) $botao->attr('data-mmed-art-liberar-url'), ['_token' => $botao->attr('data-mmed-art-liberar-token')]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->totalDeOrdens());
        $tela = $this->abrir();
        self::assertCount(0, $tela->filter('section[data-mmed-secao="contas"] [data-mmed-pedido]'));
        self::assertStringContainsString('Liberação de artigo pedida', $tela->filter('section[data-mmed-secao="audit"]')->text());
    }

    #[TestDox('Guardas: papel comum 403, CSRF errado recusa, GET é 405, ação inventada é 404, artigo desconhecido não cria ordem')]
    public function testGuardas(): void
    {
        $this->iniciar();
        $artigo = $this->artigo($this->conta('Ana Lima'), 'Pub');
        $caminho = '/master/med/artigos/' . $artigo->getIdNoMed();

        $this->client->request('GET', $caminho . '/bloquear');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', $caminho . '/apagar', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', $caminho . '/bloquear', ['_token' => 'forjado', 'motivo' => 'superlativo']);
        self::assertSame(0, $this->totalDeOrdens(), 'CSRF errado');
        $this->client->request('POST', '/master/med/artigos/999999/bloquear', ['_token' => 'forjado', 'motivo' => 'superlativo']);
        self::assertSame(0, $this->totalDeOrdens());

        $this->iniciar(true, ['ROLE_USER']);
        $this->client->request('POST', $caminho . '/bloquear', ['_token' => 'x', 'motivo' => 'superlativo']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->totalDeOrdens());
    }

    #[TestDox('Sem N+1: mais artigos não mudam o número de consultas da página')]
    public function testSemConsultaPorLinha(): void
    {
        $this->iniciar();
        $this->artigo($this->conta('Ana Lima'), 'Um');
        $this->abrir();
        $antes = $this->contarConsultas();

        for ($i = 0; $i < 4; ++$i) {
            $conta = $this->conta('Extra ' . $i);
            $this->artigo($conta, 'Extra ' . $i, resultado: 'a_revisar');
            $this->artigo($conta, 'Extra bis ' . $i, SituacaoDoArtigo::Bloqueado, motivo: 'superlativo');
        }

        self::assertSame($antes, $this->contarConsultas());
    }

    #[TestDox('Sem travessão (— ou –) na tela com artigos, em português e em inglês; o inglês traduz a aba')]
    public function testSemTravessaoEIdiomas(): void
    {
        $this->iniciar();
        $this->artigo($this->conta('Ana Lima'), 'Um', SituacaoDoArtigo::EmConferencia, resultado: 'a_revisar');
        $this->abrir();
        self::assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', (string) $this->client->getResponse()->getContent());

        $this->iniciar(true, ['ROLE_MASTER_MED'], 'en');
        $this->artigo($this->conta('Bia Souza'), 'Two', resultado: 'reprovado');
        $this->abrir();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', $html);
        self::assertStringNotContainsString('master.med.blog', $html, 'nenhuma chave de tradução sem texto');
    }

    private function contarConsultas(): int
    {
        $this->em->clear();
        $this->client->enableProfiler();
        $this->client->request('GET', '/master/med');
        self::assertResponseIsSuccessful();
        $perfil = $this->client->getProfile();
        self::assertNotFalse($perfil);
        $db = $perfil->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $db);

        return $db->getQueryCount();
    }
}
