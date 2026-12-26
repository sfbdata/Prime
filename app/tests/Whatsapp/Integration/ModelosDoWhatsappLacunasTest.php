<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Tenant\Tenant;
use App\Repository\UserTenantRepository;
use App\Tenant\Service\RegraDosPrimarios;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Tests\Whatsapp\Apoio\PessoasDoEscritorio;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Whatsapp\DTO\ModeloInput;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Meta\ModeloNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\UseCase\EditarModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\SincronizarModelosDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * As lacunas do PR 2.5 fechadas no 2.5b: editar não apaga cabeçalho, rodapé nem botões do modelo (recusa antes da
 * Meta) e os exemplos do modelo vindo da Meta são aproveitados na sincronização.
 */
#[CoversClass(EditarModeloDoWhatsappUseCase::class)]
#[CoversClass(SincronizarModelosDoWhatsappUseCase::class)]
#[CoversClass(ModeloDoWhatsapp::class)]
final class ModelosDoWhatsappLacunasTest extends KernelTestCase
{
    use CenarioDoWhatsapp;
    use PessoasDoEscritorio;

    private const CORPO = 'Olá, {{1}}. Sua audiência é dia {{2}}.';

    private EntityManagerInterface $em;
    private ClienteDaMetaFalso $meta;
    private Tenant $tenant;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->meta = new ClienteDaMetaFalso();
        [$this->tenant] = $this->escritorioConectado('PN-LAC', 'WABA-LAC');
    }

    /** @return iterable<string, array{list<array<string, mixed>>}> */
    public static function componentesAlemDoCorpo(): iterable
    {
        $corpo = ['type' => 'BODY', 'text' => self::CORPO];
        yield 'cabeçalho' => [[['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Aviso'], $corpo]];
        yield 'rodapé' => [[$corpo, ['type' => 'FOOTER', 'text' => 'Escritório']]];
        yield 'botões' => [[$corpo, ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Ok']]]]];
    }

    /** @param list<array<string, mixed>> $componentes */
    #[DataProvider('componentesAlemDoCorpo')]
    #[TestDox('Editar modelo com $_dataName: recusa com texto claro e a Meta não é chamada')]
    public function testEditarRecusaComponenteAlemDoCorpo(array $componentes): void
    {
        $modelo = $this->modelo($componentes);

        try {
            $this->editar()->executar($this->primarioDe($this->tenant), $this->tenant, (int) $modelo->getId(), self::input());
            self::fail('Deveria recusar.');
        } catch (PedidoRecusadoNoWhatsapp $e) {
            self::assertStringContainsString('só o WhatsApp Manager edita', $e->getMessage());
        }
        self::assertSame([], $this->meta->chamadas, 'nada vai à Meta: ela apagaria o cabeçalho, o rodapé ou os botões');
        self::assertSame(SituacaoDoModelo::Aprovado, $modelo->getSituacao());
        self::assertSame($componentes, $modelo->getComponentes());
    }

    #[TestDox('Modelo só com o corpo (da Meta ou criado aqui) continua editável')]
    public function testSoCorpoEditavel(): void
    {
        $daMeta = $this->modelo([['type' => 'BODY', 'text' => self::CORPO]], '7001', 'da_meta');
        $criadoAqui = $this->modelo([], '7002', 'criado_aqui');

        foreach ([$daMeta, $criadoAqui] as $modelo) {
            self::assertTrue($modelo->temSoCorpo());
            $this->editar()->executar($this->primarioDe($this->tenant), $this->tenant, (int) $modelo->getId(), new ModeloInput($modelo->getNome(), 'pt_BR', CategoriaDoModelo::Utilidade, self::CORPO, ['Maria', '15/01']));
        }
        self::assertCount(2, $this->meta->modelosEditados);
    }

    #[TestDox('Sincronizar aproveita os exemplos do BODY da Meta; sem exemplo na Meta, fica nulo e a edição os exige')]
    public function testExemplosVindosDaMeta(): void
    {
        $this->meta->modelosNaMeta = [
            new ModeloNaMeta('8001', 'com_exemplo', 'pt_BR', 'UTILITY', 'APPROVED', null, self::CORPO, [['type' => 'BODY', 'text' => self::CORPO, 'example' => ['body_text' => [['Maria', '15/01']]]]], null),
            new ModeloNaMeta('8002', 'sem_exemplo', 'pt_BR', 'UTILITY', 'APPROVED', null, self::CORPO, [['type' => 'BODY', 'text' => self::CORPO]], null),
        ];
        $this->sincronizar()->executar($this->tenant, null);

        $com = $this->modelos()->porMetaId($this->tenant, '8001');
        $sem = $this->modelos()->porMetaId($this->tenant, '8002');
        self::assertSame(['Maria', '15/01'], $com?->getExemplos());
        self::assertNull($sem?->getExemplos());

        // Já existente sem exemplo: uma nova sincronização com exemplo preenche; sem exemplo, não apaga o que havia.
        $this->meta->modelosNaMeta[1] = new ModeloNaMeta('8002', 'sem_exemplo', 'pt_BR', 'UTILITY', 'APPROVED', null, self::CORPO, [['type' => 'BODY', 'text' => self::CORPO, 'example' => ['body_text' => [['Ana', '20/02']]]]], null);
        $this->meta->modelosNaMeta[0] = new ModeloNaMeta('8001', 'com_exemplo', 'pt_BR', 'UTILITY', 'APPROVED', null, self::CORPO, [['type' => 'BODY', 'text' => self::CORPO]], null);
        $this->sincronizar()->executar($this->tenant, null);
        self::assertSame(['Ana', '20/02'], $sem?->getExemplos());
        self::assertSame(['Maria', '15/01'], $com?->getExemplos());

        $this->expectException(PedidoRecusadoNoWhatsapp::class);
        $this->expectExceptionMessage('Dê um exemplo para cada variável');
        $this->editar()->executar($this->primarioDe($this->tenant), $this->tenant, (int) $this->semExemplo()->getId(), new ModeloInput('x', 'pt_BR', CategoriaDoModelo::Utilidade, self::CORPO, []));
    }

    #[TestDox('exemplosDosComponentes: lê o body_text; formato estranho vira nulo')]
    public function testLeitorDeExemplos(): void
    {
        self::assertSame(['a'], ModeloDoWhatsapp::exemplosDosComponentes([['type' => 'body', 'example' => ['body_text' => [['a']]]]]));
        self::assertNull(ModeloDoWhatsapp::exemplosDosComponentes([]));
        self::assertNull(ModeloDoWhatsapp::exemplosDosComponentes([['type' => 'BODY', 'example' => ['body_text' => [[1, 'b']]]]]));
        self::assertNull(ModeloDoWhatsapp::exemplosDosComponentes([['type' => 'HEADER', 'example' => ['body_text' => [['a']]]]]));
    }

    private function semExemplo(): ModeloDoWhatsapp
    {
        return $this->modelo([['type' => 'BODY', 'text' => self::CORPO]], '7777', 'sem_exemplo_local');
    }

    /** @param list<array<string, mixed>> $componentes */
    private function modelo(array $componentes, string $metaId = '7001', string $nome = 'aviso_audiencia'): ModeloDoWhatsapp
    {
        $modelo = ModeloDoWhatsapp::daMeta($this->tenant, $metaId, $nome, 'pt_BR', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Aprovado, self::CORPO, $componentes, new \DateTimeImmutable());
        $this->em->persist($modelo);
        $this->em->flush();

        return $modelo;
    }

    private static function input(): ModeloInput
    {
        return new ModeloInput('aviso_audiencia', 'pt_BR', CategoriaDoModelo::Utilidade, self::CORPO, ['Maria', '15/01']);
    }

    private function modelos(): ModeloDoWhatsappRepository
    {
        return static::getContainer()->get(ModeloDoWhatsappRepository::class);
    }

    private function conexao(): ConexaoAtivaDoWhatsapp
    {
        return new ConexaoAtivaDoWhatsapp(static::getContainer()->get(ConexaoWhatsappRepository::class), self::cofreDeTeste());
    }

    private function editar(): EditarModeloDoWhatsappUseCase
    {
        $c = static::getContainer();
        $primario = new PrimarioDoWhatsapp($c->get(UserTenantRepository::class), $c->get(RegraDosPrimarios::class));

        return new EditarModeloDoWhatsappUseCase($this->em, $this->modelos(), $this->conexao(), $this->meta, $primario, $c->get(TrilhaDoWhatsapp::class), $c->get(ClockInterface::class));
    }

    private function sincronizar(): SincronizarModelosDoWhatsappUseCase
    {
        $c = static::getContainer();

        return new SincronizarModelosDoWhatsappUseCase($this->em, $this->modelos(), $this->conexao(), $this->meta, $c->get(TrilhaDoWhatsapp::class), $c->get(ClockInterface::class));
    }
}
