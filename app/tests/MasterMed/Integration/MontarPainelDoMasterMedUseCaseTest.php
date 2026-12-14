<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\MasterMed\DTO\Painel\AlertaDoPainel;
use App\MasterMed\DTO\Painel\PainelDoMasterMedOutput;
use App\MasterMed\DTO\Painel\UsuarioDoPainel;
use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\Entity\MedConsumoDoMes;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedInscricao;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Entity\MedUsuario;
use App\MasterMed\Enum\ModalidadeDoAtendimento;
use App\MasterMed\Enum\PapelDoUsuario;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoSite;
use App\MasterMed\Enum\SituacaoDoUsuario;
use App\MasterMed\Enum\TipoDaInscricao;
use App\MasterMed\UseCase\MontarPainelDoMasterMedUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * P5a do Master Med: o painel das quatro abas do grupo 1 lido do espelho (banco real, DAMA). Cada indicador e cada
 * alerta tem um caso que liga e um que desliga; conta excluída e usuário removido ficam fora de tudo.
 */
#[CoversClass(MontarPainelDoMasterMedUseCase::class)]
final class MontarPainelDoMasterMedUseCaseTest extends KernelTestCase
{
    private const GB = 1073741824;

    private EntityManagerInterface $em;
    private MontarPainelDoMasterMedUseCase $useCase;
    private \DateTimeImmutable $agora;
    private int $proximoId = 100;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->useCase = self::getContainer()->get(MontarPainelDoMasterMedUseCase::class);
        $this->agora = new \DateTimeImmutable('2026-12-15 10:00:00');
    }

    /** @param list<string> $motivos */
    private function conta(
        string $nome = 'Dra. Ana Lima',
        SituacaoDaConta $situacao = SituacaoDaConta::Ativa,
        SituacaoDoSite $site = SituacaoDoSite::ForaDoAr,
        ?int $questionario = 100,
        ?string $especialidade = 'Cardiologia',
        array $motivos = [],
        string $criadaEm = '2026-10-10',
        ?int $limite = null,
        ?string $endereco = null,
        ?int $limiteDeUsuarios = null,
    ): MedConta {
        $id = ++$this->proximoId;
        $conta = MedConta::doRetrato(new RetratoDaConta(
            $id,
            $nome,
            $especialidade,
            'Brasília',
            'DF',
            ModalidadeDoAtendimento::AsDuas,
            SituacaoDaAgenda::Aberta,
            $endereco ?? 'conta' . $id . '.bluejus.com.br',
            $site,
            $motivos,
            $situacao,
            $questionario,
            new \DateTimeImmutable($criadaEm),
            null,
        ), $this->agora, $this->agora);
        $conta->definirLimites($limite, $limiteDeUsuarios, $this->agora);
        $this->em->persist($conta);

        return $conta;
    }

    private function usuario(MedConta $conta, string $nome, PapelDoUsuario $papel = PapelDoUsuario::Titular, SituacaoDoUsuario $situacao = SituacaoDoUsuario::Ativo): void
    {
        $this->em->persist(new MedUsuario($conta, ++$this->proximoId, $nome, $papel, $situacao, $this->agora, $this->agora, $this->agora));
    }

    private function inscricao(MedConta $conta, string $uf, string $numero, TipoDaInscricao $tipo = TipoDaInscricao::Principal, ?string $rqe = null, ?\DateTimeImmutable $conferidaEm = null): void
    {
        $this->em->persist(new MedInscricao($conta, $uf, $numero, $tipo, $this->agora, $this->agora, $this->agora, rqe: $rqe, especialidade: $rqe === null ? null : 'Cardiologia', conferidaEm: $conferidaEm));
    }

    private function consumo(MedConta $conta, string $mes, int $atendimentos, int $documentos, int $armazenamento = 0): void
    {
        $this->em->persist(new MedConsumoDoMes($conta, $mes, $this->agora, $this->agora, $this->agora, $atendimentos, $documentos, $armazenamento));
    }

    private function painel(): PainelDoMasterMedOutput
    {
        $this->em->flush();
        $this->em->clear();

        return $this->useCase->executar($this->agora);
    }

    #[TestDox('sem conta nenhuma: tudo em zero, sem gráfico, sem alerta, sem linha')]
    public function testSemContas(): void
    {
        $painel = $this->painel();

        self::assertSame(0, $painel->indicadores->medicos);
        self::assertSame(0, $painel->indicadores->atendimentos);
        self::assertSame(0.0, $painel->indicadores->armazenamentoEmGb);
        self::assertSame(0, $painel->indicadores->receitaEmCentavos);
        self::assertNull($painel->grafico);
        self::assertSame([], $painel->alertas);
        self::assertSame([], $painel->contas);
        self::assertSame([], $painel->usuarios);
        self::assertSame([], $painel->revisaoDeCrm);
        self::assertSame(0, $painel->pendentesDaRevisao);
        self::assertFalse($painel->crmRepetido);
    }

    #[TestDox('I1: conta excluída (quarentena e eliminada) fica fora de tudo; ativa, em teste e suspensa contam')]
    public function testUniversoEMedicos(): void
    {
        $this->conta('A', SituacaoDaConta::Ativa);
        $this->conta('B', SituacaoDaConta::Ativa);
        $this->conta('C', SituacaoDaConta::EmTeste);
        $this->conta('D', SituacaoDaConta::Suspensa);
        $excluida = $this->conta('E', SituacaoDaConta::ExcluidaEmQuarentena, SituacaoDoSite::Publicado, 10);
        $eliminada = $this->conta('F', SituacaoDaConta::Eliminada, SituacaoDoSite::Retido, 10);
        foreach ([$excluida, $eliminada] as $morta) {
            $this->usuario($morta, 'Fantasma ' . $morta->getIdNoMed());
            $this->usuario($morta, 'Secretária fantasma ' . $morta->getIdNoMed(), PapelDoUsuario::Secretaria);
            $this->inscricao($morta, 'SP', '777');
            $this->consumo($morta, '2026-12', 500, 500, 9 * self::GB);
        }

        $painel = $this->painel();

        self::assertSame(4, $painel->indicadores->medicos);
        self::assertSame([2, 1, 1], [$painel->indicadores->ativas, $painel->indicadores->emTeste, $painel->indicadores->suspensas]);
        self::assertCount(4, $painel->contas);
        self::assertSame(0, $painel->indicadores->sitesPublicados);
        self::assertSame(0, $painel->indicadores->atendimentos);
        self::assertSame(0, $painel->indicadores->crmsUnicos);
        self::assertSame(0, $painel->indicadores->secretarias);
        self::assertSame(0.0, $painel->indicadores->armazenamentoEmGb);
        self::assertSame([], $painel->usuarios);
        self::assertSame([], $painel->alertas, 'questionário 10% e site retido de conta excluída não alertam');
    }

    #[TestDox('I2: só a conta com site publicado conta')]
    public function testSitesPublicados(): void
    {
        $this->conta('A', site: SituacaoDoSite::Publicado);
        $this->conta('B', site: SituacaoDoSite::Retido);
        $this->conta('C', site: SituacaoDoSite::ForaDoAr);

        self::assertSame(1, $this->painel()->indicadores->sitesPublicados);
    }

    #[TestDox('I3: secretária ativa conta; inativa, removida e titular não')]
    public function testSecretarias(): void
    {
        $conta = $this->conta();
        $this->usuario($conta, 'Titular');
        $this->usuario($conta, 'Secretária ativa', PapelDoUsuario::Secretaria);
        $this->usuario($conta, 'Secretária inativa', PapelDoUsuario::Secretaria, SituacaoDoUsuario::Inativo);
        $this->usuario($conta, 'Secretária removida', PapelDoUsuario::Secretaria, SituacaoDoUsuario::Removido);

        $painel = $this->painel();

        self::assertSame(1, $painel->indicadores->secretarias);
        self::assertSame(['Titular', 'Secretária ativa', 'Secretária inativa'], array_map(static fn (UsuarioDoPainel $u): string => $u->nome, $painel->usuarios), 'removido fora da lista; titular primeiro');
    }

    #[TestDox('I4: CRMs únicos são pares distintos de UF e número; conta com secundária entra na linha de baixo')]
    public function testCrmsUnicos(): void
    {
        $a = $this->conta('A');
        $b = $this->conta('B');
        $this->inscricao($a, 'DF', '1000');
        $this->inscricao($a, 'GO', '2000', TipoDaInscricao::Secundaria);
        $this->inscricao($b, 'DF', '3000');
        $this->inscricao($b, 'df', '3000', TipoDaInscricao::Secundaria);

        $indicadores = $this->painel()->indicadores;

        self::assertSame(3, $indicadores->crmsUnicos);
        self::assertSame(2, $indicadores->contasComSecundaria);
    }

    #[TestDox('I4 desligado: sem nenhuma inscrição os CRMs e as secundárias ficam em zero')]
    public function testSemInscricoes(): void
    {
        $this->conta();

        $indicadores = $this->painel()->indicadores;

        self::assertSame(0, $indicadores->crmsUnicos);
        self::assertSame(0, $indicadores->contasComSecundaria);
    }

    #[TestDox('I5 e I6: soma de todos os meses guardados da conta e das contas')]
    public function testAtendimentosEDocumentos(): void
    {
        $a = $this->conta('A');
        $b = $this->conta('B');
        $this->consumo($a, '2026-11', 10, 4);
        $this->consumo($a, '2026-12', 5, 1);
        $this->consumo($b, '2026-12', 7, 2);

        $painel = $this->painel();

        self::assertSame(22, $painel->indicadores->atendimentos);
        self::assertSame(7, $painel->indicadores->documentos);
        self::assertSame([15, 5], [$painel->contas[0]->atendimentos, $painel->contas[0]->documentos]);
        self::assertSame([7, 2], [$painel->contas[1]->atendimentos, $painel->contas[1]->documentos]);
    }

    #[TestDox('I7: armazenamento é o do mês mais recente de cada conta; "de X GB" soma os limites quando todas têm limite')]
    public function testArmazenamentoComLimite(): void
    {
        $a = $this->conta('A', limite: 2 * self::GB);
        $b = $this->conta('B', limite: 3 * self::GB);
        $this->consumo($a, '2026-11', 1, 1, 9 * self::GB);
        $this->consumo($a, '2026-12', 1, 1, 1 * self::GB);
        $this->consumo($b, '2026-12', 1, 1, (int) (self::GB / 2));

        $indicadores = $this->painel()->indicadores;

        self::assertEqualsWithDelta(1.5, $indicadores->armazenamentoEmGb, 0.0001);
        self::assertEqualsWithDelta(5.0, (float) $indicadores->limiteEmGb, 0.0001);
    }

    #[TestDox('I7 desligado: basta uma conta sem limite (ou com limite zero) para a linha ficar "sem limite definido"')]
    public function testArmazenamentoSemLimite(): void
    {
        $this->conta('A', limite: 2 * self::GB);
        $this->conta('B', limite: null);
        self::assertNull($this->painel()->indicadores->limiteEmGb);

        $this->em->createQuery('UPDATE ' . MedConta::class . ' c SET c.limiteDeArmazenamento = 0 WHERE c.limiteDeArmazenamento IS NULL')->execute();
        self::assertNull($this->useCase->executar($this->agora)->indicadores->limiteEmGb, 'limite zero não conta como limite');
    }

    #[TestDox('I8: receita mensal fica em zero até o patrocínio existir')]
    public function testReceita(): void
    {
        $this->conta();

        self::assertSame(0, $this->painel()->indicadores->receitaEmCentavos);
    }

    #[TestDox('A1 liga: questionário abaixo de 100% em conta não suspensa; desliga: 100%, sem questionário e suspensa')]
    public function testAlertaDoQuestionario(): void
    {
        $this->conta('Liga', SituacaoDaConta::EmTeste, questionario: 40);
        $this->conta('Cem', questionario: 100);
        $this->conta('Sem questionario', questionario: null);
        $this->conta('Suspensa', SituacaoDaConta::Suspensa, questionario: 20);

        $alertas = $this->painel()->alertas;

        self::assertCount(1, $alertas);
        self::assertSame(AlertaDoPainel::TIPO_QUESTIONARIO, $alertas[0]->tipo);
        self::assertSame('Liga', $alertas[0]->nomeDoMedico);
        self::assertSame(40, $alertas[0]->questionario);
        self::assertSame('bi-clipboard-check', $alertas[0]->icone);
        self::assertSame('contas', $alertas[0]->destino);
    }

    #[TestDox('A2 liga: principal sem RQE e com especialidade; desliga: com RQE, sem especialidade, só secundária e sem inscrição')]
    public function testAlertaSemRqe(): void
    {
        $liga = $this->conta('Liga');
        $this->inscricao($liga, 'DF', '1');
        $comRqe = $this->conta('Com RQE');
        $this->inscricao($comRqe, 'DF', '2', rqe: '55');
        $semEspecialidade = $this->conta('Sem especialidade', especialidade: null);
        $this->inscricao($semEspecialidade, 'DF', '3');
        $soSecundaria = $this->conta('So secundaria');
        $this->inscricao($soSecundaria, 'DF', '4', TipoDaInscricao::Secundaria);
        $this->conta('Sem inscricao');

        $alertas = $this->painel()->alertas;

        self::assertCount(1, $alertas);
        self::assertSame(AlertaDoPainel::TIPO_SEM_RQE, $alertas[0]->tipo);
        self::assertSame('Liga', $alertas[0]->nomeDoMedico);
        self::assertSame('bi-patch-exclamation', $alertas[0]->icone);
        self::assertSame('rcrm', $alertas[0]->destino);
    }

    #[TestDox('A3 liga: site retido em conta não suspensa, com os motivos traduzidos; desliga: suspensa e site publicado')]
    public function testAlertaDoSiteRetido(): void
    {
        $this->conta('Liga', site: SituacaoDoSite::Retido, questionario: 100, motivos: ['questionario_incompleto', 'rqe_nao_conferido', 'master', 'conta_suspensa', 'codigo_que_nao_existe', 'questionario_incompleto']);
        $this->conta('Suspensa', SituacaoDaConta::Suspensa, SituacaoDoSite::Retido, motivos: ['master']);
        $this->conta('Publicada', site: SituacaoDoSite::Publicado);

        $alertas = $this->painel()->alertas;

        self::assertCount(1, $alertas);
        self::assertSame(AlertaDoPainel::TIPO_SITE_RETIDO, $alertas[0]->tipo);
        self::assertSame('bi-globe2', $alertas[0]->icone);
        self::assertSame('contas', $alertas[0]->destino);
        self::assertSame(['questionário em 100%', 'RQE não conferido', 'retido pelo Master', 'conta suspensa', 'outro motivo'], $alertas[0]->motivos, 'sem código cru e sem repetição');
    }

    #[TestDox('motivo questionario_incompleto sem N vira "questionário incompleto"')]
    public function testMotivoSemQuestionario(): void
    {
        $this->conta('Liga', site: SituacaoDoSite::Retido, questionario: null, motivos: ['questionario_incompleto']);

        self::assertSame(['questionário incompleto'], $this->painel()->alertas[0]->motivos);
    }

    #[TestDox('os alertas vêm em bloco: todos os A1, depois os A2, depois os A3')]
    public function testOrdemDosAlertas(): void
    {
        $a = $this->conta('Aaa', site: SituacaoDoSite::Retido, questionario: 10, motivos: ['master']);
        $this->inscricao($a, 'DF', '1');
        $b = $this->conta('Bbb', questionario: 20);
        $this->inscricao($b, 'DF', '2');

        $alertas = $this->painel()->alertas;

        self::assertSame(
            [['a1', 'Aaa'], ['a1', 'Bbb'], ['a2', 'Aaa'], ['a2', 'Bbb'], ['a3', 'Aaa']],
            array_map(static fn (AlertaDoPainel $a): array => [$a->tipo, $a->nomeDoMedico], $alertas),
        );
    }

    #[TestDox('conta sem nome devolve nome nulo (a tela mostra "Médico sem nome") e iniciais vazias')]
    public function testContaSemNome(): void
    {
        $conta = new MedConta(900, new \DateTimeImmutable('2026-12-01'), $this->agora, $this->agora, $this->agora, nomeDoMedico: null, situacao: SituacaoDaConta::EmTeste);
        $this->em->persist($conta);

        $painel = $this->painel();

        self::assertNull($painel->contas[0]->nome);
        self::assertSame('', $painel->contas[0]->iniciais);
    }

    #[TestDox('contas: retida não suspensa liga o filtro e mostra os motivos; suspensa retida não; busca em minúsculas')]
    public function testLinhaDaConta(): void
    {
        $retida = $this->conta('Dr. João Lima', SituacaoDaConta::Ativa, SituacaoDoSite::Retido, 50, motivos: ['rqe_nao_conferido'], endereco: 'joao.bluejus.com.br');
        $this->inscricao($retida, 'DF', '123', rqe: '9');
        $this->conta('Suspensa', SituacaoDaConta::Suspensa, SituacaoDoSite::Retido, motivos: ['master']);

        $painel = $this->painel();
        $linha = $painel->contas[0];

        self::assertSame('Dr. João Lima', $linha->nome);
        self::assertSame('DJ', $linha->iniciais);
        self::assertSame('CRM/DF 123', $linha->crm);
        self::assertSame('9', $linha->rqe);
        self::assertTrue($linha->siteRetido);
        self::assertSame(['RQE não conferido'], $linha->motivosDoSite);
        self::assertSame('as_duas', $linha->modalidade);
        self::assertStringContainsString('dr. joão lima', $linha->busca);
        self::assertStringContainsString('cardiologia', $linha->busca);
        self::assertStringContainsString('brasília', $linha->busca);
        self::assertStringContainsString('joao.bluejus.com.br', $linha->busca);
        self::assertStringContainsString('crm/df 123', $linha->busca);
        self::assertCount(1, $painel->contasRetidas());
        self::assertFalse($painel->contas[1]->siteRetido);
        self::assertSame([], $painel->contas[1]->motivosDoSite);
    }

    #[TestDox('usuários: titular com RQE, sem RQE, sem inscrição e secretária, com a situação derivada da inscrição')]
    public function testEstadosDosUsuarios(): void
    {
        $comRqe = $this->conta('Com RQE');
        $this->usuario($comRqe, 'Titular com RQE');
        $this->usuario($comRqe, 'Secretaria da Com RQE', PapelDoUsuario::Secretaria);
        $this->inscricao($comRqe, 'DF', '1', rqe: '77');
        $this->inscricao($comRqe, 'GO', '2', TipoDaInscricao::Secundaria);
        $semRqe = $this->conta('Sem RQE');
        $this->usuario($semRqe, 'Titular sem RQE');
        $this->inscricao($semRqe, 'DF', '3');
        $semInscricao = $this->conta('Sem inscricao');
        $this->usuario($semInscricao, 'Titular sem inscricao');

        $porNome = [];
        foreach ($this->painel()->usuarios as $u) {
            $porNome[$u->nome] = $u;
        }

        self::assertSame(UsuarioDoPainel::ESTADO_PODE_ANUNCIAR, $porNome['Titular com RQE']->estado);
        self::assertTrue($porNome['Titular com RQE']->comInscricao);
        self::assertSame('CRM/DF 1', $porNome['Titular com RQE']->crmPrincipal);
        self::assertSame('CRM/GO 2', $porNome['Titular com RQE']->crmSecundaria);
        self::assertSame('77', $porNome['Titular com RQE']->rqe);
        self::assertSame(UsuarioDoPainel::ESTADO_APOIO, $porNome['Secretaria da Com RQE']->estado);
        self::assertFalse($porNome['Secretaria da Com RQE']->titular);
        self::assertSame('Com RQE', $porNome['Secretaria da Com RQE']->nomeDoMedico);
        self::assertNull($porNome['Secretaria da Com RQE']->crmPrincipal);
        self::assertSame(UsuarioDoPainel::ESTADO_SEM_RQE, $porNome['Titular sem RQE']->estado);
        self::assertSame(UsuarioDoPainel::ESTADO_A_CONFERIR, $porNome['Titular sem inscricao']->estado);
        self::assertFalse($porNome['Titular sem inscricao']->comInscricao);
    }

    #[TestDox('CRM repetido: mesma UF e número em duas contas liga o alerta; duas inscrições da mesma conta ou números diferentes não')]
    public function testCrmRepetido(): void
    {
        $a = $this->conta('A');
        $b = $this->conta('B');
        $this->inscricao($a, 'DF', '10');
        $this->inscricao($a, 'DF', '10', TipoDaInscricao::Secundaria);
        $this->inscricao($b, 'DF', '11');
        self::assertFalse($this->painel()->crmRepetido);

        $c = $this->conta('C');
        $this->inscricao($c, 'DF', '10');
        self::assertTrue($this->painel()->crmRepetido);
    }

    #[TestDox('CRM repetido com a outra conta excluída não liga')]
    public function testCrmRepetidoComContaExcluida(): void
    {
        $this->inscricao($this->conta('A'), 'DF', '10');
        $this->inscricao($this->conta('B', SituacaoDaConta::Eliminada), 'DF', '10');

        self::assertFalse($this->painel()->crmRepetido);
    }

    #[TestDox('Revisão de CRM: só conta com inscrição; pendente = não conferida e (sem RQE, ou secundária, ou em teste)')]
    public function testRevisaoDeCrm(): void
    {
        $pendenteSemRqe = $this->conta('Pendente sem RQE');
        $this->inscricao($pendenteSemRqe, 'DF', '1');
        $pendenteSecundaria = $this->conta('Pendente secundaria');
        $this->inscricao($pendenteSecundaria, 'DF', '2', rqe: '5');
        $this->inscricao($pendenteSecundaria, 'GO', '3', TipoDaInscricao::Secundaria);
        $pendenteTeste = $this->conta('Pendente teste', SituacaoDaConta::EmTeste);
        $this->inscricao($pendenteTeste, 'DF', '4', rqe: '6');
        $emOrdem = $this->conta('Em ordem');
        $this->inscricao($emOrdem, 'DF', '5', rqe: '7');
        $conferida = $this->conta('Conferida');
        $this->inscricao($conferida, 'DF', '6', conferidaEm: $this->agora);
        $suspensa = $this->conta('Suspensa', SituacaoDaConta::Suspensa);
        $this->inscricao($suspensa, 'DF', '7', rqe: '8');
        $this->conta('Sem inscricao', SituacaoDaConta::EmTeste);

        $painel = $this->painel();

        self::assertCount(6, $painel->revisaoDeCrm);
        self::assertSame(3, $painel->pendentesDaRevisao);
        $porNome = [];
        foreach ($painel->revisaoDeCrm as $linha) {
            $porNome[$linha->nome] = $linha;
        }
        self::assertTrue($porNome['Pendente sem RQE']->pendente);
        self::assertTrue($porNome['Pendente secundaria']->pendente);
        self::assertSame('CRM/GO 3', $porNome['Pendente secundaria']->crmSecundaria);
        self::assertTrue($porNome['Pendente teste']->pendente);
        self::assertFalse($porNome['Em ordem']->pendente);
        self::assertFalse($porNome['Conferida']->pendente);
        self::assertTrue($porNome['Conferida']->conferida);
        self::assertTrue($porNome['Suspensa']->contaSuspensa);
        self::assertFalse($porNome['Suspensa']->pendente);
    }

    #[TestDox('gráfico: meses da conta mais antiga até o corrente, contas acumuladas e atendimentos do mês')]
    public function testSerieDoGrafico(): void
    {
        $a = $this->conta('A', criadaEm: '2026-09-20');
        $this->conta('B', criadaEm: '2026-11-02');
        $this->conta('Excluida', SituacaoDaConta::Eliminada, criadaEm: '2026-01-01');
        $this->consumo($a, '2026-10', 6, 0);
        $this->consumo($a, '2026-12', 4, 0);

        $grafico = $this->painel()->grafico;

        self::assertNotNull($grafico);
        self::assertSame([[9, '26'], [10, '26'], [11, '26'], [12, '26']], array_map(static fn (array $m): array => [$m['mes'], $m['ano']], $grafico->meses));
        self::assertSame([1, 1, 2, 2], $this->serie($grafico->pontosDeContas, 6));
        self::assertSame([0, 6, 0, 4], $this->serie($grafico->pontosDeAtendimentos, 6));
        self::assertSame(1200, $grafico->largura);
        self::assertSame([0, 3, 6], array_map(static fn (array $g): int => $g['rotulo'], $grafico->guias));
    }

    /**
     * Volta do y de cada ponto ao valor (o inverso do `py` do desenho: y = 190 - 24 - v / máximo * 136).
     *
     * @param list<array{float, float}> $pontos
     *
     * @return list<int>
     */
    private function serie(array $pontos, int $maximo): array
    {
        return array_map(static fn (array $p): int => (int) round((190 - 24 - $p[1]) / (190 - 54) * $maximo), $pontos);
    }

    #[TestDox('gráfico com mais de 12 meses de história mostra só os últimos 12')]
    public function testGraficoLimitadoAosUltimosDozeMeses(): void
    {
        $this->conta('Antiga', criadaEm: '2025-01-10');

        $grafico = $this->painel()->grafico;

        self::assertNotNull($grafico);
        self::assertCount(12, $grafico->meses);
        self::assertSame([1, '26'], [$grafico->meses[0]['mes'], $grafico->meses[0]['ano']]);
        self::assertSame([12, '26'], [$grafico->meses[11]['mes'], $grafico->meses[11]['ano']]);
    }

    #[TestDox('P5b: pedido da linha vem da última ordem de suspender, reativar ou excluir de cada conta viva; a anterior e a de conta morta não contam')]
    public function testPedidoDaConta(): void
    {
        $ana = $this->conta('Ana');
        $morta = $this->conta('Morta', SituacaoDaConta::ExcluidaEmQuarentena);
        $recente = $this->agora->modify('+1 day');
        $antiga = new MedOrdem('00000000-0000-4000-8000-000000000001', 'conta.excluir', 'Master', $this->agora, $recente, $ana);
        $antiga->expirar();
        $atual = new MedOrdem('00000000-0000-4000-8000-000000000002', 'conta.suspender', 'Master', $this->agora->modify('+1 minute'), $recente, $ana);
        $deAviso = new MedOrdem('00000000-0000-4000-8000-000000000003', 'aviso.publicar', 'Master', $this->agora->modify('+2 minutes'), $recente);
        $daMorta = new MedOrdem('00000000-0000-4000-8000-000000000004', 'conta.suspender', 'Master', $this->agora, $recente, $morta);
        foreach ([$antiga, $atual, $deAviso, $daMorta] as $ordem) {
            $this->em->persist($ordem);
        }

        $painel = $this->painel();

        self::assertCount(1, $painel->contas);
        self::assertSame('aguardando', $painel->contas[0]->pedido->estado, 'a última (suspender, aberta) vale; a excluir expirada e o aviso não');
        self::assertNull($painel->contas[0]->pedido->motivo);
        self::assertFalse($painel->medConectado, 'a suíte não tem Med configurado');
        self::assertSame(EstadoDaOrdem::Pendente, $atual->getEstado());
    }

    #[TestDox('Planos (P7a): uso, limite e percentual por conta; limite nulo ou zero vira "sem limite"; acima do limite a barra para em 100')]
    public function testPlanosDeArmazenamento(): void
    {
        $dentro = $this->conta('Dentro', limite: 2 * self::GB);
        $this->consumo($dentro, '2026-11', 1, 1, self::GB / 2);
        $this->consumo($dentro, '2026-12', 1, 1, (int) (1.5 * self::GB));
        $acima = $this->conta('Acima', limite: self::GB);
        $this->consumo($acima, '2026-12', 1, 1, 3 * self::GB);
        $nulo = $this->conta('Sem limite nulo', limite: null);
        $this->consumo($nulo, '2026-12', 1, 1, self::GB);
        $zero = $this->conta('Sem limite zero', limite: 0);
        $semConsumo = $this->conta('Sem consumo', limite: self::GB);
        $excluida = $this->conta('Excluída', SituacaoDaConta::ExcluidaEmQuarentena, limite: self::GB);
        $this->consumo($excluida, '2026-12', 1, 1, self::GB);
        self::assertNotNull($zero);
        self::assertNotNull($semConsumo);

        $porNome = [];
        foreach ($this->painel()->consumoPorConta as $linha) {
            $porNome[(string) $linha->nome] = $linha;
        }

        self::assertCount(5, $porNome, 'só as contas vivas');
        self::assertArrayNotHasKey('Excluída', $porNome);
        self::assertEqualsWithDelta(1.5, $porNome['Dentro']->usadoEmGb, 0.0001, 'o mês mais recente, não a soma');
        self::assertEqualsWithDelta(2.0, (float) $porNome['Dentro']->limiteEmGb, 0.0001);
        self::assertSame(75, $porNome['Dentro']->percentual);
        self::assertSame(100, $porNome['Acima']->percentual, 'passou do limite: a barra para em 100');
        self::assertEqualsWithDelta(3.0, $porNome['Acima']->usadoEmGb, 0.0001);
        foreach (['Sem limite nulo', 'Sem limite zero'] as $nome) {
            self::assertNull($porNome[$nome]->limiteEmGb, $nome);
            self::assertNull($porNome[$nome]->percentual, $nome);
        }
        self::assertEqualsWithDelta(1.0, $porNome['Sem limite nulo']->usadoEmGb, 0.0001);
        self::assertSame(0.0, $porNome['Sem consumo']->usadoEmGb);
        self::assertSame(0, $porNome['Sem consumo']->percentual);
    }

    #[TestDox('Planos (P7a): usuários = só os ativos da conta (inativo e removido não contam); limite de usuários só quando informado; modalidade e agenda do espelho')]
    public function testPlanosDeUsuarios(): void
    {
        $com = $this->conta('Com limite', limiteDeUsuarios: 3);
        $this->usuario($com, 'Titular');
        $this->usuario($com, 'Secretária ativa', PapelDoUsuario::Secretaria);
        $this->usuario($com, 'Secretária inativa', PapelDoUsuario::Secretaria, SituacaoDoUsuario::Inativo);
        $this->usuario($com, 'Secretária removida', PapelDoUsuario::Secretaria, SituacaoDoUsuario::Removido);
        $sem = $this->conta('Sem limite');
        $this->usuario($sem, 'Titular de outra conta');

        $porNome = [];
        foreach ($this->painel()->consumoPorConta as $linha) {
            $porNome[(string) $linha->nome] = $linha;
        }

        self::assertSame(2, $porNome['Com limite']->usuariosAtivos);
        self::assertSame(3, $porNome['Com limite']->limiteDeUsuarios);
        self::assertSame(1, $porNome['Sem limite']->usuariosAtivos);
        self::assertNull($porNome['Sem limite']->limiteDeUsuarios);
        self::assertSame('as_duas', $porNome['Com limite']->modalidade);
        self::assertSame('aberta', $porNome['Com limite']->agenda);
        self::assertSame('ativa', $porNome['Com limite']->situacao);
    }
}
