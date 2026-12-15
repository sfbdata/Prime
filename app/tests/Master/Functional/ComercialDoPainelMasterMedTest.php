<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Comercial\Enum\CentralDaCampanha;
use App\Comercial\Service\RastreioDaLeitura;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\PainelMasterMedController;
use App\Profile\Entity\UserProfile;
use App\Profile\Enum\Idioma;
use App\MasterMed\Service\MontadorDasCampanhasDoPainel;
use App\Tests\Comercial\Support\CriaCampanhas;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * PR 9c: a aba Comercial e e-mails do Master Med (desenho 21, V.com L459-469, grade .gh): as campanhas da Central do Med,
 * sem as das outras Centrais nem os testes, o botão "Nova campanha" (novaCamp L707) que só o Master do BlueJus aciona.
 * Arranjo por filho direto; datas sempre relativas a hoje.
 */
#[CoversClass(PainelMasterMedController::class)]
#[CoversClass(MontadorDasCampanhasDoPainel::class)]
final class ComercialDoPainelMasterMedTest extends JusPrimeWebTestCase
{
    use CriaCampanhas;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $ator;
    private int $seq = 0;

    /** @param list<string> $papeis */
    private function iniciar(array $papeis = ['ROLE_MASTER_MED'], string $idioma = 'pt_BR'): void
    {
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant();
        $tenant->setName('Escritório Comercial Med ' . uniqid());
        $this->em->persist($tenant);
        $perfil = new TenantRole();
        $perfil->setTenant($tenant);
        $perfil->setName('Advogado (a)');
        $perfil->setIsSystem(false);
        $this->em->persist($perfil);
        $user = new User();
        $user->setEmail(uniqid('com_med_') . '@test.com');
        $user->setFullName('Master Med Teste');
        $user->setRoles($papeis);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);
        $vinculo = new UserTenant($user, $tenant);
        $vinculo->setTenantRole($perfil);
        $this->em->persist($vinculo);
        $this->em->flush();
        $this->ator = $user;
        $this->logarComTenant($this->client, $user, $tenant);
        if ($idioma !== 'pt_BR') {
            $this->em->persist((new UserProfile($user))->setIdioma(Idioma::Ingles));
            $this->em->flush();
        }
    }

    /** @param array<string, mixed> $troca */
    private function campanhaMed(string $assunto, array $troca = []): int
    {
        return $this->campanha(['a@exemplo.com'], array_merge(['central' => CentralDaCampanha::Med, 'assunto' => $assunto, 'estado' => 'enviada'], $troca));
    }

    private function destino(int $campanhaId, ?string $situacao, bool $aberto = false): void
    {
        $conexao = static::getContainer()->get(Connection::class);
        $envioId = null;
        $email = 'dest' . ++$this->seq . '@exemplo.com';
        if ($situacao !== null) {
            $envioId = (int) $conexao->fetchOne(
                "INSERT INTO comercial_envio (token, destinatario, assunto, tipo, lista, origem, situacao, criado_em, enviado_em, primeira_abertura_em, aberturas, cliques)
                 VALUES (:token, :para, 'Assunto', 'lista', 'comercial_campanhas', :origem, :situacao, NOW(), NOW(), :aberto, 0, 0) RETURNING id",
                ['token' => bin2hex(random_bytes(16)), 'para' => $email, 'origem' => 'campanha:' . $campanhaId, 'situacao' => $situacao,
                    'aberto' => $aberto ? (new \DateTimeImmutable())->format('Y-m-d H:i:s') : null],
            );
        }
        $conexao->executeStatement('INSERT INTO comercial_campanha_destino (campanha_id, execucao, email, envio_id, criado_em) VALUES (?, 1, ?, ?, NOW())', [$campanhaId, $email, $envioId]);
    }

    private function abrir(): Crawler
    {
        $tela = $this->client->request('GET', '/master/med');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    private static function limpo(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace(["\u{00A0}", "\u{202F}"], ' ', $texto)));
    }

    private function cartao(Crawler $tela): Crawler
    {
        return $tela->filter('section[data-mmed-secao="com"] > .mmed-card');
    }

    #[TestDox('Grade .gh com as 6 colunas do desenho, só do Med e sem testes, da mais nova para a mais antiga, com 6 células por linha')]
    public function testGrade(): void
    {
        $this->iniciar(['ROLE_SUPER_ADMIN']);
        $this->campanha(['a@exemplo.com'], ['assunto' => 'Do Comercial']);
        $this->campanha(['a@exemplo.com'], ['central' => CentralDaCampanha::Indicacoes, 'assunto' => 'Da venda']);
        $nula = $this->campanha(['a@exemplo.com'], ['assunto' => 'Antiga nula']);
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE comercial_campanha SET central = NULL WHERE id = ?', [$nula]);
        $this->campanhaMed('Teste do Med', ['estado' => 'teste']);
        $primeira = $this->campanhaMed('Primeira <b>do Med</b>', ['publico' => 'prim', 'agendada_para' => new \DateTimeImmutable('-3 days 10:00')]);
        $this->campanhaMed('Segunda do Med');
        $this->destino($primeira, 'enviado');

        $cartao = $this->cartao($this->abrir());
        self::assertSame(['CAMPANHA', 'PÚBLICO', 'ENVIO', 'ENVIADOS', 'ABERTURA', 'SITUAÇÃO'], $cartao->filter(':scope > .mmed-th.mmed-gh > span')->each(fn (Crawler $c): string => self::limpo($c->text())));
        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gh');
        self::assertCount(2, $linhas);
        self::assertSame(['Segunda do Med', 'Primeira <b>do Med</b>'], $linhas->each(fn (Crawler $l): string => self::limpo($l->filter(':scope > span')->eq(0)->filter('b')->text())));
        foreach ($linhas as $no) {
            self::assertCount(6, (new Crawler($no))->filter(':scope > span'));
        }
        $c = $linhas->eq(1)->filter(':scope > span');
        self::assertSame('Usuários primários', self::limpo($c->eq(1)->filter('.mmed-sub')->text()));
        self::assertSame((new \DateTimeImmutable('-3 days'))->format('d/m/Y'), self::limpo($c->eq(2)->text()), 'a data agendada vale mais que a da criação');
        self::assertSame(['1', 'destinatários'], [self::limpo($c->eq(3)->filter('b')->text()), self::limpo($c->eq(3)->filter('.mmed-sub')->text())]);
        self::assertCount(0, $linhas->eq(1)->filter('i, b i'), 'nada do nome virou marcação');
    }

    #[TestDox('Situação: Enviada (ok), Programada (az) para agendada, na fila e recorrente, Enviando (az) e Cancelada (no)')]
    public function testSituacao(): void
    {
        $this->iniciar(['ROLE_SUPER_ADMIN']);
        foreach (['cancelada', 'enviando', 'recorrente', 'na_fila', 'agendada', 'enviada'] as $estado) {
            $this->campanhaMed('C ' . $estado, ['estado' => $estado]);
        }
        $linhas = $this->cartao($this->abrir())->filter(':scope > .mmed-tr.mmed-gh');

        $selos = $linhas->each(static function (Crawler $l): array {
            $selo = $l->filter(':scope > span')->eq(5)->filter('.mmed-et');

            return [self::limpo($selo->text()), str_contains((string) $selo->attr('class'), 'mmed-et-ok') ? 'ok' : (str_contains((string) $selo->attr('class'), 'mmed-et-no') ? 'no' : 'az')];
        });
        self::assertSame([['Enviada', 'ok'], ['Programada', 'az'], ['Programada', 'az'], ['Programada', 'az'], ['Enviando', 'az'], ['Cancelada', 'no']], $selos);
    }

    #[TestDox('Abertura: "-" sem envio, sem rastreio ou com 0; parcial arredondada com o rastreio ligado')]
    public function testAbertura(): void
    {
        $this->iniciar(['ROLE_SUPER_ADMIN']);
        static::getContainer()->set(RastreioDaLeitura::class, new RastreioDaLeitura(true, true));
        $sem = $this->campanhaMed('Sem envio', ['rastrear_leitura' => true]);
        $zero = $this->campanhaMed('Zero', ['rastrear_leitura' => true]);
        $this->destino($zero, 'enviado');
        $parcial = $this->campanhaMed('Parcial', ['rastrear_leitura' => true]);
        foreach ([true, false, false] as $aberto) {
            $this->destino($parcial, 'enviado', $aberto);
        }
        $naoRastreia = $this->campanhaMed('Nao rastreia');
        $this->destino($naoRastreia, 'enviado', true);
        self::assertNotSame(0, $sem);

        $linhas = $this->cartao($this->abrir())->filter(':scope > .mmed-tr.mmed-gh');
        $abertura = $linhas->each(fn (Crawler $l): string => self::limpo($l->filter(':scope > span')->eq(4)->text()));
        self::assertSame(['-', '33%abertura', '-', '-'], [$abertura[0], $abertura[1], $abertura[2], $abertura[3]], 'o número e a legenda são dois elementos');
    }

    #[TestDox('Sem campanha do Med: a casca vazia de hoje, mas com o botão e o rodapé')]
    public function testVazio(): void
    {
        $this->iniciar(['ROLE_SUPER_ADMIN']);
        $this->campanha(['a@exemplo.com']);
        $cartao = $this->cartao($this->abrir());

        self::assertCount(1, $cartao->filter(':scope > .mmed-vz[data-mmed-vazio]'));
        self::assertCount(0, $cartao->filter(':scope > .mmed-th'));
        self::assertSame('O disparo é do BlueJus; a conta do médico não envia e-mail a paciente por aqui.', self::limpo($cartao->filter(':scope > .mmed-rod > .mmed-m')->text()));
    }

    #[TestDox('Master do BlueJus: "Nova campanha" é um link para a Central do Med; só Master Med: botão desligado com o motivo')]
    public function testNovaCampanha(): void
    {
        $this->iniciar(['ROLE_SUPER_ADMIN']);
        $link = $this->cartao($this->abrir())->filter(':scope > .mmed-rod > a.mmed-b[data-mmed-nova-campanha]');
        self::assertCount(1, $link);
        self::assertSame('/master?central=med#sec=com', $link->attr('href'));
        self::assertSame('Nova campanha', self::limpo($link->text()));

        $this->iniciar(['ROLE_MASTER_MED']);
        $botao = $this->cartao($this->abrir())->filter(':scope > .mmed-rod > button.mmed-b[data-mmed-nova-campanha]');
        self::assertCount(1, $botao);
        self::assertNotNull($botao->attr('disabled'));
        self::assertSame('Só o Master do BlueJus envia campanhas.', $botao->attr('title'));
    }

    #[TestDox('O servidor continua recusando quem é só Master Med em /master e em /master/comercial: 403')]
    public function testServidorRecusa(): void
    {
        $this->iniciar(['ROLE_MASTER_MED']);
        $this->client->request('GET', '/master?central=med');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/master/comercial/relatorio?secao=med');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/master/comercial/campanhas', [], [], ['CONTENT_TYPE' => 'application/json'], '{"central":"med"}');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('A remoção que o Master fez no Relatório vale na aba; nunca aparece e-mail de destinatário nem HTML da campanha')]
    public function testRemovidaESemVazamento(): void
    {
        $this->iniciar(['ROLE_SUPER_ADMIN']);
        $fica = $this->campanhaMed('Fica');
        $some = $this->campanhaMed('Removida');
        $this->destino($fica, 'enviado');
        static::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO comercial_campanha_marca (campanha_id, user_id, estrela, arquivada, removida_em, alterada_em) VALUES (?, ?, false, false, NOW(), NOW())',
            [$some, $this->ator->getId()],
        );
        $tela = $this->abrir();
        $html = (string) $this->client->getResponse()->getContent();

        self::assertCount(1, $this->cartao($tela)->filter(':scope > .mmed-tr.mmed-gh'));
        self::assertStringNotContainsString('dest1@exemplo.com', $html);
        self::assertStringNotContainsString('Nome a@exemplo.com', $html);
        self::assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', $html);
    }

    #[TestDox('Em inglês a aba traduz cabeçalho, selo e botão; sem travessão')]
    public function testIngles(): void
    {
        $this->iniciar(['ROLE_MASTER_MED'], 'en');
        $this->campanhaMed('Em ingles');
        $cartao = $this->cartao($this->abrir());

        self::assertSame(['CAMPAIGN', 'AUDIENCE', 'SEND DATE', 'SENT', 'OPENED', 'STATUS'], $cartao->filter(':scope > .mmed-th > span')->each(fn (Crawler $c): string => self::limpo($c->text())));
        self::assertSame('Sent', self::limpo($cartao->filter(':scope > .mmed-tr .mmed-et')->text()));
        self::assertSame('New campaign', self::limpo($cartao->filter(':scope > .mmed-rod > .mmed-b[data-mmed-nova-campanha]')->text()));
        self::assertSame('Only the BlueJus Master sends campaigns.', $cartao->filter(':scope > .mmed-rod > .mmed-b')->attr('title'));
        self::assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('Sem N+1: o número de consultas não cresce com o número de campanhas')]
    public function testSemNMaisUm(): void
    {
        $this->iniciar(['ROLE_SUPER_ADMIN']);
        $this->destino($this->campanhaMed('Uma'), 'enviado');
        $antes = $this->contarConsultas();
        for ($i = 0; $i < 6; ++$i) {
            $this->destino($this->campanhaMed('Mais ' . $i), 'enviado', true);
        }

        self::assertSame($antes, $this->contarConsultas());
    }

    private function contarConsultas(): int
    {
        $this->em->clear();
        // Uma volta de aquecimento: o contador também soma o que a montagem do cenário gravou antes da requisição.
        $this->client->request('GET', '/master/med');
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
