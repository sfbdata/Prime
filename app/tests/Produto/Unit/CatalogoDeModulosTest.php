<?php

declare(strict_types=1);

namespace App\Tests\Produto\Unit;

use App\Produto\Enum\Produto;
use App\Produto\Service\CatalogoDeModulos;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Catálogo dos módulos que o usuário primário liga e desliga (spec configuracoes-m8-secoes-e-finblue §3): a ordem do
 * desenho, o produto de cada um e a rota que cada um bloqueia.
 */
#[CoversClass(CatalogoDeModulos::class)]
final class CatalogoDeModulosTest extends TestCase
{
    #[TestDox('os 13 módulos na ordem do desenho bj-config.js')]
    public function testOrdemDoDesenho(): void
    {
        self::assertSame(
            ['demandas', 'metas', 'push', 'assinatura', 'agenda', 'trabalho', 'ponto', 'voto', 'calculo', 'servicedesk', 'cobrancas', 'kanban', 'ia'],
            CatalogoDeModulos::chaves(),
        );
    }

    /** @return iterable<string, array{0: string, 1: ?string}> */
    public static function rotas(): iterable
    {
        yield 'agenda' => ['agenda_index', 'agenda'];
        yield 'agenda legado' => ['app_agenda_evento_novo', 'agenda'];
        yield 'push' => ['push_processual_index', 'push'];
        yield 'metas' => ['tarefa_minhas', 'metas'];
        yield 'ponto' => ['ponto_index', 'ponto'];
        yield 'horas pagas da ficha do colaborador ficam livres' => ['ponto_horas_pagas_lancar', null];
        yield 'jornada da ficha do colaborador fica livre' => ['app_jornada_tenant_get', null];
        yield 'assinatura' => ['assinatura_eletronica_index', 'assinatura'];
        yield 'ia' => ['chat_ia_index', 'ia'];
        yield 'inteligência' => ['inteligencia_painel', 'ia'];
        yield 'expediente não é módulo' => ['expediente_index', null];
        yield 'perfil não é módulo' => ['perfil_configuracoes_modulos', null];
        yield 'sem rota' => ['', null];
    }

    #[DataProvider('rotas')]
    #[TestDox('a rota $rota pertence ao módulo $esperado')]
    public function testModuloDaRota(string $rota, ?string $esperado): void
    {
        self::assertSame($esperado, CatalogoDeModulos::moduloDaRota($rota));
    }

    #[TestDox('produto, tela do Master e atalho do topo de cada módulo; chave fora do catálogo não existe')]
    public function testDadosDoModulo(): void
    {
        self::assertTrue(CatalogoDeModulos::existe('agenda'));
        self::assertFalse(CatalogoDeModulos::existe('expediente'));
        self::assertSame(Produto::Ponto, CatalogoDeModulos::produto('ponto'));
        self::assertSame(Produto::Expediente, CatalogoDeModulos::produto('demandas'));
        self::assertSame('trabalho', CatalogoDeModulos::recurso('trabalho'));
        self::assertNull(CatalogoDeModulos::recurso('agenda'));
        self::assertSame('servicedesk', CatalogoDeModulos::atalho('servicedesk'));
        self::assertNull(CatalogoDeModulos::atalho('kanban'));
    }
}
