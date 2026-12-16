<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\Entity\EstadoDaIntegracaoFinblue;
use App\Integracao\Entity\EventoDaIntegracaoFinblue;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Entity\ModoDosDocumentosFinblue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Regras do vínculo com o FinBlue na entidade: código de 10 minutos e de uso único, token trocado, desvincular. */
#[CoversClass(IntegracaoFinblue::class)]
final class IntegracaoFinblueTest extends TestCase
{
    private \DateTimeImmutable $agora;
    private User $primario;

    protected function setUp(): void
    {
        $this->agora = new \DateTimeImmutable('2026-12-02 10:00:00');
        $this->primario = (new User())->setFullName('Primário');
    }

    #[TestDox('nasce desligada; com código fica aguardando e o código vale 10 minutos, depois volta a desligada sozinho')]
    public function testCodigoValeDezMinutos(): void
    {
        $i = new IntegracaoFinblue(new Tenant());
        self::assertSame(EstadoDaIntegracaoFinblue::Desligado, $i->estadoEm($this->agora));

        $i->gerarCodigo('r1', $this->primario, $this->agora);

        self::assertSame(EstadoDaIntegracaoFinblue::Aguardando, $i->estadoEm($this->agora));
        self::assertTrue($i->codigoValeEm($this->agora->modify('+9 minutes 59 seconds')));
        self::assertFalse($i->codigoValeEm($this->agora->modify('+10 minutes')));
        self::assertSame(EstadoDaIntegracaoFinblue::Desligado, $i->estadoEm($this->agora->modify('+11 minutes')));
        self::assertTrue($i->codigoConfere('r1'));
        self::assertFalse($i->codigoConfere('r2'));
    }

    #[TestDox('vincular: só com código valendo; guarda o token, quem gerou o código e mata o código (uso único)')]
    public function testVincular(): void
    {
        $i = new IntegracaoFinblue(new Tenant());
        $i->gerarCodigo('r1', $this->primario, $this->agora);

        $i->vincular('t1', '77', 'Org', $this->agora->modify('+1 minute'));

        self::assertSame(EstadoDaIntegracaoFinblue::Vinculado, $i->estadoEm($this->agora));
        self::assertTrue($i->tokenConfere('t1'));
        self::assertFalse($i->tokenConfere('t2'));
        self::assertSame($this->primario, $i->getVinculadoPor());
        self::assertSame('Org', $i->getOrganizacaoNome());
        self::assertFalse($i->codigoConfere('r1'));
        $this->expectException(\DomainException::class);
        $i->vincular('t2', '77', 'Org', $this->agora->modify('+2 minutes'));
    }

    #[TestDox('vincular com código vencido é recusado')]
    public function testVincularComCodigoVencido(): void
    {
        $i = new IntegracaoFinblue(new Tenant());
        $i->gerarCodigo('r1', $this->primario, $this->agora);

        $this->expectException(\DomainException::class);
        $i->vincular('t1', '77', 'Org', $this->agora->modify('+10 minutes'));
    }

    #[TestDox('código novo com vínculo em uso: o token antigo vale até o FinBlue trocar; aí só o novo confere')]
    public function testVincularDeNovoTrocaOToken(): void
    {
        $i = new IntegracaoFinblue(new Tenant());
        $i->gerarCodigo('r1', $this->primario, $this->agora);
        $i->vincular('t1', '77', 'Org', $this->agora);

        $i->gerarCodigo('r2', $this->primario, $this->agora);
        self::assertSame(EstadoDaIntegracaoFinblue::Vinculado, $i->estadoEm($this->agora));
        self::assertTrue($i->tokenConfere('t1'));
        $i->vincular('t2', '77', 'Org', $this->agora);

        self::assertFalse($i->tokenConfere('t1'));
        self::assertTrue($i->tokenConfere('t2'));
    }

    #[TestDox('desvincular apaga o token e os dados do vínculo; sem vínculo é recusado')]
    public function testDesvincular(): void
    {
        $i = new IntegracaoFinblue(new Tenant());
        $i->gerarCodigo('r1', $this->primario, $this->agora);
        $i->vincular('t1', '77', 'Org', $this->agora);
        $i->registrarConsulta(5, false, $this->agora);

        $i->desvincular(EventoDaIntegracaoFinblue::DesvinculadoPeloFinblue, $this->agora);

        self::assertSame(EstadoDaIntegracaoFinblue::Desligado, $i->estadoEm($this->agora));
        self::assertFalse($i->tokenConfere('t1'));
        self::assertNull($i->getOrganizacaoNome());
        self::assertNull($i->getUltimaConsultaPastas());
        $this->expectException(\DomainException::class);
        $i->desvincular(EventoDaIntegracaoFinblue::Desvinculado, $this->agora);
    }

    #[TestDox('cancelar o código volta ao estado anterior; sem código é recusado')]
    public function testCancelarCodigo(): void
    {
        $i = new IntegracaoFinblue(new Tenant());
        $i->gerarCodigo('r1', $this->primario, $this->agora);

        $i->cancelarCodigo($this->agora);

        self::assertSame(EstadoDaIntegracaoFinblue::Desligado, $i->estadoEm($this->agora));
        self::assertFalse($i->codigoConfere('r1'));
        $this->expectException(\DomainException::class);
        $i->cancelarCodigo($this->agora);
    }

    #[TestDox('a consulta recomeça a contagem na primeira página e soma nas seguintes (com cursor)')]
    public function testRegistrarConsulta(): void
    {
        $i = new IntegracaoFinblue(new Tenant());

        $i->registrarConsulta(100, false, $this->agora);
        $i->registrarConsulta(30, true, $this->agora);
        self::assertSame(130, $i->getUltimaConsultaPastas());

        $i->registrarConsulta(7, false, $this->agora);
        self::assertSame(7, $i->getUltimaConsultaPastas());
    }

    #[TestDox('sincronizar só com vínculo')]
    public function testSincronizarSemVinculo(): void
    {
        $this->expectException(\DomainException::class);
        (new IntegracaoFinblue(new Tenant()))->pedirSincronizacao($this->agora);
    }

    #[TestDox('documentos da pasta: nasce desligada e por referência; liga e desliga cada chave e o modo, cada mudança com o seu evento')]
    public function testDocumentosDaPasta(): void
    {
        $i = $this->vinculada();
        self::assertFalse($i->enviaContrato());
        self::assertFalse($i->enviaIdentificacao());
        self::assertSame(ModoDosDocumentosFinblue::Referencia, $i->getModoDosDocumentos());

        $casos = [
            [fn () => $i->enviarContrato(true, $this->agora), EventoDaIntegracaoFinblue::ContratoLigado],
            [fn () => $i->enviarContrato(false, $this->agora), EventoDaIntegracaoFinblue::ContratoDesligado],
            [fn () => $i->enviarIdentificacao(true, $this->agora), EventoDaIntegracaoFinblue::IdentificacaoLigada],
            [fn () => $i->enviarIdentificacao(false, $this->agora), EventoDaIntegracaoFinblue::IdentificacaoDesligada],
            [fn () => $i->escolherModoDosDocumentos(ModoDosDocumentosFinblue::Copia, $this->agora), EventoDaIntegracaoFinblue::DocsPorCopia],
            [fn () => $i->escolherModoDosDocumentos(ModoDosDocumentosFinblue::Referencia, $this->agora), EventoDaIntegracaoFinblue::DocsPorReferencia],
        ];
        foreach ($casos as [$acao, $evento]) {
            $acao();
            self::assertSame($evento, (new \ReflectionProperty($i, 'ultimoEvento'))->getValue($i));
        }
    }

    #[TestDox('documentos da pasta: repetir o que já vale não grava evento')]
    public function testDocumentosSemMudancaNaoGravaEvento(): void
    {
        $i = $this->vinculada();
        $evento = (new \ReflectionProperty($i, 'ultimoEvento'))->getValue($i);

        $i->enviarContrato(false, $this->agora->modify('+1 hour'));
        $i->enviarIdentificacao(false, $this->agora->modify('+1 hour'));
        $i->escolherModoDosDocumentos(ModoDosDocumentosFinblue::Referencia, $this->agora->modify('+1 hour'));

        self::assertSame($evento, (new \ReflectionProperty($i, 'ultimoEvento'))->getValue($i));
        self::assertEquals($this->agora, (new \ReflectionProperty($i, 'ultimoEventoEm'))->getValue($i));
    }

    #[TestDox('documentos da pasta: sem vínculo as três ações são recusadas')]
    public function testDocumentosSemVinculo(): void
    {
        $i = new IntegracaoFinblue(new Tenant());
        foreach ([
            fn () => $i->enviarContrato(true, $this->agora),
            fn () => $i->enviarIdentificacao(true, $this->agora),
            fn () => $i->escolherModoDosDocumentos(ModoDosDocumentosFinblue::Copia, $this->agora),
        ] as $acao) {
            try {
                $acao();
                self::fail('passou sem vínculo');
            } catch (\DomainException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertFalse($i->enviaContrato());
    }

    #[TestDox('documentos da pasta: vínculo novo (ligar, desvincular, vincular de novo) volta tudo a desligado e referência')]
    public function testVinculoNovoComecaDesligado(): void
    {
        $i = $this->vinculada();
        $i->enviarContrato(true, $this->agora);
        $i->enviarIdentificacao(true, $this->agora);
        $i->escolherModoDosDocumentos(ModoDosDocumentosFinblue::Copia, $this->agora);
        $i->desvincular(EventoDaIntegracaoFinblue::Desvinculado, $this->agora);

        $i->gerarCodigo('r2', $this->primario, $this->agora);
        $i->vincular('t2', '78', 'Outra Org', $this->agora);

        self::assertFalse($i->enviaContrato());
        self::assertFalse($i->enviaIdentificacao());
        self::assertSame(ModoDosDocumentosFinblue::Referencia, $i->getModoDosDocumentos());
    }

    #[TestDox('documentos da pasta: desvincular guarda as escolhas até o vínculo novo')]
    public function testDesvincularGuardaAsEscolhas(): void
    {
        $i = $this->vinculada();
        $i->enviarContrato(true, $this->agora);
        $i->escolherModoDosDocumentos(ModoDosDocumentosFinblue::Copia, $this->agora);

        $i->desvincular(EventoDaIntegracaoFinblue::Desvinculado, $this->agora);

        self::assertTrue($i->enviaContrato());
        self::assertSame(ModoDosDocumentosFinblue::Copia, $i->getModoDosDocumentos());
    }

    private function vinculada(): IntegracaoFinblue
    {
        $i = new IntegracaoFinblue(new Tenant());
        $i->gerarCodigo('r1', $this->primario, $this->agora);
        $i->vincular('t1', '77', 'Org', $this->agora);

        return $i;
    }
}
