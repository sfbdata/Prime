<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Controller\PontoController;
use App\Ponto\DTO\IntervalosDaFolha;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Entity\HomeOfficeConfig;
use App\Ponto\Entity\JornadaColaborador;
use App\Ponto\Entity\JornadaTenant;
use App\Ponto\Repository\FeriadoRepository;
use App\Ponto\Repository\JustificativaPontoRepository;
use App\Ponto\Repository\RegistroPontoRepository;
use App\Ponto\Service\AlertasAntesDaBatida;
use App\Ponto\Service\ConteudoDaFolhaDoMes;
use App\Ponto\Service\DadosDaFolhaExportada;
use App\Ponto\Service\FolhaPontoBuilder;
use App\Ponto\Service\FuncoesDoPonto;
use App\Ponto\Service\InicioContagemResolver;
use App\Ponto\Service\LinhasDaFolhaImpressa;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Ponto\Support\CenarioDeJornadaPorEscritorioTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * E11 do desenho do Ponto (spec docs/specs/ponto-desenho-0811.md, P21; risco ALTO): o intervalo curto, a interjornada
 * e o 7º dia seguido avisam antes de gravar, com os mínimos da Jornada do escritório (aqui 30 minutos de intervalo e
 * 8 horas de interjornada). A primeira tentativa devolve o alerta sem gravar; "Registrar assim mesmo" manda de novo com
 * a confirmação e o mesmo `idEnvio`, a batida grava e a folha marca o não conforme. Com a chave `ponto-alertas`
 * desligada nada avisa e nada recusa: a batida grava direto e a folha continua marcando (desenho L498). O "Descanso
 * Semanal Remunerado" da folha sai da maior sequência de dias com registro (desenho L693). A folha se lê nos dois
 * documentos: o XLSX pelos dados da folha exportada e a folha em PDF (E16) pelo quadro "CONTROLE DE INTERVALOS" do
 * conteúdo que o desenho recebe ({@see IntervalosDaFolha}). A batida da fila e a saída de
 * esquecimento ficam em BatidaSemInternet*Test e InterjornadaDeEsquecimentoTest.
 *
 * A pessoa tem home office liberado todo dia (a batida passa sem GPS).
 */
#[Group('ponto')]
#[CoversClass(PontoController::class)]
#[CoversClass(AlertasAntesDaBatida::class)]
#[CoversClass(ConteudoDaFolhaDoMes::class)]
#[CoversClass(LinhasDaFolhaImpressa::class)]
final class AlertasAntesDaBatidaControllerTest extends JusPrimeWebTestCase
{
    use CenarioDeJornadaPorEscritorioTrait;

    private const ID_DO_ENVIO = '7c1e9a40-5b2d-4f63-8e17-2a9c0d4b6e11';
    private const ALERTA_DO_INTERVALO = 'Faltam 18 minutos para completar o intervalo mínimo de 30min. Se registrar agora, a folha marcará o intervalo intrajornada como não conforme.';
    private const SETIMO_DIA = 'Este será o 7º dia seguido com registro, sem o descanso semanal.';

    private KernelBrowser $client;
    private Tenant $escritorio;
    private User $pessoa;
    private JornadaTenant $jornada;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfFalso();
        $this->escritorio = $this->escritorio('Escritório alertas');
        $this->pessoa = $this->pessoa('alertas');
        $this->vincular($this->pessoa, $this->escritorio);
        $this->jornada = $this->jornadaPadrao($this->escritorio, [[[1, 2, 3, 4, 5, 6, 7], '08:00', '12:00', '13:00', '17:00']]);
        $this->jornada->setMinimoMinutosRepouso(30);
        $this->jornada->setMinimoMinutosInterjornada(480);
        $homeOffice = new HomeOfficeConfig();
        $homeOffice->setUser($this->pessoa);
        $homeOffice->setTenant($this->escritorio);
        $homeOffice->setDiasSemana([1, 2, 3, 4, 5, 6, 7]);
        $homeOffice->setAtivo(true);
        $this->em()->persist($homeOffice);
        $this->em()->flush();
    }

    #[TestDox('Retorno 12 minutos depois do repouso: o alerta volta sem gravar; com a confirmação e o mesmo idEnvio, grava, e a folha marca o intrajornada não conforme')]
    public function testRetornoComRepousoCurto(): void
    {
        $this->pularPertoDaMeiaNoite();
        $this->jornadaPessoal($this->pessoa, $this->escritorio, [[[1, 2, 3, 4, 5, 6, 7], '08:00', '12:00', '13:00', '17:00']]);
        $this->registrarBatida($this->pessoa, $this->escritorio, 'entrada', new \DateTimeImmutable('-40 minutes'));
        $this->registrarBatida($this->pessoa, $this->escritorio, 'repouso', new \DateTimeImmutable('-12 minutes'));

        $alerta = $this->bater('retorno');

        self::assertResponseIsSuccessful();
        self::assertFalse($alerta['success']);
        self::assertSame(self::ALERTA_DO_INTERVALO, $alerta['alerta']);
        self::assertSame('intervalo', $alerta['contador'] ?? null, 'a janela mostra o contador regressivo do intervalo');
        // 30 min de mínimo, repouso há 12 min: faltam uns 18 min, na hora do servidor (a tela acerta a conta por eles).
        self::assertIsInt($alerta['faltamSegundos'] ?? null);
        self::assertGreaterThan(17 * 60, $alerta['faltamSegundos']);
        self::assertLessThanOrEqual(18 * 60, $alerta['faltamSegundos']);
        self::assertSame(0, $this->batidas('retorno'), 'o alerta não grava');

        $gravou = $this->bater('retorno', true);

        self::assertTrue($gravou['success'], (string) ($gravou['message'] ?? ''));
        self::assertSame(1, $this->batidas('retorno'));
        self::assertSame(self::ID_DO_ENVIO, $this->em()->getConnection()->fetchOne("SELECT id_envio FROM registro_ponto WHERE user_id = ? AND tipo = 'retorno'", [$this->pessoa->getId()]));
        $this->saidaLogoDepois();
        self::assertFalse($this->dadosDaFolha(new \DateTimeImmutable())['intrajornadaConforme'], 'o XLSX reflete o horário real');
        $intervalos = $this->intervalosDaFolhaEmPdf(new \DateTimeImmutable());
        self::assertFalse($intervalos->intrajornadaConforme(), 'a folha em PDF reflete o horário real: "Não conforme"');
        self::assertSame('Dias ' . (new \DateTimeImmutable())->format('d'), IntervalosDaFolha::textoDosDias($intervalos->diasIntrajornada));
        self::assertSame(30, $intervalos->minimoIntrajornada, 'o rótulo mostra o mínimo da Jornada do escritório (decisão 26)');
    }

    #[TestDox('Prévia antes da câmera (M19.1, PR 4): o mesmo alerta do retorno curto, com o contador, e nada grava (nem a batida nem a trilha)')]
    public function testPreviaDoRetornoComRepousoCurto(): void
    {
        $this->pularPertoDaMeiaNoite();
        $this->jornadaPessoal($this->pessoa, $this->escritorio, [[[1, 2, 3, 4, 5, 6, 7], '08:00', '12:00', '13:00', '17:00']]);
        $this->registrarBatida($this->pessoa, $this->escritorio, 'entrada', new \DateTimeImmutable('-40 minutes'));
        $this->registrarBatida($this->pessoa, $this->escritorio, 'repouso', new \DateTimeImmutable('-12 minutes'));
        $eventos = (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM ponto_auditoria WHERE tenant_id = ?', [$this->escritorio->getId()]);
        $this->logarComTenant($this->client, $this->pessoa, $this->escritorio);

        $previa = $this->chamarJson($this->client, 'GET', '/ponto/batida/previa?tipo=retorno');

        self::assertResponseIsSuccessful();
        self::assertSame(self::ALERTA_DO_INTERVALO, $previa['alerta']);
        self::assertSame('intervalo', $previa['contador'] ?? null);
        self::assertGreaterThan(17 * 60, $previa['faltamSegundos']);
        self::assertSame(0, $this->batidas('retorno'), 'a prévia não grava');
        self::assertSame($eventos, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM ponto_auditoria WHERE tenant_id = ?', [$this->escritorio->getId()]));
    }

    #[TestDox('Entrada antes das 8 horas de interjornada do escritório: o alerta volta sem gravar; com a confirmação, grava, e a folha marca a interjornada não conforme')]
    public function testEntradaAntesDaInterjornada(): void
    {
        // 40 horas de interjornada contadas da saída de ontem às 08:00: falta sempre algo, a qualquer hora de hoje.
        $this->jornada->setMinimoMinutosInterjornada(2400);
        $this->em()->flush();
        $this->jornadaPessoal($this->pessoa, $this->escritorio, [[[1, 2, 3, 4, 5, 6, 7], '08:00', '12:00', '13:00', '17:00']]);
        $ontem = new \DateTimeImmutable('yesterday');
        $this->registrarBatida($this->pessoa, $this->escritorio, 'entrada', $ontem->setTime(7, 0));
        $this->registrarBatida($this->pessoa, $this->escritorio, 'saida', $ontem->setTime(8, 0));

        $alerta = $this->bater('entrada');

        self::assertResponseIsSuccessful();
        self::assertFalse($alerta['success']);
        self::assertMatchesRegularExpression(
            '/^Faltam (\d+h\d{2}|\d+ minutos?) para completar 40h de descanso desde a saída de ontem\. Se registrar agora, a folha marcará a interjornada como não conforme\.$/u',
            (string) $alerta['alerta'],
        );
        self::assertArrayNotHasKey('contador', $alerta, 'o contador é só do intervalo');
        self::assertArrayNotHasKey('faltamSegundos', $alerta);
        self::assertSame(1, $this->batidas('entrada'), 'só a de ontem');

        self::assertTrue($this->bater('entrada', true)['success']);
        self::assertSame(2, $this->batidas('entrada'));
        if ((int) $ontem->format('n') === (int) date('n')) {   // a folha do mês não vê a saída do mês anterior
            self::assertFalse($this->dadosDaFolha(new \DateTimeImmutable())['interjornadaConforme'], 'o XLSX');
            self::assertFalse($this->intervalosDaFolhaEmPdf(new \DateTimeImmutable())->interjornadaConforme(), 'a folha em PDF');
        }
    }

    #[TestDox('7º dia seguido com registro (seis dias antes de hoje): o alerta volta sem gravar; com a confirmação, grava')]
    public function testSetimoDiaAvisa(): void
    {
        $this->diasComRegistro(6);

        $alerta = $this->bater('entrada');

        self::assertFalse($alerta['success']);
        self::assertSame(self::SETIMO_DIA, $alerta['alerta']);
        self::assertSame(6, $this->batidas('entrada'));

        self::assertTrue($this->bater('entrada', true)['success']);
        self::assertSame(7, $this->batidas('entrada'));
    }

    #[TestDox('6º dia seguido (cinco dias antes de hoje): nada avisa, a entrada grava')]
    public function testSextoDiaNaoAvisa(): void
    {
        $this->diasComRegistro(5);

        $resposta = $this->bater('entrada');

        self::assertTrue($resposta['success'], (string) ($resposta['message'] ?? ''));
        self::assertArrayNotHasKey('alerta', $resposta);
        self::assertSame(6, $this->batidas('entrada'));
    }

    #[TestDox('Validação do intervalo desligada na Jornada do escritório: o retorno 12 minutos depois do repouso grava sem alerta')]
    public function testValidacaoDoIntervaloDesligadaNaoAvisa(): void
    {
        $this->pularPertoDaMeiaNoite();
        $this->jornada->setValidacaoRepousoHabilitada(false);
        $this->em()->flush();
        $this->registrarBatida($this->pessoa, $this->escritorio, 'entrada', new \DateTimeImmutable('-40 minutes'));
        $this->registrarBatida($this->pessoa, $this->escritorio, 'repouso', new \DateTimeImmutable('-12 minutes'));

        $resposta = $this->bater('retorno');

        self::assertTrue($resposta['success'], (string) ($resposta['message'] ?? ''));
        self::assertArrayNotHasKey('alerta', $resposta);
    }

    #[TestDox('Validação da interjornada desligada na Jornada do escritório: a entrada antes da interjornada grava sem alerta')]
    public function testValidacaoDaInterjornadaDesligadaNaoAvisa(): void
    {
        $this->jornada->setMinimoMinutosInterjornada(2400);   // a saída de ontem às 09:00 ainda não cumpriu as 40 horas
        $this->jornada->setValidacaoInterjornadaHabilitada(false);
        $this->em()->flush();
        $this->diasComRegistro(3);

        $resposta = $this->bater('entrada');

        self::assertTrue($resposta['success'], (string) ($resposta['message'] ?? ''));
        self::assertArrayNotHasKey('alerta', $resposta);
    }

    #[TestDox('O 7º dia segue só a chave ponto-alertas: com a validação da interjornada desligada na Jornada, ainda avisa')]
    public function testSetimoDiaSemAValidacaoDaInterjornada(): void
    {
        $this->jornada->setValidacaoInterjornadaHabilitada(false);
        $this->em()->flush();
        $this->diasComRegistro(6);

        $alerta = $this->bater('entrada');

        self::assertFalse($alerta['success']);
        self::assertSame(self::SETIMO_DIA, $alerta['alerta']);
    }

    #[TestDox('O 7º dia conta só este escritório: seis dias de batida no escritório B não fazem a 1ª entrada no A avisar')]
    public function testSetimoDiaNaoContaOutroEscritorio(): void
    {
        $outro = $this->escritorio('Escritório B');
        $this->vincular($this->pessoa, $outro);
        for ($d = 1; $d <= 6; ++$d) {
            $dia = new \DateTimeImmutable(sprintf('-%d days', $d));
            $this->registrarBatida($this->pessoa, $outro, 'entrada', $dia->setTime(8, 0));
            $this->registrarBatida($this->pessoa, $outro, 'saida', $dia->setTime(9, 0));
        }

        $resposta = $this->bater('entrada');

        self::assertTrue($resposta['success'], (string) ($resposta['message'] ?? ''));
        self::assertArrayNotHasKey('alerta', $resposta);
        self::assertSame(1, $this->batidas('entrada'), 'a entrada de hoje no A');
    }

    #[TestDox('Chave ponto-alertas desligada no escritório: o retorno curto grava direto, sem alerta nem recusa, a folha marca o intrajornada não conforme e o cartão perde o aviso do intervalo')]
    public function testChaveDesligadaGravaSemAviso(): void
    {
        $this->pularPertoDaMeiaNoite();
        self::assertSame('30', $this->minimoDoAvisoNoCartao(), 'com a chave ligada o cartão avisa com o mínimo do escritório');
        $this->jornadaPessoal($this->pessoa, $this->escritorio, [[[1, 2, 3, 4, 5, 6, 7], '08:00', '12:00', '13:00', '17:00']]);
        $this->desligarOsAlertasNoEscritorio();
        $this->registrarBatida($this->pessoa, $this->escritorio, 'entrada', new \DateTimeImmutable('-40 minutes'));
        $this->registrarBatida($this->pessoa, $this->escritorio, 'repouso', new \DateTimeImmutable('-12 minutes'));

        $resposta = $this->bater('retorno');

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['success'], (string) ($resposta['message'] ?? ''));
        self::assertArrayNotHasKey('alerta', $resposta);
        self::assertSame(1, $this->batidas('retorno'));
        $this->saidaLogoDepois();
        self::assertFalse($this->dadosDaFolha(new \DateTimeImmutable())['intrajornadaConforme'], 'o XLSX continua marcando com a chave desligada');
        self::assertFalse($this->intervalosDaFolhaEmPdf(new \DateTimeImmutable())->intrajornadaConforme(), 'e a folha em PDF também');
        self::assertSame('0', $this->minimoDoAvisoNoCartao());
    }

    #[TestDox('Chave ponto-alertas desligada: a entrada antes da interjornada grava direto, sem alerta nem recusa, e a folha marca a interjornada não conforme')]
    public function testChaveDesligadaEntradaAntesDaInterjornadaGrava(): void
    {
        $this->jornada->setMinimoMinutosInterjornada(2400);
        $this->em()->flush();
        $this->jornadaPessoal($this->pessoa, $this->escritorio, [[[1, 2, 3, 4, 5, 6, 7], '08:00', '12:00', '13:00', '17:00']]);
        $this->desligarOsAlertasNoEscritorio();
        $ontem = new \DateTimeImmutable('yesterday');
        $this->registrarBatida($this->pessoa, $this->escritorio, 'entrada', $ontem->setTime(7, 0));
        $this->registrarBatida($this->pessoa, $this->escritorio, 'saida', $ontem->setTime(8, 0));

        $resposta = $this->bater('entrada');

        self::assertTrue($resposta['success'], (string) ($resposta['message'] ?? ''));
        self::assertArrayNotHasKey('alerta', $resposta);
        self::assertSame(2, $this->batidas('entrada'));
        if ((int) $ontem->format('n') === (int) date('n')) {   // a folha do mês não vê a saída do mês anterior
            self::assertFalse($this->dadosDaFolha(new \DateTimeImmutable())['interjornadaConforme'], 'o XLSX');
            self::assertFalse($this->intervalosDaFolhaEmPdf(new \DateTimeImmutable())->interjornadaConforme(), 'a folha em PDF');
        }
    }

    #[TestDox('Folha: 7 dias seguidos com registro no mês marcam o Descanso Semanal Remunerado não conforme no XLSX e no PDF; 6 dias, conforme')]
    public function testDescansoSemanalDaFolha(): void
    {
        $outubro = new \DateTimeImmutable('2026-10-05');
        for ($d = 0; $d < 6; ++$d) {
            $this->registrarBatida($this->pessoa, $this->escritorio, 'entrada', $outubro->modify(sprintf('+%d days', $d))->setTime(8, 0));
            $this->registrarBatida($this->pessoa, $this->escritorio, 'saida', $outubro->modify(sprintf('+%d days', $d))->setTime(17, 0));
        }
        self::assertTrue($this->dadosDaFolha($outubro)['descansoSemanalConforme'], '6 dias seguidos: conforme no XLSX');
        $seis = $this->intervalosDaFolhaEmPdf($outubro);
        self::assertSame([6, true], [$seis->maiorSequencia, $seis->descansoSemanalConforme()], '6 dias seguidos: conforme no PDF');
        self::assertStringNotContainsString('dias seguidos', $seis->textoDaContagem());

        $this->registrarBatida(
            $this->em()->getReference(User::class, (int) $this->pessoa->getId()),
            $this->em()->getReference(Tenant::class, (int) $this->escritorio->getId()),
            'entrada',
            $outubro->modify('+6 days')->setTime(8, 0),
        );   // o 7º dia seguido (a leitura da folha limpou o EntityManager)
        $folha = $this->dadosDaFolha($outubro);
        $sete = $this->intervalosDaFolhaEmPdf($outubro);

        self::assertFalse($folha['descansoSemanalConforme'], 'o XLSX');
        self::assertSame([7, false], [$sete->maiorSequencia, $sete->descansoSemanalConforme()], 'a folha em PDF: "Não conforme"');
        self::assertStringEndsWith(' · 7 dias seguidos', $sete->textoDaContagem());
    }

    #[TestDox('Chave ponto-alertas desligada: o 7º dia seguido não é olhado, a entrada grava')]
    public function testChaveDesligadaNaoOlhaOSetimoDia(): void
    {
        $this->desligarOsAlertasNoEscritorio();
        $this->diasComRegistro(6);

        self::assertTrue($this->bater('entrada')['success']);
    }

    #[TestDox('A janela "Antes de registrar" na moldura do desenho: topo com ícone, título e "x"; o alerta e a nota; a linha de erro; Aguardar e Registrar assim mesmo, sem Bootstrap')]
    public function testJanelaNaTela(): void
    {
        $this->logarComTenant($this->client, $this->pessoa, $this->escritorio);
        $tela = $this->client->request('GET', '/ponto/');
        self::assertResponseIsSuccessful();

        $janela = $tela->filter('.pe-page > div.pe-janela-fundo#ponto-janela-alerta[hidden] > div.pe-janela[role="dialog"][aria-modal="true"][aria-label="Antes de registrar"][aria-describedby="ponto-alerta-texto"]');
        self::assertCount(1, $janela);
        self::assertCount(1, $janela->filter('div.pe-janela > div.pe-janela-topo:first-child + div.pe-janela-alerta + div.pe-janela-erro[data-janela-erro][hidden] + div.pe-janela-rodape:last-child'));
        self::assertCount(1, $janela->filter('div.pe-janela-topo > i.bi.bi-exclamation-triangle[aria-hidden="true"]:first-child + b.pe-janela-titulo + button.pe-janela-fechar[type="button"][aria-label="Fechar"][data-janela-fechar]:last-child'));
        self::assertSame('Antes de registrar', trim($janela->filter('b.pe-janela-titulo')->text()));
        self::assertCount(1, $janela->filter('div.pe-janela-alerta > div#ponto-alerta-contador.pe-janela-contador[data-alerta-contador][hidden]:first-child + div#ponto-alerta-texto[data-alerta-texto] + div.pe-janela-alerta-nota:last-child'));
        self::assertCount(1, $janela->filter('#ponto-alerta-contador > div.pe-janela-contador-valor[role="timer"][data-alerta-contador-valor]:first-child + div.pe-janela-contador-rotulo[data-alerta-contador-rotulo]:last-child'));
        $catalogo = json_decode((string) $tela->filter('script[type="application/json"][data-bj-t]')->reduce(
            static fn ($s) => str_contains($s->text(), 'ponto_intervalo.js.'),
        )->text(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('Faltam para completar o intervalo mínimo de {minimo}. Se registrar agora, a folha marcará o intervalo intrajornada como não conforme.', $catalogo['ponto_intervalo.js.janela_faltam']);
        self::assertSame('Intervalo mínimo de {minimo} cumprido. Pode registrar o retorno.', $catalogo['ponto_intervalo.js.janela_cumprido']);
        self::assertSame('Volte às {hora}', $catalogo['ponto_intervalo.js.volte_as']);
        self::assertSame('Já pode voltar', $catalogo['ponto_intervalo.js.ja_pode_voltar']);
        self::assertSame('Em repouso há {decorrido}', $catalogo['ponto_intervalo.js.em_repouso_ha']);
        self::assertArrayNotHasKey('ponto_intervalo.js.aviso_faltam', $catalogo, 'o texto longo do intervalo voltou');
        self::assertSame('', trim($janela->filter('#ponto-alerta-texto')->text()), 'o alerta entra pelo script (textContent)');
        self::assertSame(AlertasAntesDaBatida::NOTA, trim($janela->filter('.pe-janela-alerta-nota')->text()));
        $rodape = $janela->filter('div.pe-janela-rodape');
        self::assertCount(1, $rodape->filter('div > button.pe-janela-cancelar[type="button"][data-janela-fechar]:first-child + button.pe-janela-acao[type="button"][data-alerta-registrar]:last-child'));
        self::assertSame('Aguardar', trim($rodape->filter('.pe-janela-cancelar')->text()));
        self::assertSame('Registrar assim mesmo', trim($rodape->filter('.pe-janela-acao')->text()));
        self::assertCount(0, $janela->filter('.modal, .modal-dialog, .btn, .alert, [data-bs-dismiss], [data-bs-toggle]'), 'componentes do desenho, nada do Bootstrap');
    }

    // ----------------------------------------------------------------- apoio

    /** A chave `ponto-alertas` desligada na camada Escritório (o Global continua ligado). */
    private function desligarOsAlertasNoEscritorio(): void
    {
        $configuracao = new ConfiguracaoDoPonto($this->escritorio);
        $configuracao->definir(FuncoesDoPonto::ALERTAS, false, $this->pessoa, new \DateTimeImmutable());
        $this->em()->persist($configuracao);
        $this->em()->flush();
    }

    /**
     * A saída logo depois do retorno: a folha só mede o intervalo do dia com horas apuradas, e o dia de hoje só apura com
     * a saída. Por referência: as requisições limparam o EntityManager.
     */
    private function saidaLogoDepois(): void
    {
        $this->registrarBatida(
            $this->em()->getReference(User::class, (int) $this->pessoa->getId()),
            $this->em()->getReference(Tenant::class, (int) $this->escritorio->getId()),
            'saida',
            new \DateTimeImmutable('+1 second'),
        );
    }

    /** As batidas de minutos atrás cairiam em ontem perto da meia-noite. */
    private function pularPertoDaMeiaNoite(): void
    {
        if ((int) (new \DateTimeImmutable())->format('Hi') < 100) {
            self::markTestSkipped('Antes da 01:00 as batidas de minutos atrás cairiam em ontem.');
        }
    }

    /** Uma entrada e uma saída, das 08:00 às 09:00, em cada um dos `$dias` dias antes de hoje. */
    private function diasComRegistro(int $dias): void
    {
        for ($d = 1; $d <= $dias; ++$d) {
            $dia = new \DateTimeImmutable(sprintf('-%d days', $d));
            $this->registrarBatida($this->pessoa, $this->escritorio, 'entrada', $dia->setTime(8, 0));
            $this->registrarBatida($this->pessoa, $this->escritorio, 'saida', $dia->setTime(9, 0));
        }
    }

    /** @return array<string, mixed> */
    private function bater(string $tipo, bool $confirmar = false, string $idEnvio = self::ID_DO_ENVIO): array
    {
        $this->logarComTenant($this->client, $this->pessoa, $this->escritorio);
        $corpo = ['tipo' => $tipo, 'idEnvio' => $idEnvio];
        if ($confirmar) {
            $corpo[AlertasAntesDaBatida::CAMPO_DA_CONFIRMACAO] = true;
        }

        return $this->chamarJson($this->client, 'POST', '/ponto/batida', $corpo);
    }

    private function batidas(string $tipo): int
    {
        return (int) $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM registro_ponto WHERE user_id = ? AND tenant_id = ? AND tipo = ?',
            [$this->pessoa->getId(), $this->escritorio->getId(), $tipo],
        );
    }

    private function minimoDoAvisoNoCartao(): string
    {
        $this->logarComTenant($this->client, $this->pessoa, $this->escritorio);
        $tela = $this->client->request('GET', '/ponto/');
        self::assertResponseIsSuccessful();

        return (string) $tela->filter('#ponto-aviso-dia')->attr('data-intervalo-minimo-minutos');
    }

    /**
     * Os dados da folha exportada que o XLSX recebe: as linhas do `FolhaPontoBuilder` do mês e o mesmo
     * `DadosDaFolhaExportada::montar` da rota `ponto_exportar_xlsx`.
     *
     * @return array<string, mixed>
     */
    private function dadosDaFolha(\DateTimeImmutable $dia): array
    {
        $container = static::getContainer();
        $this->em()->clear();
        $pessoa = $this->em()->find(User::class, $this->pessoa->getId());
        $escritorio = $this->em()->find(Tenant::class, $this->escritorio->getId());
        self::assertNotNull($pessoa);
        self::assertNotNull($escritorio);
        $ano = (int) $dia->format('Y');
        $mes = (int) $dia->format('n');
        $jornada = $this->em()->getRepository(JornadaColaborador::class)->findOneBy(['user' => $pessoa, 'tenant' => $escritorio]);
        $builder = $container->get(FolhaPontoBuilder::class);
        $feriados = $container->get(FeriadoRepository::class)->findByTenant($escritorio);
        $jornadaTenant = $escritorio->getJornadaTenant();
        $inicioContagem = $container->get(InicioContagemResolver::class)->resolver($pessoa, $escritorio);
        $inicio = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $ano, $mes));
        $rows = $builder->buildRows(
            $inicio,
            $inicio->modify('last day of this month')->setTime(23, 59, 59),
            $container->get(RegistroPontoRepository::class)->findByUserAndCompetencia($pessoa, $escritorio, $ano, $mes),
            true,
            false,
            $jornada,
            $feriados,
            $container->get(JustificativaPontoRepository::class)->findByUserAndCompetenciaIndexed($pessoa, $escritorio, $ano, $mes),
            $jornadaTenant,
            $inicioContagem,
        );
        /** @var array<string, mixed> $dados */
        $dados = $container->get(DadosDaFolhaExportada::class)
            ->montar($pessoa, $escritorio, $ano, $mes, $rows, $feriados, $jornada, $jornadaTenant, $inicioContagem);

        return $dados;
    }

    /**
     * O quadro "CONTROLE DE INTERVALOS" da folha em PDF (E16): o conteúdo que a rota `ponto_exportar_pdf` manda desenhar,
     * pelo mesmo {@see ConteudoDaFolhaDoMes}, com o EntityManager limpo como numa requisição.
     */
    private function intervalosDaFolhaEmPdf(\DateTimeImmutable $dia): IntervalosDaFolha
    {
        $this->em()->clear();
        $pessoa = $this->em()->find(User::class, $this->pessoa->getId());
        $escritorio = $this->em()->find(Tenant::class, $this->escritorio->getId());
        self::assertNotNull($pessoa);
        self::assertNotNull($escritorio);

        return static::getContainer()->get(ConteudoDaFolhaDoMes::class)
            ->montar($escritorio, $pessoa, (int) $dia->format('Y'), (int) $dia->format('n'), new \DateTimeImmutable())
            ->intervalos;
    }
}
