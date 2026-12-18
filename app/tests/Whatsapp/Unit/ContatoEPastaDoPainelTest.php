<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Service\PastaDaConversa;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * As regras de entidade do painel "Dados do contato" (PR 2.4b): corrigir nome e telefone, trocar a foto, anotar, e
 * vincular a conversa só a pasta do mesmo escritório.
 */
#[CoversClass(ContatoDoWhatsapp::class)]
#[CoversClass(ConversaDoWhatsapp::class)]
#[CoversClass(PastaDaConversa::class)]
final class ContatoEPastaDoPainelTest extends TestCase
{
    #[TestDox('Corrigir: nome vazio volta ao nome do WhatsApp; telefone nulo mantém o atual')]
    public function testCorrigir(): void
    {
        $contato = $this->contato();
        $contato->atualizarDoWhatsapp('Maria do WhatsApp', null, null);

        $contato->corrigir('  Maria Souza  ', TelefoneE164::deDigitos('5561996301177'));
        self::assertSame('Maria Souza', $contato->getNome());
        self::assertSame('5561996301177', $contato->getTelefoneE164());

        $contato->corrigir('', null);
        self::assertNull($contato->getNome());
        self::assertSame('Maria do WhatsApp', $contato->getNomeParaMostrar());
        self::assertSame('5561996301177', $contato->getTelefoneE164(), 'telefone vazio não apaga o número');
    }

    #[TestDox('Foto: a troca devolve a chave anterior, para sair depois do COMMIT')]
    public function testTrocarFoto(): void
    {
        $contato = $this->contato();

        self::assertNull($contato->trocarFoto('a.jpg'));
        self::assertSame('a.jpg', $contato->trocarFoto('b.jpg'));
        self::assertSame('b.jpg', $contato->getFotoChave());
    }

    #[TestDox('Observações: texto aparado; vazio apaga')]
    public function testAnotar(): void
    {
        $contato = $this->contato();

        $contato->anotar("  Prefere depois das 14h.\n");
        self::assertSame('Prefere depois das 14h.', $contato->getObservacoes());
        $contato->anotar('   ');
        self::assertNull($contato->getObservacoes());
    }

    #[TestDox('Vincular pasta: só do mesmo escritório')]
    public function testVincularPasta(): void
    {
        $tenant = new Tenant();
        $conversa = new ConversaDoWhatsapp($tenant, $this->contato($tenant));
        $pasta = (new Pasta())->setTenant($tenant);

        $conversa->vincularPasta($pasta);
        self::assertSame($pasta, $conversa->getPasta());

        $this->expectException(\InvalidArgumentException::class);
        $conversa->vincularPasta((new Pasta())->setTenant(new Tenant()));
    }

    #[TestDox('Texto da pasta como no desenho: "número · ação"')]
    public function testTextoDaPasta(): void
    {
        $pasta = (new Pasta())->setNup('1361')->setNomeAcao('Indenizatória');

        self::assertSame('1361 · INDENIZATÓRIA', PastaDaConversa::texto($pasta));
    }

    private function contato(?Tenant $tenant = null): ContatoDoWhatsapp
    {
        return new ContatoDoWhatsapp($tenant ?? new Tenant(), TelefoneE164::deDigitos('5561988880001'), null, new \DateTimeImmutable());
    }
}
