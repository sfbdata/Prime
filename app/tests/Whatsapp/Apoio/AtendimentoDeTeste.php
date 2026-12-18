<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Apoio;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Pasta\PastaFactory;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Pessoas e conversas para os testes do atendimento (PR 2.3): primário, colaborador com o módulo, gente sem o módulo e
 * conversas com atendimento aberto. Quem usa precisa do kernel ligado e da fábrica do Foundry.
 */
trait AtendimentoDeTeste
{
    private static int $sequenciaDoProtocolo = 0;

    protected function emDoAtendimento(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** 'primario' é o perfil de sistema; 'colaborador' tem `modules.whatsapp.view`; 'sem_modulo' não tem. */
    protected function pessoa(Tenant $tenant, string $papel, string $nome = 'Pessoa da equipe'): User
    {
        $em = $this->emDoAtendimento();
        $user = UserFactory::createOne(['fullName' => $nome, 'roles' => ['ROLE_USER']])->_real();
        $perfil = (new TenantRole())->setTenant($tenant)->setName('Perfil ' . uniqid())->setIsSystem('primario' === $papel);
        $em->persist($perfil);
        if ('colaborador' === $papel) {
            $this->concederOWhatsapp($perfil);
        }
        $em->persist((new UserTenant($user, $tenant))->setTenantRole($perfil));
        $em->flush();

        return $user;
    }

    protected function conversaAberta(Tenant $tenant, string $telefone = '5561999998888'): ConversaDoWhatsapp
    {
        $em = $this->emDoAtendimento();
        $momento = new \DateTimeImmutable('-1 hour');
        $contato = new ContatoDoWhatsapp($tenant, TelefoneE164::deDigitos($telefone), null, $momento);
        $conversa = new ConversaDoWhatsapp($tenant, $contato);
        $atendimento = new AtendimentoDoWhatsapp($tenant, $conversa, (int) $momento->format('Y'), ++self::$sequenciaDoProtocolo, $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, 'Bom dia');
        $em->persist($contato);
        $em->persist($conversa);
        $em->persist($atendimento);
        $em->flush();

        return $conversa;
    }

    /** @return list<EventoDaTrilhaDoWhatsapp> */
    protected function eventosDaTrilha(Tenant $tenant, string $acao): array
    {
        return $this->emDoAtendimento()->getRepository(EventoDaTrilhaDoWhatsapp::class)->findBy(['acao' => $acao, 'tenant' => $tenant], ['id' => 'ASC']);
    }

    /**
     * O colaborador passa a ver a conversa pela pasta (B4): ganha o módulo de pastas e a permissão de ver pasta, e a
     * conversa fica ligada a uma pasta do escritório. A conversa ganha pasta no PR 2.4; até lá, o teste liga direto no
     * campo.
     */
    protected function verPelaPasta(User $pessoa, Tenant $tenant, ConversaDoWhatsapp $conversa): void
    {
        $em = $this->emDoAtendimento();
        $perfil = $em->getRepository(UserTenant::class)->findOneBy(['user' => $pessoa, 'tenant' => $tenant])?->getTenantRole();
        \assert($perfil instanceof TenantRole);
        foreach (['modules.pastas.view' => 'modules', 'resources.pasta.view' => 'resources'] as $codigo => $grupo) {
            $permissao = $em->getRepository(Permission::class)->findOneBy(['code' => $codigo])
                ?? (new Permission())->setCode($codigo)->setDescription('Ver pastas')->setGroup($grupo);
            $em->persist($permissao);
            $concessao = (new TenantRolePermission())->setTenantRole($perfil)->setPermission($permissao);
            $em->persist($concessao);
            $perfil->getTenantRolePermissions()->add($concessao);
        }
        (new \ReflectionProperty(ConversaDoWhatsapp::class, 'pasta'))->setValue($conversa, PastaFactory::createOne(['tenant' => $tenant])->_real());
        $em->flush();
    }

    private function concederOWhatsapp(TenantRole $perfil): void
    {
        $em = $this->emDoAtendimento();
        $permissao = $em->getRepository(Permission::class)->findOneBy(['code' => 'modules.whatsapp.view']);
        if (null === $permissao) {
            $permissao = (new Permission())->setCode('modules.whatsapp.view')->setDescription('Acesso ao módulo WhatsApp')->setGroup('modules');
            $em->persist($permissao);
        }
        $concessao = (new TenantRolePermission())->setTenantRole($perfil)->setPermission($permissao);
        $em->persist($concessao);
        $perfil->getTenantRolePermissions()->add($concessao);
    }
}
