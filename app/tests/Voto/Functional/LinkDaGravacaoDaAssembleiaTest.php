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
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\CicloDaPautaController;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\LiberacaoDoVoto;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\ParticipacaoNaPauta;
use App\Voto\Repository\OpcaoDaPautaRepository;
use App\Voto\Service\HtmlDaMinutaDeAta;
use App\Voto\UseCase\ObterAtaDaAssembleiaUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * Link da gravação da reunião: campo no formulário, rota própria (CSRF, posse, vale encerrada), item de menu e linha no
 * cartão, linha na ata imprimível e na minuta (Word e PDF), auditoria e ausência no portal do eleitor.
 */
#[CoversClass(CicloDaPautaController::class)]
#[Group('voto')]
final class LinkDaGravacaoDaAssembleiaTest extends JusPrimeWebTestCase
{
    use Factories;

    private const LINK = 'https://drive.google.com/file/d/gravacao-da-assembleia/view';
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = TenantFactory::createOne(['name' => 'Condomínio da Gravação ' . uniqid()])->_real();
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'voto']);
        if (null !== $estado) {
            $estado->reativar(null, new \DateTimeImmutable());
        }
        $liberacao = new LiberacaoDoVoto($this->escritorio);
        $liberacao->liberar();
        $this->em->persist($liberacao);
        $this->em->flush();
        $this->logarComTenant($this->client, $this->usuario(), $this->escritorio);
    }

    #[TestDox('Formulário de editar: tem o campo "Link da gravação" abaixo da sala virtual, grava https e recusa http')]
    public function testFormularioGrava(): void
    {
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Form'])->create()->_real();

        $tela = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/editar');
        $campo = $tela->filter('form[data-voto-assistente-form] input[name="link_da_gravacao"]');
        self::assertCount(1, $campo);
        self::assertSame('url', $campo->attr('type'));
        self::assertSame('500', $campo->attr('maxlength'));
        self::assertSame('https://drive.google.com/...', $campo->attr('placeholder'));
        self::assertStringContainsString('Link da gravação', $campo->ancestors()->filter('label')->first()->text());
        self::assertStringContainsString('Opcional. Depois da reunião, cole o link do vídeo gravado. Ele aparece na ata.', $tela->filter('form[data-voto-assistente-form]')->text());
        $html = (string) $tela->filter('form[data-voto-assistente-form]')->html();
        self::assertLessThan(strpos($html, 'name="link_da_gravacao"'), strpos($html, 'name="link_sala_virtual"'), 'logo abaixo da sala virtual');

        $tela = $this->client->submit($tela->selectButton('Salvar e sair')->form(['link_da_gravacao' => 'http://drive.google.com/x']));
        self::assertStringContainsString('O link da gravação deve começar com https://.', $tela->filter('.voto-erro')->text());
        self::assertNull($this->linkNoBanco($assembleia->getId()));

        $this->client->submit($tela->selectButton('Salvar e sair')->form(['link_da_gravacao' => self::LINK]));
        self::assertResponseRedirects();
        self::assertSame(self::LINK, $this->linkNoBanco($assembleia->getId()));
    }

    #[TestDox('Rota: salva, vazio apaga, http e 501 caracteres avisam sem gravar; vale com a votação encerrada')]
    public function testSalvarPelaRota(): void
    {
        $assembleia = $this->encerrada('AGO Rota');
        $id = $assembleia->getId();

        $this->postar($id, self::LINK);
        self::assertSame('Link da gravação salvo.', $this->avisoDoPainel());
        self::assertSame(self::LINK, $this->linkNoBanco($id));

        $this->postar($id, 'http://drive.google.com/x');
        self::assertSame('O link da gravação deve começar com https://.', $this->avisoDoPainel());
        $this->postar($id, 'https://a.com/' . str_repeat('x', 487));
        self::assertSame('O link da gravação tem no máximo 500 caracteres.', $this->avisoDoPainel());
        self::assertSame(self::LINK, $this->linkNoBanco($id));

        $this->postar($id, '');
        self::assertNull($this->linkNoBanco($id));
    }

    #[TestDox('Rota: sem CSRF nada muda; outro escritório dá 404 e nada grava')]
    public function testCsrfEPosse(): void
    {
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Csrf'])->publicada()->create()->_real();
        $alheia = AssembleiaFactory::new(['titulo' => 'AGO Alheia'])->publicada()->create()->_real();

        $this->client->request('POST', '/voto/assembleias/' . $assembleia->getId() . '/link-da-gravacao', ['_token' => 'invalido', 'link_da_gravacao' => self::LINK]);
        self::assertSame('A sessão expirou. Recarregue a página e tente de novo.', $this->avisoDoPainel());
        self::assertNull($this->linkNoBanco($assembleia->getId()));

        $this->postar($alheia->getId(), self::LINK);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->linkNoBanco($alheia->getId()));
    }

    #[TestDox('Cartão: item "Link da gravação" no menu com a votação encerrada e em simulação; linha "Gravação" só com link, como filho direto')]
    public function testCartao(): void
    {
        $com = $this->encerrada('AGO Com');
        $sem = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Sem'])->publicada()->create()->_real();
        $simulada = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Simulada'])->simulacao()->publicada()->create()->_real();
        $rascunho = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Rascunho'])->create()->_real();
        $this->gravarLink($com);

        $tela = $this->client->request('GET', '/voto?aba=ges');

        foreach ([$com, $sem, $simulada] as $a) {
            self::assertCount(1, $tela->filter('[data-voto-janela="#janela-gravacao-' . $a->getId() . '"]'), 'item de menu ' . $a->getId());
            self::assertCount(1, $tela->filter('#janela-gravacao-' . $a->getId() . ' form[action="/voto/assembleias/' . $a->getId() . '/link-da-gravacao"] input[name="link_da_gravacao"]'));
        }
        self::assertCount(0, $tela->filter('[data-voto-janela="#janela-gravacao-' . $rascunho->getId() . '"]'));
        self::assertCount(0, $tela->filter('[data-voto-janela="#janela-sala-' . $com->getId() . '"]'), 'a sala virtual continua sumindo na encerrada');
        $linha = $tela->filter('#assembleia-' . $com->getId() . ' > .voto-gravacao-gestao[data-voto-gravacao-gestao] > a');
        self::assertCount(1, $linha);
        self::assertSame(self::LINK, $linha->attr('href'));
        self::assertSame('_blank', $linha->attr('target'));
        self::assertSame('noopener noreferrer', $linha->attr('rel'));
        self::assertStringStartsWith('Gravação:', trim($tela->filter('#assembleia-' . $com->getId() . ' > .voto-gravacao-gestao')->text()));
        self::assertCount(0, $tela->filter('#assembleia-' . $sem->getId() . ' [data-voto-gravacao-gestao]'));
    }

    #[TestDox('Ata imprimível: com link traz "Gravação completa da assembleia: link"; sem link não traz a linha')]
    public function testAtaImprimivel(): void
    {
        $a = $this->encerrada('AGO Ata');

        $sem = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/ata');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $sem->filter('[data-voto-ata-gravacao]'));
        self::assertStringNotContainsString('Gravação completa', (string) $this->client->getResponse()->getContent());

        $this->gravarLink($a);
        $com = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/ata');
        self::assertSame('Gravação completa da assembleia: ' . self::LINK, trim($com->filter('[data-voto-ata-gravacao]')->text()));
    }

    #[TestDox('Minuta Word e PDF: linha da gravação antes das assinaturas quando preenchido; sem link, nada muda')]
    public function testMinuta(): void
    {
        $a = $this->encerrada('AGO Minuta');
        $linha = 'Gravação completa da assembleia: ' . self::LINK;

        $textoSem = $this->docx($a);
        self::assertStringNotContainsString('Gravação completa', $textoSem);
        self::assertStringNotContainsString('Gravação completa', $this->htmlDoPdf($a));

        $this->gravarLink($a);
        $texto = $this->docx($a);
        self::assertStringContainsString($linha, $texto);
        self::assertLessThan(strpos($texto, 'Presidência da assembleia'), strpos($texto, $linha), 'antes das assinaturas');
        self::assertStringContainsString($linha, $this->htmlDoPdf($a));

        $this->client->request('POST', '/voto/assembleias/' . $a->getId() . '/minuta/pdf', ['_token' => $this->token($a)]);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('A minuta de uma votação só também leva a linha, e o link com "&" e aspas sai inteiro no Word, no PDF e no cartão')]
    public function testMinutaDeUmaPautaSoELinkComCaracteresEspeciais(): void
    {
        $a = $this->encerrada('AGO Minuta da pauta');
        $link = 'https://drive.google.com/file/d/abc/view?usp=sharing&t=1\'30"';
        $this->gravarLink($a, $link);
        $pautaId = (int) $this->em->getConnection()->fetchOne('SELECT id FROM voto.assembleia_pauta WHERE assembleia_id = ?', [$a->getId()]);
        self::assertGreaterThan(0, $pautaId);

        self::assertStringContainsString('Gravação completa da assembleia: ' . $link, $this->docx($a, $pautaId), 'a minuta de uma votação só também leva a linha, com o link inteiro');
        self::assertStringContainsString('Gravação completa da assembleia: ' . htmlspecialchars($link, \ENT_QUOTES), $this->htmlDoPdf($a), 'escapado na folha do PDF');

        $cartao = $this->client->request('GET', '/voto?aba=ges')->filter('#assembleia-' . $a->getId() . ' > [data-voto-gravacao-gestao] > a');
        self::assertCount(1, $cartao);
        self::assertSame($link, $cartao->attr('href'), 'o cartão leva o link inteiro, escapado pelo Twig');
    }

    #[TestDox('O link da gravação não aparece no portal do eleitor')]
    public function testPortalNaoMostra(): void
    {
        $a = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Portal'])->publicada()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $a])->comOpcoesPadrao()->aberta()->create();
        $unidade = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a])->_real();
        $this->gravarLink($a);

        $this->client->request('GET', '/votar/' . UnidadeDaAssembleiaFactory::tokenDe($unidade));

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('gravacao-da-assembleia', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsStringIgnoringCase('grava', (string) $this->client->getCrawler()->filter('body')->text(), 'nem o link nem o rótulo da gravação no portal');
    }

    #[TestDox('Auditoria: mudar o link da gravação gera registro de atualização no audit_log')]
    public function testAuditoria(): void
    {
        $a = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Audit'])->publicada()->create()->_real();
        $contar = fn (): int => (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE entity_class = ? AND entity_id = ? AND action = 'update'", [Assembleia::class, (string) $a->getId()]);
        $antes = $contar();

        $this->postar($a->getId(), self::LINK);

        self::assertGreaterThan($antes, $contar(), 'o registro de atualização fica no audit_log');
        $mudancas = (string) $this->em->getConnection()->fetchOne("SELECT changes FROM audit_log WHERE entity_class = ? AND entity_id = ? AND action = 'update' ORDER BY id DESC LIMIT 1", [Assembleia::class, (string) $a->getId()]);
        self::assertStringContainsString('linkDaGravacao', $mudancas);
    }

    /** Grava o link na entidade lida de novo (depois de uma requisição a instância antiga pode estar solta do gerenciador). */
    private function gravarLink(Assembleia $a, string $link = self::LINK): void
    {
        $viva = $this->em->find(Assembleia::class, $a->getId());
        $viva->definirLinkDaGravacao($link);
        $this->em->flush();
    }

    private function docx(Assembleia $a, ?int $pautaId = null): string
    {
        $this->client->request('POST', '/voto/assembleias/' . $a->getId() . (null === $pautaId ? '' : '/pautas/' . $pautaId) . '/minuta/docx', ['_token' => $this->token($a)]);
        self::assertResponseIsSuccessful();
        $caminho = (string) tempnam(sys_get_temp_dir(), 'saida');
        file_put_contents($caminho, (string) $this->client->getResponse()->getContent());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($caminho, \ZipArchive::RDONLY));
        $doc = new \DOMDocument();
        $doc->loadXML((string) $zip->getFromName('word/document.xml'));
        $zip->close();
        unlink($caminho);
        $partes = [];
        foreach ($doc->getElementsByTagNameNS(self::W, 'p') as $p) {
            $partes[] = $p->textContent;
        }

        return implode(' ', $partes);
    }

    /** A folha HTML que vira o PDF (o PDF em si é comprimido, não dá para ler o texto). */
    private function htmlDoPdf(Assembleia $a): string
    {
        $ata = static::getContainer()->get(ObterAtaDaAssembleiaUseCase::class)->executar($this->escritorio, (int) $a->getId(), 'Teste', comVotantes: false);

        return static::getContainer()->get(HtmlDaMinutaDeAta::class)->folhaDoPdf($ata);
    }

    private function postar(?int $id, string $link): void
    {
        $this->client->request('POST', '/voto/assembleias/' . $id . '/link-da-gravacao', ['_token' => $this->token($id), 'link_da_gravacao' => $link]);
    }

    /** Grava na sessão um token CSRF conhecido (como a SalaVirtualDaAssembleiaTest). */
    private function token(Assembleia|int|null $alvo): string
    {
        $id = $alvo instanceof Assembleia ? $alvo->getId() : $alvo;
        $this->client->request('GET', '/voto?aba=ele');
        $sessao = $this->client->getRequest()->getSession();
        $sessao->set('_csrf/voto_assembleia_' . $id, 'token-de-teste');
        $sessao->save();

        return 'token-de-teste';
    }

    private function avisoDoPainel(): string
    {
        if (!$this->client->getResponse()->isRedirect()) {
            return '';
        }
        $tela = $this->client->followRedirect();

        return trim($tela->filter('.voto-toast')->count() > 0 ? $tela->filter('.voto-toast')->first()->text() : '');
    }

    /** Publicada, com uma pauta encerrada e 3 votos Sim (a minuta só sai com votação apurada). */
    private function encerrada(string $titulo): Assembleia
    {
        $a = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => $titulo, 'entidadeNome' => 'Condomínio Modelo'])->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $a, 'ordem' => 1, 'titulo' => 'Pauta encerrada'])->comOpcoesPadrao()->encerrada()->create()->_real();
        $opcoes = static::getContainer()->get(OpcaoDaPautaRepository::class);
        $sim = array_values(array_filter($pauta->getOpcoes()->toArray(), static fn (OpcaoDaPauta $o): bool => 1 === $o->getNumero()));
        foreach (['T101', 'T102', 'T103'] as $identificacao) {
            $unidade = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'identificacao' => $identificacao])->_real();
            $this->em->persist(new ParticipacaoNaPauta($unidade, $pauta));
            $opcoes->somarVotos($sim, $unidade->pesoDoVoto());
        }
        $this->em->flush();
        $this->em->refresh($a);

        return $a;
    }

    private function linkNoBanco(?int $id): ?string
    {
        $valor = $this->em->getConnection()->fetchOne('SELECT link_da_gravacao FROM voto.assembleia WHERE id = ?', [$id]);

        return false === $valor ? null : $valor;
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
