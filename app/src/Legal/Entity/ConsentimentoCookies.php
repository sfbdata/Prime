<?php

declare(strict_types=1);

namespace App\Legal\Entity;

use App\Entity\Auth\User;
use App\Legal\Enum\EscolhaDeCookies;
use App\Legal\Repository\ConsentimentoCookiesRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Registro do consentimento de cookies (comentário do bj-cookies.js: "usuário ou visitante, versão, data, escolhas").
 * GLOBAL, sem tenant: a escolha é da pessoa no aparelho. Guarda o usuário logado (nulo para visitante ou depois que a conta
 * é excluída) e NUNCA IP nem navegador (spec metricas-e-consentimento-login-v137 §2).
 */
#[ORM\Entity(repositoryClass: ConsentimentoCookiesRepository::class)]
#[SemIsolamentoDeTenant('Escolha de cookies da pessoa ou do visitante sem login, que não tem escritório; o aviso vale para o site inteiro e só o Master lê os totais')]
#[ORM\Table(name: 'consentimento_cookies')]
#[ORM\Index(name: 'idx_consentimento_cookies_usuario', columns: ['usuario_id'])]
class ConsentimentoCookies
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'usuario_id', nullable: true, onDelete: 'SET NULL')]
        private ?User $usuario,
        #[ORM\Column(type: 'smallint')]
        private int $versao,
        #[ORM\Column(length: 12, enumType: EscolhaDeCookies::class)]
        private EscolhaDeCookies $escolha,
        #[ORM\Column(type: 'boolean')]
        private bool $funcionalidade,
        #[ORM\Column(type: 'boolean')]
        private bool $desempenho,
        #[ORM\Column(type: 'boolean')]
        private bool $publicidade,
        #[ORM\Column(name: 'registrado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $registradoEm,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUsuario(): ?User
    {
        return $this->usuario;
    }

    public function getVersao(): int
    {
        return $this->versao;
    }

    public function getEscolha(): EscolhaDeCookies
    {
        return $this->escolha;
    }

    public function permiteFuncionalidade(): bool
    {
        return $this->funcionalidade;
    }

    public function permiteDesempenho(): bool
    {
        return $this->desempenho;
    }

    public function permitePublicidade(): bool
    {
        return $this->publicidade;
    }

    public function getRegistradoEm(): \DateTimeImmutable
    {
        return $this->registradoEm;
    }
}
