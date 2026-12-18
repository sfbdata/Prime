<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\Auditavel;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Exception\DadoInvalidoNoWhatsappException;
use App\Whatsapp\Repository\RespostaRapidaDoWhatsappRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Resposta rápida do escritório (F38, F94 e C22 do desenho; spec whatsapp-api-oficial-1812, §4.3 e B9): o atalho que a
 * caixa de texto reconhece depois da barra, o título da lista e o texto, que pode ter variáveis como `{escritorio}`.
 * Todos usam; só o primário cria, edita e exclui (conferido no caso de uso).
 */
#[ORM\Entity(repositoryClass: RespostaRapidaDoWhatsappRepository::class)]
#[ORM\Table(name: 'whatsapp_resposta_rapida')]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_resposta_rapida_atalho', columns: ['tenant_id', 'atalho'])]
class RespostaRapidaDoWhatsapp implements TenantAware, Auditavel
{
    public const TAMANHO_DO_ATALHO = 30;
    public const TAMANHO_DO_TITULO = 80;
    /** O texto vai como mensagem: o mesmo teto da mensagem de texto da Meta. */
    public const TAMANHO_DO_TEXTO = MensagemDoWhatsapp::MAX_TEXTO;
    /** A barra, depois de 1 a 29 letras minúsculas, números, hífen ou sublinhado (de 2 a 30 caracteres no total). */
    private const FORMATO_DO_ATALHO = '~^/[a-z0-9_-]{1,29}$~';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(length: self::TAMANHO_DO_ATALHO)]
    private string $atalho;

    #[ORM\Column(length: self::TAMANHO_DO_TITULO)]
    private string $titulo;

    #[ORM\Column(type: 'text')]
    private string $texto;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'atualizada_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $atualizadaPor;

    #[ORM\Column(name: 'atualizada_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $atualizadaEm;

    /** @throws DadoInvalidoNoWhatsappException */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
        private Tenant $tenant,
        string $atalho,
        string $titulo,
        string $texto,
        ?User $por,
        \DateTimeImmutable $momento,
    ) {
        $this->editar($atalho, $titulo, $texto, $por, $momento);
    }

    /**
     * Confere os três campos antes de trocar qualquer um: a recusa não deixa a resposta pela metade.
     *
     * @throws DadoInvalidoNoWhatsappException
     */
    public function editar(string $atalho, string $titulo, string $texto, ?User $por, \DateTimeImmutable $momento): void
    {
        $atalho = self::normalizarAtalho($atalho);
        $titulo = self::exigirTitulo($titulo);
        $texto = self::exigirTexto($texto);
        $this->atalho = $atalho;
        $this->titulo = $titulo;
        $this->texto = $texto;
        $this->atualizadaPor = $por;
        $this->atualizadaEm = $momento;
    }

    /**
     * O atalho sem espaço nas pontas e em minúsculas, conferido contra o formato.
     *
     * @throws DadoInvalidoNoWhatsappException
     */
    public static function normalizarAtalho(string $atalho): string
    {
        $limpo = mb_strtolower(trim($atalho));
        if (1 !== preg_match(self::FORMATO_DO_ATALHO, $limpo)) {
            throw new DadoInvalidoNoWhatsappException('whatsapp.recusa.resposta_atalho');
        }

        return $limpo;
    }

    private static function exigirTitulo(string $titulo): string
    {
        $limpo = trim($titulo);
        $tamanho = mb_strlen($limpo);
        if ($tamanho < 1 || $tamanho > self::TAMANHO_DO_TITULO) {
            throw new DadoInvalidoNoWhatsappException('whatsapp.recusa.resposta_titulo');
        }

        return $limpo;
    }

    private static function exigirTexto(string $texto): string
    {
        $limpo = trim($texto);
        if ('' === $limpo || mb_strlen($limpo) > self::TAMANHO_DO_TEXTO) {
            throw new DadoInvalidoNoWhatsappException('whatsapp.recusa.resposta_texto');
        }

        return $limpo;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function getAtalho(): string
    {
        return $this->atalho;
    }

    public function getTitulo(): string
    {
        return $this->titulo;
    }

    public function getTexto(): string
    {
        return $this->texto;
    }

    public function getAtualizadaPor(): ?User
    {
        return $this->atualizadaPor;
    }

    public function getAtualizadaEm(): \DateTimeImmutable
    {
        return $this->atualizadaEm;
    }
}
