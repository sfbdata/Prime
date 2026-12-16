<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\ExportacoesDoPainelMasterMedController;
use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\Entity\MedConsumoDoMes;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedInscricao;
use App\MasterMed\Enum\ModalidadeDoAtendimento;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoSite;
use App\MasterMed\Enum\TipoDaInscricao;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * P10 do Master Med: o Relatório para imprimir, o CSV da lista de contas e os dados de uma conta (desenho 21, L304-310,
 * L657-667, L691-694 e L725-730; spec master-med 3 e 4, regra 2). Guarda, conteúdo exato, cabeçalhos, 404, escape,
 * vazio, inglês, nenhum e-mail e o registro no `audit_log`.
 */
#[CoversClass(ExportacoesDoPainelMasterMedController::class)]
final class ExportacoesDoPainelMasterMedTest extends JusPrimeWebTestCase
{
    private const BOM = "\u{FEFF}";

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private \DateTimeImmutable $agora;
    private int $proximoId = 800;

    /** `$idioma` é o valor de `Idioma` (`pt-BR` ou `en`): a língua da pessoa, como o Meu Perfil a guarda na sessão. */
    private function iniciar(array $papeis = ['ROLE_MASTER_MED'], string $idioma = 'pt-BR'): User
    {
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->agora = new \DateTimeImmutable();
        $tenant = new Tenant();
        $tenant->setName('Escritório Exportar Med ' . uniqid());
        $this->em->persist($tenant);
        $perfil = new TenantRole();
        $perfil->setTenant($tenant);
        $perfil->setName('Advogado (a)');
        $perfil->setIsSystem(false);
        $this->em->persist($perfil);
        $user = new User();
        $user->setEmail(uniqid('exportar_med_') . '@test.com');
        $user->setFullName('Marina <b>Master</b> & Cia');
        $user->setRoles($papeis);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);
        $vinculo = new UserTenant($user, $tenant);
        $vinculo->setTenantRole($perfil);
        $this->em->persist($vinculo);
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $tenant);
        if ($idioma !== 'pt-BR') {
            $sessao = $this->client->getSession();
            $sessao->set('bj_idioma', ['usuario' => $user->getId(), 'idioma' => $idioma]);
            $sessao->save();
        }

        return $user;
    }

    private function conta(string $nome, SituacaoDaConta $situacao = SituacaoDaConta::Ativa, ?string $especialidade = 'Cardiologia', ?\DateTimeImmutable $acesso = null): MedConta
    {
        $id = ++$this->proximoId;
        $conta = MedConta::doRetrato(new RetratoDaConta(
            $id,
            $nome,
            $especialidade,
            'Brasília',
            'DF',
            ModalidadeDoAtendimento::AsDuas,
            SituacaoDaAgenda::Aberta,
            'medico' . $id . '.bluejus.com.br',
            SituacaoDoSite::Publicado,
            [],
            $situacao,
            80,
            new \DateTimeImmutable('2026-10-10'),
            $acesso,
        ), $this->agora, $this->agora);
        $this->em->persist($conta);
        $this->em->flush();

        return $conta;
    }

    private function inscricao(MedConta $conta, ?string $rqe): void
    {
        $this->em->persist(new MedInscricao($conta, 'DF', (string) (1000 + $conta->getIdNoMed()), TipoDaInscricao::Principal, $this->agora, $this->agora, $this->agora, rqe: $rqe));
        $this->em->flush();
    }

    private function consumo(MedConta $conta, int $atendimentos, int $documentos, int $bytes): void
    {
        $this->em->persist(new MedConsumoDoMes($conta, '2026-12', $this->agora, $this->agora, $this->agora, $atendimentos, $documentos, $bytes));
        $this->em->flush();
    }

    /** @return list<array<string, mixed>> */
    private function registros(): array
    {
        return static::getContainer()->get(Connection::class)->fetchAllAssociative("SELECT * FROM audit_log WHERE action LIKE 'med\\_%' ORDER BY id");
    }

    private function baixar(string $url): string
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    #[TestDox('guarda das três rotas: Master Med e Master passam; usuário comum 403; anônimo vai ao login; só GET')]
    public function testGuardaEMetodo(): void
    {
        $this->iniciar(['ROLE_MASTER_MED']);
        $conta = $this->conta('Ana Lima');
        $rotas = ['/master/med/contas.csv', '/master/med/contas/' . $conta->getIdNoMed() . '/dados.csv', '/master/med/relatorio'];
        foreach ($rotas as $rota) {
            $this->client->request('GET', $rota);
            self::assertResponseStatusCodeSame(200, 'Master Med ' . $rota);
            $this->client->request('POST', $rota);
            self::assertResponseStatusCodeSame(405, 'POST ' . $rota);
        }
        $this->iniciar(['ROLE_SUPER_ADMIN']);
        foreach ($rotas as $rota) {
            $this->client->request('GET', $rota);
            self::assertResponseStatusCodeSame(200, 'Master ' . $rota);
        }
        $antes = \count($this->registros());
        $this->iniciar(['ROLE_USER']);
        foreach ($rotas as $rota) {
            $this->client->request('GET', $rota);
            self::assertResponseStatusCodeSame(403, 'comum ' . $rota);
        }
        self::assertCount($antes, $this->registros(), 'o 403 não grava registro');
        static::ensureKernelShutdown();
        $anonimo = static::createClient();
        foreach ($rotas as $rota) {
            $anonimo->request('GET', $rota);
            self::assertResponseRedirects();
            self::assertStringContainsString('/login', (string) $anonimo->getResponse()->headers->get('Location'));
        }
    }

    #[TestDox('CSV da lista: BOM, ponto e vírgula, acento, RQE ou "sem RQE", site inteiro, GB, só as contas vivas, célula de fórmula protegida')]
    public function testCsvDaLista(): void
    {
        $this->iniciar();
        $ana = $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $this->inscricao($ana, '55');
        $this->consumo($ana, 12, 3, 1_610_612_736);
        $bia = $this->conta('=HYPERLINK("x")', SituacaoDaConta::EmTeste, 'Pediatria; infantil');
        $this->inscricao($bia, null);
        $this->conta('Caio Sousa', SituacaoDaConta::Suspensa);
        $this->conta('Excluída Eliminada', SituacaoDaConta::ExcluidaEmQuarentena);
        $corpo = $this->baixar('/master/med/contas.csv');
        $resposta = $this->client->getResponse();

        self::assertStringStartsWith(self::BOM . "Médico;CRM;RQE;Especialidade;Cidade;Modalidade;Site;Situação;Atendimentos;Documentos;Armazenamento\n", $corpo);
        $linhas = explode("\n", rtrim($corpo, "\n"));
        self::assertCount(4, $linhas, 'cabeçalho e 3 contas vivas (a excluída fica fora)');
        self::assertSame('Ana Lima;CRM/DF ' . (1000 + $ana->getIdNoMed()) . ';55;Cardiologia;Brasília;Presencial e telemedicina;medico' . $ana->getIdNoMed() . '.bluejus.com.br;Ativa;12;3;1,5 GB', $linhas[1]);
        $hostil = array_values(array_filter($linhas, static fn (string $l): bool => str_contains($l, 'HYPERLINK')));
        self::assertCount(1, $hostil);
        self::assertStringStartsWith('"\'=HYPERLINK(""x"")";CRM/DF ' . (1000 + $bia->getIdNoMed()) . ';sem RQE;"Pediatria; infantil";', $hostil[0]);
        self::assertStringContainsString(';Teste;0;0;0,0 GB', $hostil[0]);
        self::assertContains('Caio Sousa;não informado;sem RQE;Cardiologia;Brasília;Presencial e telemedicina;medico' . ($bia->getIdNoMed() + 1) . '.bluejus.com.br;Suspensa;0;0;0,0 GB', $linhas);
        self::assertStringContainsString('attachment; filename=med-contas.csv', (string) $resposta->headers->get('Content-Disposition'));
        self::assertSame('text/csv; charset=utf-8', $resposta->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $resposta->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $resposta->headers->get('Cache-Control'));
        self::assertSame('nosniff', $resposta->headers->get('X-Content-Type-Options'));
    }

    #[TestDox('CSV da lista sem nenhuma conta: só o cabeçalho')]
    public function testCsvDaListaVazia(): void
    {
        $this->iniciar();

        self::assertSame(self::BOM . "Médico;CRM;RQE;Especialidade;Cidade;Modalidade;Site;Situação;Atendimentos;Documentos;Armazenamento\n", $this->baixar('/master/med/contas.csv'));
        self::assertSame(['linhas' => 0], json_decode((string) $this->registros()[0]['changes'], true));
    }

    #[TestDox('dados da conta: duas colunas Campo;Valor, 14 campos, datas dd/mm/aaaa, sem acesso, arquivo med-conta-ID.csv')]
    public function testDadosDaConta(): void
    {
        $this->iniciar();
        $conta = $this->conta('Ana Lima', SituacaoDaConta::Ativa, 'Cardiologia', new \DateTimeImmutable('2026-12-01 10:00:00'));
        $this->inscricao($conta, '55');
        $this->consumo($conta, 12, 3, 1_610_612_736);
        $id = $conta->getIdNoMed();
        $corpo = $this->baixar('/master/med/contas/' . $id . '/dados.csv');

        $esperado = self::BOM . implode("\n", [
            'Campo;Valor', 'Médico;Ana Lima', 'CRM;CRM/DF ' . (1000 + $id), 'RQE;55', 'Especialidade;Cardiologia', 'Cidade;Brasília',
            'Modalidade;Presencial e telemedicina', 'Agenda;agenda aberta', 'Site;medico' . $id . '.bluejus.com.br',
            'Criada em;10/10/2026', 'Último acesso;01/12/2026', 'Questionário;80%', 'Atendimentos;12', 'Documentos;3', 'Armazenamento;1,5 GB',
        ]) . "\n";
        self::assertSame($esperado, $corpo);
        self::assertStringContainsString('filename=med-conta-' . $id . '.csv', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        $outra = $this->conta('Bia Souza');
        self::assertStringContainsString("Último acesso;sem acesso\n", $this->baixar('/master/med/contas/' . $outra->getIdNoMed() . '/dados.csv'));
        self::assertStringContainsString("RQE;sem RQE\n", $this->baixar('/master/med/contas/' . $outra->getIdNoMed() . '/dados.csv'));
    }

    #[TestDox('dados da conta: inexistente, excluída ou id enorme dão 404 e nada é registrado')]
    public function testContaInexistenteOuNaoViva(): void
    {
        $this->iniciar();
        $excluida = $this->conta('Excluída', SituacaoDaConta::ExcluidaEmQuarentena);
        $eliminada = $this->conta('Eliminada', SituacaoDaConta::Eliminada);

        foreach ([999999, $excluida->getIdNoMed(), $eliminada->getIdNoMed(), 4294967295] as $id) {
            $this->client->request('GET', '/master/med/contas/' . $id . '/dados.csv');
            self::assertResponseStatusCodeSame(404, 'id ' . $id);
        }
        $this->client->request('GET', '/master/med/contas/abc/dados.csv');
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->registros());
    }

    #[TestDox('Relatório: página própria sem a moldura, cabeçalho do desenho, linha de quem gerou escapada, colunas, rodapé, CSP restrita e script externo')]
    public function testRelatorio(): void
    {
        $user = $this->iniciar();
        $ana = $this->conta('Ana <script>alert(1)</script> Lima');
        $this->inscricao($ana, '55');
        $this->consumo($ana, 1, 1, 536_870_912);
        $bia = $this->conta('Bia Souza', SituacaoDaConta::Suspensa);
        $this->inscricao($bia, null);
        $html = $this->baixar('/master/med/relatorio');
        $resposta = $this->client->getResponse();
        $tela = $this->client->getCrawler();

        self::assertSame('Med BlueJus · contas dos médicos', trim($tela->filter('header > h1')->text()));
        self::assertSame(['MÉDICO', 'ESPECIALIDADE', 'CIDADE', 'MODALIDADE', 'SITUAÇÃO', 'CONSUMO'], $tela->filter('thead th')->each(static fn ($th): string => $th->text()));
        self::assertCount(2, $tela->filter('tbody tr'));
        self::assertMatchesRegularExpression('#^Gerado em \d{2}/\d{2}/\d{4} \d{2}:\d{2} por Marina <b>Master</b> & Cia \(Master do Sistema Med BlueJus\) · 2 conta\(s\)$#', trim($tela->filter('main > p')->text()));
        self::assertStringContainsString('· CRM/DF ' . (1000 + $ana->getIdNoMed()) . ' · RQE 55', $tela->filter('tbody tr')->eq(0)->filter('td span')->text());
        self::assertStringContainsString('sem RQE', $tela->filter('tbody tr')->eq(1)->filter('td span')->text());
        self::assertSame('0,5 GB', trim($tela->filter('tbody tr')->eq(0)->filter('td')->last()->text()));
        self::assertStringContainsString('Contém apenas metadados administrativos: nenhum dado de paciente.', $tela->filter('footer')->text());
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('&lt;b&gt;Master&lt;/b&gt; &amp; Cia', $html);
        self::assertStringContainsString('@page{size:A4 landscape;margin:12mm}', $html);
        self::assertStringContainsString('print-color-adjust:exact', $html);
        self::assertSame(0, $tela->filter('.main-sidebar, .navbar, nav')->count(), 'sem a moldura do sistema');
        self::assertSame(1, $tela->filter('script')->count());
        self::assertStringContainsString('js/master/med-relatorio.js', (string) $tela->filter('script')->attr('src'));
        self::assertSame('', trim($tela->filter('script')->text('', false)));
        self::assertStringContainsString("script-src 'self';", (string) $resposta->headers->get('Content-Security-Policy'));
        self::assertStringNotContainsString("'unsafe-inline'", explode('style-src', (string) $resposta->headers->get('Content-Security-Policy'))[0]);
        self::assertStringContainsString('noindex', (string) $tela->filter('meta[name="robots"]')->attr('content'));
        self::assertStringContainsString('no-store', (string) $resposta->headers->get('Cache-Control'));
        self::assertSame('nosniff', $resposta->headers->get('X-Content-Type-Options'));
        self::assertStringNotContainsString($user->getEmail(), $html);
    }

    #[TestDox('Relatório sem nenhuma conta: a frase de vazio do painel e "0 conta(s)"')]
    public function testRelatorioVazio(): void
    {
        $this->iniciar();
        $this->baixar('/master/med/relatorio');
        $tela = $this->client->getCrawler();

        self::assertSame('Nada para mostrar aqui ainda.', trim($tela->filter('tbody tr td')->text()));
        self::assertStringEndsWith('· 0 conta(s)', trim($tela->filter('main > p')->text()));
    }

    #[TestDox('quem gerou está sem nome no cadastro: o Relatório e a trilha dizem "Usuário não identificado", nunca em branco')]
    public function testAutorSemNome(): void
    {
        $this->iniciar()->setFullName(' ');
        $this->em->flush();
        $this->baixar('/master/med/relatorio');
        self::assertStringContainsString(' por Usuário não identificado (', $this->client->getCrawler()->filter('main > p')->text());

        $crawler = $this->client->request('GET', '/master/med');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Usuário não identificado', $crawler->filter('[data-mmed-secao="audit"]')->text());
    }

    #[TestDox('em inglês: rótulos do CSV e do Relatório traduzidos, GB com ponto e sem travessão')]
    public function testEmIngles(): void
    {
        $this->iniciar(['ROLE_MASTER_MED'], 'en');
        $ana = $this->conta('Ana Lima');
        $this->consumo($ana, 1, 1, 1_610_612_736);
        $lista = $this->baixar('/master/med/contas.csv');
        $conta = $this->baixar('/master/med/contas/' . $ana->getIdNoMed() . '/dados.csv');
        $relatorio = $this->baixar('/master/med/relatorio');

        self::assertStringStartsWith(self::BOM . "Doctor;CRM;RQE;Specialty;City;Modality;Site;Status;Appointments;Documents;Storage\n", $lista);
        self::assertStringContainsString('1.5 GB', $lista);
        self::assertStringStartsWith(self::BOM . "Field;Value\nDoctor;Ana Lima\n", $conta);
        self::assertStringContainsString('Generated on', $relatorio);
        self::assertStringContainsString('account(s)', $relatorio);
        foreach ([$lista, $conta, $relatorio] as $saida) {
            self::assertStringNotContainsString('—', $saida);
            self::assertStringNotContainsString('–', $saida);
        }
    }

    #[TestDox('nenhuma das três saídas traz e-mail, telefone ou conteúdo clínico')]
    public function testSemDadoPessoal(): void
    {
        $user = $this->iniciar();
        $ana = $this->conta('Ana Lima');
        $this->inscricao($ana, '55');
        $saidas = [
            $this->baixar('/master/med/contas.csv'),
            $this->baixar('/master/med/contas/' . $ana->getIdNoMed() . '/dados.csv'),
            $this->baixar('/master/med/relatorio'),
        ];

        foreach ($saidas as $saida) {
            self::assertStringNotContainsString('@', preg_replace('#<style>.*?</style>#s', '', $saida) ?? '');
            self::assertStringNotContainsString($user->getEmail(), $saida);
        }
    }

    #[TestDox('registro: uma linha por exportação, sem escritório, com autor e rota, sem nome nem CRM; a lista e o Relatório levam só a quantidade')]
    public function testRegistro(): void
    {
        $user = $this->iniciar();
        $ana = $this->conta('Ana Lima');
        // Número longo de propósito: um curto pode coincidir com o id da conta gravado no registro.
        $this->inscricao($ana, '90441782');
        $this->conta('Bia Souza');
        $this->baixar('/master/med/contas.csv');
        $this->baixar('/master/med/relatorio');
        $this->baixar('/master/med/contas/' . $ana->getIdNoMed() . '/dados.csv');
        $registros = $this->registros();

        self::assertSame(['med_lista', 'med_relat', 'med_export'], array_column($registros, 'action'));
        self::assertSame([null, null, null], array_column($registros, 'tenant_id'));
        self::assertSame([$user->getId(), $user->getId(), $user->getId()], array_column($registros, 'actor_user_id'));
        self::assertSame(['master_med_contas_csv', 'master_med_relatorio', 'master_med_conta_csv'], array_column($registros, 'route'));
        self::assertSame(MedConta::class, $registros[2]['entity_class']);
        self::assertSame((string) $ana->getId(), $registros[2]['entity_id']);
        self::assertNull($registros[2]['changes']);
        self::assertSame(['linhas' => 2], json_decode((string) $registros[0]['changes'], true));
        self::assertSame(['linhas' => 2], json_decode((string) $registros[1]['changes'], true));
        $tudo = json_encode($registros, JSON_THROW_ON_ERROR);
        foreach (['Ana Lima', 'CRM/DF', 'Cardiologia', '90441782'] as $proibido) {
            self::assertStringNotContainsString($proibido, $tudo);
        }
    }

    #[TestDox('se o registro falha, a exportação não sai')]
    public function testRegistroFalhaNaoExporta(): void
    {
        $this->iniciar();
        $this->conta('Ana Lima');
        $this->client->catchExceptions(false);
        $conexao = static::getContainer()->get(Connection::class);
        $conexao->executeStatement('SAVEPOINT p10_teste');
        $conexao->executeStatement('ALTER TABLE audit_log ADD CONSTRAINT med_p10_teste CHECK (action NOT LIKE \'med\\_%\')');

        $saiu = false;
        try {
            $this->client->request('GET', '/master/med/contas.csv');
            $saiu = true;
        } catch (\Throwable) {
            // esperado: o registro recusado derruba a exportação
        } finally {
            $conexao->executeStatement('ROLLBACK TO SAVEPOINT p10_teste');
        }
        self::assertFalse($saiu, 'A exportação saiu sem o registro.');
    }

    #[TestDox('consultas constantes: 1 conta e 30 contas fazem o mesmo número de consultas nas três saídas')]
    public function testConsultasConstantes(): void
    {
        $this->iniciar();
        $primeira = $this->conta('Ana Lima');
        $this->inscricao($primeira, '55');
        $this->consumo($primeira, 1, 1, 1000);
        $rotas = ['/master/med/contas.csv', '/master/med/relatorio', '/master/med/contas/' . $primeira->getIdNoMed() . '/dados.csv'];
        array_map($this->consultas(...), $rotas);
        $com1 = array_map($this->consultas(...), $rotas);
        for ($i = 0; $i < 30; ++$i) {
            $conta = $this->conta('Médico ' . $i);
            $this->inscricao($conta, (string) $i);
            $this->consumo($conta, $i, $i, $i * 1000);
        }
        $com31 = array_map($this->consultas(...), $rotas);

        self::assertSame($com1, $com31, 'o número de consultas não cresce com as contas');
    }

    private function consultas(string $rota): int
    {
        $this->em->clear();
        $this->client->enableProfiler();
        $this->client->request('GET', $rota);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $perfil = $this->client->getProfile();
        self::assertNotFalse($perfil, 'O profiler não está ligado no ambiente de teste.');
        $db = $perfil->getCollector('db');
        self::assertInstanceOf(\Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector::class, $db);

        return $db->getQueryCount();
    }
}
