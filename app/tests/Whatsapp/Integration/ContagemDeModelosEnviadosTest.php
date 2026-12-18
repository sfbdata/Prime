<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Shared\Telefone\TelefoneE164;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * As duas contas do limite de destinatários da guarda de envio rodam no banco. Mensagem recebida (mesmo do tipo
 * modelo, que não chega assim) não conta: só a enviada pelo escritório.
 */
#[CoversClass(MensagemDoWhatsappRepository::class)]
final class ContagemDeModelosEnviadosTest extends KernelTestCase
{
    public function testRecebidaNaoContaComoModeloEnviado(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = TenantFactory::createOne()->_real();
        $contato = new ContatoDoWhatsapp($tenant, TelefoneE164::deDigitos('5561999998888'), null, new \DateTimeImmutable());
        $conversa = new ConversaDoWhatsapp($tenant, $contato);
        $agora = new \DateTimeImmutable();
        $recebida = MensagemDoWhatsapp::recebida($conversa, null, 'wamid.teste.1', TipoDeMensagem::Modelo, null, $agora, $agora);
        $em->persist($contato);
        $em->persist($conversa);
        $em->persist($recebida);
        $em->flush();

        $repositorio = self::getContainer()->get(MensagemDoWhatsappRepository::class);
        $desde = $agora->modify('-24 hours');
        self::assertSame(0, $repositorio->conversasComModeloDesde($tenant, $desde));
        self::assertFalse($repositorio->conversaRecebeuModeloDesde($conversa, $desde));
    }
}
