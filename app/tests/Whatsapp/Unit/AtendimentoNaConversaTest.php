<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EtiquetaDoWhatsapp;
use App\Whatsapp\Entity\RespostaRapidaDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConversa;
use App\Whatsapp\Exception\DadoInvalidoNoWhatsappException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Atendimento da central (PR 2.3, spec whatsapp-api-oficial-1812 §4.3): os métodos de domínio da conversa e do
 * atendimento, a etiqueta e a resposta rápida, sem banco.
 */
#[CoversClass(ConversaDoWhatsapp::class)]
#[CoversClass(AtendimentoDoWhatsapp::class)]
#[CoversClass(EtiquetaDoWhatsapp::class)]
#[CoversClass(RespostaRapidaDoWhatsapp::class)]
#[CoversClass(DadoInvalidoNoWhatsappException::class)]
final class AtendimentoNaConversaTest extends TestCase
{
    private Tenant $tenant;
    private ConversaDoWhatsapp $conversa;
    private AtendimentoDoWhatsapp $atendimento;
    private \DateTimeImmutable $agora;

    protected function setUp(): void
    {
        $this->tenant = new Tenant();
        $this->agora = new \DateTimeImmutable('2026-12-18 10:00:00');
        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos('5561999998888'), null, $this->agora);
        $this->conversa = new ConversaDoWhatsapp($this->tenant, $contato);
        $this->atendimento = new AtendimentoDoWhatsapp($this->tenant, $this->conversa, 2026, 123, $this->agora);
        $this->conversa->comecarAtendimento($this->atendimento);
    }

    #[TestDox('fixar, desafixar, não lida, lida, arquivar e desarquivar trocam só a própria marca')]
    public function testMarcasSimples(): void
    {
        $this->conversa->fixar();
        $this->conversa->marcarNaoLida();
        $this->conversa->arquivar();
        self::assertTrue($this->conversa->isFixada());
        self::assertFalse($this->conversa->isLida());
        self::assertTrue($this->conversa->isArquivada());

        $this->conversa->desafixar();
        $this->conversa->marcarLida();
        $this->conversa->desarquivar();
        self::assertFalse($this->conversa->isFixada());
        self::assertTrue($this->conversa->isLida());
        self::assertFalse($this->conversa->isArquivada());
        self::assertSame(SituacaoDaConversa::Aberta, $this->conversa->getSituacao());
    }

    #[TestDox('assumir troca o responsável mesmo de outro; o atendimento guarda só o primeiro; liberar deixa sem responsável')]
    public function testAssumirELiberar(): void
    {
        $ana = $this->usuario(1);
        $bia = $this->usuario(2);

        $this->conversa->assumir($ana, $this->agora);
        $this->conversa->assumir($bia, $this->agora->modify('+1 hour'));

        self::assertSame($bia, $this->conversa->getResponsavel());
        self::assertSame($ana, $this->atendimento->getResponsavel());
        self::assertEquals($this->agora, $this->atendimento->getAssumidoEm());

        $this->conversa->liberar();
        self::assertNull($this->conversa->getResponsavel());
    }

    #[TestDox('transferir passa a conversa para outra pessoa; para quem já é o responsável, recusa')]
    public function testTransferir(): void
    {
        $ana = $this->usuario(1);
        $bia = $this->usuario(2);
        $this->conversa->assumir($ana, $this->agora);

        $this->conversa->transferir($bia, $this->agora);
        self::assertSame($bia, $this->conversa->getResponsavel());

        $this->expectException(DadoInvalidoNoWhatsappException::class);
        $this->expectExceptionMessage('whatsapp.recusa.transferir_mesmo');
        $this->conversa->transferir($bia, $this->agora);
    }

    #[TestDox('finalizar grava quando e quem no atendimento; não finaliza duas vezes')]
    public function testFinalizar(): void
    {
        $ana = $this->usuario(1);

        $this->conversa->finalizar($ana, $this->agora);

        self::assertSame(SituacaoDaConversa::Finalizada, $this->conversa->getSituacao());
        self::assertFalse($this->atendimento->estaAberto());
        self::assertSame($ana, $this->atendimento->getFinalizadoPor());
        self::assertEquals($this->agora, $this->atendimento->getFinalizadoEm());

        $this->expectException(DadoInvalidoNoWhatsappException::class);
        $this->expectExceptionMessage('whatsapp.recusa.atendimento_finalizado');
        $this->conversa->finalizar($ana, $this->agora);
    }

    #[TestDox('reabrir volta a conversa às abertas e reabre o MESMO atendimento, com o mesmo protocolo; conversa aberta não reabre')]
    public function testReabrir(): void
    {
        $this->conversa->finalizar($this->usuario(1), $this->agora);

        $this->conversa->reabrir();

        self::assertSame(SituacaoDaConversa::Aberta, $this->conversa->getSituacao());
        self::assertSame($this->atendimento, $this->conversa->getAtendimentoAtual());
        self::assertSame('2026-000123', $this->atendimento->getProtocolo());
        self::assertTrue($this->atendimento->estaAberto());
        self::assertNull($this->atendimento->getFinalizadoPor());

        $this->expectException(DadoInvalidoNoWhatsappException::class);
        $this->expectExceptionMessage('whatsapp.recusa.atendimento_aberto');
        $this->conversa->reabrir();
    }

    #[TestDox('etiqueta: aplicar não repete, remover tira; etiqueta de outro escritório é recusada')]
    public function testEtiquetas(): void
    {
        $urgente = new EtiquetaDoWhatsapp($this->tenant, '  Urgente ', null, $this->agora);
        self::assertSame('Urgente', $urgente->getNome());

        $this->conversa->aplicarEtiqueta($urgente);
        $this->conversa->aplicarEtiqueta($urgente);
        self::assertSame([$urgente], $this->conversa->getEtiquetas());

        $this->conversa->removerEtiqueta($urgente);
        self::assertSame([], $this->conversa->getEtiquetas());

        $this->expectException(\InvalidArgumentException::class);
        $this->conversa->aplicarEtiqueta(new EtiquetaDoWhatsapp(new Tenant(), 'Outra', null, $this->agora));
    }

    #[TestDox('nome de etiqueta vazio ou com mais de 40 caracteres: recusado')]
    public function testNomeDaEtiquetaInvalido(): void
    {
        foreach (['', '   ', str_repeat('a', 41)] as $nome) {
            try {
                new EtiquetaDoWhatsapp($this->tenant, $nome, null, $this->agora);
                self::fail('deveria recusar "' . $nome . '"');
            } catch (DadoInvalidoNoWhatsappException $e) {
                self::assertSame('whatsapp.recusa.etiqueta_nome', $e->getMessage());
            }
        }
        self::assertSame(str_repeat('a', 40), (new EtiquetaDoWhatsapp($this->tenant, str_repeat('a', 40), null, $this->agora))->getNome());
    }

    #[TestDox('resposta rápida: atalho em minúsculas, sem espaço nas pontas; título e texto sem espaço nas pontas')]
    public function testRespostaRapidaValida(): void
    {
        $resposta = new RespostaRapidaDoWhatsapp($this->tenant, ' /Retorno_2-a ', ' Retorno ', " Volto já \n", null, $this->agora);

        self::assertSame('/retorno_2-a', $resposta->getAtalho());
        self::assertSame('Retorno', $resposta->getTitulo());
        self::assertSame('Volto já', $resposta->getTexto());
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function respostasInvalidas(): iterable
    {
        yield 'atalho sem barra' => ['retorno', 'Título', 'Texto', 'whatsapp.recusa.resposta_atalho'];
        yield 'atalho só com a barra' => ['/', 'Título', 'Texto', 'whatsapp.recusa.resposta_atalho'];
        yield 'atalho com espaço' => ['/bom dia', 'Título', 'Texto', 'whatsapp.recusa.resposta_atalho'];
        yield 'atalho com acento' => ['/reunião', 'Título', 'Texto', 'whatsapp.recusa.resposta_atalho'];
        yield 'atalho com 31 caracteres' => ['/' . str_repeat('a', 30), 'Título', 'Texto', 'whatsapp.recusa.resposta_atalho'];
        yield 'título vazio' => ['/ok', '  ', 'Texto', 'whatsapp.recusa.resposta_titulo'];
        yield 'título com 81 caracteres' => ['/ok', str_repeat('t', 81), 'Texto', 'whatsapp.recusa.resposta_titulo'];
        yield 'texto vazio' => ['/ok', 'Título', " \n ", 'whatsapp.recusa.resposta_texto'];
    }

    #[DataProvider('respostasInvalidas')]
    #[TestDox('resposta rápida inválida: $_dataName')]
    public function testRespostaRapidaInvalida(string $atalho, string $titulo, string $texto, string $chave): void
    {
        $this->expectException(DadoInvalidoNoWhatsappException::class);
        $this->expectExceptionMessage($chave);
        new RespostaRapidaDoWhatsapp($this->tenant, $atalho, $titulo, $texto, null, $this->agora);
    }

    #[TestDox('atalho com 30 caracteres no total é aceito')]
    public function testAtalhoNoLimite(): void
    {
        $atalho = '/' . str_repeat('a', 29);

        self::assertSame($atalho, (new RespostaRapidaDoWhatsapp($this->tenant, $atalho, 'T', 'X', null, $this->agora))->getAtalho());
    }

    private function usuario(int $id): User
    {
        $usuario = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($usuario, $id);

        return $usuario;
    }
}
