<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Entity\RecursoEstado;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\OpcaoDaPautaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\AssembleiaController;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\LiberacaoDoVoto;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Enum\CenarioDaAssembleia;
use App\Voto\Enum\SigiloDoVoto;
use App\Voto\Enum\TipoDaPauta;
use App\Voto\UseCase\ListarVotacoesParaVotarUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Zenstruck\Foundry\Test\Factories;

/**
 * Aba Votar de /voto (B15, desenho 18, aba 'ele'): um cartão por votação publicada, com chip, frase, menu e "Votar".
 * Rascunho, assembleia arquivada, pauta retirada, encerrada ou cancelada e outro escritório ficam de fora. O arranjo é conferido por filho
 * direto.
 */
#[CoversClass(AssembleiaController::class)]
#[CoversClass(ListarVotacoesParaVotarUseCase::class)]
#[Group('voto')]
final class VotarNaAbaTest extends JusPrimeWebTestCase
{
    use Factories;

    private const CARTAO = '.voto-tela > .voto-painel[data-aba="ele"] > .vC.voto-votar-cartao';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;
    private Assembleia $assembleia;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = TenantFactory::createOne(['name' => 'Condomínio Votar ' . uniqid()])->_real();
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'voto']);
        if (null !== $estado) {
            $estado->reativar(null, new \DateTimeImmutable());
        }
        $liberacao = new LiberacaoDoVoto($this->escritorio);
        $liberacao->liberar();
        $this->em->persist($liberacao);
        $this->em->flush();
        $this->logarComTenant($this->client, $this->usuario(), $this->escritorio);
        $this->assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO 2026'])->publicada()->create()->_real();
    }

    #[TestDox('Sem votação publicada: só o aviso de vazio do desenho, sem cartão')]
    public function testVazio(): void
    {
        $tela = $this->votar();

        self::assertSame('Nenhuma votação publicada ainda. Crie e publique em Gestão eleitoral.', trim($tela->filter('.voto-tela > .voto-painel[data-aba="ele"] > .vAviso')->text()));
        self::assertCount(0, $tela->filter(self::CARTAO));
    }

    #[TestDox('Cartão da votação aberta: nome, descrição, chip, dados, frase e Votar ligado ao portal do evento')]
    public function testCartaoDaVotacaoAberta(): void
    {
        $pauta = $this->pauta(1, 'Aprovação das contas', true, 'Contas de 2025');
        $tela = $this->votar();

        self::assertSame(
            'Todas as votações publicadas da organização. Clique em Votar para abrir a tela do eleitor; quem recebe o link ou o QR Code vê só aquelas em que consta.',
            trim($tela->filter('.voto-tela > .voto-painel[data-aba="ele"] > .vAviso')->text()),
        );
        $cartao = $tela->filter(self::CARTAO . '[data-pauta="' . $pauta->getId() . '"]');
        self::assertCount(1, $cartao);
        $faixa = $tela->filter(self::CARTAO . '[data-pauta="' . $pauta->getId() . '"] > .vH.voto-votar-faixa[data-voto-menu-linha]');
        self::assertCount(1, $faixa, 'faixa azul do desenho, filha direta do cartão; o clique direito nela abre o menu');
        self::assertCount(1, $tela->filter(self::CARTAO . ' > .vH > i.bi-check2-square'));
        self::assertCount(1, $tela->filter(self::CARTAO . ' > .vH > .vKw > .vKm'));
        self::assertSame('Aprovação das contas', trim($tela->filter(self::CARTAO . ' > .vH > .voto-votar-titulo')->text()));
        self::assertSame('Votação aberta', trim($tela->filter(self::CARTAO . ' > .vH > .vChip')->text()));
        self::assertSame('Contas de 2025', trim($tela->filter(self::CARTAO . ' > .voto-votar-corpo > .voto-votar-desc')->text()));
        self::assertCount(0, $faixa->filter('.vModCiclo'), 'as janelas do ciclo ficam fora da faixa azul');
        $dados = $cartao->filter('.voto-votar-corpo > .voto-votar-meta > span');
        self::assertCount(4, $dados);
        self::assertMatchesRegularExpression('/^\d\d\/\d\d\/\d{4} \d\d:\d\d até|^Aberta em \d\d\/\d\d\/\d{4} \d\d:\d\d$/', trim($dados->eq(0)->text()));
        self::assertSame('Condomínio · Pautas de assembleia', trim($dados->eq(1)->text()));
        self::assertSame('Todos os grupos', trim($dados->eq(2)->text()));
        self::assertCount(1, $dados->eq(2)->filter('i.bi-geo'));
        self::assertNull($dados->eq(2)->attr('title'), 'o desenho não tem title na linha de grupos');
        self::assertMatchesRegularExpression('/^Código de conferência [A-F0-9]{4}-[A-F0-9]{4}$/', trim($dados->eq(3)->text()));
        self::assertSame('Votação aberta. Clique em Votar para abrir a tela do eleitor, a mesma do link e do QR Code.', trim($cartao->filter('.voto-votar-corpo > .voto-votar-aviso')->text()));
        $votar = $cartao->filter('.voto-votar-corpo > .voto-votar-acoes > a.vB.vP.vVotarB[data-voto-votar]');
        self::assertCount(1, $votar);
        self::assertSame('Votar', trim($votar->text()));
        self::assertStringEndsWith('/voto/v/' . $this->assembleia->getCodigoPublico(), (string) $votar->attr('href'));
        self::assertStringNotContainsString('/votar/', (string) $votar->attr('href'), 'nunca o token de uma unidade');
        self::assertCount(0, $tela->filter('.voto-tela .card, .voto-tela .btn, .voto-tela .modal'));
    }

    #[TestDox('Votação que ainda não abriu: "Votar" desligado e a frase da mesa')]
    public function testVotarDesligadoSemAbrir(): void
    {
        $pauta = $this->pauta(1, 'Aguardando');
        $cartao = $this->votar()->filter(self::CARTAO . '[data-pauta="' . $pauta->getId() . '"]');

        self::assertSame('Aguardando abertura pela mesa.', trim($cartao->filter('.voto-votar-aviso')->text()));
        self::assertCount(1, $cartao->filter('.voto-votar-acoes > button.vB.vP.vVotarB[disabled]'));
        self::assertCount(0, $cartao->filter('.voto-votar-acoes > a'));
        self::assertSame('Publicada', trim($cartao->filter('.vH > .vChip')->text()));
    }

    #[TestDox('Suspensa: chip do ciclo e frase em âmbar; encerrada e cancelada saem da aba (estão em Gestão e Resultados)')]
    public function testSoPublicadaOuAberta(): void
    {
        $suspensa = $this->pauta(1, 'Suspensa', true);
        $suspensa->suspender('Queda de energia', 'Mesa');
        $this->pauta(2, 'Cancelada', true)->cancelar('Erro na pauta', 'Mesa');
        PautaDaAssembleiaFactory::new(['assembleia' => $this->assembleia, 'ordem' => 3, 'titulo' => 'Encerrada'])->comOpcoesPadrao()->encerrada()->create();
        $this->em->flush();
        $this->em->refresh($this->assembleia);

        $tela = $this->votar();

        self::assertSame(['Suspensa'], $tela->filter(self::CARTAO . ' > .vH > .voto-votar-titulo')->each(static fn (Crawler $c): string => trim($c->text())));
        self::assertSame('Suspensa', trim($tela->filter(self::CARTAO . ' > .vH > .vChip')->text()));
        self::assertSame('Votação suspensa pela mesa. Aguarde a retomada.', trim($tela->filter(self::CARTAO . ' .voto-votar-aviso')->text()));
        self::assertStringContainsString('#8a6200', (string) $tela->filter(self::CARTAO . ' .voto-votar-aviso')->attr('style'));
        $resultados = $this->client->request('GET', '/voto?aba=tra')->filter('.voto-resultado > .vH')->each(static fn (Crawler $c): string => trim($c->text()));
        self::assertCount(2, $resultados, 'a encerrada e a cancelada continuam em Resultados');
    }

    #[TestDox('Votação programada e de voto aberto: "Abre em", o período marcado e "Voto aberto" na linha de dados')]
    public function testProgramadaEVotoAberto(): void
    {
        PautaDaAssembleiaFactory::new([
            'assembleia' => $this->assembleia, 'ordem' => 1, 'titulo' => 'Programada', 'sigilo' => SigiloDoVoto::Aberto,
            'abreEm' => new \DateTimeImmutable('2030-01-10 09:00'), 'encerraEm' => new \DateTimeImmutable('2030-01-11 18:00'),
        ])->comOpcoesPadrao()->create();
        $this->em->refresh($this->assembleia);

        $cartao = $this->votar()->filter(self::CARTAO);

        self::assertSame('Abre em 10/01/2030 09:00.', trim($cartao->filter('.voto-votar-aviso')->text()));
        self::assertSame('10/01/2030 09:00 até 11/01/2030 18:00', trim($cartao->filter('.voto-votar-meta > span')->eq(0)->text()));
        self::assertSame('Condomínio · Pautas de assembleia · Voto aberto', trim($cartao->filter('.voto-votar-meta > span')->eq(1)->text()));
    }

    #[TestDox('Menu de três pontos: itens do ciclo por situação e Gerenciar no Painel sempre')]
    public function testMenu(): void
    {
        $aguardando = $this->pauta(1, 'Aguardando');
        $aberta = $this->pauta(2, 'Aberta', true);
        $tela = $this->votar();
        $itens = static fn (PautaDaAssembleia $p): array => $tela->filter(self::CARTAO . '[data-pauta="' . $p->getId() . '"] .vH > .vKw > .vKm')->filter('button, a')->each(static fn (Crawler $c): string => trim($c->text()));

        self::assertSame(['Retirar de pauta ou cancelar', 'Simular votação', 'Gerenciar no Painel'], $itens($aguardando));
        self::assertSame(['Suspender votação', 'Cancelar votação', 'Simular votação', 'Gerenciar no Painel'], $itens($aberta));
        self::assertCount(1, $tela->filter('#janela-ciclo-' . $aguardando->getId() . '-ret.vModCiclo'));
        self::assertCount(1, $tela->filter('#janela-ciclo-' . $aberta->getId() . '-can.vModCiclo'));
        self::assertStringContainsString('aba=ges', (string) $tela->filter(self::CARTAO . ' .vKm a')->first()->attr('href'));
    }

    #[TestDox('Ficam de fora: rascunho, assembleia arquivada, pauta retirada e votação de outro escritório')]
    public function testQuemNaoAparece(): void
    {
        $visivel = $this->pauta(1, 'Visível');
        $retirada = $this->pauta(2, 'Retirada');
        $retirada->retirarDePauta('Matéria adiada', 'Mesa');
        $rascunho = PautaDaAssembleiaFactory::new(['assembleia' => AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'Rascunho']), 'titulo' => 'Do rascunho'])->comOpcoesPadrao()->create()->_real();
        $arquivada = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'Arquivada'])->publicada()->create()->_real();
        $daArquivada = PautaDaAssembleiaFactory::new(['assembleia' => $arquivada, 'titulo' => 'Da arquivada'])->comOpcoesPadrao()->create()->_real();
        $arquivada->arquivar('Assembleia antiga', 'Síndica');
        $outro = TenantFactory::createOne(['name' => 'Outro Condomínio ' . uniqid()])->_real();
        $alheia = PautaDaAssembleiaFactory::new(['assembleia' => AssembleiaFactory::new(['tenant' => $outro, 'titulo' => 'Alheia'])->publicada(), 'titulo' => 'Da outra'])->comOpcoesPadrao()->create()->_real();
        $this->em->flush();
        $this->em->refresh($this->assembleia);

        $tela = $this->votar();

        $titulos = $tela->filter(self::CARTAO . ' > .vH > .voto-votar-titulo')->each(static fn (Crawler $c): string => trim($c->text()));
        self::assertSame(['Visível'], $titulos);
        $ids = array_map(static fn (object $v): int => $v->pauta->id, static::getContainer()->get(ListarVotacoesParaVotarUseCase::class)->executar($this->escritorio));
        self::assertSame([(int) $visivel->getId()], $ids);
        foreach ([$retirada, $rascunho, $daArquivada, $alheia] as $fora) {
            self::assertNotContains((int) $fora->getId(), $ids);
        }
    }

    #[TestDox('Dois eventos: mais recente primeiro, e cada Votar leva ao código do próprio evento')]
    public function testOrdemELinkPorEvento(): void
    {
        $antiga = $this->pauta(1, 'Da antiga');
        $nova = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGE 2026', 'criadaEm' => new \DateTimeImmutable('+1 day')])->publicada()->create()->_real();
        $daNova = PautaDaAssembleiaFactory::new(['assembleia' => $nova, 'titulo' => 'Da nova'])->comOpcoesPadrao()->aberta()->create()->_real();
        $this->em->flush();
        $this->em->refresh($this->assembleia);
        $this->em->refresh($nova);

        $tela = $this->votar();

        self::assertSame(['Da nova', 'Da antiga'], $tela->filter(self::CARTAO . ' > .vH > .voto-votar-titulo')->each(static fn (Crawler $c): string => trim($c->text())));
        self::assertStringEndsWith($nova->getCodigoPublico(), (string) $tela->filter(self::CARTAO . '[data-pauta="' . $daNova->getId() . '"] a[data-voto-votar]')->attr('href'));
        self::assertCount(0, $tela->filter(self::CARTAO . '[data-pauta="' . $antiga->getId() . '"] a[data-voto-votar]'));
    }

    #[TestDox('Cenário no cartão: "entidade · modalidade" do cenário e a linha de grupos com os grupos da pauta e o rótulo do cenário')]
    public function testCenarioNoCartao(): void
    {
        $classe = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'Eleição da seccional', 'cenario' => CenarioDaAssembleia::Classe, 'entidadeNome' => 'Conselho Regional'])->publicada()->create()->_real();
        $chapa = PautaDaAssembleiaFactory::new(['assembleia' => $classe, 'ordem' => 1, 'titulo' => 'Diretoria', 'tipo' => TipoDaPauta::EleicaoDeCargo, 'digitos' => 2, 'grupos' => ['Norte', 'Sul']])->comOpcoesPadrao()->aberta()->create()->_real();
        $consulta = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'Pesquisa interna', 'cenario' => CenarioDaAssembleia::Consulta])->publicada()->create()->_real();
        $pergunta = PautaDaAssembleiaFactory::new(['assembleia' => $consulta, 'ordem' => 1, 'titulo' => 'Pergunta'])->comOpcoesPadrao()->aberta()->create()->_real();
        $this->em->flush();
        $this->em->refresh($classe);
        $this->em->refresh($consulta);

        $tela = $this->votar();

        $dadosChapa = $tela->filter(self::CARTAO . '[data-pauta="' . $chapa->getId() . '"] .voto-votar-meta > span');
        self::assertSame('Conselho Regional · Eleição por chapa', trim($dadosChapa->eq(1)->text()));
        self::assertSame('Norte, Sul', trim($dadosChapa->eq(2)->text()));
        $dadosConsulta = $tela->filter(self::CARTAO . '[data-pauta="' . $pergunta->getId() . '"] .voto-votar-meta > span');
        self::assertSame('Organização · Consulta', trim($dadosConsulta->eq(1)->text()), 'sem entidade informada, o rótulo da entidade do cenário');
        self::assertSame('Todos os grupos', trim($dadosConsulta->eq(2)->text()));
    }

    #[TestDox('Conhecer candidaturas em todo cartão: eleição mostra as candidaturas (sem a unidade); assembleia mostra as opções da pauta')]
    public function testConhecerCandidaturas(): void
    {
        $eleicao = PautaDaAssembleiaFactory::new(['assembleia' => $this->assembleia, 'ordem' => 1, 'titulo' => 'Síndico(a)', 'tipo' => TipoDaPauta::EleicaoDeCargo, 'digitos' => 2])->create()->_real();
        $ana = OpcaoDaPautaFactory::createOne(['pauta' => $eleicao, 'numero' => 1, 'rotulo' => 'Ana Souza'])->_real();
        $ana->detalhar('Moradora do 12', 'Mais segurança', 'Ana e Caio', 'Apto 12');
        OpcaoDaPautaFactory::createOne(['pauta' => $eleicao, 'numero' => 2, 'rotulo' => 'Caio Lima']);
        $contas = $this->pauta(2, 'Contas');
        $this->em->flush();
        $this->em->refresh($this->assembleia);

        $tela = $this->votar();
        $cartao = $tela->filter(self::CARTAO . '[data-pauta="' . $eleicao->getId() . '"]');

        self::assertCount(1, $cartao->filter('.voto-votar-acoes > button.vB[data-voto-janela="#janela-candidaturas-' . $eleicao->getId() . '"]'));
        self::assertSame(['Votar', 'Conhecer candidaturas'], $cartao->filter('.voto-votar-acoes > button')->each(static fn (Crawler $c): string => trim($c->text())));
        $comum = $tela->filter(self::CARTAO . '[data-pauta="' . $contas->getId() . '"]');
        self::assertSame(['Votar', 'Conhecer candidaturas'], $comum->filter('.voto-votar-acoes > button')->each(static fn (Crawler $c): string => trim($c->text())));
        $opcoes = $comum->filter('.voto-votar-janela[hidden] .voto-votar-cand');
        self::assertSame(['Sim', 'Não'], $opcoes->each(static fn (Crawler $c): string => trim($c->filter('.voto-votar-cand-tx > b')->text())), 'só rótulo, sem a abstenção');
        self::assertCount(0, $opcoes->filter('.vAv'));
        $janela = $cartao->filter('.voto-votar-janela[hidden][data-voto-janela-raiz] > .vModC');
        self::assertCount(1, $janela);
        self::assertSame('Síndico(a)', trim($janela->filter('.vH > span')->first()->text()));
        $cands = $janela->filter('.voto-votar-janela-corpo > .voto-votar-janela-grupo > .voto-votar-cand');
        self::assertCount(2, $cands, 'a abstenção não é candidatura');
        self::assertSame('AS', trim($cands->eq(0)->filter('.vAv')->text()), 'sem foto: iniciais');
        self::assertSame('01 · Ana Souza', trim($cands->eq(0)->filter('.voto-votar-cand-tx > b')->text()));
        $texto = $cands->eq(0)->text();
        self::assertStringNotContainsString('Apto 12', $texto, 'a unidade não está no desenho');
        self::assertStringNotContainsString('Unidade', $texto);
        foreach (['Moradora do 12', 'Mais segurança', 'Ana e Caio'] as $trecho) {
            self::assertStringContainsString($trecho, $texto);
        }
    }

    #[TestDox('Simular votação: a cabine de treino leva só dados da pauta, sem token, CSRF nem URL de voto')]
    public function testSimularNaoLevaCredencial(): void
    {
        $pauta = $this->pauta(1, 'Aprovação das contas', true);
        $tela = $this->votar();

        self::assertCount(0, $tela->filter(self::CARTAO . ' .voto-votar-acoes [data-vc-abrir-simulacao]'), 'saiu da linha de botões, como no desenho');
        $botao = $tela->filter(self::CARTAO . ' > .vH > .vKw > .vKm > button[role="menuitem"][data-vc-abrir-simulacao]');
        self::assertCount(1, $botao, 'a função continua ao alcance, nos três pontos');
        self::assertSame('Simular votação', trim($botao->text()));
        self::assertSame((string) $pauta->getId(), $botao->attr('data-vc-pauta'));
        $dados = json_decode((string) $tela->filter('[data-vc-cabine-dados]')->attr('data-vc-cabine-dados'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('', $dados['csrf']);
        self::assertSame('', $dados['urlVotar']);
        self::assertSame([], $dados['pautas'], 'nada para votar de verdade');
        self::assertSame($pauta->getId(), $dados['simulacao'][0]['id']);
        self::assertSame([1, 2, 0], array_column($dados['simulacao'][0]['opcoes'], 'numero'));
        self::assertTrue($dados['simulacao'][0]['opcoes'][2]['abstencao']);
        self::assertCount(1, $tela->filter('[data-vc-cabine][hidden]'));
        self::assertStringNotContainsString('/votar/', (string) $tela->html());
    }

    #[TestDox('Menu da aba Votar volta para a aba Votar com voltar=votar; sem o campo ou com valor estranho, volta para a Gestão')]
    public function testVoltarParaAAbaVotar(): void
    {
        $aberta = $this->pauta(1, 'Aberta', true);
        $id = (int) $this->assembleia->getId();
        $tela = $this->votar();
        self::assertSame('votar', $tela->filter('#janela-ciclo-' . $aberta->getId() . '-sus form input[name="voltar"]')->attr('value'));

        $this->postar($id, 'pautas/' . $aberta->getId() . '/suspender', ['motivo' => 'Queda de energia', 'voltar' => 'votar']);
        self::assertResponseRedirects('/voto?aba=ele');
        $this->postar($id, 'pautas/' . $aberta->getId() . '/retomar', ['voltar' => 'votar']);
        self::assertResponseRedirects('/voto?aba=ele');
        $this->postar($id, 'pautas/' . $aberta->getId() . '/suspender', ['motivo' => 'Queda de energia', 'voltar' => 'https://mal.example']);
        self::assertResponseRedirects('/voto?aba=ges#assembleia-' . $id);
        $this->postar($id, 'pautas/' . $aberta->getId() . '/retomar');
        self::assertResponseRedirects('/voto?aba=ges#assembleia-' . $id);
        $this->postar($id, 'pautas/' . $aberta->getId() . '/encerrar', ['motivo' => 'Fim', 'voltar' => 'votar']);
        self::assertResponseRedirects('/voto?aba=ele');
    }

    /** @param array<string, string> $dados */
    private function postar(int $id, string $caminho, array $dados = []): void
    {
        $this->client->request('GET', '/voto/assembleias/nova');
        $sessao = $this->client->getRequest()->getSession();
        $sessao->set('_csrf/voto_assembleia_' . $id, 'token-de-teste');
        $sessao->save();
        $this->client->request('POST', '/voto/assembleias/' . $id . '/' . $caminho, ['_token' => 'token-de-teste'] + $dados);
    }

    private function pauta(int $ordem, string $titulo, bool $aberta = false, ?string $descricao = null): PautaDaAssembleia
    {
        $fabrica = PautaDaAssembleiaFactory::new(['assembleia' => $this->assembleia, 'ordem' => $ordem, 'titulo' => $titulo, 'descricao' => $descricao])->comOpcoesPadrao();
        $pauta = ($aberta ? $fabrica->aberta() : $fabrica)->create()->_real();
        $this->em->refresh($this->assembleia);

        return $pauta;
    }

    private function votar(): Crawler
    {
        $tela = $this->client->request('GET', '/voto?aba=ele');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    private function usuario(): User
    {
        $user = UserFactory::createOne(['fullName' => 'Síndica Teste', 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil do Voto ' . uniqid())->setIsSystem(true);
        $this->em->persist($papel);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }
}
