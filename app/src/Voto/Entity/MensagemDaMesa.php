<?php

declare(strict_types=1);

namespace App\Voto\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\TenantAware;
use App\Voto\Repository\MensagemDaMesaRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Mensagem do "Canal com a mesa" (desenho 18 de 09/12/26, aba Acompanhar): a dúvida de uma votação chega a quem conduz a
 * assembleia, que responde ou encaminha a alguém da equipe; a conversa fica registrada junto da votação.
 *
 * Quem escreve: o morador, pelo link pessoal da unidade (sem conta; `unidade` preenchida), ou alguém da equipe logado
 * (`autor` preenchido). O nome de quem escreveu, o rótulo da unidade, quem respondeu e para quem foi encaminhada ficam
 * CONGELADOS na gravação: mudar o cadastro depois não reescreve a conversa. Os vínculos com conta caem para `null` se a
 * conta sair; os nomes ficam.
 *
 * Estado: "Aguardando a mesa" (sem resposta nem encaminhamento), "Com {nome}" (encaminhada) e "Respondida" (com resposta,
 * a última palavra). Uma resposta só: responder de novo é recusado. O tenant vem da assembleia (nunca de fora). Nada
 * de voto aqui: o canal não conhece opção, contador nem cédula.
 */
#[ORM\Entity(repositoryClass: MensagemDaMesaRepository::class)]
#[ORM\Table(name: 'mensagem_da_mesa', schema: 'voto')]
#[ORM\Index(name: 'idx_voto_mensagem_da_mesa_assembleia', columns: ['assembleia_id', 'criada_em'])]
#[ORM\Index(name: 'idx_voto_mensagem_da_mesa_unidade', columns: ['unidade_id'])]
class MensagemDaMesa implements TenantAware
{
    public const MAXIMO_DO_TEXTO = 1000;
    public const MAXIMO_POR_UNIDADE = 20;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\Column(length: 1000)]
    private string $texto;

    #[ORM\Column(length: 1000, nullable: true)]
    private ?string $resposta = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $respondidaPorNome = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $respondidaPor = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $respondidaEm = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $encaminhadaPara = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $encaminhadaParaNome = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $encaminhadaPorNome = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $encaminhadaEm = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Assembleia::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Assembleia $assembleia,
        #[ORM\ManyToOne(targetEntity: PautaDaAssembleia::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?PautaDaAssembleia $pauta,
        #[ORM\ManyToOne(targetEntity: UnidadeDaAssembleia::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?UnidadeDaAssembleia $unidade,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $autor,
        #[ORM\Column(length: 180)]
        private string $nomeDoAutor,
        #[ORM\Column(length: 180, nullable: true)]
        private ?string $rotuloDaUnidade,
        string $texto,
        #[ORM\Column(type: 'datetime_immutable')]
        private \DateTimeImmutable $criadaEm,
    ) {
        if ((null === $unidade) === (null === $autor)) {
            throw new \InvalidArgumentException('A mensagem é do morador (unidade) ou de alguém da equipe (conta), nunca dos dois.');
        }
        $this->tenant = $assembleia->getTenant();
        $this->texto = self::textoValido($texto);
        $this->nomeDoAutor = mb_substr(trim($nomeDoAutor), 0, 180);
        $this->rotuloDaUnidade = null === $rotuloDaUnidade ? null : mb_substr($rotuloDaUnidade, 0, 180);
    }

    /**
     * Texto limpo, de 1 a 1000 caracteres; vazio ou maior que isso é recusado (nunca corta em silêncio). Defesa da
     * invariante: o UseCase confere antes e recusa com a mensagem do catálogo de tradução.
     */
    public static function textoValido(string $texto): string
    {
        $texto = trim($texto);
        if ('' === $texto) {
            throw new \InvalidArgumentException('Mensagem vazia.');
        }
        if (mb_strlen($texto) > self::MAXIMO_DO_TEXTO) {
            throw new \InvalidArgumentException('Mensagem maior que ' . self::MAXIMO_DO_TEXTO . ' caracteres.');
        }

        return $texto;
    }

    /** A resposta da mesa. Uma só: a mensagem já respondida recusa outra. */
    public function responder(string $resposta, User $por, string $nome, \DateTimeImmutable $em): void
    {
        if ($this->respondida()) {
            throw new \LogicException('Mensagem já respondida.');
        }
        $this->resposta = self::textoValido($resposta);
        $this->respondidaPor = $por;
        $this->respondidaPorNome = mb_substr(trim($nome), 0, 180);
        $this->respondidaEm = $em;
    }

    /** Passa a mensagem a alguém da equipe, que pode responder. Respondida não se encaminha mais. */
    public function encaminhar(User $para, string $nomeDoDestino, string $porNome, \DateTimeImmutable $em): void
    {
        if ($this->respondida()) {
            throw new \LogicException('Mensagem já respondida.');
        }
        $this->encaminhadaPara = $para;
        $this->encaminhadaParaNome = mb_substr(trim($nomeDoDestino), 0, 180);
        $this->encaminhadaPorNome = mb_substr(trim($porNome), 0, 180);
        $this->encaminhadaEm = $em;
    }

    public function respondida(): bool
    {
        return null !== $this->resposta;
    }

    public function encaminhadaA(User $pessoa): bool
    {
        return null !== $this->encaminhadaPara && $this->encaminhadaPara->getId() === $pessoa->getId();
    }

    public function escritaPor(User $pessoa): bool
    {
        return null !== $this->autor && $this->autor->getId() === $pessoa->getId();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getAssembleia(): Assembleia
    {
        return $this->assembleia;
    }

    public function getPauta(): ?PautaDaAssembleia
    {
        return $this->pauta;
    }

    public function getUnidade(): ?UnidadeDaAssembleia
    {
        return $this->unidade;
    }

    public function getAutor(): ?User
    {
        return $this->autor;
    }

    public function getNomeDoAutor(): string
    {
        return $this->nomeDoAutor;
    }

    public function getRotuloDaUnidade(): ?string
    {
        return $this->rotuloDaUnidade;
    }

    public function getTexto(): string
    {
        return $this->texto;
    }

    public function getCriadaEm(): \DateTimeImmutable
    {
        return $this->criadaEm;
    }

    public function getResposta(): ?string
    {
        return $this->resposta;
    }

    public function getRespondidaPorNome(): ?string
    {
        return $this->respondidaPorNome;
    }

    public function getRespondidaEm(): ?\DateTimeImmutable
    {
        return $this->respondidaEm;
    }

    public function getEncaminhadaPara(): ?User
    {
        return $this->encaminhadaPara;
    }

    public function getEncaminhadaParaNome(): ?string
    {
        return $this->encaminhadaParaNome;
    }

    public function getEncaminhadaPorNome(): ?string
    {
        return $this->encaminhadaPorNome;
    }

    public function getEncaminhadaEm(): ?\DateTimeImmutable
    {
        return $this->encaminhadaEm;
    }
}
