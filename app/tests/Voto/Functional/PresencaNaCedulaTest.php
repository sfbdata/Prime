<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Entity\RecursoEstado;
use App\Tests\Auth\Doubles\RateLimiterFactoryEspiao;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\ParticipacaoNaPautaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\CedulaController;
use App\Voto\DTO\LinhaDeUnidade;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\LiberacaoDoVoto;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Repository\PresencaDaUnidadeRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\EquipeNoLink;
use App\Voto\UseCase\GerarNovoLinkDaUnidadeUseCase;
use App\Voto\UseCase\RegistrarAberturaDoLinkUseCase;
use App\Voto\UseCase\RegistrarPresencaUseCase;
use App\Voto\UseCase\ReiniciarSimulacaoDaAssembleiaUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Zenstruck\Foundry\Test\Factories;

/**
 * Os dois fatos da spec docs/specs/voto-presenca-1612.md: "Abriu o link" nasce no GET da cédula, "Presente" no POST do
 * primeiro gesto. Aqui a janela de cada um, quem não conta, o que cada ação apaga e a linha na cédula.
 */
#[CoversClass(CedulaController::class)]
#[CoversClass(RegistrarAberturaDoLinkUseCase::class)]
#[CoversClass(RegistrarPresencaUseCase::class)]
#[CoversClass(PresencaDaUnidadeRepository::class)]
#[CoversClass(EquipeNoLink::class)]
#[CoversClass(GerarNovoLinkDaUnidadeUseCase::class)]
#[Group('voto')]
final class PresencaNaCedulaTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;
    private Assembleia $assembleia;
    private PautaDaAssembleia $pauta;
    private UnidadeDaAssembleia $unidade;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'voto'])?->reativar(null, new \DateTimeImmutable());
        $this->escritorio = TenantFactory::createOne(['name' => 'Presença ' . uniqid()])->_real();
        $liberacao = new LiberacaoDoVoto($this->escritorio);
        $liberacao->liberar();
        $this->em->persist($liberacao);
        $this->em->flush();
        $this->assembleia = AssembleiaFactory::new()->publicada()->create(['tenant' => $this->escritorio])->_real();
        $this->pauta = PautaDaAssembleiaFactory::new()->comOpcoesPadrao()->create(['assembleia' => $this->assembleia])->_real();
        $this->unidade = $this->novaUnidade();
    }

    #[TestDox('Abrir a cédula grava "Abriu o link" uma vez e nunca a presença, mesmo aberta 20 vezes com a pauta aberta')]
    public function testAbrirNaoEPresenca(): void
    {
        $this->abrirPauta();
        $this->pedir('GET', $this->link());
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->coluna('link_aberto_em'));
        $this->gravar('link_aberto_em', '2026-12-01 10:00:00');

        for ($i = 0; $i < 20; ++$i) {
            $this->pedir('GET', $this->link());
        }

        self::assertSame('2026-12-01 10:00:00', $this->coluna('link_aberto_em'), 'só a primeira vez');
        self::assertNull($this->coluna('presente_em'), 'abrir não é estar presente');
    }

    #[TestDox('HEAD, pré-carregamento, rascunho e assembleia terminada não gravam a abertura')]
    public function testAberturasQueNaoContam(): void
    {
        $this->pedir('HEAD', $this->link());
        $this->pedir('GET', $this->link(), server: ['HTTP_SEC_PURPOSE' => 'prefetch;prerender']);
        self::assertResponseIsSuccessful();
        self::assertNull($this->coluna('link_aberto_em'));

        $rascunho = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $deRascunho = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $rascunho])->_real();
        $this->pedir('GET', $this->link($deRascunho));
        self::assertNull($this->coluna('link_aberto_em', $deRascunho));

        $this->abrirPauta();
        $this->encerrarPauta();
        $this->pedir('GET', $this->link());
        self::assertResponseIsSuccessful();
        self::assertNull($this->coluna('link_aberto_em'));
    }

    #[TestDox('Se a gravação da abertura falhar, a cédula abre do mesmo jeito')]
    public function testFalhaNaAberturaNaoDerrubaACedula(): void
    {
        $quebrado = $this->createMock(PresencaDaUnidadeRepository::class);
        $quebrado->expects(self::once())->method('marcarAberturaDoLink')->willThrowException(new \RuntimeException('banco fora do ar'));
        static::getContainer()->set(PresencaDaUnidadeRepository::class, $quebrado);

        $this->pedir('GET', $this->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.vcUnidade');
    }

    #[TestDox('Antes da primeira pauta abrir não há presença; com ela aberta, suspensa e entre pautas há; depois do fim não')]
    public function testJanelaDaPresenca(): void
    {
        $outra = PautaDaAssembleiaFactory::new()->comOpcoesPadrao()->create(['assembleia' => $this->assembleia, 'ordem' => 2])->_real();
        self::assertSame(['registrada' => false, 'em' => null], $this->registrar());
        self::assertNull($this->coluna('presente_em'));

        $this->abrirPauta();
        self::assertTrue($this->registrar()['registrada'], 'pauta aberta');

        $this->pauta->suspender('Falta de luz', 'Mesa');
        $this->em->flush();
        self::assertTrue($this->registrar($suspensa = $this->novaUnidade())['registrada'], 'pauta suspensa');
        self::assertNotNull($this->coluna('presente_em', $suspensa));

        $this->pauta->retomar('Mesa');
        $this->encerrarPauta();
        self::assertTrue($this->registrar($this->novaUnidade())['registrada'], 'uma encerrada, outra por abrir');

        $outra = $this->relida($outra);
        $outra->retirarDePauta('Sem debate', 'Mesa');
        $this->em->flush();
        $tarde = $this->novaUnidade();
        self::assertFalse($this->registrar($tarde)['registrada'], 'acabou');
        self::assertNull($this->coluna('presente_em', $tarde));
    }

    #[TestDox('Prazo vencido já fecha a janela, mesmo com a pauta ainda marcada como aberta no banco')]
    public function testPrazoVencidoFechaAJanela(): void
    {
        $this->pauta->abrir('Mesa', 1, new \DateTimeImmutable('-1 minute'), new \DateTimeImmutable('-1 hour'));
        $this->em->flush();

        self::assertFalse($this->registrar()['registrada']);
        self::assertNull($this->coluna('presente_em'));
    }

    #[TestDox('Arquivada durante o POST: o UPDATE confere no banco e não grava')]
    public function testArquivadaNaoGrava(): void
    {
        $this->abrirPauta();
        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia SET arquivada_em = NOW() WHERE id = ?', [$this->assembleia->getId()]);

        self::assertFalse($this->registrar()['registrada']);
    }

    #[TestDox('O segundo POST devolve e mantém a primeira hora')]
    public function testPrimeiraHoraVale(): void
    {
        $this->abrirPauta();
        $this->gravar('presente_em', date('Y-m-d') . ' 08:07:00');

        self::assertSame(['registrada' => true, 'em' => '08:07'], $this->registrar());
        self::assertSame(date('Y-m-d') . ' 08:07:00', $this->coluna('presente_em'));
    }

    #[TestDox('Sem CSRF 403; link inexistente 404 e consome o limite de inválidos; acima do limite por link 429')]
    public function testRecusas(): void
    {
        $this->abrirPauta();
        static::getContainer()->set('limiter.voto_cedula_invalido', $invalidos = new RateLimiterFactoryEspiao());
        $this->pedir('POST', $this->link() . '/presenca');
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->coluna('presente_em'));

        $this->postar(str_repeat('a', 40));
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $invalidos->chavesConsumidas);
    }

    #[TestDox('Acima do limite por link, 429 sem gravar; a chave do limite é o resumo do token, nunca o token nem o IP')]
    public function testLimitePorLink(): void
    {
        $this->abrirPauta();
        $token = UnidadeDaAssembleiaFactory::tokenDe($this->unidade);
        static::getContainer()->set('limiter.voto_cedula_presenca', $espiao = new RateLimiterFactoryEspiao(aceita: false));

        $this->postar($token);

        self::assertResponseStatusCodeSame(429);
        self::assertSame([hash('sha256', $token)], $espiao->chavesConsumidas);
        self::assertNull($this->coluna('presente_em'));
    }

    #[TestDox('Pessoa do escritório e Master conferindo o link não gravam nada; logado em outro escritório grava')]
    public function testQuemEstaConferindoNaoConta(): void
    {
        $this->abrirPauta();
        $outro = TenantFactory::createOne(['name' => 'Outro ' . uniqid()])->_real();
        $doOutro = $this->pessoaDo($outro);
        $master = UserFactory::createOne(['roles' => ['ROLE_SUPER_ADMIN', 'ROLE_USER']])->_real();
        foreach ([[$this->pessoaDo($this->escritorio), $this->escritorio], [$master, $outro]] as [$pessoa, $naSessao]) {
            $this->logarComTenant($this->client, $pessoa, $naSessao);
            $tela = $this->pedir('GET', $this->link());
            self::assertResponseIsSuccessful();
            self::assertCount(0, $tela->filter('[data-vc-presenca-url]'), 'a página não pede a presença');
            self::assertFalse($this->registrar()['registrada']);
            self::assertSame([null, null], [$this->coluna('link_aberto_em'), $this->coluna('presente_em')]);
        }

        $this->logarComTenant($this->client, $doOutro, $outro);
        $this->pedir('GET', $this->link());
        self::assertTrue($this->registrar()['registrada']);
        self::assertNotNull($this->coluna('link_aberto_em'));
    }

    #[TestDox('Unidade não apta abre o link e não vira presente; tornada apta pelo conselho, vira')]
    public function testNaoApta(): void
    {
        $this->abrirPauta();
        $inapta = UnidadeDaAssembleiaFactory::new()->inapta()->create(['assembleia' => $this->assembleia])->_real();

        $tela = $this->pedir('GET', $this->link($inapta));
        self::assertNotNull($this->coluna('link_aberto_em', $inapta));
        self::assertCount(0, $tela->filter('[data-vc-presenca]'));
        self::assertFalse($this->registrar($inapta)['registrada']);

        $inapta = $this->relida($inapta);
        $inapta->tornarAptaPeloConselho();
        $this->em->flush();
        self::assertTrue($this->registrar($inapta)['registrada']);
    }

    #[TestDox('Terminal presencial: o POST com o link do participante anterior volta ao portal e não grava')]
    public function testTerminalBarraOParticipanteAnterior(): void
    {
        $this->abrirPauta();
        $token = UnidadeDaAssembleiaFactory::tokenDe($this->unidade);
        $sessao = $this->client->getSession();
        $sessao->set('voto_terminal_codigo', $this->assembleia->getCodigoPublico());
        $sessao->set('voto_terminal_token_hash', hash('sha256', 'outro participante'));
        $sessao->set('_csrf/voto_cedula_' . $token, 'token-de-teste');
        $sessao->save();

        $this->pedir('POST', $this->link() . '/presenca', ['_token' => 'token-de-teste']);

        self::assertResponseRedirects('/voto/v/' . $this->assembleia->getCodigoPublico(), 303);
        self::assertNull($this->coluna('presente_em'));
    }

    #[TestDox('Terminal presencial aberto pela equipe logada: o gesto é do participante e conta')]
    public function testTerminalDaEquipeLogada(): void
    {
        $this->abrirPauta();
        $this->logarComTenant($this->client, $this->pessoaDo($this->escritorio), $this->escritorio);
        $sessao = $this->client->getSession();
        $sessao->set('voto_terminal_codigo', $this->assembleia->getCodigoPublico());
        $sessao->set('voto_terminal_token_hash', hash('sha256', UnidadeDaAssembleiaFactory::tokenDe($this->unidade)));
        $sessao->save();

        self::assertCount(1, $this->pedir('GET', $this->link())->filter('[data-vc-presenca-url]'));
        self::assertTrue($this->registrar()['registrada']);
        self::assertNotNull($this->coluna('link_aberto_em'));
    }

    #[TestDox('Novo link com a assembleia arquivada no mesmo instante: a presença fica, porque a lista já é a final')]
    public function testNovoLinkNaoApagaDeArquivada(): void
    {
        $this->abrirPauta();
        $this->gravarOsDois();
        $presencas = static::getContainer()->get(PresencaDaUnidadeRepository::class);
        // Arquivada por fora: a cópia em memória ainda está em andamento.
        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia SET arquivada_em = NOW() WHERE id = ?', [$this->assembleia->getId()]);

        self::assertFalse($presencas->apagarPresenca($this->unidade));
        self::assertNotNull($this->coluna('presente_em'));
    }

    #[TestDox('A linha da cédula: avisa antes, confirma com a hora depois, e sem a hora para quem só votou')]
    public function testLinhaNaCedula(): void
    {
        $tela = $this->pedir('GET', $this->link());
        self::assertCount(0, $tela->filter('[data-vc-presenca]'), 'antes da abertura não se promete presença');

        $this->abrirPauta();
        $tela = $this->pedir('GET', $this->link());
        $linha = $tela->filter('.vC.vcUnidade > .vcPresenca[role="status"]');
        self::assertSame('Ao usar esta página, sua presença na assembleia é registrada.', $linha->text());
        self::assertSame($this->link() . '/presenca', $linha->attr('data-vc-presenca-url'));
        self::assertNotSame('', (string) $linha->attr('data-vc-presenca-csrf'));
        self::assertSame('Presença registrada às {hora}.', $linha->attr('data-vc-presenca-texto'));
        self::assertCount(1, $tela->filter('script[src="/js/voto-presenca.js"]'));

        $this->gravar('presente_em', date('Y-m-d') . ' 19:05:00');
        $tela = $this->pedir('GET', $this->link());
        self::assertSame('Presença registrada às 19:05.', $tela->filter('.vcPresenca')->text());
        self::assertCount(0, $tela->filter('[data-vc-presenca-url], script[src="/js/voto-presenca.js"]'));
        $this->gravar('presente_em', '2026-12-01 19:05:00');
        self::assertSame('Presença registrada em 01/12, às 19:05.', $this->pedir('GET', $this->link())->filter('.vcPresenca')->text());

        $soVotou = $this->novaUnidade();
        ParticipacaoNaPautaFactory::createOne(['unidade' => $soVotou, 'pauta' => $this->pauta]);
        $tela = $this->pedir('GET', $this->link($soVotou));
        self::assertSame('Presença registrada.', $tela->filter('.vcPresenca')->text());
        self::assertCount(0, $tela->filter('[data-vc-presenca-url]'));
    }

    #[TestDox('Gerar novo link em andamento apaga os dois fatos, e o POST pelo link antigo não volta a gravar')]
    public function testNovoLinkEmAndamento(): void
    {
        $this->abrirPauta();
        $antigo = UnidadeDaAssembleiaFactory::tokenDe($this->unidade);
        $this->gravarOsDois();

        self::assertTrue($this->gerarNovoLink(), 'havia presença');

        self::assertSame([null, null], [$this->coluna('link_aberto_em'), $this->coluna('presente_em')]);
        $this->postar($antigo);
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($this->gerarNovoLink(), 'sem presença não há o que avisar');
    }

    #[TestDox('Gravação atrasada do link antigo não pega: o UPDATE exige o hash vigente')]
    public function testGravacaoAtrasadaDoLinkAntigo(): void
    {
        $this->abrirPauta();
        $presencas = static::getContainer()->get(PresencaDaUnidadeRepository::class);
        // A linha ganha outro hash por fora: a cópia em memória ainda é a do link antigo.
        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia_unidade SET token_hash = ? WHERE id = ?', [hash('sha256', 'novo'), $this->unidade->getId()]);

        self::assertFalse($presencas->marcarAberturaDoLink($this->unidade, new \DateTimeImmutable()));
        self::assertFalse($presencas->marcarPresenca($this->unidade, new \DateTimeImmutable()));
        self::assertSame([null, null], [$this->coluna('link_aberto_em'), $this->coluna('presente_em')]);
    }

    #[TestDox('Gerar novo link com a assembleia terminada mantém a presença')]
    public function testNovoLinkDepoisDoFim(): void
    {
        $this->abrirPauta();
        $this->gravarOsDois();
        $this->encerrarPauta();

        self::assertFalse($this->gerarNovoLink());

        self::assertNull($this->coluna('link_aberto_em'));
        self::assertNotNull($this->coluna('presente_em'), 'a lista final não muda');
    }

    #[TestDox('Trocar o e-mail apaga a abertura e mantém a presença; corrigir só o nome não apaga nada')]
    public function testTrocaDoEmail(): void
    {
        $this->gravarOsDois();
        $u = $this->unidade;

        $u->corrigirContato(self::linha($u, 'Outro nome', $u->getEmail()));
        $this->em->flush();
        self::assertNotNull($this->coluna('link_aberto_em'));

        $u->corrigirContato(self::linha($u, 'Outro nome', 'novo@exemplo.test'));
        $this->em->flush();
        self::assertNull($this->coluna('link_aberto_em'));
        self::assertNotNull($this->coluna('presente_em'));

        $this->gravarOsDois();
        $u->editarCadastro(self::linha($u, 'Outro nome', 'terceiro@exemplo.test'));
        $this->em->flush();
        self::assertNull($this->coluna('link_aberto_em'));
        self::assertNotNull($this->coluna('presente_em'));
    }

    #[TestDox('Reiniciar a simulação apaga os dois fatos')]
    public function testReiniciarSimulacao(): void
    {
        $treino = AssembleiaFactory::new()->simulacao()->publicada()->create(['tenant' => $this->escritorio])->_real();
        PautaDaAssembleiaFactory::new()->comOpcoesPadrao()->aberta()->create(['assembleia' => $treino]);
        $this->unidade = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $treino])->_real();
        $this->gravarOsDois();

        static::getContainer()->get(ReiniciarSimulacaoDaAssembleiaUseCase::class)->executar($this->escritorio, (int) $treino->getId());

        self::assertSame([null, null], [$this->coluna('link_aberto_em'), $this->coluna('presente_em')]);
    }

    #[TestDox('Presença sem voto não conta em participação nem em quórum, e não aparece no "N de M já votaram"')]
    public function testPresencaNaoEVoto(): void
    {
        $this->abrirPauta();
        $this->registrar();

        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM voto.assembleia_participacao WHERE unidade_id = ?', [$this->unidade->getId()]));
        self::assertSame([], static::getContainer()->get(UnidadeDaAssembleiaRepository::class)->listarQueVotaram($this->assembleia));
        $this->pedir('GET', $this->link() . '/participacao');
        self::assertSame(0, json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['pautas'][0]['votaram']);
    }

    private static function linha(UnidadeDaAssembleia $u, string $responsavel, ?string $email): LinhaDeUnidade
    {
        return new LinhaDeUnidade(linha: 1, identificacao: $u->getIdentificacao(), bloco: $u->getBloco(), situacao: $u->getSituacao(), fracao: $u->getFracao(), responsavel: $responsavel, email: $email);
    }

    private function gerarNovoLink(): bool
    {
        $apagou = static::getContainer()->get(GerarNovoLinkDaUnidadeUseCase::class)->executar($this->escritorio, (int) $this->assembleia->getId(), (int) $this->unidade->getId());
        $this->unidade = $this->relida($this->unidade);

        return $apagou;
    }

    private function novaUnidade(): UnidadeDaAssembleia
    {
        return UnidadeDaAssembleiaFactory::createOne(['assembleia' => $this->assembleia])->_real();
    }

    private function pessoaDo(Tenant $tenant): User
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($tenant)->setName('Perfil ' . uniqid())->setIsSystem(false);
        $this->em->persist($papel);
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function abrirPauta(): void
    {
        $this->pauta->abrir('Mesa', 1, null, new \DateTimeImmutable('-10 minutes'));
        $this->em->flush();
    }

    private function encerrarPauta(): void
    {
        $this->pauta->encerrar('Mesa', 'Fim da votação');
        $this->em->flush();
    }

    private function gravarOsDois(): void
    {
        $this->gravar('link_aberto_em', '2026-12-16 18:50:00');
        $this->gravar('presente_em', '2026-12-16 19:05:00');
    }

    private function gravar(string $coluna, string $hora): void
    {
        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia_unidade SET ' . $coluna . ' = ? WHERE id = ?', [$hora, $this->unidade->getId()]);
        $this->unidade = $this->relida($this->unidade);
    }

    /**
     * O pedido e, depois dele, as entidades do cenário relidas: entre um pedido e outro o kernel limpa o EntityManager, e
     * mexer na cópia antiga não gravaria nada.
     *
     * @param array<string, string> $campos
     * @param array<string, string> $server
     */
    private function pedir(string $metodo, string $url, array $campos = [], array $server = []): Crawler
    {
        $tela = $this->client->request($metodo, $url, $campos, [], $server);
        $this->escritorio = $this->relida($this->escritorio);
        $this->assembleia = $this->relida($this->assembleia);
        $this->pauta = $this->relida($this->pauta);
        $this->unidade = $this->relida($this->unidade);

        return $tela;
    }

    /**
     * @template T of object
     *
     * @param T $entidade
     *
     * @return T
     */
    private function relida(object $entidade): object
    {
        if ($this->em->contains($entidade)) {
            $this->em->refresh($entidade);

            return $entidade;
        }

        return $this->em->find($entidade::class, $entidade->getId()) ?? self::fail('sumiu do banco');
    }

    /** O valor no banco, não o da cópia em memória. */
    private function coluna(string $coluna, ?UnidadeDaAssembleia $unidade = null): ?string
    {
        $unidade ??= $this->unidade;
        $valor = $this->em->getConnection()->fetchOne('SELECT ' . $coluna . ' FROM voto.assembleia_unidade WHERE id = ?', [$unidade->getId()]);

        return \is_string($valor) ? $valor : null;
    }

    private function link(?UnidadeDaAssembleia $unidade = null): string
    {
        return '/votar/' . UnidadeDaAssembleiaFactory::tokenDe($unidade ?? $this->unidade);
    }

    /** @return array{registrada: bool, em: string|null} */
    private function registrar(?UnidadeDaAssembleia $unidade = null): array
    {
        $this->postar(UnidadeDaAssembleiaFactory::tokenDe($unidade ?? $this->unidade));
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function postar(string $token): void
    {
        $sessao = $this->client->getSession();
        $sessao->set('_csrf/voto_cedula_' . $token, 'token-de-teste');
        $sessao->save();
        $this->pedir('POST', '/votar/' . $token . '/presenca', ['_token' => 'token-de-teste']);
    }
}
