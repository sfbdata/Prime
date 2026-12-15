<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Unit;

use App\Integracao\Entity\TipoDeDocumentoDoFinblue;
use App\Integracao\Service\ReconhecedorDeDocumentoDoFinblue;
use App\Pasta\Entity\PastaDocumento;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** O palpite pelo nome: só abre a pergunta, nunca envia. */
#[CoversClass(ReconhecedorDeDocumentoDoFinblue::class)]
final class ReconhecedorDeDocumentoDoFinblueTest extends TestCase
{
    /** @return iterable<string, array{string, ?TipoDeDocumentoDoFinblue}> */
    public static function nomes(): iterable
    {
        yield 'contrato de honorários' => ['Contrato de Honorários assinado.pdf', TipoDeDocumentoDoFinblue::ContratoDeHonorarios];
        yield 'contrato com separadores' => ['contrato_de_honorarios-final.pdf', TipoDeDocumentoDoFinblue::ContratoDeHonorarios];
        yield 'RG' => ['RG do cliente.pdf', TipoDeDocumentoDoFinblue::Identificacao];
        yield 'RG colado por sublinhado' => ['joao_rg.jpg', TipoDeDocumentoDoFinblue::Identificacao];
        yield 'CNH' => ['CNH.pdf', TipoDeDocumentoDoFinblue::Identificacao];
        yield 'os dois: vale o contrato' => ['Contrato de honorários e RG.pdf', TipoDeDocumentoDoFinblue::ContratoDeHonorarios];
        yield 'outro documento' => ['Petição inicial.pdf', null];
        yield 'rg no meio de outra palavra' => ['cargos e encargos.pdf', null];
    }

    #[TestDox('o nome do arquivo decide o palpite: $_dataName')]
    #[DataProvider('nomes')]
    public function testPeloNome(string $nome, ?TipoDeDocumentoDoFinblue $esperado): void
    {
        self::assertSame($esperado, ReconhecedorDeDocumentoDoFinblue::tipoPeloNome($this->documento($nome)));
    }

    #[TestDox('categoria exata não gera palpite, nem do mesmo tipo nem do outro')]
    public function testCategoriaExata(): void
    {
        foreach ([PastaDocumento::CATEGORIA_CONTRATO, PastaDocumento::CATEGORIA_IDENTIFICACAO] as $categoria) {
            self::assertNull(ReconhecedorDeDocumentoDoFinblue::tipoPeloNome($this->documento('RG e contrato de honorários.pdf', $categoria)));
        }
    }

    #[TestDox('o título só conta quando o arquivo não tem nome: a pergunta é sobre o que a tela mostra')]
    public function testTitulo(): void
    {
        self::assertNull(ReconhecedorDeDocumentoDoFinblue::tipoPeloNome($this->documento('foto.pdf')->setTitulo('RG do cliente')));
        self::assertSame(TipoDeDocumentoDoFinblue::Identificacao, ReconhecedorDeDocumentoDoFinblue::tipoPeloNome($this->documento(' ')->setTitulo('RG do cliente')));
    }

    private function documento(string $nome, string $categoria = PastaDocumento::CATEGORIA_DEMAIS): PastaDocumento
    {
        return (new PastaDocumento())->setCategoria($categoria)->setNomeOriginal($nome)->setTitulo($nome);
    }
}
