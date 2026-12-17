<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\CedulaController;
use App\Voto\DTO\CedulaOutput;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\LiberacaoDoVoto;
use App\Voto\Entity\ParticipacaoNaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\UseCase\RegistrarVotoUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Zenstruck\Foundry\Test\Factories;

/**
 * Várias pautas abertas ao mesmo tempo (desenho 18 de 16/12/26, .vSala no estado "varias"): a cédula lista as liberadas e a
 * unidade vota uma de cada vez, em qualquer ordem. A gravação é a de sempre: aqui se confere que votar separado não
 * cria nada que ligue a unidade à escolha.
 */
#[CoversClass(CedulaController::class)]
#[CoversClass(CedulaOutput::class)]
#[Group('voto')]
final class VariasPautasNaCedulaTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Assembleia $assembleia;
    private UnidadeDaAssembleia $unidade;
    /** @var array<string, PautaDaAssembleia> */
    private array $pautas = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'voto'])?->reativar(null, new \DateTimeImmutable());
        $escritorio = TenantFactory::createOne(['name' => 'Várias ' . uniqid()])->_real();
        $this->liberar($escritorio);
        $this->assembleia = AssembleiaFactory::new()->publicada()->create(['tenant' => $escritorio])->_real();
        foreach (['Contas', 'Obra', 'Portão'] as $i => $titulo) {
            $this->pautas[$titulo] = PautaDaAssembleiaFactory::new()->comOpcoesPadrao()->aberta()
                ->create(['assembleia' => $this->assembleia, 'ordem' => $i + 1, 'titulo' => $titulo])->_real();
        }
        $this->unidade = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $this->assembleia])->_real();
    }

    #[TestDox('Três abertas: o cartão do desenho com uma linha e um Votar por pauta, e a página que se atualiza sozinha')]
    public function testListaDasLiberadas(): void
    {
        $tela = $this->abrir();

        $cartao = $tela->filter('.vcMain > .vC.vSala');
        self::assertCount(0, $tela->filter('[role="status"] button[data-vc-pauta]'), 'o aviso ao leitor de tela não envolve botão');
        self::assertCount(1, $cartao->filter('.vSala > i.bi-list-check'));
        self::assertSame('3 pautas liberadas', $cartao->filter('.vSala > b[role="status"]')->text());
        self::assertSame(
            'Vote uma de cada vez, na ordem que preferir. Cada voto é registrado em separado e o comprovante também.',
            $cartao->filter('.vSala > .vSalaD')->text(),
        );
        self::assertSame(['Contas', 'Obra', 'Portão'], $cartao->filter('.vSalaL > .vSalaP > .vSalaPTx > b')->each(static fn (Crawler $b): string => $b->text()));
        self::assertSame(array_fill(0, 3, 'Aberta para voto'), $this->situacoes($tela));
        self::assertSame(
            array_map(static fn (PautaDaAssembleia $p): string => (string) $p->getId(), array_values($this->pautas)),
            $cartao->filter('.vSalaP > [data-vc-acoes] > button.vB.vP[data-vc-abrir-cabine]')->each(static fn (Crawler $b): string => (string) $b->attr('data-vc-pauta')),
        );
        self::assertMatchesRegularExpression('/^Atualiza sozinho · \d{2}:\d{2} · não feche esta página$/u', $cartao->filter('.vSala > .vSalaH')->text());
        self::assertSame('30', $tela->filter('body')->attr('data-vc-recarregar'));

        // O voto em sequência continua, abaixo da lista e sem o destaque.
        $sequencia = $tela->filter('.vSala ~ .vcAcoes > button[data-vc-abrir-cabine]');
        self::assertSame('Votar em todas, em sequência', trim($sequencia->text()));
        self::assertSame('vB', $sequencia->attr('class'));
        self::assertNull($sequencia->attr('data-vc-pauta'));
        self::assertCount(1, $tela->filter('.vcAcoes > [data-vc-abrir-candidaturas]'));
        self::assertCount(1, $tela->filter('.vcAcoes > [data-vc-abrir-simulacao]'));
        self::assertCount(3, $tela->filter('.vcPauta'), 'os cartões das pautas continuam');
    }

    #[TestDox('Uma aberta só: sem lista, e o botão Votar de sempre')]
    public function testUmaAbertaSo(): void
    {
        $this->encerrar('Obra');
        $this->encerrar('Portão');

        $tela = $this->abrir();

        self::assertCount(0, $tela->filter('.vSala'));
        self::assertSame('Votar', trim($tela->filter('.vcAcoes > button.vB.vP[data-vc-abrir-cabine]')->text()));
        self::assertNull($tela->filter('body')->attr('data-vc-recarregar'));
    }

    #[TestDox('Votar na 2ª antes da 1ª: só a 2ª fica registrada, a 1ª e a 3ª continuam abertas para voto')]
    public function testSegundaAntesDaPrimeira(): void
    {
        self::assertSame(200, $this->votar('Obra', 1));

        $tela = $this->abrir();
        self::assertSame(['Aberta para voto', 'Voto registrado', 'Aberta para voto'], $this->situacoes($tela));
        self::assertCount(2, $tela->filter('.vSalaP button[data-vc-abrir-cabine]'));

        self::assertSame(200, $this->votar('Contas', 2));
        $tela = $this->abrir();
        self::assertSame(['Voto registrado', 'Voto registrado', 'Aberta para voto'], $this->situacoes($tela));
        self::assertCount(0, $tela->filter('.vSala ~ .vcAcoes > [data-vc-abrir-cabine]'), 'com uma só a votar, a sequência seria igual ao Votar da lista');

        self::assertSame(200, $this->votar('Portão', 1));
        self::assertCount(0, $this->abrir()->filter('[data-vc-abrir-cabine]'));
        self::assertSame([[0, 1], [1, 0], [1, 0]], [$this->contadores('Contas'), $this->contadores('Obra'), $this->contadores('Portão')]);
    }

    #[TestDox('A mesa encerra a pauta com a urna aberta: o voto é recusado com a mensagem, nada é gravado e as outras seguem')]
    public function testEncerradaComAUrnaAberta(): void
    {
        $dados = $this->dadosDaCabine($this->abrir());
        $this->encerrar('Obra');

        self::assertSame(422, $this->votar('Obra', 1, $dados));
        self::assertSame(RegistrarVotoUseCase::PAUTA_NAO_ABERTA, $this->mensagem());
        self::assertSame([0, 0], $this->contadores('Obra'));
        self::assertSame(0, $this->participacoes());

        self::assertSame(200, $this->votar('Contas', 1, $dados), 'a mesma página ainda vota nas outras');
        self::assertSame(['Voto registrado', 'Aberta para voto'], $this->situacoes($this->abrir()), 'a encerrada sai da lista');
    }

    #[TestDox('Duas vezes na mesma pauta: a segunda é recusada e não soma, mesmo com outra pauta votada no meio')]
    public function testDuasVezesNaMesmaPauta(): void
    {
        $dados = $this->dadosDaCabine($this->abrir());
        self::assertSame(200, $this->votar('Obra', 1, $dados));
        self::assertSame(200, $this->votar('Contas', 1, $dados));

        self::assertSame(422, $this->votar('Obra', 2, $dados));
        self::assertSame(RegistrarVotoUseCase::JA_VOTOU, $this->mensagem());
        self::assertSame([1, 0], $this->contadores('Obra'));
        self::assertSame(2, $this->participacoes());
    }

    #[TestDox('Suspensa fica na lista sem Votar; a que aguarda a mesa não entra; unidade não apta vê a lista sem direito')]
    public function testSituacoesSemVotar(): void
    {
        $this->pauta('Obra')->suspender('Conferência', 'Mesa');
        $this->em->flush();
        PautaDaAssembleiaFactory::new()->comOpcoesPadrao()->create(['assembleia' => $this->assembleia, 'ordem' => 4, 'titulo' => 'Aguardando']);

        $tela = $this->abrir();
        self::assertSame(['Aberta para voto', 'Suspensa pela mesa', 'Aberta para voto'], $this->situacoes($tela));
        self::assertCount(2, $tela->filter('.vSalaP button'));

        $inapta = UnidadeDaAssembleiaFactory::new()->inapta()->create(['assembleia' => $this->assembleia])->_real();
        $tela = $this->client->request('GET', '/votar/' . UnidadeDaAssembleiaFactory::tokenDe($inapta));
        self::assertSame(array_fill(0, 3, 'Sem direito nesta pauta'), $this->situacoes($tela));
        self::assertCount(0, $tela->filter('[data-vc-abrir-cabine]'));
    }

    #[TestDox('Presença: votar uma de cada vez não muda a hora já registrada')]
    public function testPresencaUmaVezSo(): void
    {
        $csrf = $this->dadosDaCabine($this->abrir())['csrf'];
        $this->registrarPresenca($csrf);
        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia_unidade SET presente_em = ? WHERE id = ?', [date('Y-m-d') . ' 08:07:00', $this->unidade->getId()]);

        foreach (['Obra', 'Contas', 'Portão'] as $titulo) {
            self::assertSame(200, $this->votar($titulo, 1));
            $this->registrarPresenca($csrf);
        }

        $presenteEm = $this->em->getConnection()->fetchOne('SELECT presente_em FROM voto.assembleia_unidade WHERE id = ?', [$this->unidade->getId()]);
        self::assertSame(date('Y-m-d') . ' 08:07:00', $presenteEm);
    }

    #[TestDox('Sigilo: cada voto separado grava só a participação (unidade, pauta e hora); nada nominal e nada no registro de alterações')]
    public function testNadaLigaAUnidadeAoVoto(): void
    {
        $banco = $this->em->getConnection();
        $ultima = (int) $banco->fetchOne('SELECT COALESCE(MAX(id), 0) FROM audit_log');

        foreach (['Portão' => 1, 'Contas' => 2, 'Obra' => 1] as $titulo => $numero) {
            self::assertSame(200, $this->votar($titulo, $numero));
        }

        $linha = $banco->fetchAssociative('SELECT * FROM voto.assembleia_participacao WHERE unidade_id = ? LIMIT 1', [$this->unidade->getId()]);
        self::assertIsArray($linha);
        $colunas = array_keys($linha);
        sort($colunas);
        self::assertSame(['comprovante_enviado_em', 'id', 'pauta_id', 'registrada_em', 'tenant_id', 'unidade_id'], $colunas);
        self::assertSame(3, $this->participacoes());
        self::assertSame(0, (int) $banco->fetchOne('SELECT COUNT(*) FROM voto.assembleia_voto_nominal WHERE unidade_id = ?', [$this->unidade->getId()]));
        $registradas = $banco->fetchFirstColumn('SELECT DISTINCT entity_class FROM audit_log WHERE id > ?', [$ultima]);
        self::assertSame([], array_values(array_diff($registradas, [ParticipacaoNaPauta::class])), 'o registro de alterações nunca cita opção nem contagem');
    }

    private function abrir(): Crawler
    {
        $tela = $this->client->request('GET', $this->link());
        self::assertResponseIsSuccessful();

        return $tela;
    }

    private function link(): string
    {
        return '/votar/' . UnidadeDaAssembleiaFactory::tokenDe($this->unidade);
    }

    /** @return list<string> */
    private function situacoes(Crawler $tela): array
    {
        return $tela->filter('.vSala > .vSalaL > .vSalaP > .vSalaPTx > div')->each(static fn (Crawler $d): string => $d->text());
    }

    /** @return array<string, mixed> */
    private function dadosDaCabine(Crawler $tela): array
    {
        return json_decode((string) $tela->filter('[data-vc-cabine-dados]')->attr('data-vc-cabine-dados'), true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed>|null $dados os da página já aberta; null abre a cédula de novo */
    private function votar(string $titulo, int $numero, ?array $dados = null): int
    {
        $dados ??= $this->dadosDaCabine($this->abrir());
        $pauta = $this->pauta($titulo);
        $opcao = $this->em->getConnection()->fetchOne('SELECT id FROM voto.assembleia_opcao WHERE pauta_id = ? AND numero = ? AND NOT abstencao', [$pauta->getId(), $numero]);
        $this->client->request('POST', str_replace('__PAUTA__', (string) $pauta->getId(), $dados['urlVotar']), [
            '_token' => $dados['csrf'], 'opcao' => [(string) $opcao],
        ], [], ['HTTP_ACCEPT' => 'application/json']);

        return $this->client->getResponse()->getStatusCode();
    }

    private function mensagem(): string
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['mensagem'];
    }

    private function registrarPresenca(string $csrf): void
    {
        $this->client->request('POST', $this->link() . '/presenca', ['_token' => $csrf]);
        self::assertResponseIsSuccessful();
    }

    private function encerrar(string $titulo): void
    {
        $this->pauta($titulo)->encerrar('Mesa', 'Determinação da mesa', new \DateTimeImmutable());
        $this->em->flush();
    }

    private function pauta(string $titulo): PautaDaAssembleia
    {
        $pauta = $this->em->find(PautaDaAssembleia::class, $this->pautas[$titulo]->getId());
        self::assertNotNull($pauta);

        return $pauta;
    }

    /** @return array{int, int} votos (unidades) de Sim e Não, relidos do banco */
    private function contadores(string $titulo): array
    {
        $totais = $this->em->getConnection()->fetchFirstColumn('SELECT total_unidades FROM voto.assembleia_opcao WHERE pauta_id = ? AND NOT abstencao ORDER BY numero', [$this->pautas[$titulo]->getId()]);

        return [(int) $totais[0], (int) $totais[1]];
    }

    private function participacoes(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM voto.assembleia_participacao WHERE unidade_id = ?', [$this->unidade->getId()]);
    }

    private function liberar(Tenant $tenant): void
    {
        $liberacao = new LiberacaoDoVoto($tenant);
        $liberacao->liberar();
        $this->em->persist($liberacao);
        $this->em->flush();
    }
}
