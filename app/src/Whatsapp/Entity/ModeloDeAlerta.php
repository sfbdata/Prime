<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\Auditavel;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Repository\ModeloDeAlertaRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Um texto de alerta de golpista salvo pelo escritório (menu "Modelos" da aba Alerta, C28; spec
 * whatsapp-api-oficial-1812, §4.6, PR 5.2). No desenho cada usuário guardava no navegador; aqui é do escritório, com
 * até {@see self::MAXIMO_POR_ESCRITORIO} por escritório e nome único: salvar com um nome que já existe troca o texto.
 *
 * `modelo_id` liga ao modelo de utilidade enviado à Meta por este texto (decisão A23: cada modelo de alerta vira um
 * modelo da Meta pelo fluxo da B8, com {{1}} = primeiro nome e {{2}} = número do golpista). Fica nulo até o PR 5.2b,
 * que cria o modelo na Meta e põe a chave estrangeira para `whatsapp_modelo` (PR 2.5).
 *
 * Auditado como o {@see ModeloDoWhatsapp}: é configuração do escritório, e criar, trocar o texto e excluir entram na trilha.
 */
#[ORM\Entity(repositoryClass: ModeloDeAlertaRepository::class)]
#[ORM\Table(name: 'whatsapp_modelo_de_alerta')]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_modelo_de_alerta_nome', columns: ['tenant_id', 'nome'])]
class ModeloDeAlerta implements TenantAware, Auditavel
{
    public const MAXIMO_POR_ESCRITORIO = 30;
    public const NOME_MAXIMO = 80;
    /** O corpo de um modelo na Meta tem até 1.024 caracteres (o texto vira o corpo do modelo, A23). */
    public const TEXTO_MAXIMO = 1024;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
    private Tenant $tenant;

    #[ORM\Column(length: self::NOME_MAXIMO)]
    private string $nome;

    #[ORM\Column(type: 'text')]
    private string $texto;

    /** O modelo da Meta que leva este texto (A23); a chave estrangeira entra no PR 5.2b. */
    #[ORM\Column(name: 'modelo_id', type: 'integer', nullable: true)]
    private ?int $modeloId = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'criado_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $criadoPor;

    #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $criadoEm;

    public function __construct(Tenant $tenant, string $nome, string $texto, ?User $criadoPor, \DateTimeImmutable $em)
    {
        $this->tenant = $tenant;
        $this->nome = $nome;
        $this->texto = $texto;
        $this->criadoPor = $criadoPor;
        $this->criadoEm = $em;
    }

    /**
     * Salvar de novo com o mesmo nome (o desenho substitui): troca o texto, e quem salvou e quando passam a ser os de
     * agora. O modelo da Meta do texto antigo deixa de valer (o 5.2b manda o novo para análise).
     */
    public function substituirTexto(string $texto, ?User $por, \DateTimeImmutable $em): void
    {
        $this->texto = $texto;
        $this->criadoPor = $por;
        $this->criadoEm = $em;
        $this->modeloId = null;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getNome(): string
    {
        return $this->nome;
    }

    public function getTexto(): string
    {
        return $this->texto;
    }

    public function getModeloId(): ?int
    {
        return $this->modeloId;
    }

    public function getCriadoPor(): ?User
    {
        return $this->criadoPor;
    }

    public function getCriadoEm(): \DateTimeImmutable
    {
        return $this->criadoEm;
    }
}
