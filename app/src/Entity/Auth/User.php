<?php

namespace App\Entity\Auth;

use App\Auth\Enum\FormaDaSegundaEtapa;
use App\Auth\Enum\StatusOab;
use App\Profile\Entity\UserProfile;
use App\Repository\UserRepository;
use App\Shared\Contract\Auditavel;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[ORM\UniqueConstraint(name: 'uniq_user_codigo_pessoal', columns: ['codigo_pessoal'], options: ['where' => '(codigo_pessoal IS NOT NULL)'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface, Auditavel
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    private ?string $email = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $password = null;

    #[ORM\Column(type: 'json')]
    private array $roles = [];

    #[ORM\Column(length: 255)]
    private ?string $fullName = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(type: 'boolean')]
    private bool $isActive = true;

    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    private ?string $invitationToken = null;

    #[ORM\OneToOne(mappedBy: 'user', cascade: ['persist', 'remove'])]
    private ?UserProfile $profile = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $oabNumero = null;

    #[ORM\Column(length: 2, nullable: true)]
    private ?string $oabUf = null;

    #[ORM\Column(type: 'string', enumType: StatusOab::class, nullable: true)]
    private ?StatusOab $oabStatus = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $oabNomeOficial = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $oabVerificadaEm = null;

    /**
     * Preenchido só pelo cadastro do desenho 10, que entra antes do clique no link de confirmação; o clique
     * zera. Nulo = e-mail sem pendência (as contas antigas e as de convite provaram o e-mail pelo próprio link).
     */
    #[ORM\Column(name: 'email_a_confirmar_desde', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $emailAConfirmarDesde = null;

    /**
     * "Sair de todos os aparelhos": toda sessão aberta antes deste instante é encerrada no pedido seguinte dela
     * (`SessaoEncerradaEmTodosOsAparelhosListener`). Nulo: a pessoa nunca usou o botão.
     */
    #[ORM\Column(name: 'sessoes_encerradas_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $sessoesEncerradasEm = null;

    /**
     * Identificador estável da conta Google ligada (`sub` do OpenID Connect), gravado no primeiro "Entrar com o
     * Google" (spec entrar-com-google). Único: um `sub` pertence a uma conta só.
     */
    #[ORM\Column(name: 'google_sub', length: 255, unique: true, nullable: true)]
    private ?string $googleSub = null;

    /**
     * `id` do Facebook ligado à conta, gravado só no cadastro pelo "Continuar com Facebook" (spec login-cupom-e-facebook,
     * PR B). Prova quem é a pessoa para o app, nunca o e-mail dela. Único: um `id` pertence a uma conta só. Não aparece
     * em tela.
     */
    #[ORM\Column(name: 'facebook_id', length: 255, unique: true, nullable: true)]
    private ?string $facebookId = null;

    /**
     * Código pessoal `BJ-XXXX-XXXX-XXXX` com que a pessoa recebe pastas de outras contas (spec
     * acesso-restrito-e-compartilhar §4.5). Nasce na primeira vez que ela o vê (`CodigoPessoal::garantir`); fica fora
     * da auditoria (`AuditLogSubscriber`).
     */
    #[ORM\Column(name: 'codigo_pessoal', length: 20, nullable: true)]
    private ?string $codigoPessoal = null;

    /**
     * Verificação em duas etapas (spec duas-etapas): segredo TOTP cifrado (`SegredoDoUsuario`). Preenchido com
     * `doisFatoresAtivadoEm` nulo = ativação em curso. Fica fora da auditoria (`AuditLogSubscriber`).
     */
    #[ORM\Column(name: 'dois_fatores_segredo', type: 'text', nullable: true)]
    private ?string $doisFatoresSegredo = null;

    /** Quando a verificação foi ligada. Não nulo, com o segredo, = verificação ativa. */
    #[ORM\Column(name: 'dois_fatores_ativado_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $doisFatoresAtivadoEm = null;

    /** Passo de 30 s do último código aceito: o mesmo código não vale duas vezes. Fora da auditoria. */
    #[ORM\Column(name: 'dois_fatores_ultimo_passo', type: 'bigint', nullable: true)]
    private ?int $doisFatoresUltimoPasso = null;

    /**
     * Resumos (HMAC) dos códigos de recuperação ainda válidos, nunca os códigos. Fora da auditoria.
     *
     * @var list<string>
     */
    #[ORM\Column(name: 'codigos_de_recuperacao', type: 'json', options: ['default' => '[]'])]
    private array $codigosDeRecuperacao = [];

    /**
     * Forma da segunda etapa (spec entrada-google-apple-codigo-por-email): o aplicativo (com o segredo acima) ou o
     * código por e-mail (sem segredo). Volta ao padrão quando a verificação é desligada.
     */
    #[ORM\Column(name: 'dois_fatores_metodo', length: 12, enumType: FormaDaSegundaEtapa::class, options: ['default' => 'aplicativo'])]
    private FormaDaSegundaEtapa $doisFatoresMetodo = FormaDaSegundaEtapa::Aplicativo;

    // -------------------------
    // Construtor
    // -------------------------
    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    // -------------------------
    // Métodos obrigatórios
    // -------------------------

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUserIdentifier(): string
    {
        return (string) $this->email;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;
        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;
        return $this;
    }

    public function getRoles(): array
    {
        $roles = $this->roles;
        // garante que todo usuário tenha pelo menos ROLE_USER
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    public function setRoles(array $roles): self
    {
        $this->roles = $roles;
        return $this;
    }

    public function eraseCredentials(): void
    {
        // Se você armazenar dados sensíveis temporários, limpe-os aqui
    }

    public function getFullName(): ?string
    {
        return $this->fullName;
    }

    public function setFullName(string $fullName): static
    {
        $this->fullName = $fullName;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;
        return $this;
    }

    public function getEmailAConfirmarDesde(): ?\DateTimeImmutable
    {
        return $this->emailAConfirmarDesde;
    }

    public function isEmailConfirmado(): bool
    {
        return $this->emailAConfirmarDesde === null;
    }

    public function marcarEmailAConfirmar(\DateTimeImmutable $agora): void
    {
        $this->emailAConfirmarDesde = $agora;
    }

    /**
     * Confirma o e-mail. O `facebook_id` NÃO sobrevive à confirmação, salvo `$manterFacebook` (só o link aberto na mesma
     * sessão que criou a conta pelo Facebook): o e-mail digitado no cadastro pelo Facebook não é do Facebook, e quem
     * o confirma pode ser outra pessoa (spec login-cupom-e-facebook, pré-sequestro).
     */
    public function confirmarEmail(bool $manterFacebook = false): void
    {
        $this->emailAConfirmarDesde = null;
        if (!$manterFacebook) {
            $this->facebookId = null;
        }
    }

    public function getGoogleSub(): ?string
    {
        return $this->googleSub;
    }

    /** Liga a conta Google; uma vez ligada, não troca por outra (o "Entrar com o Google" recusa antes). */
    public function ligarAoGoogle(string $sub): void
    {
        if (null !== $this->googleSub && $this->googleSub !== $sub) {
            throw new \DomainException('Esta conta já está ligada a outra conta Google.');
        }
        $this->googleSub = $sub;
    }

    public function getFacebookId(): ?string
    {
        return $this->facebookId;
    }

    /** Liga a conta ao Facebook; uma vez ligada, não troca por outro `id`. */
    public function ligarAoFacebook(string $id): void
    {
        if (null !== $this->facebookId && $this->facebookId !== $id) {
            throw new \DomainException('Esta conta já está ligada a outra conta do Facebook.');
        }
        $this->facebookId = $id;
    }

    public function getCodigoPessoal(): ?string
    {
        return $this->codigoPessoal;
    }

    /** Grava o código pessoal uma vez só: depois de dado a alguém, ele não troca. */
    public function definirCodigoPessoal(string $codigo): void
    {
        if (null !== $this->codigoPessoal && $this->codigoPessoal !== $codigo) {
            throw new \DomainException('O código pessoal já foi definido.');
        }
        $this->codigoPessoal = $codigo;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;
        return $this;
    }

    public function getSessoesEncerradasEm(): ?\DateTimeImmutable
    {
        return $this->sessoesEncerradasEm;
    }

    /** Encerra, a partir de `$agora`, toda sessão que entrou antes (o botão "Sair de todos os aparelhos"). */
    public function encerrarSessoes(\DateTimeImmutable $agora): void
    {
        $this->sessoesEncerradasEm = $agora;
    }

    // -------------------------
    // Verificação em duas etapas
    // -------------------------

    /** Ativa: com a data da ativação e, no aplicativo, com o segredo; no e-mail não há segredo. */
    public function temDoisFatores(): bool
    {
        return null !== $this->doisFatoresAtivadoEm
            && (FormaDaSegundaEtapa::Email === $this->doisFatoresMetodo || null !== $this->doisFatoresSegredo);
    }

    public function getFormaDaSegundaEtapa(): FormaDaSegundaEtapa
    {
        return $this->doisFatoresMetodo;
    }

    public function getDoisFatoresAtivadoEm(): ?\DateTimeImmutable
    {
        return $this->doisFatoresAtivadoEm;
    }

    /**
     * O que assina o cookie de "Manter conectado" (`signature_properties` do security.yaml): a senha e, com a
     * verificação ativa, o instante da ativação. O login que leu o usuário antes da ativação assina sem esse instante,
     * e o cookie dele não vale depois. Sem a verificação o valor é só a senha, igual ao padrão do Symfony: os cookies
     * que já existiam continuam valendo.
     */
    public function getAssinaturaDoManterConectado(): string
    {
        $senha = (string) $this->getPassword();

        return $this->temDoisFatores() ? $senha . '|duas-etapas:' . $this->doisFatoresAtivadoEm?->getTimestamp() : $senha;
    }

    public function getDoisFatoresSegredo(): ?string
    {
        return $this->doisFatoresSegredo;
    }

    /** Começa (ou recomeça) a ativação com um segredo novo, já cifrado. Só sem a verificação ativa. */
    public function iniciarDoisFatores(string $segredoCifrado): void
    {
        $this->exigirDoisFatoresDesligados();
        $this->doisFatoresSegredo = $segredoCifrado;
        $this->doisFatoresMetodo = FormaDaSegundaEtapa::Aplicativo;
        $this->doisFatoresUltimoPasso = null;
        $this->codigosDeRecuperacao = [];
    }

    /**
     * Liga a verificação depois do primeiro código certo. `$agora` sem fração de segundo: a coluna guarda só segundos.
     *
     * @param list<string> $resumosDosCodigos
     */
    public function ativarDoisFatores(int $passo, array $resumosDosCodigos, \DateTimeImmutable $agora): void
    {
        $this->exigirDoisFatoresDesligados();
        if (null === $this->doisFatoresSegredo) {
            throw new \LogicException('Ativação sem segredo.');
        }
        $this->doisFatoresMetodo = FormaDaSegundaEtapa::Aplicativo;
        $this->doisFatoresAtivadoEm = $agora;
        $this->doisFatoresUltimoPasso = $passo;
        $this->codigosDeRecuperacao = $resumosDosCodigos;
    }

    /**
     * Liga a verificação pelo código por e-mail, depois de a pessoa provar que recebe o e-mail da conta. Sem segredo
     * do aplicativo: um segredo de ativação em curso é descartado. `$agora` sem fração de segundo.
     *
     * @param list<string> $resumosDosCodigos
     */
    public function ativarDoisFatoresPorEmail(array $resumosDosCodigos, \DateTimeImmutable $agora): void
    {
        $this->exigirDoisFatoresDesligados();
        $this->doisFatoresSegredo = null;
        $this->doisFatoresMetodo = FormaDaSegundaEtapa::Email;
        $this->doisFatoresAtivadoEm = $agora;
        $this->doisFatoresUltimoPasso = null;
        $this->codigosDeRecuperacao = $resumosDosCodigos;
    }

    public function desligarDoisFatores(): void
    {
        $this->doisFatoresSegredo = null;
        $this->doisFatoresMetodo = FormaDaSegundaEtapa::Aplicativo;
        $this->doisFatoresAtivadoEm = null;
        $this->doisFatoresUltimoPasso = null;
        $this->codigosDeRecuperacao = [];
    }

    public function getDoisFatoresUltimoPasso(): ?int
    {
        return $this->doisFatoresUltimoPasso;
    }

    public function registrarPassoUsado(int $passo): void
    {
        $this->doisFatoresUltimoPasso = $passo;
    }

    public function quantosCodigosDeRecuperacao(): int
    {
        return \count($this->codigosDeRecuperacao);
    }

    /** @param list<string> $resumos */
    public function trocarCodigosDeRecuperacao(array $resumos): void
    {
        $this->codigosDeRecuperacao = $resumos;
    }

    /** Tira o código da lista se ele estiver lá. Falso se não estava (errado ou já usado). */
    public function usarCodigoDeRecuperacao(string $resumo): bool
    {
        foreach ($this->codigosDeRecuperacao as $i => $guardado) {
            if (hash_equals($guardado, $resumo)) {
                unset($this->codigosDeRecuperacao[$i]);
                $this->codigosDeRecuperacao = array_values($this->codigosDeRecuperacao);

                return true;
            }
        }

        return false;
    }

    private function exigirDoisFatoresDesligados(): void
    {
        if ($this->temDoisFatores()) {
            throw new \DomainException('A verificação em duas etapas já está ativa.');
        }
    }

    public function getInvitationToken(): ?string
    {
        return $this->invitationToken;
    }

    public function setInvitationToken(?string $token): static
    {
        $this->invitationToken = $token;
        return $this;
    }

    public function getProfile(): ?UserProfile
    {
        return $this->profile;
    }

    public function setProfile(?UserProfile $profile): static
    {
        $this->profile = $profile;
        return $this;
    }

    public function getOabNumero(): ?string { return $this->oabNumero; }

    public function setOabNumero(?string $oabNumero): static
    {
        $this->oabNumero = $oabNumero;

        return $this;
    }

    public function getOabUf(): ?string { return $this->oabUf; }

    public function setOabUf(?string $oabUf): static
    {
        $this->oabUf = $oabUf;

        return $this;
    }

    public function getOabStatus(): ?StatusOab { return $this->oabStatus; }

    public function setOabStatus(?StatusOab $oabStatus): static
    {
        $this->oabStatus = $oabStatus;

        return $this;
    }

    public function getOabNomeOficial(): ?string { return $this->oabNomeOficial; }

    public function setOabNomeOficial(?string $oabNomeOficial): static
    {
        $this->oabNomeOficial = $oabNomeOficial;

        return $this;
    }

    public function getOabVerificadaEm(): ?\DateTimeImmutable { return $this->oabVerificadaEm; }

    public function setOabVerificadaEm(?\DateTimeImmutable $oabVerificadaEm): static
    {
        $this->oabVerificadaEm = $oabVerificadaEm;

        return $this;
    }

    /** Único status que libera criar escritório. */
    public function isOabConfirmada(): bool
    {
        return $this->oabStatus === StatusOab::Confirmada;
    }
}
