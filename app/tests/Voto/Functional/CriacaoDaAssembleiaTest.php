<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Entity\Permission\Permission;
use App\Master\Entity\RecursoEstado;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\AssembleiaController;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\LiberacaoDoVoto;
use App\Voto\Entity\MembroDaEquipe;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Enum\CenarioDaAssembleia;
use App\Voto\Enum\OrdemDasCandidaturas;
use App\Voto\Enum\PapelNaEquipe;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Enum\SigiloDoVoto;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Zenstruck\Foundry\Test\Factories;

/**
 * A criação da assembleia como o desenho de 16/12: várias pautas de uma vez na etapa 1, o Voto simples de 4 etapas, a
 * escolha de um rascunho que já existe e a etapa "Regras e prazo", que preenche as pautas sem apagar o que cada uma já tem.
 */
#[CoversClass(AssembleiaController::class)]
final class CriacaoDaAssembleiaTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = TenantFactory::createOne(['name' => 'Criação da assembleia ' . uniqid()])->_real();
        $liberacao = new LiberacaoDoVoto($this->escritorio);
        $liberacao->liberar();
        $this->em->persist($liberacao);
        $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'voto'])?->reativar(null, new \DateTimeImmutable());
        $this->em->flush();
        $this->logarComTenant($this->client, $this->usuario(true), $this->escritorio);
    }

    #[TestDox('Etapa 1: a 1ª pauta e as outras nascem com as regras da categoria; a descrição é só da 1ª; linha em branco é ignorada')]
    public function testVariasPautasDeUmaVez(): void
    {
        $id = $this->criar(['entidade' => 'Condomínio Rio', 'pauta_nova' => ['Prestação de contas', '', 'Obra da fachada', 'Fundo de reserva'], 'descricao' => 'Contas de 2026']);

        $a = $this->ler($id);
        self::assertSame(['Prestação de contas', 'Obra da fachada', 'Fundo de reserva'], $this->titulos($a));
        self::assertSame(['Contas de 2026', null, null], $a->getPautas()->map(static fn (PautaDaAssembleia $p): ?string => $p->getDescricao())->toArray());
        self::assertSame(PesoDoVoto::Unidade, $a->getPeso(), 'o condomínio nasce com um voto por unidade');
        foreach ($a->getPautas() as $pauta) {
            self::assertSame('50.00', $pauta->getQuorumPrimeira());
            self::assertSame(['Sim', 'Não'], array_slice(array_values($pauta->getOpcoes()->map(static fn (OpcaoDaPauta $o): string => $o->getRotulo())->toArray()), 0, 2));
            self::assertFalse($pauta->programada(), 'nasce conduzida pela mesa');
        }
        $edicao = $this->client->request('GET', '/voto/assembleias/' . $id . '/editar');
        self::assertSame('Prestação de contas', $edicao->filter('[data-voto-primeira-pauta]')->attr('value'));
        self::assertSame(['2ª', '3ª'], $edicao->filter('[data-voto-outras-linhas] > [data-voto-outra-pauta] > [data-voto-ordem]')->each(static fn (Crawler $c): string => trim($c->text())));
        self::assertSame('Contas de 2026', $edicao->filter('textarea[name="descricao"]')->text());
        self::assertCount(0, $edicao->filter('select[name="rascunho"]'), 'a lista de assembleias é só da criação');
    }

    #[TestDox('Etapa 1 do rascunho: renomear, remover e incluir pautas sem mexer nas regras nem nas opções das que ficam')]
    public function testEditarAsPautasNaEtapa1(): void
    {
        $a = $this->rascunho();
        $primeira = $this->pauta($a, 'Contas', ['quorumPrimeira' => '33.00']);
        $segunda = $this->pauta($a, 'Obra');
        $valores = $this->valoresDaEtapa1($a);
        $valores['pauta_titulo'] = [$primeira->getId() => 'Contas de 2026'];
        $valores['pauta_remover'] = [(string) $segunda->getId()];
        $valores['pauta_nova'] = ['Regimento'];
        $this->client->request('POST', '/voto/assembleias/' . $a->getId() . '/editar', $valores);
        self::assertResponseRedirects('/voto/assembleias/' . $a->getId() . '/passo/2');

        $lida = $this->ler((int) $a->getId());
        self::assertSame(['Contas de 2026', 'Regimento'], $this->titulos($lida));
        self::assertSame($primeira->getId(), $lida->getPautas()->first()->getId());
        self::assertSame('33.00', $lida->getPautas()->first()->getQuorumPrimeira());
    }

    #[TestDox('Rascunho antigo (peso por fração, pautas com regras próprias): abrir e salvar cada etapa não perde nenhum campo')]
    public function testRascunhoAntigoSalvaSemPerder(): void
    {
        $a = $this->rascunho(PesoDoVoto::Fracao);
        $a->definirRotulos('Matrícula', 'Seção');
        $a->definirLinkDaSalaVirtual('https://meet.google.com/abc');
        $abre = new \DateTimeImmutable('+2 days 09:00');
        $contas = $this->pauta($a, 'Contas', ['descricao' => 'Texto antigo']);
        $contas->definirParticipacao($abre, $abre->modify('+3 hours'), ['Bloco A'], OrdemDasCandidaturas::Sorteada, SigiloDoVoto::Aberto);
        $this->pauta($a, 'Obra');
        $this->em->flush();
        $antes = $this->fotografia((int) $a->getId());

        $base = '/voto/assembleias/' . $a->getId();
        $this->client->submit($this->client->request('GET', $base . '/editar')->selectButton('Continuar')->form());
        self::assertResponseRedirects($base . '/passo/2');
        $etapa2 = $this->client->followRedirect();
        self::assertSame(['Como está em cada pauta'], array_values(array_unique($etapa2->filter('[data-voto-regras] .vG2 option[value=""][selected]')->each(static fn (Crawler $c): string => trim($c->text())))));
        $this->client->submit($etapa2->selectButton('Continuar')->form());
        self::assertResponseRedirects($base . '/pautas');

        self::assertSame($antes, $this->fotografia((int) $a->getId()));
    }

    #[TestDox('Etapa 2: o horário, o sigilo, os grupos e a ordem valem para todas as pautas; o quórum de cada uma não muda')]
    public function testRegrasValemParaTodasAsPautas(): void
    {
        $a = $this->rascunho();
        $this->pauta($a, 'Contas', ['quorumPrimeira' => '10.00']);
        $this->pauta($a, 'Obra', ['quorumPrimeira' => '20.00']);
        $abre = new \DateTimeImmutable('+1 day 08:00');
        $caminho = '/voto/assembleias/' . $a->getId() . '/passo/2';
        $pagina = $this->client->request('GET', $caminho);
        self::assertStringContainsString('Conduzida pela mesa', $pagina->filter('[data-voto-regras-mesa]:not([hidden])')->text());
        self::assertSame('Confira o início e o encerramento.', $pagina->filter('input[name="abre_em"]')->attr('data-voto-confira'));
        self::assertCount(1, $pagina->filter('details[data-voto-avancadas]:not([open]) input[name="grupos"]'));
        $this->client->submit($pagina->selectButton('Continuar')->form([
            'peso' => 'unidade', 'modo_horario' => 'horario', 'abre_em' => $abre->format('Y-m-d\TH:i'), 'encerra_em' => $abre->format('Y-m-d\T18:00'),
            'sigilo_voto' => 'aberto', 'grupos' => 'Bloco A, Bloco B', 'ordem_candidaturas' => 'sorteada',
        ]));
        self::assertResponseRedirects('/voto/assembleias/' . $a->getId() . '/pautas');

        $lida = $this->ler((int) $a->getId());
        foreach ($lida->getPautas() as $pauta) {
            self::assertSame($abre->format('d/m/Y H:i'), $pauta->getAbreEm()?->format('d/m/Y H:i'));
            self::assertSame(SigiloDoVoto::Aberto, $pauta->getSigilo());
            self::assertSame(['Bloco A', 'Bloco B'], $pauta->getGrupos());
            self::assertSame(OrdemDasCandidaturas::Sorteada, $pauta->getOrdemDasCandidaturas());
        }
        self::assertSame(['10.00', '20.00'], $lida->getPautas()->map(static fn (PautaDaAssembleia $p): string => $p->getQuorumPrimeira())->toArray());

        // A pauta seguinte já nasce com as regras da etapa 2.
        $etapa3 = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/pautas');
        self::assertSame('aberto', $etapa3->filter('#pauta-nova select[name="sigilo_voto"] option[selected]')->attr('value'));
        self::assertSame('Bloco A, Bloco B', $etapa3->filter('#pauta-nova input[name="grupos"]')->attr('value'));
    }

    #[TestDox('Etapa 2: encerramento antes do início é recusado, nada muda e a tela volta com o que foi digitado')]
    public function testRegrasRecusadasNaoGravam(): void
    {
        $a = $this->rascunho();
        $this->pauta($a, 'Contas');
        $antes = $this->fotografia((int) $a->getId());
        $pagina = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/passo/2');
        $volta = $this->client->submit($pagina->selectButton('Continuar')->form(['modo_horario' => 'horario', 'abre_em' => '2030-01-02T10:00', 'encerra_em' => '2030-01-02T09:00', 'sigilo_voto' => 'aberto']));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $volta->filter('.voto-erro[role="alert"]'));
        self::assertSame('2030-01-02T10:00', $volta->filter('input[name="abre_em"]')->attr('value'));
        self::assertSame('aberto', $volta->filter('select[name="sigilo_voto"] option[selected]')->attr('value'));
        self::assertSame($antes, $this->fotografia((int) $a->getId()));
    }

    #[TestDox('Voto simples: 4 etapas, uma pergunta só, sem quórum, e Continuar pula "Regras e prazo"')]
    public function testVotoSimples(): void
    {
        $nova = $this->client->request('GET', '/voto/assembleias/nova');
        self::assertSame(
            ['1. Categoria', '2. A pergunta', '3. Quem vota', '4. Enviar e abrir'],
            $nova->filter('.voto-trilho[data-voto-trilho="simples"][hidden] > .vPas')->each(static fn (Crawler $c): string => trim($c->text())),
        );
        $id = $this->criar(['cenario' => 'simples', 'entidade' => 'Turma', 'pauta_nova' => ['Vamos ao parque?', 'Não deveria entrar']]);
        $this->client->followRedirect();
        self::assertResponseRedirects('/voto/assembleias/' . $id . '/pautas', null, 'sem a etapa 2');

        $a = $this->ler($id);
        self::assertSame(CenarioDaAssembleia::Simples, $a->getCenario());
        self::assertSame(['Vamos ao parque?'], $this->titulos($a));
        self::assertSame('0.00', $a->getPautas()->first()->getQuorumPrimeira());
        self::assertSame(PesoDoVoto::Unidade, $a->getPeso());

        $etapa3 = $this->client->request('GET', '/voto/assembleias/' . $id . '/pautas');
        self::assertSame('2. A pergunta', trim($etapa3->filter('.voto-trilho > .vPasAt')->text()));
        self::assertCount(1, $etapa3->filter('.voto-trilho'));
        self::assertSame('/voto/assembleias/' . $id . '/editar', $etapa3->selectLink('Voltar')->attr('href'));
        $edicao = $this->client->request('GET', '/voto/assembleias/' . $id . '/editar');
        self::assertStringContainsString('Nome do evento', $edicao->filter('[data-voto-nome]')->text());
        self::assertCount(1, $edicao->filter('[data-voto-outras-pautas][hidden]'));
    }

    #[TestDox('Rascunho que vira Voto simples passa a um voto por unidade, porque a etapa do peso some')]
    public function testVirarSimplesTiraAFracao(): void
    {
        $a = $this->rascunho(PesoDoVoto::Fracao);
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'fracao' => '0.500000']);
        $this->client->request('POST', '/voto/assembleias/' . $a->getId() . '/editar', ['cenario' => 'simples'] + $this->valoresDaEtapa1($a));

        self::assertSame(PesoDoVoto::Unidade, $this->ler((int) $a->getId())->getPeso());
    }

    #[TestDox('Escolher um rascunho na lista inclui as pautas nele, no fim, e não cria outra assembleia')]
    public function testEscolherRascunhoExistente(): void
    {
        $a = $this->rascunho();
        $contas = $this->pauta($a, 'Contas', ['descricao' => 'Fica']);
        $contas->definirParticipacao(null, null, ['Bloco A'], OrdemDasCandidaturas::Fixa, SigiloDoVoto::Aberto);
        $this->em->flush();
        AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'Já publicada'])->publicada()->create();

        $nova = $this->client->request('GET', '/voto/assembleias/nova');
        self::assertSame(['AGE do teste', 'Nova assembleia'], $nova->filter('select[name="rascunho"] > option')->each(static fn (Crawler $c): string => trim($c->text())), 'a publicada fica fora');
        self::assertSame('', $nova->filter('select[name="rascunho"] > option[selected]')->attr('value'));
        self::assertSame((int) $a->getId(), $this->criar(['rascunho' => (string) $a->getId(), 'titulo' => '', 'pauta_nova' => ['Obra', 'Regimento'], 'descricao' => 'Da obra']));

        $lida = $this->ler((int) $a->getId());
        self::assertSame(['Contas', 'Obra', 'Regimento'], $this->titulos($lida));
        self::assertSame(['Fica', 'Da obra', null], $lida->getPautas()->map(static fn (PautaDaAssembleia $p): ?string => $p->getDescricao())->toArray());
        self::assertSame('AGE do teste', $lida->getTitulo());
        foreach ($lida->getPautas() as $pauta) {
            self::assertSame(['Bloco A'], $pauta->getGrupos(), 'as novas copiam os grupos e o sigilo da 1ª');
            self::assertSame(SigiloDoVoto::Aberto, $pauta->getSigilo());
        }
        self::assertSame(2, $this->quantas(), 'nenhuma assembleia nova');
    }

    #[TestDox('Rascunho de outro escritório, publicada ou sem permissão de editar: fora da lista, e o POST é recusado sem gravar')]
    public function testRascunhoProibidoERecusado(): void
    {
        $alheio = AssembleiaFactory::createOne(['titulo' => 'De outro escritório'])->_real();
        $publicada = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'Já publicada'])->publicada()->create()->_real();
        $deOutraEquipe = $this->rascunho();
        $fiscal = $this->usuario(false);
        $this->em->persist(new MembroDaEquipe($deOutraEquipe, PapelNaEquipe::Fiscal, 'Fiscal', null, '', $fiscal));
        $this->em->flush();
        $this->logarComTenant($this->client, $fiscal, $this->escritorio);

        $nova = $this->client->request('GET', '/voto/assembleias/nova');
        self::assertSame(['Nova assembleia (primeira desta conta)'], $nova->filter('select[name="rascunho"] > option')->each(static fn (Crawler $c): string => trim($c->text())));
        $valores = $nova->selectButton('Continuar')->form()->getPhpValues();
        foreach ([$alheio, $publicada, $deOutraEquipe] as $proibida) {
            $tela = $this->client->request('POST', '/voto/assembleias/nova', ['rascunho' => (string) $proibida->getId(), 'pauta_nova' => ['Invasora']] + $valores);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('não recebe mais pautas', $tela->filter('.voto-erro')->text());
            self::assertSame('Invasora', $tela->filter('[data-voto-primeira-pauta]')->attr('value'), 'o que foi digitado volta');
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM voto.assembleia_pauta WHERE titulo = 'Invasora'"));
    }

    #[TestDox('Etapa 1: os campos do sistema que o desenho não mostra ficam em "Mais opções", fechado, e continuam gravando')]
    public function testMaisOpcoesGuardaOsCamposDoSistema(): void
    {
        $nova = $this->client->request('GET', '/voto/assembleias/nova');
        $mais = $nova->filter('.vG2 > details[data-voto-mais-opcoes]:not([open])');
        self::assertCount(1, $mais);
        foreach (['cnpj', 'simulacao', 'rotulo_unidade', 'rotulo_bloco', 'link_sala_virtual', 'link_da_gravacao'] as $campo) {
            self::assertCount(1, $mais->filter('[name="' . $campo . '"]'), $campo);
        }
        self::assertSame(
            ['Informe a entidade.', 'Informe o nome da 1ª pauta.', 'Dê um nome a cada pauta ou remova a linha em branco.'],
            $nova->filter('[data-voto-falta]')->each(static fn (Crawler $c): string => (string) $c->attr('data-voto-falta')),
            'as frases do campo que falta (a terceira é da linha de pauta que o botão acrescenta)',
        );
        $id = $this->criar(['rotulo_unidade' => 'Matrícula', 'link_sala_virtual' => 'https://meet.google.com/abc', 'simulacao' => '1']);
        $a = $this->ler($id);
        self::assertSame('Matrícula', $a->getRotuloUnidade());
        self::assertSame('https://meet.google.com/abc', $a->getLinkSalaVirtual());
        self::assertTrue($a->isSimulacao());
    }

    #[TestDox('Revisão: 1ª pauta, outras pautas, sigilo, quando e acesso, cada uma levando à etapa certa')]
    public function testRevisaoMostraAsLinhasNovas(): void
    {
        $a = $this->rascunho();
        $this->pauta($a, 'Contas');
        $this->pauta($a, 'Obra');
        $pagina = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/publicar');
        $linhas = [];
        $pagina->filter('.voto-revisao-quadro')->first()->filter('.voto-revisao-linha')->each(static function (Crawler $c) use (&$linhas): void {
            $linhas[trim($c->filter('span')->text())] = [trim($c->filter('b')->text()), (string) $c->filter('a')->attr('href')];
        });
        $base = '/voto/assembleias/' . $a->getId();
        self::assertSame(['Contas', $base . '/editar'], $linhas['1ª pauta']);
        self::assertSame(['Obra', $base . '/editar'], $linhas['Já nesta assembleia']);
        self::assertSame(['Secreto', $base . '/passo/2'], $linhas['Sigilo']);
        self::assertSame(['Conduzida pela mesa', $base . '/passo/2'], $linhas['Quando']);
        self::assertSame(['Um voto por eleitor', $base . '/passo/2'], $linhas['Peso do voto']);
        self::assertSame(['Pelo link ou QR Code de cada unidade', $base . '/unidades'], $linhas['Acesso']);
    }

    /**
     * Envia a etapa 1 de uma assembleia nova e devolve o id para onde ela levou.
     *
     * @param array<string, mixed> $campos
     */
    private function criar(array $campos): int
    {
        $valores = $this->client->request('GET', '/voto/assembleias/nova')->selectButton('Continuar')->form()->getPhpValues();
        $this->client->request('POST', '/voto/assembleias/nova', $campos + ['titulo' => 'AGE criada'] + $valores);
        self::assertSame(1, preg_match('#/voto/assembleias/(\d+)/passo/2$#', (string) $this->client->getResponse()->headers->get('Location'), $m), (string) $this->client->getResponse()->getStatusCode());

        return (int) $m[1];
    }

    /** @return array<string, mixed> */
    private function valoresDaEtapa1(Assembleia $a): array
    {
        return $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/editar')->selectButton('Continuar')->form()->getPhpValues();
    }

    private function rascunho(PesoDoVoto $peso = PesoDoVoto::Unidade): Assembleia
    {
        return AssembleiaFactory::createOne(['tenant' => $this->escritorio, 'titulo' => 'AGE do teste', 'peso' => $peso])->_real();
    }

    /** @param array{quorumPrimeira?: string, descricao?: string} $campos */
    private function pauta(Assembleia $a, string $titulo, array $campos = []): PautaDaAssembleia
    {
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $a, 'titulo' => $titulo])->comOpcoesPadrao()->create()->_real();
        if (isset($campos['descricao'])) {
            $pauta->editar($titulo, $campos['descricao']);
        }
        if (isset($campos['quorumPrimeira'])) {
            (new \ReflectionProperty(PautaDaAssembleia::class, 'quorumPrimeira'))->setValue($pauta, $campos['quorumPrimeira']);
        }
        $this->em->flush();

        return $pauta;
    }

    private function ler(int $id): Assembleia
    {
        $this->em->clear();

        return $this->em->find(Assembleia::class, $id) ?? self::fail('a assembleia sumiu');
    }

    /** @return list<string> */
    private function titulos(Assembleia $a): array
    {
        return array_values($a->getPautas()->map(static fn (PautaDaAssembleia $p): string => $p->getTitulo())->toArray());
    }

    /** @return array<string, mixed> a assembleia, as pautas e as opções como estão no banco */
    private function fotografia(int $id): array
    {
        $banco = $this->em->getConnection();

        return [
            'assembleia' => $banco->fetchAssociative('SELECT * FROM voto.assembleia WHERE id = ?', [$id]),
            'pautas' => $banco->fetchAllAssociative('SELECT * FROM voto.assembleia_pauta WHERE assembleia_id = ? ORDER BY id', [$id]),
            'opcoes' => $banco->fetchAllAssociative('SELECT o.* FROM voto.assembleia_opcao o JOIN voto.assembleia_pauta p ON p.id = o.pauta_id WHERE p.assembleia_id = ? ORDER BY o.id', [$id]),
        ];
    }

    private function quantas(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM voto.assembleia WHERE tenant_id = ?', [$this->escritorio->getId()]);
    }

    /** `administracao`: perfil de sistema (primário); senão, colega com o módulo `voto`. */
    private function usuario(bool $administracao): User
    {
        $user = UserFactory::createOne(['fullName' => 'Pessoa ' . uniqid(), 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil ' . uniqid())->setIsSystem($administracao);
        $this->em->persist($papel);
        if (!$administracao) {
            $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.voto.view']);
            if (null === $permissao) {
                $permissao = (new Permission())->setCode('modules.voto.view')->setDescription('Acesso ao módulo Voto (eleições e votações)')->setGroup('modules');
                $this->em->persist($permissao);
            }
            $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
            $this->em->persist($concessao);
            $papel->getTenantRolePermissions()->add($concessao);
        }
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }
}
