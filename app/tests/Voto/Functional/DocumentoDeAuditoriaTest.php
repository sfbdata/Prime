<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Master\Entity\RecursoEstado;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\RelatorioDaAssembleiaController;
use App\Voto\DTO\DocumentoDeAuditoria;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\LiberacaoDoVoto;
use App\Voto\Entity\MembroDaEquipe;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\ParticipacaoNaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\CenarioDaAssembleia;
use App\Voto\Enum\PapelNaEquipe;
use App\Voto\Repository\OpcaoDaPautaRepository;
use App\Voto\Service\PdfDoDocumentoDeAuditoria;
use App\Voto\UseCase\GerarDocumentoDeAuditoriaUseCase;
use App\Voto\UseCase\RegistrarAuditoriaDaRelacaoDeVotantesUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;
use Zenstruck\Foundry\Test\Factories;

/**
 * Documento de auditoria de uma pauta (menu da linha do Acompanhar, decisões 08/12 "Voto lote 3"): PDF só com quem
 * votou (nome, identificação, faixa horária e comprovante BJV) e o código BJA; nunca o voto, IP, aparelho ou
 * localização. Só para quem vê a relação de votantes (403 para o conselho), 404 fora do escritório ou sem lista de
 * votantes, aviso para a pauta que espera a mesa; cada emissão vai para o audit_log.
 */
#[CoversClass(RelatorioDaAssembleiaController::class)]
#[CoversClass(GerarDocumentoDeAuditoriaUseCase::class)]
#[CoversClass(PdfDoDocumentoDeAuditoria::class)]
#[CoversClass(DocumentoDeAuditoria::class)]
#[Group('voto')]
final class DocumentoDeAuditoriaTest extends JusPrimeWebTestCase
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
        $this->escritorio = $this->escritorioLiberado();
    }

    #[TestDox('Comissão baixa o PDF como anexo e a emissão vai para o audit_log, só com ids')]
    public function testComissaoBaixaOPdf(): void
    {
        [$assembleia, $pauta] = $this->assembleiaComPautaAberta(CenarioDaAssembleia::Condominio);
        $this->unidade($assembleia, 'Ana', '101', $pauta);
        $this->entrar($this->colega());

        $this->client->request('GET', $this->url($assembleia, $pauta));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertResponseHeaderSame('Content-Disposition', 'attachment; filename="auditoria-pauta-' . $pauta->getId() . '.pdf"');
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());
        $changes = $this->em->getConnection()->fetchOne(
            'SELECT changes FROM audit_log WHERE action = ? AND tenant_id = ?',
            [RegistrarAuditoriaDaRelacaoDeVotantesUseCase::ACAO_DOCUMENTO, $this->escritorio->getId()],
        );
        self::assertIsString($changes);
        self::assertSame(
            ['evento' => 'Documento de auditoria emitido', 'assembleia_id' => $assembleia->getId(), 'pauta_ids' => [$pauta->getId()]],
            json_decode($changes, true),
        );
    }

    #[TestDox('Só quem votou entra, em ordem de nome, com a hora reduzida à hora cheia, o BJV de cada um e o BJA do documento')]
    public function testConteudoSoComQuemVotou(): void
    {
        [$assembleia, $pauta] = $this->assembleiaComPautaAberta(CenarioDaAssembleia::Condominio);
        $ana = $this->unidade($assembleia, 'Ana Souza', '102', $pauta, new \DateTimeImmutable('2026-12-09 14:37:21'));
        // O voto da Ana existe de verdade (opção com rótulo reconhecível e contador somado, pauta secreta): não pode vazar.
        $secreta = new OpcaoDaPauta($pauta, 3, 'Opção Xyzzy');
        $this->em->persist($secreta);
        $this->em->flush();
        static::getContainer()->get(OpcaoDaPautaRepository::class)->somarVotos([$secreta], $ana->pesoDoVoto(), $pauta);
        $this->unidade($assembleia, 'Álvaro Lima', '101', $pauta, new \DateTimeImmutable('2026-12-09 15:05:00'));
        $this->unidade($assembleia, 'Beto Não Votou', '103');
        $this->unidade($assembleia, 'Carla Inapta', '104', apta: false);
        $ator = $this->colega();

        $documento = static::getContainer()->get(GerarDocumentoDeAuditoriaUseCase::class)
            ->executar($this->escritorio, (int) $assembleia->getId(), (int) $pauta->getId(), $ator, 'Equipe Teste');

        self::assertSame(3, $documento->aptos, 'as unidades aptas da pauta');
        self::assertSame(2, $documento->votaram());
        self::assertSame(['Álvaro Lima', 'Ana Souza'], array_map(static fn ($v): string => $v->nome, $documento->votantes));
        self::assertSame('14:00', $documento->votantes[1]->faixa->format('H:i'), 'hora cheia, nunca o minuto do voto');
        foreach ($documento->votantes as $votante) {
            self::assertMatchesRegularExpression('/^BJV-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}$/', $votante->comprovante);
        }
        self::assertMatchesRegularExpression('/^BJA-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}$/', $documento->codigo);
        self::assertSame('Equipe Teste', $documento->emitidoPor);

        $html = static::getContainer()->get(Environment::class)->render('voto/assembleia/documento_auditoria_pdf.html.twig', ['documento' => $documento, 'logo' => null]);
        self::assertStringContainsString($documento->codigo, $html);
        self::assertStringContainsString('Álvaro Lima', $html);
        self::assertStringNotContainsString('Beto Não Votou', $html, 'quem não votou não entra');
        // Sem a hora da emissão, que é a do relógio e pode ser 14:37 de verdade.
        $semEmissao = str_replace($documento->emitidoEm->format('d/m/Y H:i:s'), '', $html, $emissoes);
        self::assertSame(1, $emissoes);
        self::assertStringNotContainsString('14:37', $semEmissao, 'nunca o minuto do voto');
        self::assertStringNotContainsString('Xyzzy', $html, 'nunca a opção votada');
        self::assertStringNotContainsString('Xyzzy', var_export($documento, true), 'nem no DTO');
    }

    #[TestDox('BJA: o mesmo para os mesmos votantes e outro quando entra mais um votante')]
    public function testCodigoDeAuditoriaDeterministico(): void
    {
        [$assembleia, $pauta] = $this->assembleiaComPautaAberta(CenarioDaAssembleia::Condominio);
        $this->unidade($assembleia, 'Ana', '101', $pauta, new \DateTimeImmutable('2026-12-09 10:10:00'));
        $this->unidade($assembleia, 'Beto', '102');
        $ator = $this->colega();
        $gerar = static::getContainer()->get(GerarDocumentoDeAuditoriaUseCase::class);
        $emitir = fn (): string => $gerar->executar($this->escritorio, (int) $assembleia->getId(), (int) $pauta->getId(), $ator, 'Equipe')->codigo;

        $primeiro = $emitir();
        self::assertSame($primeiro, $emitir(), 'refazer com os mesmos dados dá o mesmo código');
        $this->unidade($assembleia, 'Carla', '103', $pauta, new \DateTimeImmutable('2026-12-09 10:20:00'));
        self::assertNotSame($primeiro, $emitir(), 'outro votante, outro código');
        self::assertSame(3, $this->emissoes(), 'cada emissão registrada');
    }

    #[TestDox('403 para o conselho (não vê a relação) e o item some do menu dele')]
    public function testConselhoRecebe403(): void
    {
        [$assembleia, $pauta] = $this->assembleiaComPautaAberta(CenarioDaAssembleia::Condominio);
        $this->unidade($assembleia, 'Ana', '101', $pauta);
        $comissao = $this->colega();
        $conselho = $this->colega();
        $this->em->persist(new MembroDaEquipe($assembleia, PapelNaEquipe::Comissao, 'Presidência', null, '', $comissao));
        $this->em->persist(new MembroDaEquipe($assembleia, PapelNaEquipe::Conselho, 'Conselho', null, '', $conselho));
        $this->em->flush();

        $this->entrar($conselho);
        $this->client->request('GET', $this->url($assembleia, $pauta));
        self::assertResponseStatusCodeSame(403);
        $aba = $this->client->request('GET', '/voto?aba=aco');
        self::assertCount(0, $aba->filter('[data-voto-documento-auditoria]'));

        $this->entrar($comissao);
        $aba = $this->client->request('GET', '/voto?aba=aco');
        $item = $aba->filter('.voto-aco-linha[data-voto-menu-linha] > .vKw[data-voto-menu] > .vKm > a[role="menuitem"][data-voto-documento-auditoria]');
        self::assertCount(1, $item);
        self::assertSame('Documento de auditoria', trim($item->text()));
        self::assertStringEndsWith($this->url($assembleia, $pauta), (string) $item->attr('href'));
        self::assertNull($item->attr('target'), 'download na mesma janela, sem abrir aba vazia');
        self::assertCount(1, $item->filter('i.bi-file-earmark-pdf'));
        self::assertSame(0, $this->emissoes(), 'abrir a aba não emite nada');
    }

    #[TestDox('Encerrada e cancelada: fora do Acompanhar; a Gestão leva Lista de aptos, Assistir, Lista nominal e Documento de auditoria, e o conselho só vê Assistir')]
    public function testEncerradaLevaOsItensParaAGestao(): void
    {
        [$assembleia, $encerrada] = $this->assembleiaComPautaAberta(CenarioDaAssembleia::Condominio);
        $cancelada = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia, 'ordem' => 2, 'titulo' => 'Obra'])->comOpcoesPadrao()->aberta()->create()->_real();
        $this->unidade($assembleia, 'Ana', '101', $encerrada);
        $encerrada->encerrar('Mesa', 'Fim');
        $cancelada->cancelar('Erro na pauta', 'Mesa');
        $comissao = $this->colega();
        $conselho = $this->colega();
        $this->em->persist(new MembroDaEquipe($assembleia, PapelNaEquipe::Comissao, 'Presidência', null, '', $comissao));
        $this->em->persist(new MembroDaEquipe($assembleia, PapelNaEquipe::Conselho, 'Conselho', null, '', $conselho));
        $this->em->flush();
        $menu = fn (PautaDaAssembleia $p): Crawler => $this->client->request('GET', '/voto?aba=ges')
            ->filter('#pauta-' . $p->getId() . ' > .voto-pauta-topo > .vKw > .vKm > a[role="menuitem"]');
        $rotulos = static fn (Crawler $itens): array => $itens->each(static fn (Crawler $c): string => trim($c->text()));

        $this->entrar($comissao);
        self::assertCount(0, $this->client->request('GET', '/voto?aba=aco')->filter('.voto-aco-linha'));
        foreach ([$encerrada, $cancelada] as $pauta) {
            $itens = $menu($pauta);
            self::assertSame(['Lista de aptos desta votação', 'Assistir ao vivo', 'Lista nominal', 'Documento de auditoria'], $rotulos($itens));
            self::assertStringEndsWith($this->url($assembleia, $pauta), (string) $itens->eq(3)->attr('href'));
        }
        $this->client->request('GET', $this->url($assembleia, $encerrada));
        self::assertResponseIsSuccessful();

        $this->entrar($conselho);
        self::assertSame(['Assistir ao vivo'], $rotulos($menu($encerrada)), 'conselho não vê a relação de votantes');
        self::assertSame(['Assistir ao vivo'], $rotulos($menu($cancelada)));
    }

    #[TestDox('Cenário sem lista de votantes, outro escritório e pauta de outra assembleia: 404, sem audit_log')]
    public function testForaDoAlcanceDa404(): void
    {
        [$classe, $pautaDaClasse] = $this->assembleiaComPautaAberta(CenarioDaAssembleia::Classe);
        [$assembleia] = $this->assembleiaComPautaAberta(CenarioDaAssembleia::Condominio);
        [, $pautaDaOutra] = $this->assembleiaComPautaAberta(CenarioDaAssembleia::Condominio);
        $estrangeiro = TenantFactory::createOne(['name' => 'Outro Voto ' . uniqid()])->_real();
        $deFora = AssembleiaFactory::new(['tenant' => $estrangeiro, 'cenario' => CenarioDaAssembleia::Condominio])->publicada()->create()->_real();
        $pautaDeFora = PautaDaAssembleiaFactory::new(['assembleia' => $deFora])->comOpcoesPadrao()->aberta()->create()->_real();
        $this->entrar($this->colega());

        $this->client->request('GET', $this->url($classe, $pautaDaClasse));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->url($assembleia, $pautaDaOutra));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->url($deFora, $pautaDeFora));
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->emissoes());
    }

    #[TestDox('Pauta que espera a mesa: volta ao Acompanhar com o aviso, sem audit_log; no menu o item fica indisponível')]
    public function testPautaQueEsperaAMesaAvisa(): void
    {
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio, 'cenario' => CenarioDaAssembleia::Condominio])->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create()->_real();
        $this->unidade($assembleia, 'Ana', '101');
        $this->entrar($this->colega());

        $aba = $this->client->request('GET', '/voto?aba=aco');
        $linha = $aba->filter('[data-pauta="' . $pauta->getId() . '"]');
        self::assertCount(0, $linha->filter('[data-voto-documento-auditoria]'));
        self::assertContains('Documento de auditoria', $linha->filter('.vKm > button[role="menuitem"][data-voto-indisponivel]')->each(static fn (Crawler $c): string => trim($c->text())));

        $this->client->request('GET', $this->url($assembleia, $pauta));
        self::assertResponseRedirects('/voto?aba=aco');
        $tela = $this->client->followRedirect();
        self::assertStringContainsString(GerarDocumentoDeAuditoriaUseCase::PAUTA_NAO_ABERTA, $tela->text());
        self::assertSame(0, $this->emissoes());
    }

    private function emissoes(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ? AND tenant_id = ?', [RegistrarAuditoriaDaRelacaoDeVotantesUseCase::ACAO_DOCUMENTO, $this->escritorio->getId()]);
    }

    private function url(Assembleia $assembleia, PautaDaAssembleia $pauta): string
    {
        return '/voto/assembleias/' . $assembleia->getId() . '/relatorio/pautas/' . $pauta->getId() . '/auditoria.pdf';
    }

    private function escritorioLiberado(): Tenant
    {
        $escritorio = TenantFactory::createOne(['name' => 'Auditoria do Voto ' . uniqid()])->_real();
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'voto']);
        if (null !== $estado) {
            $estado->reativar(null, new \DateTimeImmutable());
        }
        $liberacao = new LiberacaoDoVoto($escritorio);
        $liberacao->liberar();
        $this->em->persist($liberacao);
        $this->em->flush();

        return $escritorio;
    }

    /** @return array{0: Assembleia, 1: PautaDaAssembleia} */
    private function assembleiaComPautaAberta(CenarioDaAssembleia $cenario): array
    {
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio, 'cenario' => $cenario, 'titulo' => 'AGO ' . uniqid()])->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia, 'titulo' => 'Contas'])->comOpcoesPadrao()->aberta()->create()->_real();

        return [$assembleia, $pauta];
    }

    private function unidade(Assembleia $assembleia, string $nome, string $identificacao, ?PautaDaAssembleia $votouEm = null, ?\DateTimeImmutable $quando = null, bool $apta = true): UnidadeDaAssembleia
    {
        $fabrica = UnidadeDaAssembleiaFactory::new();
        $unidade = ($apta ? $fabrica : $fabrica->inapta())->create(['assembleia' => $assembleia, 'responsavel' => $nome, 'identificacao' => $identificacao, 'bloco' => 'A'])->_real();
        if (null !== $votouEm) {
            $this->em->persist(new ParticipacaoNaPauta($unidade, $votouEm, $quando ?? new \DateTimeImmutable()));
            $this->em->flush();
        }

        return $unidade;
    }

    private function colega(): User
    {
        $user = UserFactory::createOne(['fullName' => 'Pessoa ' . uniqid(), 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil ' . uniqid())->setIsSystem(false);
        $this->em->persist($papel);
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.voto.view']);
        if (null === $permissao) {
            $permissao = (new Permission())->setCode('modules.voto.view')->setDescription('Acesso ao módulo Voto (eleições e votações)')->setGroup('modules');
            $this->em->persist($permissao);
        }
        $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
        $this->em->persist($concessao);
        $papel->getTenantRolePermissions()->add($concessao);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }
}
