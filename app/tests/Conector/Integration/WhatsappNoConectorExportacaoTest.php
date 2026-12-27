<?php

declare(strict_types=1);

namespace App\Tests\Conector\Integration;

use App\Conector\Exception\ErroDaFerramenta;
use App\Conector\Ferramenta\ExportarRegistroFerramenta;
use App\Conector\Service\ConversasDoWhatsappNoConector;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Tests\Conector\Support\CenarioDoWhatsappNoConectorTrait;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\RegistroExportadoDoWhatsapp;
use App\Whatsapp\UseCase\ExportarConversaDoWhatsappUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * `exportar_registro` (spec mcp-remoto-oauth 6.10, PR 2.8b da spec whatsapp-api-oficial-1812): o mesmo "Exportar" da
 * central pelo conector. Gera o PDF com selo, grava o registro e a nota "Registro exportado"; devolve o código e os
 * endereços, nunca o PDF. As travas e a B4 são as de toda ferramenta do WhatsApp.
 */
#[CoversClass(ExportarRegistroFerramenta::class)]
final class WhatsappNoConectorExportacaoTest extends KernelTestCase
{
    use CenarioDoWhatsappNoConectorTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->montarCenario();
    }

    protected function tearDown(): void
    {
        static::getContainer()->get('services_resetter')->reset();
        parent::tearDown();
    }

    #[TestDox('exportar_registro: gera o registro sem as notas internas, com o PDF guardado, a nota na conversa e os endereços')]
    public function testExporta(): void
    {
        $notas = $this->mensagensNoBanco($this->conversaId, 'nota');

        $resposta = $this->executar(ExportarRegistroFerramenta::class, ['conversa_id' => $this->conversaId]);

        self::assertSame('gerado', $resposta->dados['estado']);
        self::assertFalse($resposta->dados['com_notas'], 'as notas internas só entram quando pedidas');
        $registro = $this->em()->find(RegistroExportadoDoWhatsapp::class, $resposta->dados['registro_id']);
        self::assertNotNull($registro);
        self::assertSame($this->conversaId, $registro->getConversa()->getId());
        self::assertSame($this->escritorioId, $registro->getTenant()?->getId());
        self::assertSame($this->pessoaId, $registro->getEmitidoPor()?->getId());
        self::assertSame($registro->getCodigo(), $resposta->dados['codigo']);
        self::assertFalse($registro->isComNotasInternas());
        self::assertTrue(static::getContainer()->get(ArmazenamentoDeArquivos::class)->existe(ChavesDeWhatsapp::registroExportado($registro)), 'o PDF foi guardado');
        self::assertSame($notas + 1, $this->mensagensNoBanco($this->conversaId, 'nota'), 'a nota "Registro exportado" na conversa');
        self::assertSame(1, $this->notasComOTexto(sprintf(ExportarConversaDoWhatsappUseCase::NOTA_SEM, $registro->getCodigo())));
        self::assertStringEndsWith('/' . $registro->getTokenValidacao(), $resposta->dados['validacao']);
        self::assertMatchesRegularExpression('#^https?://#', $resposta->dados['validacao'], 'a validação é o endereço público inteiro');
        self::assertMatchesRegularExpression('#^https?://.+/whatsapp/exportacoes/' . $registro->getId() . '/pdf$#', $resposta->dados['baixar']);
        self::assertSame(['registro' => 1], $resposta->contagens);
        self::assertSame(['conversa' => [$this->conversaId], 'registro' => [(int) $registro->getId()]], $resposta->ids);
        self::assertSame(1, $this->trilhaDoRegistro(), 'a trilha do WhatsApp registra a exportação');
    }

    #[TestDox('exportar_registro: com_notas = true leva as notas internas e a nota diz isso')]
    public function testExportaComNotas(): void
    {
        $resposta = $this->executar(ExportarRegistroFerramenta::class, ['conversa_id' => $this->conversaId, 'com_notas' => true]);

        self::assertTrue($resposta->dados['com_notas']);
        $registro = $this->em()->find(RegistroExportadoDoWhatsapp::class, $resposta->dados['registro_id']);
        self::assertNotNull($registro);
        self::assertTrue($registro->isComNotasInternas());
        self::assertSame(1, $this->notasComOTexto(sprintf(ExportarConversaDoWhatsappUseCase::NOTA_COM, $registro->getCodigo())));
    }

    #[TestDox('exportar_registro: sem o escopo de escrita, sem permissão; com_notas que não é sim ou não e campo a mais, entrada inválida; conversa que não existe, não encontrado')]
    public function testRecusasDaEntrada(): void
    {
        try {
            static::getContainer()->get(ExportarRegistroFerramenta::class)->executar(['conversa_id' => $this->conversaId], $this->chamadaDe($this->pessoaId, ['mcp:leitura']));
            self::fail('deveria recusar sem mcp:escrita');
        } catch (ErroDaFerramenta $e) {
            self::assertSame(ErroDaFerramenta::MOTIVO_SEM_PERMISSAO, $e->motivo);
        }
        $this->assertRecusa(ExportarRegistroFerramenta::class, ['conversa_id' => $this->conversaId, 'com_notas' => 'sim'], ErroDaFerramenta::MOTIVO_ENTRADA_INVALIDA);
        $this->assertRecusa(ExportarRegistroFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => 'Oi'], ErroDaFerramenta::MOTIVO_ENTRADA_INVALIDA);
        $this->assertRecusa(ExportarRegistroFerramenta::class, ['conversa_id' => '12'], ErroDaFerramenta::MOTIVO_ENTRADA_INVALIDA);
        $this->assertRecusa(ExportarRegistroFerramenta::class, ['conversa_id' => 999999999], ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO);
        $this->assertNadaExportado();
    }

    #[TestDox('exportar_registro: outro escritório e B4, não encontrado; pasta em segredo, em segredo; nada é exportado')]
    public function testForaDoAlcance(): void
    {
        $alheia = $this->outraConversa($this->escritorio('Outro'), 'Joana Alheia', '5561977776666');
        $this->assertRecusa(ExportarRegistroFerramenta::class, ['conversa_id' => (int) $alheia->getId()], ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO);

        $this->mudarConversa($this->conversaId, 'pasta_id', $this->pastaDoCenario(1)->getId());
        $this->assertRecusa(ExportarRegistroFerramenta::class, ['conversa_id' => $this->conversaId], ErroDaFerramenta::MOTIVO_EM_SEGREDO);

        $this->mudarConversa($this->conversaId, 'pasta_id', null);
        $this->mudarConversa($this->conversaId, 'responsavel_id', $this->colegaDoCenario()->getId());
        $this->assertRecusa(ExportarRegistroFerramenta::class, ['conversa_id' => $this->conversaId], ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO);
        $this->assertRecusa(ExportarRegistroFerramenta::class, ['conversa_id' => $this->conversaId], ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO, pessoaId: (int) $this->primarioDoCenario()->getId());
        $this->assertNadaExportado();
    }

    #[TestDox('exportar_registro: como na central, a conversa que outra pessoa conduz e a pessoa vê pela pasta é exportada')]
    public function testDeOutroResponsavelVistaPelaPasta(): void
    {
        $this->mudarConversa($this->conversaId, 'pasta_id', $this->pastaDoCenario()->getId());
        $this->mudarConversa($this->conversaId, 'responsavel_id', $this->colegaDoCenario()->getId());

        $resposta = $this->executar(ExportarRegistroFerramenta::class, ['conversa_id' => $this->conversaId]);
        self::assertSame('gerado', $resposta->dados['estado']);

        $doPrimario = $this->executar(ExportarRegistroFerramenta::class, ['conversa_id' => $this->conversaId], (int) $this->primarioDoCenario()->getId());
        self::assertSame('gerado', $doPrimario->dados['estado'], 'o primário, sem o passe, exporta como colaborador pela pasta');
    }

    #[TestDox('exportar_registro: passou do limite da pessoa no escritório, recusa e nada é gerado')]
    public function testLimite(): void
    {
        // A última chamadaDe: o reset dos serviços também zera o armazenamento do limitador.
        $chamada = $this->chamadaDe($this->pessoaId);
        $chave = 'conector-exportar-' . $this->escritorioId . '-' . $this->pessoaId;
        static::getContainer()->get('limiter.whatsapp_responder')->create($chave)->consume(20);

        try {
            static::getContainer()->get(ExportarRegistroFerramenta::class)->executar(['conversa_id' => $this->conversaId], $chamada);
            self::fail('deveria recusar pelo limite');
        } catch (ErroDaFerramenta $e) {
            self::assertSame(ExportarRegistroFerramenta::MOTIVO_LIMITE, $e->motivo);
            self::assertSame(ExportarRegistroFerramenta::LIMITE, $e->getMessage());
        }
        $this->assertNadaExportado();
    }

    #[TestDox('exportar_registro: sem o módulo e o Master de fora recusam sem exportar')]
    public function testTravas(): void
    {
        $semWhatsapp = $this->colegaDoCenario(['modules.pastas.view']);
        $this->assertRecusa(ExportarRegistroFerramenta::class, ['conversa_id' => $this->conversaId], ErroDaFerramenta::MOTIVO_SEM_PERMISSAO, pessoaId: (int) $semWhatsapp->getId());

        try {
            static::getContainer()->get(ExportarRegistroFerramenta::class)->executar(['conversa_id' => $this->conversaId], $this->chamadaDoMasterDeFora(['mcp:leitura', 'mcp:escrita']));
            self::fail('deveria recusar o Master de fora');
        } catch (ErroDaFerramenta $e) {
            self::assertSame(ErroDaFerramenta::MOTIVO_RECUSADA, $e->motivo);
            self::assertSame(ConversasDoWhatsappNoConector::FORA_DO_ALCANCE, $e->getMessage());
        }
        $this->assertNadaExportado();
    }

    #[TestDox('exportar_registro: a chave whatsapp do Master desligada, função desligada e nada é exportado')]
    public function testChaveDesligada(): void
    {
        $this->desligarAChave();
        $this->assertRecusa(ExportarRegistroFerramenta::class, ['conversa_id' => $this->conversaId], ErroDaFerramenta::MOTIVO_FUNCAO_DESLIGADA);
        $this->assertNadaExportado();
    }

    #[TestDox('exportar_registro: escritório não liberado pelo Master recusa sem dizer se a conversa existe')]
    public function testEscritorioNaoLiberado(): void
    {
        $this->bloquearOEscritorio();
        $this->assertRecusa(ExportarRegistroFerramenta::class, ['conversa_id' => $this->conversaId], ErroDaFerramenta::MOTIVO_RECUSADA, ConversasDoWhatsappNoConector::FORA_DO_ALCANCE);
        $this->assertNadaExportado();
    }

    private function assertNadaExportado(): void
    {
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM whatsapp_registro_exportado'));
        self::assertSame(1, $this->mensagensNoBanco($this->conversaId, 'nota'), 'só a nota do cenário');
    }

    private function notasComOTexto(string $texto): int
    {
        return (int) $this->em()->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM whatsapp_mensagem WHERE conversa_id = ? AND direcao = 'nota' AND texto = ?",
            [$this->conversaId, $texto],
        );
    }

    private function trilhaDoRegistro(): int
    {
        return (int) $this->em()->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM whatsapp_trilha WHERE tenant_id = ? AND acao = 'registro_exportado' AND conversa_ref = ?",
            [$this->escritorioId, $this->conversaId],
        );
    }
}
