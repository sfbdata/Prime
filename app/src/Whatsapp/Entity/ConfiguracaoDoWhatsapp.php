<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\Auditavel;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Enum\DiasDeAtendimento;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Horário de atendimento e mensagens automáticas de UM escritório (C07 a C12 do desenho; spec whatsapp-api-oficial-1812,
 * §4.1). Fica separada da conexão porque sobrevive à troca de número. Os textos padrão são os do desenho.
 */
#[ORM\Entity(repositoryClass: ConfiguracaoDoWhatsappRepository::class)]
#[ORM\Table(name: 'whatsapp_configuracao')]
class ConfiguracaoDoWhatsapp implements TenantAware, Auditavel
{
    /** O fim é o texto único da B11 (spec whatsapp-api-oficial-1812), igual ao do aviso de segurança. */
    public const BOAS_VINDAS_PADRAO = 'Olá, {primeiro_nome}! Aqui é o escritório {escritorio}. Recebemos a sua mensagem e em instantes um de nós responde. Nunca pedimos senha ou código de banco. O código do dia serve só para você conferir que é o escritório.';
    public const AUSENCIA_PADRAO = 'Olá, {primeiro_nome}. Recebemos a sua mensagem fora do horário de atendimento. O expediente é de {horario}. Retornamos no próximo dia útil, e a sua mensagem já está registrada no sistema do escritório.';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(length: 12, enumType: DiasDeAtendimento::class)]
    private DiasDeAtendimento $dias = DiasDeAtendimento::SegundaASexta;

    #[ORM\Column(type: 'time_immutable')]
    private \DateTimeImmutable $horaInicio;

    #[ORM\Column(type: 'time_immutable')]
    private \DateTimeImmutable $horaFim;

    #[ORM\Column(length: 40, options: ['default' => 'America/Sao_Paulo'])]
    private string $fuso = 'America/Sao_Paulo';

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $boasVindasLigada = true;

    #[ORM\Column(type: 'text')]
    private string $boasVindasTexto = self::BOAS_VINDAS_PADRAO;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $ausenciaLigada = true;

    #[ORM\Column(type: 'text')]
    private string $ausenciaTexto = self::AUSENCIA_PADRAO;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $atualizadaPor = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $atualizadaEm;

    /** A17: o Master libera o WhatsApp para este escritório (o piloto). Sem a liberação, a aba e as rotas não abrem. */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $liberadoPeloMaster = false;

    public function __construct(
        #[ORM\OneToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
        private Tenant $tenant,
    ) {
        $this->horaInicio = new \DateTimeImmutable('09:00');
        $this->horaFim = new \DateTimeImmutable('18:00');
        $this->atualizadaEm = new \DateTimeImmutable();
    }

    public function definirHorario(DiasDeAtendimento $dias, \DateTimeImmutable $inicio, \DateTimeImmutable $fim, ?User $por): void
    {
        if ($fim <= $inicio) {
            throw new \DomainException('O fim do atendimento precisa ser depois do início.');
        }
        $this->dias = $dias;
        $this->horaInicio = $inicio;
        $this->horaFim = $fim;
        $this->registrar($por);
    }

    public function definirAutomaticas(bool $boasVindasLigada, string $boasVindasTexto, bool $ausenciaLigada, string $ausenciaTexto, ?User $por): void
    {
        $this->boasVindasLigada = $boasVindasLigada;
        $this->boasVindasTexto = $boasVindasTexto;
        $this->ausenciaLigada = $ausenciaLigada;
        $this->ausenciaTexto = $ausenciaTexto;
        $this->registrar($por);
    }

    /** Aberto se o dia vale e início <= agora < fim, no fuso do escritório. */
    public function estaNoHorario(\DateTimeImmutable $agora): bool
    {
        $local = $agora->setTimezone(new \DateTimeZone($this->fuso));
        $hora = $local->format('H:i:s');

        return $this->dias->inclui((int) $local->format('N'))
            && $hora >= $this->horaInicio->format('H:i:s')
            && $hora < $this->horaFim->format('H:i:s');
    }

    public function liberarPeloMaster(): void
    {
        $this->liberadoPeloMaster = true;
    }

    /** Bloquear não mexe na conexão nem nas conversas: elas voltam se o Master liberar de novo. */
    public function bloquearPeloMaster(): void
    {
        $this->liberadoPeloMaster = false;
    }

    public function isLiberadoPeloMaster(): bool
    {
        return $this->liberadoPeloMaster;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getDias(): DiasDeAtendimento
    {
        return $this->dias;
    }

    public function getHoraInicio(): \DateTimeImmutable
    {
        return $this->horaInicio;
    }

    public function getHoraFim(): \DateTimeImmutable
    {
        return $this->horaFim;
    }

    public function getFuso(): string
    {
        return $this->fuso;
    }

    public function isBoasVindasLigada(): bool
    {
        return $this->boasVindasLigada;
    }

    public function getBoasVindasTexto(): string
    {
        return $this->boasVindasTexto;
    }

    public function isAusenciaLigada(): bool
    {
        return $this->ausenciaLigada;
    }

    public function getAusenciaTexto(): string
    {
        return $this->ausenciaTexto;
    }

    public function getAtualizadaPor(): ?User
    {
        return $this->atualizadaPor;
    }

    public function getAtualizadaEm(): \DateTimeImmutable
    {
        return $this->atualizadaEm;
    }

    private function registrar(?User $por): void
    {
        $this->atualizadaPor = $por;
        $this->atualizadaEm = new \DateTimeImmutable();
    }
}
