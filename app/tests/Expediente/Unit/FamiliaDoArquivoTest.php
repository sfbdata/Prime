<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use App\Expediente\DTO\ArquivoAchadoOutput;
use App\Expediente\DTO\FamiliaDoArquivo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

#[CoversClass(FamiliaDoArquivo::class)]
#[CoversClass(ArquivoAchadoOutput::class)]
#[Group('expediente')]
final class FamiliaDoArquivoTest extends TestCase
{
    #[TestDox('a família sai da extensão, sem diferença de maiúscula; sem extensão conhecida é "outro"')]
    public function testFamilia(): void
    {
        $casos = ['Laudo.PDF' => 'documento', 'a.xlsm' => 'planilha', 'foto.HEIC' => 'imagem', 'x.key' => 'apresentacao', 'audio.opus' => 'midia',
            'carta.eml' => 'email', 'tudo.7z' => 'compactado', 'peca.pdf.p7s' => 'assinatura', 'sem extensao' => 'outro', '.pdf' => 'documento', 'x.' => 'outro'];
        foreach ($casos as $nome => $familia) {
            self::assertSame($familia, FamiliaDoArquivo::doNome($nome)->value, $nome);
        }
    }

    #[TestDox('toda família tem nome nos dois idiomas e ícone próprio do desenho')]
    public function testTodaFamiliaTemNomeEIcone(): void
    {
        foreach (['pt_BR', 'en'] as $idioma) {
            $nomes = Yaml::parseFile(dirname(__DIR__, 3) . "/translations/expediente/messages+intl-icu.{$idioma}.yaml")['expediente']['arquivos']['familia'];
            self::assertSame(array_map(static fn (FamiliaDoArquivo $f): string => $f->value, FamiliaDoArquivo::cases()), array_keys($nomes), $idioma);
        }
        $icones = array_map(static fn (FamiliaDoArquivo $f): string => $f->icone(), FamiliaDoArquivo::cases());
        self::assertSame($icones, array_unique($icones));
    }

    #[TestDox('o tamanho segue o desenho: KB até 1 MB, depois MB com vírgula; desconhecido não aparece')]
    public function testTamanho(): void
    {
        foreach ([0 => '', 1 => '1 KB', 187392 => '183 KB', 1048576 => '1024 KB', 1468006 => '1,4 MB'] as $bytes => $texto) {
            self::assertSame($texto, ArquivoAchadoOutput::tamanhoDe($bytes));
        }
    }
}
