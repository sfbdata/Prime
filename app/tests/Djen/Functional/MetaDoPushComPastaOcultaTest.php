<?php

declare(strict_types=1);

namespace App\Tests\Djen\Functional;

use App\Djen\Controller\PublicacaoPrazoController;
use App\Djen\Entity\PublicacaoDjen;
use App\Djen\UseCase\CriarMetaDoPrazoDaPublicacaoUseCase;
use App\Entity\Auth\User;
use App\Entity\Tarefa\Tarefa;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\NivelDeAcesso;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaPrazo;
use App\Processo\Entity\Processo;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * "Criar meta" da publicação do Push: a meta nasce só em pasta que a pessoa vê pelo cadeado e com a data do prazo do
 * teor dessa pasta; a pasta oculta (mesmo a de menor id) e o prazo dela não entram.
 */
#[CoversClass(PublicacaoPrazoController::class)]
#[CoversClass(CriarMetaDoPrazoDaPublicacaoUseCase::class)]
#[Group('djen')]
final class MetaDoPushComPastaOcultaTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;
    use CriaFixturesDjenTrait;

    private const NUMERO = '07099999920268070001';
    private const PERMISSOES = ['modules.djen.view', 'modules.processos.view', 'resources.pasta.view', 'resources.pasta.edit', 'modules.tarefas.view'];

    private Tenant $tenant;
    private User $primario;
    private User $ana;
    private Processo $processo;
    private PublicacaoDjen $pub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
        $this->ana = $this->criarColaborador($this->tenant, 'Ana Equipe', self::PERMISSOES);

        $this->processo = new Processo();
        $this->processo->setTenant($this->tenant);
        $this->processo->setNumeroProcesso(self::NUMERO);
        $this->processo->setClasseProcessual('Procedimento Comum');
        $this->em()->persist($this->processo);
        $this->em()->flush();

        $this->pub = $this->criarPublicacao($this->tenant, (string) random_int(900000000, 999999999), self::NUMERO);
        $this->pub->setProcesso($this->processo);
        $this->em()->flush();
    }

    private function pastaComPrazo(string $cliente, string $vence): Pasta
    {
        $pasta = $this->criarPasta($this->tenant, $cliente);
        $pasta->vincularProcesso($this->processo);
        $this->em()->persist(PastaPrazo::doPush($this->tenant, $pasta, (int) $this->pub->getId(), new \DateTimeImmutable('today'), PastaPrazo::TIPO_PRAZO, 'Contestação', new \DateTimeImmutable($vence), null, true));
        $this->em()->flush();

        return $pasta;
    }

    private function criarMetaComo(User $quem): string
    {
        $this->entrar($quem, $this->tenant);
        $token = (string) $this->client->request('GET', '/push-processual')->filter('[data-pp-lote] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/push-processual/publicacoes/' . $this->pub->getId() . '/meta', ['_token' => $token]);

        return $this->client->followRedirect()->text();
    }

    private function metaCriada(): ?Tarefa
    {
        $this->em()->clear();

        return $this->em()->getRepository(PublicacaoDjen::class)->find($this->pub->getId())?->getTarefa();
    }

    #[TestDox('Pasta oculta de id menor e pasta visível: a meta nasce na visível, com a data do prazo da visível')]
    public function testMetaNasceNaPastaVisivel(): void
    {
        $oculta = $this->pastaComPrazo('CLIENTE TRANCADO', '+20 days');
        $visivel = $this->pastaComPrazo('CLIENTE LIVRE', '+40 days');
        $this->trancar($oculta, $this->primario);

        $texto = $this->criarMetaComo($this->ana);

        self::assertLessThan($visivel->getId(), $oculta->getId());
        self::assertStringContainsString('Meta criada com prazo até ' . (new \DateTimeImmutable('+40 days'))->format('d/m/Y'), $texto);
        $meta = $this->metaCriada();
        self::assertNotNull($meta);
        self::assertSame($visivel->getId(), $meta->getPasta()?->getId());
        self::assertSame((new \DateTimeImmutable('+40 days'))->format('Y-m-d'), $meta->getPrazo()?->format('Y-m-d'));
    }

    #[TestDox('Guarda: com a pasta visível só para ver (cadeado Visualizar), a meta segue sem nascer')]
    public function testSoVerNaoCriaMetaNemCaiNaOculta(): void
    {
        $oculta = $this->pastaComPrazo('CLIENTE TRANCADO', '+20 days');
        $visivel = $this->pastaComPrazo('CLIENTE LIVRE', '+40 days');
        $this->trancar($oculta, $this->primario);
        $this->trancar($visivel, $this->primario, [[$this->ana, NivelDeAcesso::Visualizar]]);

        $texto = $this->criarMetaComo($this->ana);

        self::assertStringContainsString('Você não tem permissão para criar meta nesta pasta.', $texto);
        self::assertNull($this->metaCriada());
    }

    #[TestDox('Primário vê tudo: a meta segue nascendo na pasta de menor id, com a data dela')]
    public function testPrimarioSegueNaPastaDeMenorId(): void
    {
        $oculta = $this->pastaComPrazo('CLIENTE TRANCADO', '+20 days');
        $this->pastaComPrazo('CLIENTE LIVRE', '+40 days');
        $this->trancar($oculta, $this->primario);

        $this->criarMetaComo($this->primario);

        $meta = $this->metaCriada();
        self::assertNotNull($meta);
        self::assertSame($oculta->getId(), $meta->getPasta()?->getId());
        self::assertSame((new \DateTimeImmutable('+20 days'))->format('Y-m-d'), $meta->getPrazo()?->format('Y-m-d'));
    }
}
