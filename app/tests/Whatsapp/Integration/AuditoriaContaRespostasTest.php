<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\UseCase\ObterAuditoriaDoWhatsappUseCase;
use App\Whatsapp\UseCase\ResponderConversaUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Os KPIs da janela "Auditoria e registro de uso" (PR 2.6) contam a resposta do atendente em "Mensagens respondidas"
 * (resp), não em "Envios" (env, o envio em massa). Depende da correção das categorias da trilha do PR 2.2.
 */
#[CoversClass(ObterAuditoriaDoWhatsappUseCase::class)]
final class AuditoriaContaRespostasTest extends KernelTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    private EntityManagerInterface $em;
    private Tenant $tenant;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->tenant] = $this->escritorioConectado('PN-AUD-RESP', 'WABA-AUD-RESP');
    }

    #[TestDox('Uma resposta conta 1 em "Mensagens respondidas" e 0 em "Envios"')]
    public function testRespostaContaEmResp(): void
    {
        $primario = $this->primario();
        $conversa = $this->conversaComOCliente();
        $c = static::getContainer();

        $c->get(ResponderConversaUseCase::class)->executar($primario, $this->tenant, (int) $conversa->getId(), 'Bom dia');

        $auditoria = $c->get(ObterAuditoriaDoWhatsappUseCase::class)->executar($primario, $this->tenant, ObterAuditoriaDoWhatsappUseCase::MEU);
        $kpis = array_column($auditoria['kpis'], 'valor', 'categoria');
        self::assertSame(1, $kpis['resp']);
        self::assertSame(0, $kpis['env']);
    }

    private function primario(): User
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->tenant)->setName('Perfil ' . uniqid())->setIsSystem(true);
        $this->em->persist($papel);
        $this->em->persist((new UserTenant($user, $this->tenant))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function conversaComOCliente(): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable('-1 hour');
        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos('5561999997777'), null, $momento);
        $conversa = new ConversaDoWhatsapp($this->tenant, $contato);
        $atendimento = new AtendimentoDoWhatsapp($this->tenant, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, 'Bom dia');
        $this->em->persist($contato);
        $this->em->persist($conversa);
        $this->em->persist($atendimento);
        $this->em->flush();

        return $conversa;
    }
}
