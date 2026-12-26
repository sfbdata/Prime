<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Apoio;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Factory\Auth\UserFactory;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;

/**
 * Conversa com mensagens, nota e anexo guardado, e usuários primário e colaborador, para os testes do PR 2.6 (exportar,
 * pacote, validação e auditoria). Quem usa tem `$this->em` e `$this->tenant`.
 */
trait CenarioDaExportacao
{
    protected function conversaComOCliente(string $haQuanto = '-1 hour', string $telefone = '5561999998888', string $nome = 'Maria Cliente'): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable($haQuanto);
        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos($telefone), null, $momento);
        $contato->atualizarDoWhatsapp($nome, null, null);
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

    protected function recebida(ConversaDoWhatsapp $conversa, string $texto, string $haQuanto = '-1 hour', TipoDeMensagem $tipo = TipoDeMensagem::Texto): MensagemDoWhatsapp
    {
        $momento = new \DateTimeImmutable($haQuanto);
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $conversa->getAtendimentoAtual(), 'wamid.' . bin2hex(random_bytes(8)), $tipo, $texto, $momento, $momento);
        $this->em->persist($mensagem);
        $this->em->flush();

        return $mensagem;
    }

    protected function notaInterna(ConversaDoWhatsapp $conversa, string $texto, User $autor): MensagemDoWhatsapp
    {
        $nota = MensagemDoWhatsapp::nota($conversa, $conversa->getAtendimentoAtual(), $texto, $autor, new \DateTimeImmutable('-30 minutes'));
        $this->em->persist($nota);
        $this->em->flush();

        return $nota;
    }

    /** Um anexo recebido, com o arquivo já guardado no armazenamento (disponível). */
    protected function anexoGuardado(ConversaDoWhatsapp $conversa, string $nome, string $conteudo): AnexoDoWhatsapp
    {
        $mensagem = $this->recebida($conversa, '', '-50 minutes', TipoDeMensagem::Documento);
        $anexo = new AnexoDoWhatsapp($this->tenant, $mensagem, 'midia-' . bin2hex(random_bytes(4)), 'application/pdf', $nome);
        $armazenado = static::getContainer()->get(ArmazenamentoDeArquivos::class)->gravar(ChavesDeWhatsapp::novoAnexo($anexo, 'pdf'), FonteDeConteudo::deTexto($conteudo));
        $anexo->disponibilizar($armazenado->chave->nome, \strlen($conteudo), 'application/pdf', hash('sha256', $conteudo));
        $this->em->persist($anexo);
        $this->em->flush();

        return $anexo;
    }

    /** @param bool $primario papel de sistema (o primário); o colaborador recebe `modules.whatsapp.view` */
    protected function usuario(bool $primario, ?Tenant $tenant = null, string $nome = 'Pessoa do Escritório'): User
    {
        $tenant ??= $this->tenant;
        $user = UserFactory::createOne(['fullName' => $nome, 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($tenant)->setName('Perfil ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        if (!$primario) {
            $this->concederWhatsapp($papel);
        }
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function concederWhatsapp(TenantRole $papel): void
    {
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.whatsapp.view']);
        if (null === $permissao) {
            $permissao = (new Permission())->setCode('modules.whatsapp.view')->setDescription('Acesso ao módulo WhatsApp')->setGroup('modules');
            $this->em->persist($permissao);
        }
        $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
        $this->em->persist($concessao);
        $papel->getTenantRolePermissions()->add($concessao);
    }
}
