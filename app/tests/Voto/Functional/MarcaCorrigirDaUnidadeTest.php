<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\UnidadesDaAssembleiaController;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\UseCase\DuplicarAssembleiaUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Zenstruck\Foundry\Test\Factories;

/**
 * Marca "Corrigir": a importação deixa entrar a unidade com CPF ou e-mail inválido, a tela de unidades avisa até
 * alguém corrigir, a abertura avisa (sem travar) e o valor inválido nunca vira CPF nem e-mail da unidade.
 */
#[CoversClass(UnidadesDaAssembleiaController::class)]
#[Group('voto')]
final class MarcaCorrigirDaUnidadeTest extends JusPrimeWebTestCase
{
    use ComHistoricoExcluidoDoVoto;
    use ComPessoasDoEscritorioDoVoto;
    use Factories;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->prepararEscritorioDoVoto();
    }

    #[TestDox('Importar colando: a linha com CPF e e-mail inválidos entra, o relatório conta, a tela mostra a etiqueta Corrigir com o valor ESCAPADO')]
    public function testImportaColandoEMostraNaTela(): void
    {
        $a = $this->rascunho();
        $this->entrar($this->colega());

        $this->client->request('POST', $this->base($a) . '/importar', [
            '_token' => $this->token('voto_assembleia_' . $a->getId()),
            'lista' => "301;A;;;Ana;<b>ana@;;;123\n302;A;;;Beto;beto@exemplo.com;;;529.982.247-25\n;A;;;Sem unidade\n",
        ]);
        $tela = $this->client->followRedirect();

        self::assertStringContainsString('2 registros importados, 1 deles com CPF ou e-mail para corrigir', $tela->text());
        self::assertStringContainsString('Inválidas: 1', $tela->text());
        $ana = $this->unidadeDe($this->recarregar($a), '301');
        self::assertNull($ana->getCpf());
        self::assertNull($ana->getEmail());
        self::assertSame(['cpf' => '123', 'email' => '<b>ana@'], $ana->getMarcaCorrigir());
        $linha = $tela->filter('#unidade-' . $ana->getId());
        self::assertCount(1, $linha->filter('[data-voto-corrigir]'));
        self::assertSame('Corrigir', trim($linha->filter('[data-voto-corrigir]')->text()));
        self::assertStringContainsString('CPF inválido na planilha: 123', $linha->filter('[data-voto-corrigir-cpf]')->text());
        self::assertStringContainsString('E-mail inválido na planilha: <b>ana@', $linha->filter('[data-voto-corrigir-email]')->text());
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('&lt;b&gt;ana@', $html);
        self::assertStringNotContainsString('<b>ana@', $html);
        self::assertCount(1, $tela->filter('[data-voto-corrigir-aviso]'));
        self::assertStringContainsString('1 unidade ainda precisa de correção', $tela->filter('[data-voto-corrigir-aviso]')->text());
        self::assertCount(1, $tela->filter('[data-voto-corrigir-aviso] a[href="#unidade-' . $ana->getId() . '"]'));
        $beto = $this->unidadeDe($this->recarregar($a), '302');
        self::assertCount(0, $tela->filter('#unidade-' . $beto->getId() . ' [data-voto-corrigir]'));
        self::assertSame([], $beto->getMarcaCorrigir());
    }

    #[TestDox('Importar a tabela da tela e o arquivo CSV também deixam entrar com a marca')]
    public function testImportaPelaTabelaEPeloArquivo(): void
    {
        $a = $this->rascunho();
        $this->entrar($this->colega());
        $token = $this->token('voto_assembleia_' . $a->getId());

        $this->client->request('POST', $this->base($a) . '/importar', [
            '_token' => $token, 'linha_unidade' => ['401', '402'], 'linha_nome' => ['Ana', 'Beto'], 'linha_email' => ['sem-arroba', 'beto@exemplo.com'],
        ]);
        $csv = tempnam(sys_get_temp_dir(), 'u') . '.csv';
        file_put_contents($csv, "501;A;;;Caio;;;;123\n");
        $this->client->request('POST', $this->base($a) . '/importar', ['_token' => $token], ['arquivo' => new UploadedFile($csv, 'u.csv', 'text/csv', null, true)]);

        $a = $this->recarregar($a);
        self::assertSame(['email' => 'sem-arroba'], $this->unidadeDe($a, '401')->getMarcaCorrigir());
        self::assertSame([], $this->unidadeDe($a, '402')->getMarcaCorrigir());
        self::assertSame(['cpf' => '123'], $this->unidadeDe($a, '501')->getMarcaCorrigir());
        self::assertSame(2, $this->contar($a));
    }

    #[TestDox('A marca fica na tela de unidades até corrigir; o aviso do alto some junto')]
    public function testAvisoSomeQuandoCorrige(): void
    {
        $a = $this->assembleiaComMarca();
        $this->entrar($this->colega());
        $u = $this->unidadeDe($a, '201');
        $id = (int) $u->getId();

        $tela = $this->client->request('GET', $this->base($a));
        self::assertCount(1, $tela->filter('[data-voto-corrigir-aviso]'));
        self::assertSame('999', $tela->filter('#editar-unidade-' . $id . ' input[name="cpf"]')->attr('value'), 'o Editar abre com o valor errado preenchido');
        self::assertSame('lia@', $tela->filter('#editar-unidade-' . $id . ' input[name="email"]')->attr('value'));

        // Salvar de novo com o valor inválido continua recusado, e a marca fica.
        $token = (string) $tela->filter('#editar-unidade-' . $id . ' input[name="_token"]')->attr('value');
        $campos = ['_token' => $token, 'identificacao' => '201', 'bloco' => 'A', 'situacao' => '', 'fracao' => '', 'responsavel' => 'Lia', 'email' => 'lia@', 'telefone' => '', 'cpf' => '999'];
        $this->client->request('POST', $this->base($a) . '/' . $id . '/editar', $campos);
        self::assertSame(['cpf' => '999', 'email' => 'lia@'], $this->unidadeDe($this->recarregar($a), '201')->getMarcaCorrigir());

        // Corrigido (CPF vazio resolve e o e-mail válido também): a marca sai.
        $this->client->request('POST', $this->base($a) . '/' . $id . '/editar', [...$campos, 'email' => 'lia@exemplo.com', 'cpf' => '']);
        $depois = $this->unidadeDe($this->recarregar($a), '201');
        self::assertSame([], $depois->getMarcaCorrigir());
        self::assertSame('lia@exemplo.com', $depois->getEmail());
        self::assertNull($depois->getCpf());
        $tela = $this->client->request('GET', $this->base($a));
        self::assertCount(0, $tela->filter('[data-voto-corrigir-aviso]'));
        self::assertCount(0, $tela->filter('[data-voto-corrigir]'));
    }

    #[TestDox('Depois da abertura, o formulário de correção abre com o valor errado e corrigir apaga a marca')]
    public function testCorrigirContatoDepoisDaAbertura(): void
    {
        $a = $this->assembleiaComMarca('aberta');
        $this->entrar($this->colega());
        $id = (int) $this->unidadeDe($a, '201')->getId();

        $tela = $this->client->request('GET', $this->base($a));
        self::assertSame('999', $tela->filter('#corrigir-unidade-' . $id . ' input[name="cpf"]')->attr('value'));
        self::assertCount(1, $tela->filter('#unidade-' . $id . ' [data-voto-corrigir]'));

        $this->client->request('POST', $this->base($a) . '/' . $id . '/corrigir-contato', [
            '_token' => $this->token('voto_assembleia_' . $a->getId()), 'responsavel' => 'Lia', 'email' => 'lia@exemplo.com', 'telefone' => '', 'cpf' => '529.982.247-25',
        ]);
        $depois = $this->unidadeDe($this->recarregar($a), '201');
        self::assertSame([], $depois->getMarcaCorrigir());
        self::assertSame('52998224725', $depois->getCpf());
        $trilha = (string) $this->em->getConnection()->fetchOne("SELECT changes FROM audit_log WHERE action = 'voto_corri' AND entity_id = ?", [(string) $a->getId()]);
        foreach (['999', 'lia@', '529.982', '52998224725'] as $dado) {
            self::assertStringNotContainsString($dado, $trilha);
        }
    }

    #[TestDox('Antes de abrir: o aviso aparece na janela Abrir votação (pautas e telão), na oferta pós-publicação e na conferência; abrir mesmo assim funciona')]
    public function testAvisoAntesDeAbrirEAberturaMesmoAssim(): void
    {
        $a = $this->assembleiaComMarca('aguardando');
        $this->entrar($this->colega());
        $pauta = $a->getPautas()->first();

        $pautas = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/pautas');
        self::assertResponseIsSuccessful();
        $aviso = $pautas->filter('#janela-abrir-' . $pauta->getId() . ' [data-voto-corrigir-aviso]');
        self::assertCount(1, $aviso);
        self::assertStringContainsString('1 unidade ainda precisa de correção', $aviso->text());
        self::assertStringContainsString('Você pode abrir mesmo assim', $aviso->text());
        self::assertCount(1, $aviso->filter('a[href="' . $this->base($a) . '"]'));

        $oferta = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/pautas?publicada=1');
        self::assertCount(1, $oferta->filter('[data-voto-oferta-abertura] [data-voto-corrigir-aviso]'));

        $telao = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/telao');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $telao->filter('#janela-abrir-' . $pauta->getId() . ' [data-voto-corrigir-aviso]'));

        $this->client->request('POST', '/voto/assembleias/' . $a->getId() . '/pautas/' . $pauta->getId() . '/abrir', [
            '_token' => $this->token('voto_assembleia_' . $a->getId()), 'convocacao' => '1', 'duracao' => 'sem',
        ]);
        self::assertSame('aberta', $this->em->getConnection()->fetchOne('SELECT estado FROM voto.assembleia_pauta WHERE id = ?', [$pauta->getId()]), 'o gestor abre mesmo assim');
        self::assertSame(1, $this->contar($this->recarregar($a)), 'a marca continua depois de abrir');
    }

    #[TestDox('Sem unidade marcada, nenhum aviso aparece na janela de abrir nem na tela de unidades')]
    public function testSemMarcaSemAviso(): void
    {
        $a = $this->assembleiaComUnidades('aguardando');
        $this->entrar($this->colega());

        $pautas = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/pautas');
        self::assertCount(0, $pautas->filter('[data-voto-corrigir-aviso]'));
        $tela = $this->client->request('GET', $this->base($a));
        self::assertCount(0, $tela->filter('[data-voto-corrigir-aviso]'));
    }

    #[TestDox('A conferência da publicação avisa e não bloqueia; o botão Publicar continua habilitado')]
    public function testConferenciaDaPublicacao(): void
    {
        $a = $this->rascunhoPronto();
        $this->entrar($this->colega());

        $tela = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/publicar');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $tela->filter('[data-voto-pendencias] [data-voto-corrigir-aviso]'));
        self::assertCount(0, $tela->filter('[data-voto-pronto]'), 'com unidade para corrigir não diz "tudo pronto"');
        self::assertCount(0, $tela->filter('form[data-voto-confirmar-publicacao] button[disabled]'));
    }

    #[TestDox('Unidade com e-mail inválido não recebe link por e-mail; o link dela continua valendo e CPF inválido não localiza no portal')]
    public function testLinkEPortalNaoUsamOValorInvalido(): void
    {
        $a = $this->assembleiaComMarca('aberta');
        $repositorio = static::getContainer()->get(UnidadeDaAssembleiaRepository::class);
        $u = $this->unidadeDe($a, '201');

        $paraEnviar = array_map(static fn (UnidadeDaAssembleia $x): string => $x->getIdentificacao(), $repositorio->listarParaEnvioDoLink($a));
        self::assertSame(['101'], $paraEnviar, 'a 201 está sem e-mail válido: não há para onde enviar');
        self::assertSame([], $repositorio->localizarPorNomeECpf($a, 'Lia', '999'), 'o CPF inválido não identifica o eleitor');
        self::assertFalse($repositorio->portalPedeCpf($a));
        self::assertTrue($u->isApta());
        $this->client->request('GET', '/votar/' . UnidadeDaAssembleiaFactory::tokenDe($u));
        self::assertResponseIsSuccessful();
    }

    #[TestDox('Excluir o histórico apaga a marca junto com a unidade (casca sem dado inválido)')]
    public function testCascaApagaAMarca(): void
    {
        $gestor = $this->primario();
        $a = $this->encerradaComHistorico($this->escritorio, 'AGO Marca');
        $this->em->getConnection()->executeStatement("UPDATE voto.assembleia_unidade SET marca_corrigir = '{\"cpf\":\"cpf-errado\"}' WHERE assembleia_id = ?", [$a->getId()]);
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM voto.assembleia_unidade WHERE assembleia_id = ?', [$a->getId()]));

        $this->excluirPeloUseCase($a, $gestor);

        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM voto.assembleia_unidade WHERE assembleia_id = ?', [$a->getId()]));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM voto.assembleia_unidade WHERE marca_corrigir IS NOT NULL AND assembleia_id = ?', [$a->getId()]));
        // Valor que o selo (hexadecimal) e os ids da trilha nunca formam por acaso: com "123" o teste falhava de vez em quando.
        self::assertStringNotContainsString('cpf-errado', json_encode($this->trilhaDaExclusao((int) $a->getId()), \JSON_THROW_ON_ERROR));
    }

    #[TestDox('Duplicar a votação leva a marca do CPF (o CPF é copiado) e não leva a do e-mail (o e-mail não é copiado)')]
    public function testCopiaLevaAMarcaDoCpf(): void
    {
        $a = $this->assembleiaComMarca('aguardando');

        $resultado = static::getContainer()->get(DuplicarAssembleiaUseCase::class)->executar($this->escritorio, (int) $a->getId(), 'Gestora');

        $this->em->clear();
        $copia = $this->em->getRepository(Assembleia::class)->find($resultado->assembleiaId);
        $unidade = $this->unidadeDe($copia, '201');
        self::assertNull($unidade->getCpf());
        self::assertNull($unidade->getEmail());
        self::assertSame(['cpf' => '999'], $unidade->getMarcaCorrigir());
    }

    #[TestDox('Outro escritório: a tela é 404, a contagem não vaza e importar na assembleia alheia não grava')]
    public function testOutroEscritorio(): void
    {
        $mina = $this->assembleiaComMarca('aguardando');
        $outro = TenantFactory::createOne(['name' => 'Outro ' . uniqid()])->_real();
        $alheia = AssembleiaFactory::new(['tenant' => $outro])->create()->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $alheia, 'identificacao' => '777', 'email' => null, 'marcaCorrigir' => ['email' => 'segredo@']]);
        $this->entrar($this->colega());

        $this->client->request('GET', $this->base($alheia));
        self::assertResponseStatusCodeSame(404);

        $tela = $this->client->request('GET', $this->base($mina));
        self::assertStringNotContainsString('segredo@', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('1 unidade ainda precisa de correção', $tela->filter('[data-voto-corrigir-aviso]')->text());

        $this->client->request('POST', $this->base($alheia) . '/importar', ['_token' => 'x', 'lista' => '1;A;;;Ana;;;;123']);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM voto.assembleia_unidade WHERE assembleia_id = ?', [$alheia->getId()]));
    }

    #[TestDox('O painel conta as unidades marcadas numa consulta só, não uma por assembleia; as telas de um só registro mostram a contagem')]
    public function testPainelContaEmUmaConsultaSo(): void
    {
        foreach (range(1, 4) as $_) {
            $this->assembleiaComMarca('aguardando');
        }
        $this->entrar($this->colega());
        $this->client->enableProfiler();

        $painel = $this->client->request('GET', '/voto?aba=ges');
        self::assertResponseIsSuccessful();
        $consultas = array_merge(...array_values($this->client->getProfile()->getCollector('db')->getQueries()));
        $comMarca = array_filter($consultas, static fn (array $q): bool => str_contains((string) $q['sql'], 'marca_corrigir IS NOT NULL'));
        self::assertCount(1, $comMarca, 'uma consulta agrupada para as 4 assembleias, sem N+1');
        self::assertGreaterThanOrEqual(4, $painel->filter('[data-voto-corrigir-aviso]')->count(), 'cada janela Abrir votação do painel avisa');
    }

    #[TestDox('Unidade que já votou com CPF marcado: a recusa diz que deixar o CPF vazio resolve, e deixar vazio limpa a marca')]
    public function testJaVotouComMarcaNoCpf(): void
    {
        $a = $this->assembleiaComMarca('aberta');
        $this->entrar($this->colega());
        $u = $this->unidadeDe($a, '201');
        \App\Tests\Factory\Voto\ParticipacaoNaPautaFactory::createOne(['unidade' => $u, 'pauta' => $a->getPautas()->first()]);
        $id = (int) $u->getId();
        $token = $this->token('voto_assembleia_' . $a->getId());

        $this->client->request('POST', $this->base($a) . '/' . $id . '/corrigir-contato', ['_token' => $token, 'responsavel' => 'Lia', 'email' => 'lia@exemplo.com', 'telefone' => '', 'cpf' => '529.982.247-25']);
        self::assertStringContainsString('deixe o campo do CPF vazio', $this->client->followRedirect()->text());
        self::assertSame(['cpf' => '999', 'email' => 'lia@'], $this->unidadeDe($this->recarregar($a), '201')->getMarcaCorrigir());

        $this->client->request('POST', $this->base($a) . '/' . $id . '/corrigir-contato', ['_token' => $token, 'responsavel' => 'Lia', 'email' => 'lia@exemplo.com', 'telefone' => '', 'cpf' => '']);
        self::assertSame([], $this->unidadeDe($this->recarregar($a), '201')->getMarcaCorrigir());
    }

    private function rascunho(): Assembleia
    {
        $a = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO ' . uniqid()])->create()->_real();
        $this->em->refresh($a);

        return $a;
    }

    /** Rascunho com pauta e uma unidade apta marcada: a conferência deixa publicar. */
    private function rascunhoPronto(): Assembleia
    {
        $a = $this->rascunho();
        \App\Tests\Factory\Voto\PautaDaAssembleiaFactory::new(['assembleia' => $a])->comOpcoesPadrao()->create();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'identificacao' => '201', 'email' => null, 'marcaCorrigir' => ['email' => 'lia@']]);
        $this->em->refresh($a);

        return $a;
    }

    /** Publicada, com a unidade 201 apta e marcada (CPF 999 e e-mail lia@ vieram inválidos) além da 101 e da 102 de sempre. */
    private function assembleiaComMarca(string $estadoDaPauta = 'aguardando'): Assembleia
    {
        $a = $this->assembleiaComUnidades($estadoDaPauta);
        UnidadeDaAssembleiaFactory::createOne([
            'assembleia' => $a, 'identificacao' => '201', 'responsavel' => 'Lia', 'email' => null, 'cpf' => null,
            'marcaCorrigir' => ['cpf' => '999', 'email' => 'lia@'],
        ]);
        $this->em->refresh($a);

        return $a;
    }

    private function recarregar(Assembleia $a): Assembleia
    {
        $this->em->clear();

        return $this->em->getRepository(Assembleia::class)->find($a->getId());
    }

    private function contar(Assembleia $a): int
    {
        return static::getContainer()->get(UnidadeDaAssembleiaRepository::class)->contarParaCorrigir($this->em->getRepository(Assembleia::class)->find($a->getId()));
    }

    private function base(Assembleia $a): string
    {
        return '/voto/assembleias/' . $a->getId() . '/unidades';
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }

    private function token(string $id): string
    {
        $this->client->request('GET', '/voto/assembleias/nova');
        $sessao = $this->client->getRequest()->getSession();
        $sessao->set('_csrf/' . $id, 'token-de-teste-' . $id);
        $sessao->save();

        return 'token-de-teste-' . $id;
    }
}
