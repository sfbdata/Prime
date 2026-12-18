<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Tests\Factory\Tenant\TenantFactory;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Repository\EventoDaTrilhaDoWhatsappRepository;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A trilha de auditoria do WhatsApp (O4): cada evento encadeia no anterior do MESMO escritório, e mexer numa linha
 * antiga quebra a corrente dali para a frente.
 */
#[CoversClass(TrilhaDoWhatsapp::class)]
#[CoversClass(EventoDaTrilhaDoWhatsapp::class)]
#[CoversClass(EventoDaTrilhaDoWhatsappRepository::class)]
final class TrilhaDoWhatsappTest extends KernelTestCase
{
    #[TestDox('Corrente por escritório; alterar uma linha antiga é detectado')]
    public function testCorrentePorEscritorio(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $trilha = $c->get(TrilhaDoWhatsapp::class);
        $eventos = $c->get(EventoDaTrilhaDoWhatsappRepository::class);
        $a = TenantFactory::createOne()->_real();
        $b = TenantFactory::createOne()->_real();

        [$a1, $b1, $a2] = $em->wrapInTransaction(static fn (): array => [
            $trilha->acrescentar($a, CategoriaDaTrilha::Configuracao, 'numero_conectado', ['numero' => '+556130000000']),
            $trilha->acrescentar($b, CategoriaDaTrilha::Geral, 'anexo_recusado', ['anexo_id' => 1, 'motivo' => 'tipo_recusado']),
            $trilha->acrescentar($a, CategoriaDaTrilha::Download, 'arquivo_baixado', ['nome' => 'contrato.pdf'], conversaId: 9),
        ]);

        self::assertNull($a1->getHashAnterior());
        self::assertNull($b1->getHashAnterior(), 'a corrente do outro escritório começa do zero');
        self::assertSame($a1->getHash(), $a2->getHashAnterior());
        self::assertSame(TrilhaDoWhatsapp::PAPEL_DO_SISTEMA, $a2->getPapel());
        self::assertNull($eventos->primeiroEloQuebrado($a));

        $c->get(Connection::class)->executeStatement("UPDATE whatsapp_trilha SET acao = 'outra_coisa' WHERE id = ?", [$a1->getId()]);
        $em->clear();

        self::assertSame($a1->getId(), $eventos->primeiroEloQuebrado($em->getReference($a::class, $a->getId())));
        self::assertNull($eventos->primeiroEloQuebrado($em->getReference($b::class, $b->getId())));
    }

    public function testForaDeTransacaoRecusa(): void
    {
        self::bootKernel();
        $tenant = TenantFactory::createOne()->_real();

        $this->expectException(\LogicException::class);
        static::getContainer()->get(TrilhaDoWhatsapp::class)->acrescentar($tenant, CategoriaDaTrilha::Geral, 'teste');
    }
}
