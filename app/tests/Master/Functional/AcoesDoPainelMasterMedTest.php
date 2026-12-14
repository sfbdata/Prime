<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\AcoesDoPainelMasterMedController;
use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedInscricao;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\ModalidadeDoAtendimento;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoSite;
use App\MasterMed\Enum\TipoDaInscricao;
use App\MasterMed\Enum\ViaDoResultado;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * P5b: as ações das abas Contas e Revisão de CRM (desenho 21; spec master-med 4, regras 2 e 16; 13, PR 5). Guarda,
 * CSRF, método, redirecionamento e toast, estado do pedido na linha, ações ligadas e desligadas, janela de confirmação.
 * O Med nunca é chamado de verdade: o endereço de teste é uma porta local fechada, então a ordem fica pendente.
 */
#[CoversClass(AcoesDoPainelMasterMedController::class)]
final class AcoesDoPainelMasterMedTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $tenant;
    private TenantRole $perfil;
    private \DateTimeImmutable $agora;
    private int $proximoId = 700;

    /** @var array<string, mixed> o ambiente antes do teste, para devolver no fim */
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

    /** Liga o Med (porta local fechada: nada sai de verdade) ou o deixa desconectado, e abre a sessão do Master Med. */
    private function iniciar(bool $medConectado, array $papeis = ['ROLE_MASTER_MED']): User
    {
        static::ensureKernelShutdown();
        // O .env.test deixa MED_API_URL vazia em $_ENV, que vence $_SERVER na leitura do contêiner: muda os dois.
        $_SERVER['MED_API_URL'] = $_ENV['MED_API_URL'] = $medConectado ? 'http://127.0.0.1:9' : '';
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->tenant = new Tenant();
        $this->tenant->setName('Escritório Ações Med ' . uniqid());
        $this->em->persist($this->tenant);
        $this->perfil = new TenantRole();
        $this->perfil->setTenant($this->tenant);
        $this->perfil->setName('Advogado (a)');
        $this->perfil->setIsSystem(false);
        $this->em->persist($this->perfil);

        $user = new User();
        $user->setEmail(uniqid('acoes_med_') . '@test.com');
        $user->setFullName('Master Med Teste');
        $user->setRoles($papeis);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);
        $vinculo = new UserTenant($user, $this->tenant);
        $vinculo->setTenantRole($this->perfil);
        $this->em->persist($vinculo);
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $this->tenant);

        return $user;
    }

    private function conta(string $nome, SituacaoDaConta $situacao): MedConta
    {
        $id = ++$this->proximoId;
        $conta = MedConta::doRetrato(new RetratoDaConta(
            $id,
            $nome,
            'Cardiologia',
            'Brasília',
            'DF',
            ModalidadeDoAtendimento::AsDuas,
            SituacaoDaAgenda::Aberta,
            'medico' . $id . '.bluejus.com.br',
            SituacaoDoSite::Publicado,
            [],
            $situacao,
            100,
            new \DateTimeImmutable('2026-10-10'),
            new \DateTimeImmutable('2026-12-01'),
        ), $this->agora, $this->agora);
        $this->em->persist($conta);
        $this->em->flush();

        return $conta;
    }

    private function inscricao(MedConta $conta, ?string $rqe = '55'): MedInscricao
    {
        $inscricao = new MedInscricao($conta, 'DF', (string) (1000 + $conta->getIdNoMed()), TipoDaInscricao::Principal, $this->agora, $this->agora, $this->agora, rqe: $rqe);
        $this->em->persist($inscricao);
        $this->em->flush();

        return $inscricao;
    }

    private function ordem(MedConta $conta, string $tipo, EstadoDaOrdem $estado, ?string $motivo = null, string $expiraEm = '+24 hours', ?\DateTimeImmutable $respondidaEm = null): MedOrdem
    {
        $pedida = $this->agora->modify('-1 hour');
        // Nasce pendente: só a ordem aberta aceita a resposta do Med (MedOrdem::registrarResposta).
        $ordem = new MedOrdem(bin2hex(random_bytes(4)) . '-0000-4000-8000-' . bin2hex(random_bytes(6)), $tipo, 'Master', $pedida, $this->agora->modify($expiraEm), $conta);
        if ($estado === EstadoDaOrdem::Recusada) {
            $ordem->registrarResposta(false, $this->agora, $motivo, ViaDoResultado::Resposta);
        }
        if ($estado === EstadoDaOrdem::Confirmada) {
            $ordem->registrarResposta(true, $respondidaEm ?? $this->agora, null, ViaDoResultado::Resposta);
        }
        $this->em->persist($ordem);
        $this->em->flush();

        return $ordem;
    }

    private function recarregada(MedInscricao $inscricao): MedInscricao
    {
        $this->em->clear();

        return $this->em->find(MedInscricao::class, $inscricao->getId()) ?? throw new \LogicException('inscrição sumiu');
    }

    private function abrir(): Crawler
    {
        $tela = $this->client->request('GET', '/master/med');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    private function linhasDeContas(Crawler $tela): Crawler
    {
        return $tela->filter('section[data-mmed-secao="contas"] > .mmed-card > .mmed-tr');
    }

    private function acoesDaLinha(Crawler $linha): Crawler
    {
        return $linha->filter(':scope > span:nth-child(6) > .mmed-ac');
    }

    private function totalDeOrdens(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM med_ordem');
    }

    /** Envia o formulário da linha como o navegador faria (action e token do próprio HTML). */
    private function enviar(Crawler $formulario, array $extra = []): void
    {
        $this->client->request('POST', (string) $formulario->attr('action'), ['_token' => $formulario->filter('input[name="_token"]')->attr('value')] + $extra);
    }

    #[TestDox('guarda: Master e Master Med passam (303); usuário comum 403; anônimo vai ao login; GET é 405')]
    public function testGuardaEMetodo(): void
    {
        $this->iniciar(true);
        $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $conta = $this->conta('Bia Souza', SituacaoDaConta::Ativa);
        $caminho = '/master/med/contas/' . $conta->getIdNoMed();

        foreach (['/suspender', '/reativar', '/excluir', '/crm-conferido'] as $final) {
            $this->client->request('GET', $caminho . $final);
            self::assertResponseStatusCodeSame(405, 'GET ' . $final);
        }
        $this->client->request('POST', $caminho . '/suspender', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(303, 'Master Med passa pela guarda');

        $this->iniciar(true, ['ROLE_SUPER_ADMIN']);
        $this->client->request('POST', $caminho . '/crm-conferido', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(303, 'o Master do BlueJus passa');

        $this->iniciar(true, ['ROLE_USER']);
        foreach (['/suspender', '/reativar', '/excluir', '/crm-conferido'] as $final) {
            $this->client->request('POST', $caminho . $final, ['_token' => 'x']);
            self::assertResponseStatusCodeSame(403, 'comum ' . $final);
        }
        self::assertSame(0, $this->totalDeOrdens());
    }

    #[TestDox('anônimo vai ao login')]
    public function testAnonimo(): void
    {
        $client = static::createClient();
        $client->request('POST', '/master/med/contas/1/suspender', ['_token' => 'x']);

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    #[TestDox('suspender: ordem pedida, 303 para #sec=contas, toast no desenho 05 (sem alerta do sistema), uma vez só, conta intacta')]
    public function testSuspenderFluxo(): void
    {
        $this->iniciar(true);
        $ana = $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $form = $this->acoesDaLinha($this->linhasDeContas($this->abrir())->eq(0))->filter(':scope > form[data-mmed-envio]')->eq(0);
        self::assertSame('/master/med/contas/' . $ana->getIdNoMed() . '/suspender', $form->attr('action'));
        self::assertNotNull($form->attr('data-mmed-confirmar'), 'suspender abre a janela de confirmação (decisão de 14/12)');
        self::assertSame('Suspender a conta de Ana Lima?', $form->attr('data-mmed-conf-titulo'));
        self::assertSame('O pedido vai ao Med. Quando ele confirmar, o médico e a equipe não conseguem entrar e o site sai do ar até você reativar. Nada é apagado.', $form->attr('data-mmed-conf-texto'));
        self::assertSame('Suspender conta', $form->attr('data-mmed-conf-botao'));
        self::assertSame('0', $form->filter('input[name="confirmada"]')->attr('value'), 'o script só vira 1 quando o Master confirma');

        $this->enviar($form);
        self::assertSame(0, $this->totalDeOrdens(), 'sem a confirmação nada é pedido');
        self::assertSame('Confirme na janela para suspender a conta.', trim($this->abrir()->filter('.mmed-toast-erro > span')->text()));

        $this->enviar($form, ['confirmada' => '1']);

        self::assertResponseStatusCodeSame(303);
        self::assertSame('/master/med#sec=contas', $this->client->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->totalDeOrdens());
        $tela = $this->abrir();
        $toast = $tela->filter('.mmed-page > .mmed-toast.mmed-toast-ok[role="status"]');
        self::assertCount(1, $toast);
        self::assertSame('Pedido de suspensão enviado ao Med. A conta muda quando ele confirmar.', trim($toast->filter(':scope > span')->text()));
        self::assertCount(0, $tela->filter('.alert'), 'sem alerta do sistema duplicado');
        self::assertCount(0, $this->abrir()->filter('.mmed-toast'), 'o toast aparece uma vez só');
        self::assertSame(SituacaoDaConta::Ativa, $this->em->find(MedConta::class, $ana->getId())?->getSituacao(), 'só a confirmação do Med muda a conta');
    }

    #[TestDox('CSRF errado: recusado com toast de erro e nenhuma ordem')]
    public function testCsrfErrado(): void
    {
        $this->iniciar(true);
        $ana = $this->conta('Ana Lima', SituacaoDaConta::Ativa);

        $this->client->request('POST', '/master/med/contas/' . $ana->getIdNoMed() . '/excluir', ['_token' => 'forjado']);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->totalDeOrdens());
        $toast = $this->abrir()->filter('.mmed-toast.mmed-toast-erro[role="alert"]');
        self::assertSame('Não foi possível confirmar o pedido. Recarregue a página e tente de novo.', trim($toast->filter(':scope > span')->text()));
    }

    #[TestDox('conta que sumiu do espelho depois de abrir a tela: recusa com toast e nenhuma ordem')]
    public function testContaInexistente(): void
    {
        $this->iniciar(true);
        $ana = $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $form = $this->acoesDaLinha($this->linhasDeContas($this->abrir())->eq(0))->filter(':scope > form[data-mmed-envio]')->eq(0);
        $this->em->remove($this->em->find(MedConta::class, $ana->getId()) ?? throw new \LogicException("conta sumiu"));
        $this->em->flush();

        $this->enviar($form, ['confirmada' => '1']);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->totalDeOrdens());
        self::assertSame('Esta conta não está mais na lista.', trim($this->abrir()->filter('.mmed-toast-erro > span')->text()));
    }

    #[TestDox('dois cliques: o segundo é recusado porque o pedido do primeiro está aberto; a linha mostra "Pedido enviado, aguardando o Med" e desliga as ações')]
    public function testLinhaAguardando(): void
    {
        $this->iniciar(true);
        $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $form = $this->acoesDaLinha($this->linhasDeContas($this->abrir())->eq(0))->filter(':scope > form[data-mmed-envio]')->eq(0);

        $this->enviar($form, ['confirmada' => '1']);
        $this->enviar($form, ['confirmada' => '1']);

        self::assertSame(1, $this->totalDeOrdens(), 'a segunda chamada não grava outra ordem');
        $tela = $this->abrir();
        self::assertSame('Já existe um pedido desta conta aguardando resposta do Med.', trim($tela->filter('.mmed-toast-erro > span')->text()));
        $linha = $this->linhasDeContas($tela)->eq(0);
        self::assertSame('Pedido enviado, aguardando o Med', trim($linha->filter(':scope > span:nth-child(5) > .mmed-sub[data-mmed-pedido="aguardando"]')->text()));
        $acoes = $this->acoesDaLinha($linha)->filter(':scope > button.mmed-ic');
        self::assertCount(4, $acoes, 'sem formulário: as quatro ações da conta com pedido aberto são botões soltos (o exportar é um link)');
        self::assertCount(0, $this->acoesDaLinha($linha)->filter(':scope > form'));
        self::assertNotNull($acoes->eq(2)->attr('disabled'));
        self::assertSame('Aguardando o Med responder ao pedido desta conta.', $acoes->eq(2)->attr('title'));
        self::assertNotNull($acoes->eq(3)->attr('disabled'));
        self::assertCount(1, $this->acoesDaLinha($linha)->filter(':scope > a.mmed-ic[href$="/dados.csv"]:not([disabled])'), 'o exportar segue ligado com o pedido aberto');
    }

    #[TestDox('linha recusada mostra o motivo traduzido; código desconhecido vira "motivo não informado pelo Med"; sem resposta; a mudança de situação limpa')]
    public function testRecusadaESemResposta(): void
    {
        $this->iniciar(true);
        $ana = $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $bia = $this->conta('Bia Souza', SituacaoDaConta::Ativa);
        $caio = $this->conta('Caio Prado', SituacaoDaConta::Ativa);
        $dora = $this->conta('Dora Reis', SituacaoDaConta::Suspensa);
        $this->ordem($ana, 'conta.suspender', EstadoDaOrdem::Recusada, 'conta_eliminada');
        $this->ordem($bia, 'conta.excluir', EstadoDaOrdem::Recusada, 'codigo_que_o_med_inventou');
        $this->ordem($caio, 'conta.suspender', EstadoDaOrdem::Pendente, null, '-2 hours');
        // A suspensão recusada de uma conta que hoje está suspensa já não vale: a linha limpa.
        $this->ordem($dora, 'conta.suspender', EstadoDaOrdem::Recusada, 'conta_eliminada');

        $linhas = $this->linhasDeContas($this->abrir());

        $texto = fn (int $i): string => trim($linhas->eq($i)->filter(':scope > span:nth-child(5) > .mmed-sub')->count() ? $linhas->eq($i)->filter(':scope > span:nth-child(5) > .mmed-sub')->text() : '');
        self::assertSame('Recusado pelo Med: conta eliminada', $texto(0));
        self::assertSame('Recusado pelo Med: motivo não informado pelo Med', $texto(1));
        self::assertStringNotContainsString('codigo_que_o_med_inventou', (string) $this->client->getResponse()->getContent());
        self::assertSame('O Med não respondeu ao pedido a tempo', $texto(2));
        self::assertSame('', $texto(3));
        self::assertCount(2, $this->acoesDaLinha($linhas->eq(0))->filter(':scope > form[data-mmed-envio]'), 'recusada não bloqueia: as ações voltam');
    }

    #[TestDox('confirmada: a linha segue aguardando até o espelho mudar; com um fato mais novo da conta ou depois do prazo, limpa')]
    public function testConfirmadaAindaForaDoEspelho(): void
    {
        $this->iniciar(true);
        $ana = $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $bia = $this->conta('Bia Souza', SituacaoDaConta::Ativa);
        $caio = $this->conta('Caio Prado', SituacaoDaConta::Ativa);
        $dora = $this->conta('Dora Reis', SituacaoDaConta::Suspensa);
        $depois = $this->agora->modify('+1 minute');
        $this->ordem($ana, 'conta.suspender', EstadoDaOrdem::Confirmada, respondidaEm: $depois);
        $this->ordem($bia, 'conta.suspender', EstadoDaOrdem::Confirmada, respondidaEm: $this->agora->modify('-1 minute'));
        $this->ordem($caio, 'conta.suspender', EstadoDaOrdem::Confirmada, null, '-1 minute', $depois);
        $this->ordem($dora, 'conta.suspender', EstadoDaOrdem::Confirmada, respondidaEm: $depois);

        $linhas = $this->linhasDeContas($this->abrir());

        $aguardando = fn (int $i): int => $linhas->eq($i)->filter(':scope > span:nth-child(5) > .mmed-sub[data-mmed-pedido="aguardando"]')->count();
        self::assertSame([1, 0, 0, 0], array_map($aguardando, [0, 1, 2, 3]));
        self::assertCount(0, $this->acoesDaLinha($linhas->eq(0))->filter(':scope > form'), 'sem segundo clique enquanto o espelho não muda');
        self::assertCount(2, $this->acoesDaLinha($linhas->eq(1))->filter(':scope > form'));
    }

    #[TestDox('Med não conectado: aviso .mmed-info em Contas, suspender, reativar e excluir desligados com o motivo, e o POST recusa sem gravar')]
    public function testMedNaoConectado(): void
    {
        $this->iniciar(false);
        $ana = $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $this->conta('Dora Reis', SituacaoDaConta::Suspensa);

        $tela = $this->abrir();

        $cartao = $tela->filter('section[data-mmed-secao="contas"] > .mmed-card');
        self::assertSame('O Med ainda não está conectado.', trim($cartao->filter(':scope > .mmed-sc > .mmed-info > span')->text()));
        self::assertCount(0, $cartao->filter('form'));
        $linhas = $this->linhasDeContas($tela);
        foreach ([0, 1] as $i) {
            $acoes = $this->acoesDaLinha($linhas->eq($i))->filter(':scope > button.mmed-ic');
            foreach ([2, 3] as $k) {
                self::assertNotNull($acoes->eq($k)->attr('disabled'));
                self::assertSame('O Med ainda não está conectado.', $acoes->eq($k)->attr('title'));
            }
        }
        $this->client->request('POST', '/master/med/contas/' . $ana->getIdNoMed() . '/suspender', ['_token' => 'x']);
        self::assertSame(0, $this->totalDeOrdens());
    }

    #[TestDox('Med conectado: sem aviso; suspender e excluir ligados com title e aria-label do desenho; reativar na suspensa; excluir abre a janela com o texto da D4')]
    public function testAcoesLigadas(): void
    {
        $this->iniciar(true);
        $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $this->conta('Dora Reis', SituacaoDaConta::Suspensa);

        $tela = $this->abrir();

        self::assertCount(0, $tela->filter('section[data-mmed-secao="contas"] > .mmed-card > .mmed-sc > .mmed-info'));
        $linhas = $this->linhasDeContas($tela);
        $ana = $this->acoesDaLinha($linhas->eq(0));
        self::assertSame(['Suspender', 'Excluir conta'], $ana->filter(':scope > form[data-mmed-envio] > button[type="submit"].mmed-ic')->each(fn (Crawler $b): string => (string) $b->attr('title')));
        self::assertSame(['Suspender', 'Excluir conta'], $ana->filter(':scope > form > button')->each(fn (Crawler $b): string => (string) $b->attr('aria-label')));
        self::assertCount(1, $ana->filter(':scope > form > button i.bi-pause-circle'));
        $excluir = $ana->filter(':scope > form[data-mmed-confirmar][action$="/excluir"]');
        self::assertCount(1, $excluir);
        self::assertSame('Excluir a conta de Ana Lima?', $excluir->attr('data-mmed-conf-titulo'));
        self::assertSame(
            'O pedido vai ao Med. O site sai do ar quando o Med confirmar. Os dados ficam retidos por 365 dias e depois são eliminados. Nesse prazo a conta pode ser restaurada.',
            $excluir->attr('data-mmed-conf-texto'),
        );
        self::assertSame('Excluir conta', $excluir->attr('data-mmed-conf-botao'));
        self::assertCount(1, $this->acoesDaLinha($linhas->eq(1))->filter(':scope > form > button[title="Reativar"] i.bi-play-circle'));
        self::assertNull($this->acoesDaLinha($linhas->eq(1))->filter(':scope > form')->eq(0)->attr('data-mmed-confirmar'), 'reativar segue com um clique, sem janela');
        // Simular segue desligado (D5); exportar liga no PR 10, como link para o CSV da conta.
        self::assertCount(1, $ana->filter(':scope > button.mmed-ic[disabled]'));
        self::assertCount(1, $ana->filter(':scope > a.mmed-ic[href$="/dados.csv"]:not([disabled])'));
        // A janela de confirmação (desenho 05) existe uma vez, escondida, com Cancelar e o botão da ação.
        $janela = $tela->filter('.mmed-page > .mmed-jan-fundo[data-mmed-conf][hidden]');
        self::assertCount(1, $janela);
        self::assertSame('Cancelar', trim($janela->filter('.mmed-conf-cancelar')->text()));
    }

    #[TestDox('excluir e reativar pedem as ordens certas ao Med, cada uma com o toast do seu verbo')]
    public function testExcluirEReativar(): void
    {
        $this->iniciar(true);
        $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $this->conta('Dora Reis', SituacaoDaConta::Suspensa);
        $linhas = $this->linhasDeContas($this->abrir());

        $excluir = $this->acoesDaLinha($linhas->eq(0))->filter(':scope > form[data-mmed-confirmar][action$="/excluir"]');
        self::assertSame('0', $excluir->filter('input[name="confirmada"]')->attr('value'), 'o script só vira 1 quando o Master confirma');
        $this->enviar($excluir);
        self::assertSame('Confirme na janela para excluir a conta.', trim($this->abrir()->filter('.mmed-toast-erro > span')->text()));
        self::assertSame(0, $this->totalDeOrdens(), 'sem a confirmação nada é pedido');
        $this->enviar($excluir, ['confirmada' => '1']);
        self::assertSame('Pedido de exclusão enviado ao Med. A conta muda quando ele confirmar.', trim($this->abrir()->filter('.mmed-toast-ok > span')->text()));
        $this->enviar($this->acoesDaLinha($linhas->eq(1))->filter(':scope > form')->eq(0));
        self::assertSame('Pedido de reativação enviado ao Med. A conta muda quando ele confirmar.', trim($this->abrir()->filter('.mmed-toast-ok > span')->text()));

        $tipos = static::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT tipo FROM med_ordem ORDER BY id');
        self::assertSame(['conta.excluir', 'conta.reativar'], $tipos);
    }

    #[TestDox('Revisão de CRM: com RQE confere direto, grava, mostra "Conferido" e desliga a ação; só a revisão muda, a conta não')]
    public function testConferirComRqe(): void
    {
        $this->iniciar(true);
        $ana = $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $inscricao = $this->inscricao($ana, '55');
        $linha = $this->abrir()->filter('section[data-mmed-secao="rcrm"] > .mmed-card > .mmed-tr')->eq(0);
        $form = $linha->filter(':scope > span:nth-child(6) > .mmed-ac > form[data-mmed-envio]');
        self::assertNull($form->attr('data-mmed-confirmar'));
        self::assertCount(0, $form->filter('input[name="sem_rqe"]'));

        $this->enviar($form);

        self::assertResponseStatusCodeSame(303);
        self::assertSame('/master/med#sec=rcrm', $this->client->getResponse()->headers->get('Location'));
        $inscricao = $this->recarregada($inscricao);
        self::assertNotNull($inscricao->getConferidaEm());
        $tela = $this->abrir();
        self::assertSame('Conferência registrada na auditoria.', trim($tela->filter('.mmed-toast-ok > span')->text()));
        $depois = $tela->filter('section[data-mmed-secao="rcrm"] > .mmed-card > .mmed-tr')->eq(0);
        self::assertSame('Conferido', trim($depois->filter(':scope > span:nth-child(5) > .mmed-et.mmed-et-rx')->text()));
        $botao = $depois->filter(':scope > span:nth-child(6) > .mmed-ac > button.mmed-ic');
        self::assertNotNull($botao->attr('disabled'));
        self::assertSame('Este CRM já foi conferido.', $botao->attr('title'));
        self::assertSame(0, $this->totalDeOrdens(), 'a conferência não manda ordem ao Med (R11)');
    }

    #[TestDox('Revisão de CRM sem RQE: o formulário leva a janela do desenho e o servidor exige sem_rqe=1; conta suspensa fica desligada')]
    public function testConferirSemRqe(): void
    {
        $this->iniciar(false);
        $caio = $this->conta('Caio Prado', SituacaoDaConta::Ativa);
        $inscricao = $this->inscricao($caio, null);
        $dora = $this->conta('Dora Reis', SituacaoDaConta::Suspensa);
        $this->inscricao($dora, '9');
        $linhas = $this->abrir()->filter('section[data-mmed-secao="rcrm"] > .mmed-card > .mmed-tr');
        $form = $linhas->eq(0)->filter(':scope > span:nth-child(6) > .mmed-ac > form[data-mmed-confirmar]');
        self::assertSame('Caio Prado não tem RQE registrado. Confirmar mesmo assim? O site publicará a formação, não a especialidade.', $form->attr('data-mmed-conf-texto'));
        self::assertSame('0', $form->filter('input[name="sem_rqe"]')->attr('value'), 'o script só vira 1 quando o Master confirma');
        $suspensa = $linhas->eq(1)->filter(':scope > span:nth-child(6) > .mmed-ac > button.mmed-ic');
        self::assertNotNull($suspensa->attr('disabled'));
        self::assertSame('A conta está suspensa.', $suspensa->attr('title'));

        $this->enviar($form);
        $inscricao = $this->recarregada($inscricao);
        self::assertNull($inscricao->getConferidaEm(), 'sem a confirmação nada é gravado');
        self::assertSame('Sem RQE registrado: confirme na janela para conferir mesmo assim.', trim($this->abrir()->filter('.mmed-toast-erro > span')->text()));

        $this->enviar($form, ['sem_rqe' => '1']);
        $inscricao = $this->recarregada($inscricao);
        self::assertNotNull($inscricao->getConferidaEm());
    }

    #[TestDox('o aviso e os textos novos não têm travessão')]
    public function testSemTravessao(): void
    {
        $this->iniciar(true);
        $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $this->client->request('POST', '/master/med/contas/' . $this->proximoId . '/suspender', ['_token' => 'x']);
        $html = (string) $this->abrir()->filter('.mmed-page')->outerHtml();

        self::assertStringNotContainsString('—', $html);
        self::assertStringNotContainsString('–', $html);
    }
}
