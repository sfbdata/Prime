<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Ponto\Controller\PontoController;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Facial\ResultadoFacial;
use App\Ponto\Service\FuncoesDoPonto;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Ponto\Support\MotorFacialDeTeste;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A facial na tela do Ponto (M19.1, PR 3; desenho 16): o botão secundário e o principal "com facial", a janela de
 * aceite, a fase da câmera na tela cheia e, nas Configurações, a linha da pessoa e as 3 opções do escritório. O
 * arranjo é conferido por filho direto. PHPUnit não roda o JavaScript: câmera e giro são smoke do dono.
 */
#[Group('ponto')]
#[CoversClass(PontoController::class)]
final class FacialNaTelaDoPontoTest extends JusPrimeWebTestCase
{
    use CenarioDeJustificativaTrait;

    private const CHAVE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const CORPO = '.pe-page > .pe-grade > .pe-esq > section.pe-registrar > .pe-corpo';

    private KernelBrowser $client;
    private Tenant $escritorio;
    private User $ana;

    protected function setUp(): void
    {
        $_ENV['PONTO_FACIAL_CHAVE'] = $_SERVER['PONTO_FACIAL_CHAVE'] = self::CHAVE;
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfPrevisivel();
        static::getContainer()->set(MotorFacial::class, $this->name() === 'testMotorNaoConfigurado'
            ? new MotorFacialDeTeste(ResultadoFacial::indisponivel(), configurado: false)
            : MotorFacialDeTeste::aprovando());
        $this->escritorio = $this->escritorio('Escritório Tela Facial');
        $this->ana = $this->pessoa('ana');
        $this->vincularColaborador($this->ana, $this->escritorio);
        $this->facialNoMaster(true);
    }

    protected function tearDown(): void
    {
        unset($_ENV['PONTO_FACIAL_CHAVE'], $_SERVER['PONTO_FACIAL_CHAVE']);
        parent::tearDown();
    }

    #[TestDox('Com a facial valendo: o botão secundário é filho direto do corpo do cartão e a janela e a fase da câmera existem')]
    public function testBotaoSecundario(): void
    {
        $tela = $this->tela();

        self::assertCount(1, $tela->filter(self::CORPO . ' > #btn-bater-facial.pe-bater-facial[data-bater-facial]'));
        self::assertStringContainsString('Registrar com reconhecimento facial', $tela->filter('#btn-bater-facial')->text());
        self::assertCount(1, $tela->filter('#ponto-facial-dados'));
        self::assertCount(1, $tela->filter('#ponto-janela-facial.pe-janela-fundo'));
        self::assertCount(1, $tela->filter('#ponto-janela-facial [data-facial-aceite]'));
        self::assertCount(1, $tela->filter('[data-tc-fase="face"] [data-tc-face-cancelar]'));
        self::assertCount(1, $tela->filter('[data-tc-fase="face"] [data-tc-face-sistema]'));
        self::assertStringContainsString('js/ponto-facial.js', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('Os textos literais do desenho estão na janela')]
    public function testTextosDaJanela(): void
    {
        $janela = $this->tela()->filter('#ponto-janela-facial')->text();

        self::assertStringContainsString('Cadastro facial', $janela);
        self::assertStringContainsString('Li e autorizo o uso do reconhecimento facial para o registro do meu ponto.', $janela);
        self::assertStringContainsString('Não autorizo', $janela);
        self::assertStringContainsString('Continuar', $janela);
    }

    #[TestDox('Facial obrigatória: o botão principal ganha a marca, o secundário some')]
    public function testObrigatoria(): void
    {
        $configuracao = new ConfiguracaoDoPonto($this->escritorio);
        $configuracao->definirOpcoesDaFacial(true, false, 12, $this->ana, new \DateTimeImmutable());
        $this->em()->persist($configuracao);
        $this->em()->flush();

        $tela = $this->tela();

        self::assertCount(1, $tela->filter('#btn-bater-ponto[data-facial-principal]'));
        self::assertCount(0, $tela->filter('#btn-bater-facial'));
        self::assertStringContainsString('Bater Ponto com facial', $tela->filter('#btn-bater-ponto')->text());
    }

    #[TestDox('Master desligado: nenhum rastro da facial no cartão, e as Configurações ficam fechadas para quem só é colaborador')]
    public function testMasterDesligado(): void
    {
        $this->facialNoMaster(false);

        $tela = $this->tela();

        self::assertCount(0, $tela->filter('#btn-bater-facial'));
        self::assertCount(0, $tela->filter('#ponto-facial-dados'));
        self::assertCount(0, $tela->filter('[data-facial-excluir]'));
        $this->client->request('GET', '/ponto/configuracoes');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('Quem recusou a facial não vê o botão; quem já tem template vê, no modo de conferir na batida (PR 4)')]
    public function testSemBotaoParaRecusouEConfereComTemplate(): void
    {
        $cadastro = CadastroFacialDoPonto::recusado($this->escritorio, $this->ana, 1, null, null, new \DateTimeImmutable());
        $this->em()->persist($cadastro);
        $this->em()->flush();
        self::assertCount(0, $this->tela()->filter('#btn-bater-facial'));

        $this->em()->remove($this->em()->find(CadastroFacialDoPonto::class, $cadastro->getId()));
        $this->em()->flush();
        $comTemplate = CadastroFacialDoPonto::autorizado($this->escritorio, $this->ana, 1, null, null, new \DateTimeImmutable());
        $comTemplate->gravarTemplate('x', 1, CadastroFacialDoPonto::MODELO_SFACE);
        $this->em()->persist($comTemplate);
        $this->em()->flush();
        $tela = $this->tela();
        self::assertCount(1, $tela->filter(self::CORPO . ' > #btn-bater-facial'));
        self::assertSame('conferir', $tela->filter('#ponto-facial-dados')->attr('data-modo'));
    }

    #[TestDox('Sem cadastro: o botão leva ao cadastro (modo cadastrar) e os dados trazem a URL da prévia do alerta')]
    public function testModoCadastrarEUrlDaPrevia(): void
    {
        $dados = $this->tela()->filter('#ponto-facial-dados');

        self::assertSame('cadastrar', $dados->attr('data-modo'));
        self::assertSame('/ponto/batida/previa', $dados->attr('data-url-previa'));
    }

    #[TestDox('Motor não configurado: o botão some')]
    public function testMotorNaoConfigurado(): void
    {
        self::assertCount(0, $this->tela()->filter('#btn-bater-facial'));
    }

    #[TestDox('Configurações de quem não gere o ponto: só a linha da pessoa e o "Excluir meu cadastro", sem as 3 opções')]
    public function testConfiguracoesDaPessoa(): void
    {
        $this->entrar($this->ana);
        $tela = $this->painel();

        self::assertSame('Sem cadastro facial.', trim($tela->filter('.pe-config-grade > .pe-config-facial-pessoa > [data-facial-situacao]')->text()));
        self::assertStringContainsString('Excluir meu cadastro', $tela->filter('.pe-config-facial-pessoa > [data-facial-excluir]')->text());
        self::assertCount(0, $tela->filter('[data-facial-opcao]'));
    }

    #[TestDox('Configurações do gestor: as 3 opções na grade, habilitadas; com o Master desligado a linha some e a opção trava')]
    public function testConfiguracoesDoGestor(): void
    {
        $gestor = $this->pessoa('gestor');
        $this->vincularPrimario($gestor, $this->escritorio);
        $this->entrar($gestor);
        $tela = $this->painel();

        self::assertCount(1, $tela->filter('.pe-config-grade [data-config-facial]'));
        self::assertCount(3, $tela->filter('[data-config-facial] > * > [data-facial-opcao], [data-config-facial] > [data-facial-opcao], [data-config-facial] > label > [data-facial-opcao]'));
        self::assertCount(0, $tela->filter('[data-facial-opcao][disabled]'));
        $texto = $tela->filter('.pe-config-grade')->text();
        foreach (['Uso da facial', 'Opcional: a pessoa escolhe', 'Obrigatória em toda batida', 'Guardar foto de cada batida facial', 'Guardar fotos por', '6 meses', '12 meses', '24 meses'] as $esperado) {
            self::assertStringContainsString($esperado, $texto);
        }
    }

    #[TestDox('Com o Master desligado, o gestor vê as 3 opções travadas; sem cadastro, nenhuma linha da pessoa; com cadastro, a linha e o "Excluir meu cadastro" (LGPD)')]
    public function testOpcoesTravadasComMasterDesligado(): void
    {
        $gestor = $this->pessoa('gestor');
        $this->vincularPrimario($gestor, $this->escritorio);
        $this->facialNoMaster(false);
        $this->entrar($gestor);
        $tela = $this->painel();

        self::assertCount(3, $tela->filter('[data-facial-opcao][disabled]'));
        self::assertCount(0, $tela->filter('[data-facial-excluir]'));

        $this->cadastroComTemplate($gestor);
        $tela = $this->painel();

        self::assertCount(3, $tela->filter('[data-facial-opcao][disabled]'));
        self::assertCount(1, $tela->filter('.pe-config-grade > .pe-config-facial-pessoa > [data-facial-excluir]'));
        self::assertStringStartsWith('Cadastro facial ativo desde', trim($tela->filter('.pe-config-facial-pessoa > [data-facial-situacao]')->text()));
    }

    #[TestDox('D4: "Excluir meu cadastro" só abre a janela de confirmação (moldura .pe-janela, fechada); a URL de excluir mora no "Excluir" da janela')]
    public function testExcluirPedeConfirmacao(): void
    {
        $this->entrar($this->ana);
        $tela = $this->painel();
        $janela = '.pe-config-grade > div.pe-janela-fundo#ponto-janela-excluir-facial[hidden] > div.pe-janela[role="dialog"][aria-modal="true"][aria-label="Excluir cadastro facial"]';

        self::assertCount(1, $tela->filter('.pe-config-facial-pessoa > button[data-facial-excluir][aria-haspopup="dialog"]'));
        self::assertCount(0, $tela->filter('[data-facial-excluir][data-url]'), 'o botão da linha não apaga: não leva a URL');
        self::assertCount(1, $tela->filter($janela));
        self::assertSame('Excluir cadastro facial', $tela->filter($janela . ' > div.pe-janela-topo > b.pe-janela-titulo')->text());
        self::assertCount(1, $tela->filter($janela . ' > div.pe-janela-topo > button.pe-janela-fechar[data-janela-fechar]'));
        $texto = $tela->filter($janela . ' > div.pe-janela-corpo > div.pe-janela-texto')->text();
        self::assertSame('Os números que descrevem o seu rosto são apagados. Para voltar a usar a facial, será preciso cadastrar de novo.', $texto);
        self::assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', $tela->filter($janela)->text(), 'sem travessão');
        self::assertCount(1, $tela->filter($janela . ' > div.pe-janela-erro[data-janela-erro][hidden]'));
        self::assertSame('Cancelar', $tela->filter($janela . ' > div.pe-janela-rodape > button.pe-janela-cancelar[data-janela-fechar]')->text());
        $confirmar = $tela->filter($janela . ' > div.pe-janela-rodape > button.pe-janela-acao[data-facial-excluir-confirmar]');
        self::assertSame('Excluir', $confirmar->text());
        self::assertSame('/ponto/facial/excluir', $confirmar->attr('data-url'));
    }

    #[TestDox('LGPD: com a facial desligada (Master ou escritório), quem tem cadastro vê a aba Configurações e o "Excluir"; excluído, tudo some')]
    public function testCadastroComFacialDesligadaContinuaExcluivel(): void
    {
        $this->cadastroComTemplate($this->ana);

        foreach (['master', 'escritorio'] as $desligadaNo) {
            if ($desligadaNo === 'master') {
                $this->facialNoMaster(false);
            } else {
                $this->facialNoMaster(true);
                // As requisições anteriores limparam o EntityManager: o escritório e a pessoa voltam do banco.
                $configuracao = new ConfiguracaoDoPonto($this->em()->find(Tenant::class, $this->escritorio->getId()));
                $configuracao->definir(FuncoesDoPonto::FACIAL, false, $this->em()->find(User::class, $this->ana->getId()), new \DateTimeImmutable());
                $this->em()->persist($configuracao);
                $this->em()->flush();
            }

            $tela = $this->tela();
            self::assertCount(1, $tela->filter('#ponto-aba-configuracoes'), $desligadaNo);
            self::assertCount(0, $tela->filter('#btn-bater-facial'), $desligadaNo);
            self::assertCount(0, $tela->filter('#ponto-facial-dados'), $desligadaNo);
            $painel = $this->painel();
            self::assertCount(1, $painel->filter('.pe-config-grade > .pe-config-facial-pessoa > [data-facial-excluir]'), $desligadaNo);
            self::assertCount(1, $painel->filter('#ponto-janela-excluir-facial [data-facial-excluir-confirmar]'), $desligadaNo);
            self::assertCount(0, $painel->filter('[data-facial-opcao]'), $desligadaNo);
        }

        $this->client->request('POST', '/ponto/facial/excluir', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax']);
        self::assertResponseIsSuccessful();

        // Sem cadastro e com a facial desligada: nada da facial, nem a aba.
        self::assertCount(0, $this->tela()->filter('#ponto-aba-configuracoes'));
        $this->client->request('GET', '/ponto/configuracoes');
        self::assertResponseStatusCodeSame(403);
    }

    private function cadastroComTemplate(User $pessoa): void
    {
        $cadastro = CadastroFacialDoPonto::autorizado($this->escritorio, $pessoa, 1, null, null, new \DateTimeImmutable());
        $cadastro->gravarTemplate('x', 1, CadastroFacialDoPonto::MODELO_SFACE);
        $this->em()->persist($cadastro);
        $this->em()->flush();
    }

    private function entrar(User $quem): void
    {
        $this->logarComTenant($this->client, $quem, $this->escritorio);
    }

    private function tela(): Crawler
    {
        $this->entrar($this->ana);

        return $this->client->request('GET', '/ponto/');
    }

    private function painel(): Crawler
    {
        $tela = $this->client->request('GET', '/ponto/configuracoes');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    private function facialNoMaster(bool $ligada): void
    {
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => FuncoesDoPonto::FACIAL]) ?? new RecursoEstado(FuncoesDoPonto::FACIAL);
        $ligada ? $estado->reativar(null, new \DateTimeImmutable()) : $estado->desativar(null, null, null, new \DateTimeImmutable());
        $this->em()->persist($estado);
        $this->em()->flush();
    }
}
