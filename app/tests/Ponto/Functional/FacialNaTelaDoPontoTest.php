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

    #[TestDox('Quem recusou a facial não vê o botão; quem já tem template também não (PR 3)')]
    public function testSemBotaoParaRecusouETemTemplate(): void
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
        self::assertCount(0, $this->tela()->filter('#btn-bater-facial'));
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

    #[TestDox('Com o Master desligado, o gestor vê as 3 opções travadas e nenhuma linha da pessoa')]
    public function testOpcoesTravadasComMasterDesligado(): void
    {
        $gestor = $this->pessoa('gestor');
        $this->vincularPrimario($gestor, $this->escritorio);
        $this->facialNoMaster(false);
        $this->entrar($gestor);
        $tela = $this->painel();

        self::assertCount(3, $tela->filter('[data-facial-opcao][disabled]'));
        self::assertCount(0, $tela->filter('[data-facial-excluir]'));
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
