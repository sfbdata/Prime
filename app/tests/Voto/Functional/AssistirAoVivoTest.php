<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRolePermission;
use App\Entity\Tenant\TenantRole;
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
use App\Voto\Entity\VotoNominal;
use App\Voto\Enum\PapelNaEquipe;
use App\Voto\Enum\SigiloDoVoto;
use App\Entity\Auth\User;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\ParticipacaoNaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Repository\OpcaoDaPautaRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * "Assistir ao vivo" (desenho 18, vivoHtml): Projetar, resultado só com a pauta apurada, quórum "faltam N" e "Sem
 * exigência de quórum", descrição no cabeçalho, rodapé cifrado e JSON de atualização (mesmos 404, no-store, sem dado
 * pessoal, nunca parcial antes da apuração).
 */
#[CoversClass(AssembleiaController::class)]
final class AssistirAoVivoTest extends JusPrimeWebTestCase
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
        $this->escritorio = TenantFactory::createOne(['name' => 'Condomínio Assistir ' . uniqid()])->_real();
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'voto']);
        if (null !== $estado) {
            $estado->reativar(null, new \DateTimeImmutable());
            $this->em->flush();
        }
        $this->liberar();
        $this->entrar();
    }

    #[TestDox('Página: Projetar filho direto do body, sem meta refresh, descrição no cabeçalho e rodapé cifrado')]
    public function testPaginaComProjetarSemRefresh(): void
    {
        [$a, $pauta] = $this->cenario(['descricao' => 'Votação das contas de 2026'], 1, 0);

        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $tela->filter('body.voto-assistir > button#proj'));
        self::assertSame('Projetar', trim($tela->filter('body.voto-assistir > #proj')->text()));
        self::assertSame('Sair da projeção', $tela->filter('#proj')->attr('data-sair'));
        self::assertCount(0, $tela->filter('meta[http-equiv="refresh"]'));
        self::assertCount(1, $tela->filter('script[src*="voto-assistir.js"]'));
        self::assertSame($a->getTitulo() . ' · Votação das contas de 2026', trim($tela->filter('.vv > .h span')->text()));
        self::assertStringContainsString('Os votos permanecem cifrados: o resultado só existe depois da apuração.', $tela->filter('.vv > small')->text());
        self::assertMatchesRegularExpression('/Atualizado às \d\d:\d\d:\d\d\./', $tela->filter('.vv > small')->text());
        self::assertCount(0, $tela->filter('.res'), 'aberta: nunca resultado');
    }

    #[TestDox('Cabeçalho sem descrição mostra só a assembleia')]
    public function testCabecalhoSemDescricao(): void
    {
        [$a, $pauta] = $this->cenario([], 1, 0);
        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertSame($a->getTitulo(), trim($tela->filter('.vv > .h span')->text()));
    }

    #[TestDox('Quórum não atingido: "faltam 2 votos" e "faltam 1 voto"; atingido; sem exigência')]
    public function testQuorum(): void
    {
        [$a, $pauta, $unidades] = $this->cenario([], 1, 0);
        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertSame('Quórum exigido 50%, faltam 2 votos', trim($tela->filter('.vv > p[data-assistir-quorum]')->text()));
        self::assertCount(0, $tela->filter('.vv > p[data-assistir-quorum].ok'));

        $this->votar($pauta, [$unidades[0]]);
        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertSame('Quórum exigido 50%, faltam 1 voto', trim($tela->filter('.vv > p[data-assistir-quorum]')->text()));

        $this->votar($pauta, [$unidades[1]]);
        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertSame('Quórum atingido: 50%', trim($tela->filter('.vv > p.ok[data-assistir-quorum]')->text()));

        [$a2, $pauta2] = $this->cenario([], 2, 0);
        $tela = $this->client->request('GET', $this->url($a2, $pauta2));
        self::assertSame('Sem exigência de quórum', trim($tela->filter('.vv > p.ok[data-assistir-quorum]')->text()));

        // Antes de abrir, o quórum ainda não foi fixado (sai da convocação na abertura): a tela não afirma nada.
        $a3 = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        $aguardando = PautaDaAssembleiaFactory::new(['assembleia' => $a3, 'ordem' => 1, 'titulo' => 'Pauta aguardando'])->comOpcoesPadrao()->create()->_real();
        $this->em->refresh($a3);
        $tela = $this->client->request('GET', $this->url($a3, $aguardando));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $tela->filter('.vv > p[data-assistir-quorum][hidden]'));
        self::assertStringNotContainsString('Sem exigência de quórum', $tela->filter('.vv')->text());
        $this->client->request('GET', $this->url($a3, $aguardando) . '/dados');
        self::assertNull(json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['quorumTexto']);
    }

    #[TestDox('Por fração ideal: "faltam X% da fração ideal"')]
    public function testQuorumPorFracao(): void
    {
        $a = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->porFracao()->create()->_real();
        $u1 = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'fracao' => '0.400000'])->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'fracao' => '0.600000']);
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $a])->comOpcoesPadrao()->aberta(1, new \DateTimeImmutable('+5 minutes'))->create()->_real();
        $this->em->refresh($a);
        $this->votar($pauta, [$u1]);

        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertSame('Quórum exigido 50%, faltam 10% da fração ideal', trim($tela->filter('.vv > p[data-assistir-quorum]')->text()));
        self::assertSame('do peso apto', trim($tela->filter('.vv > .g > div')->eq(2)->filter('span')->text()));
    }

    #[TestDox('Resultado só com a pauta apurada, com o texto do relatório')]
    public function testResultadoSoApurada(): void
    {
        [$a, $aberta] = $this->cenario([], 1, 3);
        $this->client->request('GET', $this->url($a, $aberta) . '/dados');
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertNull($json['resultado']);

        $encerrada = PautaDaAssembleiaFactory::new(['assembleia' => $a, 'ordem' => 2, 'titulo' => 'Encerrada'])->comOpcoesPadrao()->encerrada()->create()->_real();
        $this->em->refresh($a);
        $this->votar($encerrada, $this->em->getRepository(UnidadeDaAssembleia::class)->findBy(['assembleia' => $a]));

        $tela = $this->client->request('GET', $this->url($a, $encerrada));
        self::assertCount(1, $tela->filter('.vv > .h + .res'));
        self::assertSame('Resultado', trim($tela->filter('.vv > .res > span')->text()));
        self::assertSame('Aprovada', trim($tela->filter('.vv > .res > b')->text()));
        // Chip como o stOf do desenho: "Apurada" com o fundo #0b3550
        self::assertSame('Apurada', trim($tela->filter('.vv > .h > i')->text()));
        self::assertStringContainsString('#0b3550', (string) $tela->filter('.vv > .h > i')->attr('style'));

        $this->client->request('GET', $this->url($a, $encerrada) . '/dados');
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('Aprovada', $json['resultado']);
    }

    #[TestDox('JSON: campos, no-store, sem dado pessoal e sem parcial')]
    public function testJson(): void
    {
        [$a, $pauta, $unidades] = $this->cenario([], 1, 2);
        $this->client->request('GET', $this->url($a, $pauta) . '/dados');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $bruto = (string) $this->client->getResponse()->getContent();
        $json = json_decode($bruto, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['chip', 'chipCor', 'votantes', 'aptos', 'percentual', 'largura', 'quorumMarca', 'quorumTexto', 'quorumOk', 'cronometro', 'resultado', 'nominal', 'atualizado'], array_keys($json));
        self::assertSame(2, $json['votantes']);
        self::assertSame(3, $json['aptos']);
        self::assertSame('Votação aberta', $json['chip']);
        self::assertSame('Quórum atingido: 50%', $json['quorumTexto']);
        self::assertTrue($json['quorumOk']);
        self::assertNull($json['resultado']);
        self::assertGreaterThan(280, $json['cronometro']['segundos']);
        self::assertMatchesRegularExpression('/^Atualizado às \d\d:\d\d:\d\d\.$/', $json['atualizado']);
        foreach ($unidades as $unidade) {
            self::assertStringNotContainsString((string) $unidade->getEmail(), $bruto);
            self::assertStringNotContainsString((string) $unidade->getResponsavel(), $bruto);
            self::assertStringNotContainsString($unidade->getIdentificacao(), $bruto);
        }
        self::assertStringNotContainsString('Sim', $bruto);
    }

    #[TestDox('Voto aberto ao vivo: quem vê a relação vê nome e voto na página e no JSON; quem não vê, não')]
    public function testListaNominalSoParaQuemVeARelacao(): void
    {
        [$a, $pauta, $unidades] = $this->cenario(['sigilo' => SigiloDoVoto::AbertoAoVivo], 1, 0);
        $this->registrarNominal($pauta, $unidades[0]);

        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertCount(1, $tela->filter('.vv > .nominal'));
        self::assertSame('A · A101', trim($tela->filter('.vv > .nominal > div > span')->text()));
        self::assertSame('1 Sim', trim($tela->filter('.vv > .nominal > div > b')->text()));
        self::assertStringContainsString('Votação com voto aberto.', $tela->filter('.vv > small')->text());
        $this->client->request('GET', $this->url($a, $pauta) . '/dados');
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([['nome' => 'A · A101', 'voto' => '1 Sim']], $json['nominal']);
    }

    #[TestDox('Voto aberto ao vivo, conselheiro da equipe (que não vê a relação): sem a lista, na página e no JSON')]
    public function testSemPermissaoNaoVeALista(): void
    {
        [$a, $pauta, $unidades] = $this->cenario(['sigilo' => SigiloDoVoto::AbertoAoVivo], 1, 0);
        $this->registrarNominal($pauta, $unidades[0]);
        $conselheiro = $this->colega();
        $this->em->persist(new MembroDaEquipe($this->em->find(Assembleia::class, $a->getId()), PapelNaEquipe::Conselho, 'Conselho', null, '', $this->em->find(User::class, $conselheiro->getId())));
        $this->em->flush();
        $this->logarComTenant($this->client, $conselheiro, $this->escritorio);

        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $tela->filter('.nominal'));
        self::assertStringNotContainsString('A101', $tela->text());
        $this->client->request('GET', $this->url($a, $pauta) . '/dados');
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([], $json['nominal']);
    }

    #[TestDox('Voto aberto comum: rodapé diz voto aberto (não cifrado) e não mostra a lista')]
    public function testAbertoComumSemListaEComRodapeVerdadeiro(): void
    {
        [$a, $pauta, $unidades] = $this->cenario(['sigilo' => SigiloDoVoto::Aberto], 1, 0);
        $this->registrarNominal($pauta, $unidades[0]);
        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertStringContainsString('Votação com voto aberto.', $tela->filter('.vv > small')->text());
        self::assertStringNotContainsString('cifrados', $tela->filter('.vv > small')->text());
        self::assertCount(0, $tela->filter('.nominal'));
        $this->client->request('GET', $this->url($a, $pauta) . '/dados');
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([], $json['nominal']);
    }

    #[TestDox('"Faltam N" em inteiros: 4 aptos a 50% com 2 votos é atingido; com 1 faltam 1')]
    public function testLimiteDoQuorum(): void
    {
        [$a, $pauta, $unidades] = $this->cenario([], 1, 1, 4);
        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertSame('Quórum exigido 50%, faltam 1 voto', trim($tela->filter('.vv > p[data-assistir-quorum]')->text()));
        $this->votar($pauta, [$unidades[1]]);
        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertSame('Quórum atingido: 50%', trim($tela->filter('.vv > p[data-assistir-quorum]')->text()));
    }

    #[TestDox('Chip com a cor da situação e cronômetro sem a classe ok')]
    public function testChipCorECronometro(): void
    {
        [$a, $pauta] = $this->cenario([], 1, 0);
        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertStringContainsString('background:#1e7b45', (string) $tela->filter('.vv > .h > i')->attr('style'));
        self::assertCount(1, $tela->filter('.vv > p.voto-assistir-cron:not(.ok)'));
        $this->client->request('GET', $this->url($a, $pauta) . '/dados');
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('#1e7b45', $json['chipCor']);
    }

    #[TestDox('Voto secreto nunca tem lista, mesmo com permissão')]
    public function testSecretoNuncaTemLista(): void
    {
        [$a, $pauta] = $this->cenario([], 1, 2);
        $tela = $this->client->request('GET', $this->url($a, $pauta));
        self::assertCount(0, $tela->filter('.nominal'));
        $this->client->request('GET', $this->url($a, $pauta) . '/dados');
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([], $json['nominal']);
    }

    #[TestDox('JSON e página dão 404 no outro escritório, rascunho, pauta retirada e pauta de outra assembleia')]
    public function testMesmos404(): void
    {
        $alheia = AssembleiaFactory::new()->publicada()->create()->_real();
        $pAlheia = PautaDaAssembleiaFactory::new(['assembleia' => $alheia])->comOpcoesPadrao()->create()->_real();
        $rascunho = AssembleiaFactory::new(['tenant' => $this->escritorio])->create()->_real();
        $pRascunho = PautaDaAssembleiaFactory::new(['assembleia' => $rascunho])->comOpcoesPadrao()->create()->_real();
        [$a] = $this->cenario([], 1, 0);

        foreach ([[$alheia, $pAlheia], [$rascunho, $pRascunho], [$a, $pAlheia]] as [$assembleia, $pauta]) {
            $this->client->request('GET', $this->url($assembleia, $pauta));
            self::assertResponseStatusCodeSame(404);
            $this->client->request('GET', $this->url($assembleia, $pauta) . '/dados');
            self::assertResponseStatusCodeSame(404);
        }
    }

    /**
     * Assembleia publicada com 3 unidades aptas e uma pauta aberta (convocação 1 = quórum 50%, 2 = sem exigência).
     *
     * @param array<string, mixed> $pauta
     *
     * @return array{0: Assembleia, 1: PautaDaAssembleia, 2: list<UnidadeDaAssembleia>}
     */
    private function cenario(array $pauta, int $convocacao, int $quemVotou, int $quantas = 3): array
    {
        $a = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        $unidades = [];
        foreach (array_slice(['A101', 'A102', 'A103', 'A104'], 0, $quantas) as $identificacao) {
            $unidades[] = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'identificacao' => $identificacao, 'responsavel' => 'Responsável ' . $identificacao, 'email' => strtolower($identificacao) . '@assistir.test'])->_real();
        }
        $p = PautaDaAssembleiaFactory::new(['assembleia' => $a, 'ordem' => 1, 'titulo' => 'Pauta ao vivo'] + $pauta)->comOpcoesPadrao()->aberta($convocacao, new \DateTimeImmutable('+5 minutes'))->create()->_real();
        $this->em->refresh($a);
        $this->votar($p, array_slice($unidades, 0, $quemVotou));

        return [$a, $p, $unidades];
    }

    private function registrarNominal(PautaDaAssembleia $pauta, UnidadeDaAssembleia $unidade): void
    {
        $pauta = $this->em->find(PautaDaAssembleia::class, $pauta->getId());
        $unidade = $this->em->find(UnidadeDaAssembleia::class, $unidade->getId());
        $sim = array_values(array_filter($pauta->getOpcoes()->toArray(), static fn (OpcaoDaPauta $o): bool => 1 === $o->getNumero()))[0];
        $this->em->persist(new ParticipacaoNaPauta($unidade, $pauta));
        $this->em->persist(new VotoNominal($unidade, $pauta, $sim, null, $unidade->pesoDoVoto(), new \DateTimeImmutable()));
        $this->em->flush();
    }

    private function url(Assembleia $a, PautaDaAssembleia $p): string
    {
        return '/voto/assembleias/' . $a->getId() . '/pautas/' . $p->getId() . '/assistir';
    }

    /** @param list<UnidadeDaAssembleia> $unidades */
    private function votar(PautaDaAssembleia $pauta, array $unidades): void
    {
        $opcoes = static::getContainer()->get(OpcaoDaPautaRepository::class);
        // Reanexa: as requisições do cliente esvaziam o gerenciador entre uma votação e outra
        $pauta = $this->em->find(PautaDaAssembleia::class, $pauta->getId());
        $unidades = array_map(fn (UnidadeDaAssembleia $u): UnidadeDaAssembleia => $this->em->find(UnidadeDaAssembleia::class, $u->getId()), $unidades);
        $sim = array_values(array_filter($pauta->getOpcoes()->toArray(), static fn (OpcaoDaPauta $o): bool => 1 === $o->getNumero()));
        foreach ($unidades as $unidade) {
            $this->em->persist(new ParticipacaoNaPauta($unidade, $pauta));
            $opcoes->somarVotos($sim, $unidade->pesoDoVoto());
        }
        $this->em->flush();
    }

    private function liberar(): void
    {
        $liberacao = new LiberacaoDoVoto($this->escritorio);
        $liberacao->liberar();
        $this->em->persist($liberacao);
        $this->em->flush();
    }

    private function entrar(): void
    {
        $user = UserFactory::createOne(['fullName' => 'Síndica Teste', 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil do Voto ' . uniqid())->setIsSystem(true);
        $this->em->persist($papel);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }

    /** Pessoa comum do escritório (não é Administração), com o módulo Voto. */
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
}
