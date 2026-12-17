<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Voto\DTO\PresencaPorPauta;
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
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\LiberacaoDoVoto;
use App\Voto\Entity\MembroDaEquipe;
use App\Voto\Entity\ParticipacaoNaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\CenarioDaAssembleia;
use App\Voto\Enum\FormatoDaMinuta;
use App\Voto\Enum\PapelNaEquipe;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Service\PresentesDaAssembleia;
use App\Voto\Service\SeloDeIntegridadeDaAssembleia;
use App\Voto\UseCase\GerarListaDePresencaUseCase;
use App\Voto\UseCase\GerarNovoLinkDaUnidadeUseCase;
use App\Voto\UseCase\ObterAtaDaAssembleiaUseCase;
use App\Voto\UseCase\ObterUnidadesDaAssembleiaUseCase;
use App\Voto\UseCase\RegistrarAuditoriaDaRelacaoDeVotantesUseCase;
use App\Voto\UseCase\RegistrarPresencaUseCase;
use App\Voto\UseCase\ValidarListaDePresencaUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * A presença registrada pela cédula na lista de presença, na ata e na tela de unidades (spec
 * docs/specs/voto-presenca-1612.md, seções 8 a 11). Sem nenhuma presença registrada, tudo sai como antes dela.
 */
#[CoversClass(PresentesDaAssembleia::class)]
#[CoversClass(GerarListaDePresencaUseCase::class)]
#[CoversClass(ValidarListaDePresencaUseCase::class)]
#[CoversClass(ObterAtaDaAssembleiaUseCase::class)]
#[CoversClass(ObterUnidadesDaAssembleiaUseCase::class)]
#[Group('voto')]
final class PresencaNosDocumentosTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;
    private User $gestor;
    private Assembleia $assembleia;
    private PautaDaAssembleia $contas;
    private PautaDaAssembleia $obras;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'voto'])?->reativar(null, new \DateTimeImmutable());
        $this->escritorio = TenantFactory::createOne(['name' => 'Documentos da presença ' . uniqid()])->_real();
        $liberacao = new LiberacaoDoVoto($this->escritorio);
        $liberacao->liberar();
        $this->em->persist($liberacao);
        $this->gestor = $this->colega();
        $this->assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio, 'cenario' => CenarioDaAssembleia::Condominio, 'titulo' => 'AGO', 'entidadeNome' => 'Condomínio Jardim'])->publicada()->create()->_real();
        $this->contas = $this->pauta('Contas de 2026', 1);
        $this->obras = $this->pauta('Obras do bloco B', 2, ['B']);
        $this->em->flush();
    }

    #[TestDox('Lista: quem só esteve presente entra, "Votaram em cada pauta" conta só os presentes que a pauta aceita, sem hora')]
    public function testListaComPresenca(): void
    {
        $this->unidade('Ana Votou', '1', 'A', votouEm: [$this->contas]);
        $this->unidade('Beto Presente', '2', 'A', presente: true);
        $this->unidade('Caio Presente', '3', 'B', presente: true, votouEm: [$this->obras]);
        $this->unidade('Dora Ausente', '4', 'A');

        $texto = $this->textoDaLista();

        foreach (['ANA VOTOU', 'BETO PRESENTE', 'CAIO PRESENTE'] as $nome) {
            self::assertSame(1, substr_count($texto, $nome), $nome);
        }
        self::assertStringNotContainsString('DORA', $texto);
        self::assertStringContainsString('Votaram em cada pauta|Contas de 2026: 1 de 3 presentes votou.|Obras do bloco B: 1 de 1 presente votou.', $texto);
        self::assertStringContainsString('a partir do registro eletrônico de presença e de votação, com 3 participantes', $texto);
        self::assertStringContainsString('presença e votação eletrônicas', $texto);
        // Conta as horas em vez de procurar 19:05: a da abertura, a da faixa PARCIAL e a da emissão saem do relógio e podem ser essa de verdade.
        self::assertSame(3, preg_match_all('/\d{2}:\d{2}/', $texto), 'só as horas da abertura, da faixa e da emissão: a da presença não sai');
    }

    #[TestDox('Sem presença registrada a lista é a de antes: só quem votou, sem a seção nova e com os textos antigos')]
    public function testListaSemPresenca(): void
    {
        $this->unidade('Ana Votou', '1', 'A', votouEm: [$this->contas]);
        $this->unidade('Dora Ausente', '4', 'A');

        $texto = $this->textoDaLista();

        self::assertStringNotContainsString('DORA', $texto);
        self::assertStringNotContainsString('Votaram em cada pauta', $texto);
        self::assertStringContainsString('a partir do registro eletrônico da votação, com 1 participante.', $texto);
        self::assertStringContainsString('a participação se deu por votação eletrônica na plataforma', $texto);
        self::assertSame([], static::getContainer()->get(PresentesDaAssembleia::class)->porPauta($this->assembleia));
    }

    #[TestDox('Ninguém presente: a recusa fala em presença, não em voto')]
    public function testNinguemPresente(): void
    {
        $this->unidade('Dora Ausente', '4', 'A');

        $this->expectExceptionMessage('Ninguém está presente ainda: a lista de presença sai depois da primeira presença.');
        $this->textoDaLista();
    }

    #[TestDox('Lista final já emitida: presença tardia e novo link não mudam a lista, e o código segue sem mudança')]
    public function testListaFinalNaoMuda(): void
    {
        $presente = $this->unidade('Beto Presente', '2', 'A', presente: true);
        $ausente = $this->unidade('Dora Ausente', '4', 'A');
        $this->unidade('Ana Votou', '1', 'A', votouEm: [$this->contas]);
        $this->encerrarTudo();
        $codigo = $this->codigoDaLista();

        $tarde = static::getContainer()->get(RegistrarPresencaUseCase::class)->executar(UnidadeDaAssembleiaFactory::tokenDe($ausente));
        static::getContainer()->get(GerarNovoLinkDaUnidadeUseCase::class)->executar($this->escritorio, (int) $this->assembleia->getId(), (int) $presente->getId());

        self::assertFalse($tarde->registrada);
        $conferida = static::getContainer()->get(ValidarListaDePresencaUseCase::class)->executar($codigo);
        self::assertSame([false, 2, false], [$conferida?->parcial, $conferida?->participantes, $conferida?->mudou]);
    }

    #[TestDox('Lista parcial: um voto novo de quem já estava presente muda os números da pauta, e a conferência acusa')]
    public function testNumerosPorPautaEntramNoCodigo(): void
    {
        $beto = $this->unidade('Beto Presente', '2', 'A', presente: true);
        $codigo = $this->codigoDaLista();
        self::assertFalse(static::getContainer()->get(ValidarListaDePresencaUseCase::class)->executar($codigo)?->mudou);

        $this->em->persist(new ParticipacaoNaPauta($beto, $this->contas, new \DateTimeImmutable()));
        $this->em->flush();

        self::assertTrue(static::getContainer()->get(ValidarListaDePresencaUseCase::class)->executar($codigo)?->mudou);
    }

    #[TestDox('Ata: totais para todos; nomes só com a assembleia terminada e para quem vê a relação, sem hora, com trilha')]
    public function testAta(): void
    {
        $this->unidade('Zeca Presente', '2', 'A', presente: true);
        $this->unidade('Ana Votou', '1', 'A', votouEm: [$this->contas]);
        $this->unidade('Dora Ausente', '4', 'A');
        $this->unidade('', '5', 'A', presente: true);
        $conselheiro = $this->colega();
        $this->em->persist(new MembroDaEquipe($this->assembleia, PapelNaEquipe::Comissao, 'Presidência', null, '', $this->gestor));
        $this->em->persist(new MembroDaEquipe($this->assembleia, PapelNaEquipe::Conselho, 'Conselho', null, '', $conselheiro));
        $this->em->flush();

        $emAndamento = $this->ata($this->gestor);
        self::assertStringContainsString('Presentes: 3 de 4 unidades aptas.', $emAndamento->filter('[data-voto-ata-presentes]')->text());
        self::assertStringContainsString('Contas de 2026: 1 de 3 presentes votou.', $emAndamento->filter('[data-voto-ata-presentes]')->text());
        self::assertStringContainsString('consideram as unidades que votaram nela.', $emAndamento->filter('[data-voto-ata-presentes]')->text());
        self::assertCount(0, $emAndamento->filter('[data-voto-ata-presentes-nomes]'), 'ainda não terminou');

        $this->encerrarTudo();
        $antes = $this->emissoes();
        $ata = $this->ata($this->gestor);
        self::assertSame(['Ana Votou', 'Zeca Presente', 'Não informado'], $ata->filter('[data-voto-ata-presentes-nomes] tbody tr > td:first-child')->each(static fn ($td): string => $td->text()));
        self::assertStringNotContainsString('19:05', $ata->filter('[data-voto-ata-presentes]')->text());
        self::assertSame($antes + 1, $this->emissoes());
        self::assertCount(1, $ata->filter('[data-voto-ata-presentes] ~ .voto-ata-pauta#pauta-' . $this->contas->getId()), 'antes das deliberações');

        $doConselho = $this->ata($conselheiro);
        self::assertCount(1, $doConselho->filter('[data-voto-ata-presentes]'), 'os totais saem');
        self::assertCount(0, $doConselho->filter('[data-voto-ata-presentes-nomes]'));
        self::assertStringNotContainsString('Zeca', $doConselho->filter('body')->text());
        self::assertSame($antes + 1, $this->emissoes(), 'sem nome não há emissão na trilha');
    }

    #[TestDox('Ata só com os nomes dos presentes (todas as votações canceladas) também grava a trilha')]
    public function testAtaSoComPresentesGravaATrilha(): void
    {
        $this->unidade('Zeca Presente', '2', 'A', presente: true);
        $this->obras->cancelar('Pauta errada', 'Mesa');
        $this->contas->cancelar('Pauta errada', 'Mesa');
        $this->em->flush();

        self::assertSame('Zeca Presente', $this->ata($this->gestor)->filter('[data-voto-ata-presentes-nomes] tbody td')->first()->text());
        self::assertSame(1, $this->emissoes());
        $lista = $this->textoDaLista();
        self::assertStringContainsString('ZECA PRESENTE', $lista);
        self::assertStringContainsString('registro eletrônico de presença e de votação', $lista);
        self::assertStringNotContainsString('Votaram em cada pauta', $lista);
    }

    #[TestDox('Sem presença registrada, ata e minuta não têm a seção')]
    public function testAtaSemPresenca(): void
    {
        $this->unidade('Ana Votou', '1', 'A', votouEm: [$this->contas]);

        self::assertCount(0, $this->ata($this->gestor)->filter('[data-voto-ata-presentes]'));
        $ata = static::getContainer()->get(ObterAtaDaAssembleiaUseCase::class)->executar($this->escritorio, (int) $this->assembleia->getId(), 'Mesa', comVotantes: false);
        self::assertNull($ata->presentes);
    }

    #[TestDox('Minuta: só os totais, antes das deliberações, nunca nomes; a de uma pauta traz só a linha dela')]
    public function testMinuta(): void
    {
        $this->unidade('Zeca Presente', '2', 'B', presente: true, votouEm: [$this->contas]);
        $this->encerrarTudo();
        $ata = static::getContainer()->get(ObterAtaDaAssembleiaUseCase::class)->executar($this->escritorio, (int) $this->assembleia->getId(), 'Mesa', comVotantes: false);

        $corpo = static::getContainer()->get('twig')->render('voto/assembleia/_minuta_ata_corpo.html.twig', ['ata' => $ata, 'marca' => '']);

        self::assertStringContainsString('<p>Presentes: 1 de 1 unidade apta.</p>', $corpo);
        self::assertMatchesRegularExpression('#<h2>Ordem do dia</h2>.*<h2>Presentes</h2>.*<h2>Deliberações</h2>#s', $corpo);
        self::assertStringNotContainsString('Zeca', $corpo);
        self::assertSame([], $ata->presentes?->nomes);
        self::assertSame(['Obras do bloco B'], array_column($ata->soComAPauta((int) $this->obras->getId())->presentes->porPauta ?? [], 'pauta'));
    }

    #[TestDox('Incluída depois de uma pauta encerrada: conta nos presentes, mas não no "Votaram" da pauta que já tinha encerrado')]
    public function testIncluidaDepoisDeUmaPautaEncerrada(): void
    {
        $this->unidade('Ana Votou', '1', 'A', presente: true, votouEm: [$this->contas]);
        $this->contas->encerrar('Mesa', 'Fim');
        $nova = $this->unidade('Nilo Chegou', '9', 'B', presente: true);
        $this->em->refresh($this->assembleia);
        $this->assembleia->registrarInclusao($nova, Assembleia::VERSAO_DA_ABERTURA, 'Faltou na lista', 'Mesa', new \DateTimeImmutable());
        $this->em->flush();

        $linhas = static::getContainer()->get(PresentesDaAssembleia::class)->porPauta($this->assembleia);
        self::assertSame([[1, 1], [0, 1]], array_map(static fn (PresencaPorPauta $p): array => [$p->votaram, $p->presentes], $linhas));

        $ata = $this->ata($this->gestor);
        self::assertStringContainsString('Presentes: 2 de 2 unidades aptas.', $ata->filter('[data-voto-ata-presentes]')->text());
        self::assertCount(1, $ata->filter('[data-voto-ata-presentes] ~ .voto-ata-pauta ~ [data-voto-ata-inclusoes]'), 'Presentes, deliberações e só depois as inclusões');
    }

    #[TestDox('Unidades: "Abriu o link" para a equipe; "Presente" e o total, sem hora, só para quem vê a relação de votantes')]
    public function testTelaDeUnidades(): void
    {
        $beto = $this->unidade('Beto Presente', '2', 'A', presente: true);
        $ana = $this->unidade('Ana Votou', '1', 'A', votouEm: [$this->contas]);
        $this->unidade('Dora Ausente', '4', 'A');
        $this->em->getConnection()->executeStatement("UPDATE voto.assembleia_unidade SET link_aberto_em = '2026-12-16 18:50:00' WHERE id = ?", [$beto->getId()]);
        $this->em->refresh($beto);
        $conselheiro = $this->colega();
        $this->em->persist(new MembroDaEquipe($this->assembleia, PapelNaEquipe::Comissao, 'Presidência', null, '', $this->gestor));
        $this->em->persist(new MembroDaEquipe($this->assembleia, PapelNaEquipe::Conselho, 'Conselho', null, '', $conselheiro));
        $this->em->flush();
        $url = '/voto/assembleias/' . $this->assembleia->getId() . '/unidades';

        $this->logarComTenant($this->client, $this->gestor, $this->escritorio);
        $tela = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('Abriram o link: 1 · Presentes: 2', $tela->filter('[data-voto-presenca-resumo]')->text());
        self::assertSame('Abriu o link em 16/12 às 18:50.', $tela->filter('#unidade-' . $beto->getId() . ' [data-voto-link-aberto]')->text());
        self::assertStringContainsString('antivírus do e-mail', (string) $tela->filter('[data-voto-link-aberto]')->attr('title'));
        self::assertCount(1, $tela->filter('#unidade-' . $beto->getId() . ' [data-voto-presente]'));
        self::assertSame('Presente', $tela->filter('#unidade-' . $ana->getId() . ' [data-voto-presente]')->text(), 'quem votou está presente');
        self::assertCount(2, $tela->filter('[data-voto-presente]'));
        // Nas linhas das unidades, não na página: o resto dela pode mostrar a hora do relógio.
        foreach ([$ana, $beto] as $unidade) {
            self::assertStringNotContainsString('19:05', $tela->filter('#unidade-' . $unidade->getId())->outerHtml(), 'a hora da presença não sai');
        }

        $this->logarComTenant($this->client, $conselheiro, $this->escritorio);
        $tela = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('Abriram o link: 1', $tela->filter('[data-voto-presenca-resumo]')->text());
        self::assertCount(0, $tela->filter('[data-voto-presente]'));
    }

    #[TestDox('O selo de integridade é o mesmo com e sem presença registrada')]
    public function testSeloNaoMuda(): void
    {
        $ana = $this->unidade('Ana Votou', '1', 'A', votouEm: [$this->contas]);
        $this->encerrarTudo();
        $antes = $this->selo();

        $this->marcarPresente($ana);

        self::assertSame($antes, $this->selo());
    }

    private function selo(): string
    {
        $participacoes = array_map(static fn (ParticipacaoNaPauta $p): array => [
            'unidadeId' => (int) $p->getUnidade()->getId(), 'pautaId' => (int) $p->getPauta()->getId(), 'registradaEm' => $p->getRegistradaEm(),
        ], static::getContainer()->get(ParticipacaoNaPautaRepository::class)->listarNominalDaPauta($this->contas));

        return static::getContainer()->get(SeloDeIntegridadeDaAssembleia::class)->selar($this->assembleia, $participacoes)->selo;
    }

    private function ata(User $quem): \Symfony\Component\DomCrawler\Crawler
    {
        $this->logarComTenant($this->client, $quem, $this->escritorio);
        $tela = $this->client->request('GET', '/voto/assembleias/' . $this->assembleia->getId() . '/ata');
        self::assertResponseIsSuccessful();
        // O kernel limpa o EntityManager entre pedidos: as pautas voltam gerenciadas para o próximo passo.
        $this->assembleia = $this->em->find(Assembleia::class, $this->assembleia->getId()) ?? self::fail('sem assembleia');
        $this->contas = $this->em->find(PautaDaAssembleia::class, $this->contas->getId()) ?? self::fail('sem pauta');
        $this->obras = $this->em->find(PautaDaAssembleia::class, $this->obras->getId()) ?? self::fail('sem pauta');

        return $tela;
    }

    private function emissoes(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ? AND tenant_id = ?', [RegistrarAuditoriaDaRelacaoDeVotantesUseCase::ACAO, $this->escritorio->getId()]);
    }

    /** O texto da lista em Word, um parágrafo por "|". */
    private function textoDaLista(): string
    {
        $gerada = static::getContainer()->get(GerarListaDePresencaUseCase::class)->executar($this->escritorio, (int) $this->assembleia->getId(), $this->gestor, false, FormatoDaMinuta::Docx);
        $caminho = (string) tempnam(sys_get_temp_dir(), 'presenca');
        file_put_contents($caminho, $gerada->conteudo);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($caminho, \ZipArchive::RDONLY));
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML((string) $zip->getFromName('word/document.xml')));
        $zip->close();
        unlink($caminho);
        $partes = [];
        foreach ($dom->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'p') as $p) {
            if ('' !== $p->textContent) {
                $partes[] = $p->textContent;
            }
        }

        return implode('|', $partes);
    }

    private function codigoDaLista(): string
    {
        self::assertSame(1, preg_match('/BJL(?:-[0-9A-Z]{4}){8}/', $this->textoDaLista(), $achou));

        return $achou[0];
    }

    private function encerrarTudo(): void
    {
        foreach ([$this->contas, $this->obras] as $pauta) {
            $pauta->encerrar('Mesa', 'Fim da votação');
        }
        $this->em->flush();
    }

    /** @param list<string> $grupos */
    private function pauta(string $titulo, int $ordem, array $grupos = []): PautaDaAssembleia
    {
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $this->assembleia, 'titulo' => $titulo, 'ordem' => $ordem])->comOpcoesPadrao()->aberta()->create()->_real();
        (new \ReflectionProperty(PautaDaAssembleia::class, 'grupos'))->setValue($pauta, $grupos);

        return $pauta;
    }

    /** @param list<PautaDaAssembleia> $votouEm */
    private function unidade(string $nome, string $identificacao, string $bloco, bool $presente = false, array $votouEm = []): UnidadeDaAssembleia
    {
        $unidade = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $this->assembleia, 'responsavel' => $nome, 'identificacao' => $identificacao, 'bloco' => $bloco])->_real();
        foreach ($votouEm as $pauta) {
            $this->em->persist(new ParticipacaoNaPauta($unidade, $pauta, new \DateTimeImmutable()));
        }
        $this->em->flush();
        if ($presente) {
            $this->marcarPresente($unidade);
        }

        return $unidade;
    }

    private function marcarPresente(UnidadeDaAssembleia $unidade): void
    {
        $this->em->getConnection()->executeStatement("UPDATE voto.assembleia_unidade SET presente_em = '2026-12-16 19:05:00' WHERE id = ?", [$unidade->getId()]);
        $this->em->refresh($unidade);
    }

    private function colega(): User
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil ' . uniqid())->setIsSystem(false);
        $this->em->persist($papel);
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.voto.view']);
        if (null === $permissao) {
            $permissao = (new Permission())->setCode('modules.voto.view')->setDescription('Acesso ao módulo Voto')->setGroup('modules');
            $this->em->persist($permissao);
        }
        $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
        $this->em->persist($concessao);
        $papel->getTenantRolePermissions()->add($concessao);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }
}
