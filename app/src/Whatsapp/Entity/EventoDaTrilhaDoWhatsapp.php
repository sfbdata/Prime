<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Repository\EventoDaTrilhaDoWhatsappRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Um evento da trilha de auditoria do WhatsApp (O4). Só se cria: a entidade é somente leitura para o Doctrine e cada
 * evento guarda o hash do anterior do MESMO escritório, então mexer numa linha antiga quebra a corrente dali para a
 * frente. Mesma receita da trilha da assinatura eletrônica (`EventoDaTrilha`):
 *
 * `hash = sha256(hash_anterior | tenant_id | conversa_ref | usuario_ref | papel | categoria | acao | dados (JSON,
 * chaves ordenadas) | criado_em (ISO 8601, UTC))`, com nulo como texto vazio e a hora em segundos.
 *
 * Nunca guarda o texto de mensagem: `dados` leva só ids, contagens e nomes de arquivo (a trilha sobrevive ao
 * apagamento da mensagem, e o texto apagado não pode ficar aqui). `conversa_ref` e `usuario_ref` são os ids no
 * momento do evento, sem FK, para a corrente continuar conferindo depois que a conversa ou o usuário somem.
 */
#[ORM\Entity(repositoryClass: EventoDaTrilhaDoWhatsappRepository::class, readOnly: true)]
#[ORM\Table(name: 'whatsapp_trilha')]
#[ORM\Index(name: 'idx_whatsapp_trilha_tenant_id', columns: ['tenant_id', 'id'])]
#[ORM\Index(name: 'idx_whatsapp_trilha_conversa', columns: ['conversa_ref'])]
class EventoDaTrilhaDoWhatsapp implements TenantAware
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
    private Tenant $tenant;

    #[ORM\Column(name: 'conversa_ref', type: 'integer', nullable: true)]
    private ?int $conversaRef;

    /** A relação dá o nome na tela; apagar o usuário anula a FK e o hash segue pelo `usuario_ref`. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'usuario_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $usuario;

    #[ORM\Column(name: 'usuario_ref', type: 'integer', nullable: true)]
    private ?int $usuarioRef;

    /** O papel de quem agiu no momento do evento (Advogado, Gestor, Sistema...), como a coluna "Quem" do desenho. */
    #[ORM\Column(length: 20)]
    private string $papel;

    #[ORM\Column(length: 10, enumType: CategoriaDaTrilha::class)]
    private CategoriaDaTrilha $categoria;

    #[ORM\Column(length: 40)]
    private string $acao;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    private array $dados;

    #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $criadoEm;

    #[ORM\Column(name: 'hash_anterior', length: 64, nullable: true, options: ['fixed' => true])]
    private ?string $hashAnterior;

    #[ORM\Column(length: 64, options: ['fixed' => true])]
    private string $hash;

    /** @param array<string, mixed> $dados ids, contagens e nomes de arquivo; nunca o texto de mensagem */
    public function __construct(
        Tenant $tenant,
        CategoriaDaTrilha $categoria,
        string $acao,
        string $papel,
        array $dados,
        \DateTimeImmutable $agora,
        ?string $hashAnterior,
        ?User $usuario = null,
        ?int $conversaRef = null,
    ) {
        if (null === $tenant->getId()) {
            throw new \LogicException('O evento da trilha precisa do escritório já gravado.');
        }

        $this->tenant = $tenant;
        $this->categoria = $categoria;
        $this->acao = mb_substr($acao, 0, 40);
        $this->papel = mb_substr($papel, 0, 20);
        $this->dados = $dados;
        $this->criadoEm = self::emSegundos($agora);
        $this->hashAnterior = $hashAnterior;
        $this->usuario = $usuario;
        $this->usuarioRef = $usuario?->getId();
        $this->conversaRef = $conversaRef;
        $this->hash = $this->calcularHash();
    }

    /** Recalcula o hash a partir dos campos gravados: falso = a linha foi alterada depois de criada. */
    public function hashConfere(): bool
    {
        return hash_equals($this->hash, $this->calcularHash());
    }

    public function calcularHash(): string
    {
        $partes = [
            $this->hashAnterior ?? '',
            (string) $this->tenant->getId(),
            (string) $this->conversaRef,
            (string) $this->usuarioRef,
            $this->papel,
            $this->categoria->value,
            $this->acao,
            json_encode(self::ordenar($this->dados), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR),
            $this->criadoEm->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
        ];

        // Lista em JSON, não texto juntado por um separador: nenhum campo consegue imitar a fronteira de outro.
        return hash('sha256', json_encode($partes, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function getConversaRef(): ?int
    {
        return $this->conversaRef;
    }

    public function getUsuario(): ?User
    {
        return $this->usuario;
    }

    public function getPapel(): string
    {
        return $this->papel;
    }

    public function getCategoria(): CategoriaDaTrilha
    {
        return $this->categoria;
    }

    public function getAcao(): string
    {
        return $this->acao;
    }

    /** @return array<string, mixed> */
    public function getDados(): array
    {
        return $this->dados;
    }

    public function getCriadoEm(): \DateTimeImmutable
    {
        return $this->criadoEm;
    }

    public function getHashAnterior(): ?string
    {
        return $this->hashAnterior;
    }

    public function getHash(): string
    {
        return $this->hash;
    }

    private static function emSegundos(\DateTimeImmutable $momento): \DateTimeImmutable
    {
        return $momento->setTime((int) $momento->format('H'), (int) $momento->format('i'), (int) $momento->format('s'));
    }

    /**
     * @param array<mixed> $dados
     *
     * @return array<mixed>
     */
    private static function ordenar(array $dados): array
    {
        if (!array_is_list($dados)) {
            ksort($dados);
        }
        foreach ($dados as $chave => $valor) {
            if (\is_array($valor)) {
                $dados[$chave] = self::ordenar($valor);
            }
        }

        return $dados;
    }
}
