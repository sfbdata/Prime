<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\UnidadesDaAssembleiaController;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PapelNaEquipe;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/** A tela e a rota de "Incluir participante" com a assembleia iniciada (spec voto-incluir-participante-1612, seção 8). */
#[CoversClass(UnidadesDaAssembleiaController::class)]
final class IncluirParticipanteControllerTest extends JusPrimeWebTestCase
{
    use ComPessoasDoEscritorioDoVoto;
    use Factories;

    private const CAMPOS = ['identificacao' => '201', 'bloco' => 'B', 'responsavel' => 'Pessoa Nova', 'email' => 'nova@exemplo.com', 'motivo' => 'Faltou na planilha'];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->prepararEscritorioDoVoto();
    }

    #[TestDox('A Administração abre a janela, inclui, é lembrada do link e a tela, a ata e a minuta mostram a inclusão')]
    public function testIncluiPelaTela(): void
    {
        $a = $this->assembleiaAberta();
        $this->entrar($this->primario());

        $tela = $this->client->request('GET', $this->base($a));
        self::assertCount(1, $tela->filter('button[data-voto-janela="#janela-incluir-participante"]'));
        $form = $tela->filter('#janela-incluir-participante > .vModC > form');
        self::assertSame(['identificacao', 'bloco', 'responsavel', 'email', 'telefone', 'cpf', 'motivo'], $form->filter('.vF')->each(static fn ($i): string => (string) $i->attr('name')));
        self::assertStringContainsString('Aprovação das contas', $form->filter('[data-voto-incluir-votam]')->text());
        self::assertStringContainsString('não podem ser desfeitos', $form->text());
        self::assertStringContainsString('Não escreva dado pessoal', $form->text());

        $this->client->request('POST', $this->base($a) . '/incluir', ['_token' => (string) $form->filter('input[name="_token"]')->attr('value'), ...self::CAMPOS]);
        $nova = $this->em->getRepository(UnidadeDaAssembleia::class)->findOneBy(['assembleia' => $a->getId(), 'identificacao' => '201']);
        self::assertInstanceOf(UnidadeDaAssembleia::class, $nova);
        self::assertResponseRedirects($this->base($a) . '#unidade-' . $nova->getId());

        $tela = $this->client->followRedirect();
        self::assertStringContainsString('Agora envie o link de votação', $tela->text());
        self::assertStringContainsString('(versão 2 da lista)', $tela->filter('#unidade-' . $nova->getId() . ' > .voto-unidade-dados > [data-voto-incluida]')->text());
        self::assertCount(1, $tela->filter('[data-voto-incluida]'));
        self::assertStringContainsString(substr((string) $nova->getInclusaoHash(), 0, 32), $tela->filter('[data-voto-hash-versao="2"]')->text());

        $ata = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/ata');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Motivo: Faltou na planilha', $ata->filter('[data-voto-ata-inclusoes]')->text());
    }

    #[TestDox('Sem inclusão, a ata não ganha a seção')]
    public function testAtaSemInclusao(): void
    {
        $a = $this->assembleiaAberta();
        $this->entrar($this->primario());

        $ata = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/ata');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $ata->filter('[data-voto-ata-inclusoes]'));
        self::assertStringNotContainsString('Inclusões depois da abertura', $ata->text());
    }

    #[TestDox('$papel não vê o botão e recebe 403')]
    #[DataProvider('papeis')]
    public function testSemSerAdministracao(?PapelNaEquipe $papel): void
    {
        $a = $this->assembleiaAberta();
        $pessoa = $this->colega();
        if (null !== $papel) {
            $this->membro($a, $papel, $pessoa);
        }
        $this->entrar($pessoa);

        $tela = $this->client->request('GET', $this->base($a));
        self::assertCount(0, $tela->filter('#janela-incluir-participante, [data-voto-janela="#janela-incluir-participante"]'));
        $this->incluir($a);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(2, $this->quantas($a));
    }

    /** @return iterable<string, array{?PapelNaEquipe}> */
    public static function papeis(): iterable
    {
        yield 'colega' => [null];
        foreach (PapelNaEquipe::cases() as $papel) {
            yield $papel->value => [$papel];
        }
    }

    #[TestDox('Outro escritório: 404')]
    public function testOutroEscritorio(): void
    {
        $this->entrar($this->primario());
        $alheia = AssembleiaFactory::new(['tenant' => TenantFactory::createOne()])->publicada()->create()->_real();

        $this->incluir($alheia);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->quantas($alheia));
    }

    #[TestDox('Sem o token da sessão nada é gravado; recusa de regra volta com o aviso')]
    public function testTokenERecusa(): void
    {
        $a = $this->assembleiaAberta();
        $this->entrar($this->primario());

        $this->client->request('POST', $this->base($a) . '/incluir', self::CAMPOS);
        self::assertSame(2, $this->quantas($a));
        $this->incluir($a, ['motivo' => '']);

        self::assertResponseRedirects($this->base($a));
        self::assertStringContainsString('Informe o motivo da inclusão', $this->client->followRedirect()->text());
        self::assertSame(2, $this->quantas($a));
    }

    #[TestDox('Antes da abertura e depois de encerrada o botão não aparece')]
    public function testForaDoMomento(): void
    {
        $this->entrar($this->primario());
        foreach (['aguardando', 'encerrada'] as $estado) {
            $tela = $this->client->request('GET', $this->base($this->assembleiaComUnidades($estado)));
            self::assertResponseIsSuccessful();
            self::assertCount(0, $tela->filter('#janela-incluir-participante'), $estado);
        }
    }

    private function assembleiaAberta(): Assembleia
    {
        $a = $this->assembleiaComUnidades('aberta');
        $a->travarLista();
        $this->em->flush();

        return $a;
    }

    /** @param array<string, string> $campos */
    private function incluir(Assembleia $a, array $campos = []): void
    {
        $this->client->request('POST', $this->base($a) . '/incluir', ['_token' => $this->token('voto_assembleia_' . $a->getId()), ...self::CAMPOS, ...$campos]);
    }

    private function quantas(Assembleia $a): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM voto.assembleia_unidade WHERE assembleia_id = ?', [$a->getId()]);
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
