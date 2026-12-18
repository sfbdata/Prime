<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Tenant\Tenant;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * O id de cada aviso da Meta já tratado (o `wamid` da mensagem, ou `wamid:situacao` do carimbo), para o reenvio não
 * duplicar nada: a Meta reenvia por até 7 dias o que não recebeu 200. Gravado por `INSERT ... ON CONFLICT DO NOTHING`
 * no `EventoRecebidoDoWhatsappRepository`; a limpeza apaga o que passou de 30 dias.
 *
 * `tenant_id` é nulo quando o número não é de nenhum escritório (o aviso é descartado e só o id fica). Não guarda
 * conteúdo nenhum.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'whatsapp_evento_recebido')]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_evento_recebido', columns: ['id_evento'])]
#[ORM\Index(name: 'idx_whatsapp_evento_recebido_em', columns: ['recebido_em'])]
#[SemIsolamentoDeTenant('Controle de reenvio do webhook: gravado e lido pelo worker sem sessão, nunca mostrado em tela')]
class EventoRecebidoDoWhatsapp
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(name: 'tenant_id', nullable: true)]
    private ?Tenant $tenant = null;

    #[ORM\Column(name: 'id_evento', length: 160)]
    private string $idEvento = '';

    #[ORM\Column(name: 'recebido_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $recebidoEm;

    private function __construct()
    {
        $this->recebidoEm = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function getIdEvento(): string
    {
        return $this->idEvento;
    }

    public function getRecebidoEm(): \DateTimeImmutable
    {
        return $this->recebidoEm;
    }
}
