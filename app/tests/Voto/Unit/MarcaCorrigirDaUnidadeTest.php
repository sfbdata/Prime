<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\LinhaDeUnidade;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** A marca "Corrigir" na unidade: só as chaves cpf e email, nula quando vazia, apagada por editar e por corrigir o contato. */
#[CoversClass(UnidadeDaAssembleia::class)]
#[CoversClass(LinhaDeUnidade::class)]
final class MarcaCorrigirDaUnidadeTest extends TestCase
{
    #[TestDox('Só as chaves cpf e email, com texto não vazio, entram na marca; sem nenhuma, a unidade não precisa de correção')]
    public function testMarcaLimpa(): void
    {
        $a = new Assembleia(new Tenant(), 'AGO', PesoDoVoto::Unidade, 'Gestora');

        $u = new UnidadeDaAssembleia($a, '101', 's', 'h', marcaCorrigir: ['cpf' => '123', 'email' => '', 'outra' => 'x']);
        self::assertSame(['cpf' => '123'], $u->getMarcaCorrigir());
        self::assertTrue($u->precisaCorrigir());

        $vazia = new UnidadeDaAssembleia($a, '102', 's2', 'h2', marcaCorrigir: ['email' => '', 'x' => 'y']);
        self::assertSame([], $vazia->getMarcaCorrigir());
        self::assertFalse($vazia->precisaCorrigir());
    }

    #[TestDox('editarCadastro e corrigirContato com linha sem marca apagam a marca; a unidade segue apta e com o mesmo peso')]
    public function testEditarECorrigirApagam(): void
    {
        $a = new Assembleia(new Tenant(), 'AGO', PesoDoVoto::Unidade, 'Gestora');
        $u = new UnidadeDaAssembleia($a, '101', 's', 'h', 'A', marcaCorrigir: ['cpf' => '123', 'email' => 'x@']);
        $peso = $u->pesoDoVoto();

        $u->corrigirContato(new LinhaDeUnidade(1, '101', 'A', null, null, 'Ana', 'ana@exemplo.com'));
        self::assertSame([], $u->getMarcaCorrigir(), 'linha sem marca: tudo resolvido');

        $v = new UnidadeDaAssembleia($a, '102', 's2', 'h2', 'A', marcaCorrigir: ['cpf' => '123']);
        $v->editarCadastro(new LinhaDeUnidade(1, '102', 'A', null, null, null, null));
        self::assertFalse($v->precisaCorrigir());
        self::assertTrue($u->isApta());
        self::assertSame($peso, $u->pesoDoVoto());
    }
}
