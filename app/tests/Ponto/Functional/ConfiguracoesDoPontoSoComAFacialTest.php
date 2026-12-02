<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Ponto\Controller\ConfiguracoesDoPontoController;
use App\Ponto\Controller\FuncaoDoPontoController;
use App\Ponto\Controller\LimitesDoBancoDoPontoController;
use App\Ponto\Controller\OpcoesDaFacialDoPontoController;
use App\Ponto\Controller\PontoController;
use App\Ponto\Controller\TrabalhoExternoDoPontoController;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Entity\Feriado;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Service\FuncoesDoPonto;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Ponto\Support\MotorFacialDeTeste;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Decisão (a) do Coordenador (spec facial-sem-fornecedor-m19-1, seção 11): a aba Configurações abre também para quem só
 * tem a facial, mostrando só o bloco do cadastro facial. Aqui se trava o outro lado: essa pessoa não vê nem grava
 * nenhuma outra configuração do Ponto (GET do painel e POST de cada seção), e o colaborador comum com a chave do Master
 * ligada mas sem a facial valendo no escritório não abre a aba.
 */
#[CoversClass(ConfiguracoesDoPontoController::class)]
#[CoversClass(FuncaoDoPontoController::class)]
#[CoversClass(LimitesDoBancoDoPontoController::class)]
#[CoversClass(OpcoesDaFacialDoPontoController::class)]
#[CoversClass(TrabalhoExternoDoPontoController::class)]
#[CoversClass(PontoController::class)]
#[Group('ponto')]
final class ConfiguracoesDoPontoSoComAFacialTest extends JusPrimeWebTestCase
{
    use CenarioDeJustificativaTrait;

    private const CHAVE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private KernelBrowser $client;
    private Tenant $escritorio;
    private User $ana;
    private Sede $sede;
    private Feriado $feriado;

    protected function setUp(): void
    {
        $_ENV['PONTO_FACIAL_CHAVE'] = $_SERVER['PONTO_FACIAL_CHAVE'] = self::CHAVE;
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfPrevisivel();
        static::getContainer()->set(MotorFacial::class, MotorFacialDeTeste::aprovando());
        $this->escritorio = $this->escritorio('Escritório Só Facial');
        $this->ana = $this->pessoa('ana');
        $this->vincularColaborador($this->ana, $this->escritorio);
        $this->facialNoMaster(true);

        $this->sede = (new Sede())->setNome('Maceió/AL')->setLatitude('-9.6')->setLongitude('-35.7')->setRaioPermitido(150)->setTenant($this->escritorio);
        $this->feriado = (new Feriado())->setNome('Padroeira')->setData(new \DateTime('2026-08-27'))->setRecorrente(true)->setTenant($this->escritorio);
        $this->em()->persist($this->sede);
        $this->em()->persist($this->feriado);
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        unset($_ENV['PONTO_FACIAL_CHAVE'], $_SERVER['PONTO_FACIAL_CHAVE']);
        parent::tearDown();
    }

    #[TestDox('Quem só tem a facial: o painel traz só o bloco do cadastro facial, sem funções, banco, opções da facial, trabalho externo, sedes ou feriados')]
    public function testPainelSoComOBlocoDaFacial(): void
    {
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
        $painel = $this->client->request('GET', '/ponto/configuracoes');

        self::assertResponseIsSuccessful();
        // Um só filho direto do painel além do catálogo do JS (`<script data-bj-t>`): a grade do bloco da pessoa.
        self::assertCount(1, $painel->filter('div.pe-config > :not(script)'));
        self::assertCount(1, $painel->filter('div.pe-config > div.pe-config-grade > div.pe-config-facial-pessoa > [data-facial-excluir]'));
        foreach ([
            '[data-config-funcoes]', '[data-config-funcao]', '[data-config-escritorio]', '[data-config-global]',
            '[data-config-banco]', '[data-config-banco-campo]',
            '[data-config-facial]', '[data-facial-opcao]',
            '[data-config-externo]', '[data-config-externo-caixa]',
            '[data-pc-sedes]', '[data-pc-sede-linha]', '[data-pc-feriados]',
        ] as $secao) {
            self::assertCount(0, $painel->filter($secao), $secao);
        }
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Maceió/AL', $html, 'a sede do escritório não aparece');
        self::assertStringNotContainsString('Padroeira', $html, 'o feriado do escritório não aparece');
    }

    #[TestDox('Quem só tem a facial: 403 no POST de cada seção (funções, banco, opções da facial, trabalho externo, sedes e feriados) e nada muda')]
    public function testNaoGravaNenhumaOutraConfiguracao(): void
    {
        $antes = $this->configuracaoGravada();
        $sede = (string) $this->sede->getId();
        $feriado = (string) $this->feriado->getId();
        $pedidos = [
            '/ponto/configuracoes/funcoes/' . FuncoesDoPonto::FACIAL => ['ligada' => false],
            '/ponto/configuracoes/funcoes/' . FuncoesDoPonto::GEO => ['ligada' => false],
            '/ponto/configuracoes/banco-de-horas' => ['limiteHoras' => 10],
            '/ponto/configuracoes/facial' => ['obrigatoria' => true],
            '/ponto/configuracoes/trabalho-externo' => ['permitir' => false],
            '/ponto/configuracoes/sedes' => ['nome' => 'Tomada', 'latitude' => '1', 'longitude' => '1', 'raio' => 100],
            '/ponto/configuracoes/sedes/' . $sede => ['nome' => 'Tomada', 'latitude' => '1', 'longitude' => '1', 'raio' => 100],
            '/ponto/configuracoes/sedes/' . $sede . '/remover' => [],
            '/ponto/configuracoes/feriados' => ['data' => '2026-01-02', 'nome' => 'Tomada', 'abrangencia' => ''],
            '/ponto/configuracoes/feriados/' . $feriado . '/remover' => [],
        ];

        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
        foreach ($pedidos as $rota => $corpo) {
            // JSON (funções, banco, facial, trabalho externo) e formulário (sedes e feriados), como a tela manda.
            $this->client->request('POST', $rota, $corpo, [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax'], json_encode($corpo, \JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(403, $rota);
        }

        $em = $this->emSemFiltro();
        self::assertSame($antes, $this->configuracaoGravada(), 'a configuração do escritório não muda');
        $sedeGravada = $em->getRepository(Sede::class)->find($this->sede->getId());
        self::assertSame('Maceió/AL', $sedeGravada?->getNome());
        self::assertSame(150, $sedeGravada?->getRaioPermitido());
        self::assertCount(1, $em->getRepository(Sede::class)->findBy(['tenant' => $this->escritorio->getId()]));
        self::assertNotNull($em->getRepository(Feriado::class)->find($this->feriado->getId()));
        self::assertSame([], $em->getRepository(Feriado::class)->findBy(['nome' => 'Tomada']));
    }

    #[TestDox('Colaborador comum com a chave do Master ligada e a facial desligada no escritório: sem a aba Configurações e 403 no painel')]
    public function testSemAFacialNoEscritorioNaoAbreAAba(): void
    {
        $gestor = $this->pessoa('gestor');
        $this->vincularPrimario($gestor, $this->escritorio);
        $configuracao = new ConfiguracaoDoPonto($this->escritorio);
        $configuracao->definir(FuncoesDoPonto::FACIAL, false, $gestor, new \DateTimeImmutable());
        $this->em()->persist($configuracao);
        $this->em()->flush();

        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
        $tela = $this->client->request('GET', '/ponto/', ['aba' => 'configuracoes']);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $tela->filter('#ponto-aba-configuracoes'));
        self::assertCount(0, $tela->filter('#ponto-painel-configuracoes'));
        self::assertCount(0, $tela->filter('[data-carregar="/ponto/configuracoes"]'));
        self::assertCount(0, $tela->filter('#btn-bater-facial'));
        $this->client->request('GET', '/ponto/configuracoes');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('Controle: com a facial valendo, o mesmo colaborador vê a aba Configurações')]
    public function testComAFacialVeAAba(): void
    {
        $this->logarComTenant($this->client, $this->ana, $this->escritorio);
        $tela = $this->client->request('GET', '/ponto/');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $tela->filter('#ponto-aba-configuracoes'));
        self::assertCount(1, $tela->filter('#ponto-painel-configuracoes[data-carregar="/ponto/configuracoes"]'));
    }

    /** @return array<string, mixed>|null a linha da configuração do escritório, como está no banco */
    private function configuracaoGravada(): ?array
    {
        $linha = $this->emSemFiltro()->getConnection()->fetchAssociative('SELECT * FROM ponto_config_escritorio WHERE tenant_id = ?', [$this->escritorio->getId()]);

        return $linha === false ? null : $linha;
    }

    private function facialNoMaster(bool $ligada): void
    {
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => FuncoesDoPonto::FACIAL]) ?? new RecursoEstado(FuncoesDoPonto::FACIAL);
        $ligada ? $estado->reativar(null, new \DateTimeImmutable()) : $estado->desativar(null, null, null, new \DateTimeImmutable());
        $this->em()->persist($estado);
        $this->em()->flush();
    }
}
