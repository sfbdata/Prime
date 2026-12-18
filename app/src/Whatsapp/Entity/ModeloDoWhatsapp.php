<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\Auditavel;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Um modelo de mensagem da conta do escritório na Meta (spec whatsapp-api-oficial-1812, §4.4): a cópia sincronizada
 * da Meta, ou criado no BlueJus pelo primário (B8) e mandado à Meta para aprovação. Só o aprovado é enviado (§9 O2).
 *
 * O texto (`corpo`) tem as variáveis `{{1}}`, `{{2}}`...; `exemplos` guarda um valor de exemplo para cada uma, que a
 * Meta exige na criação. `meta_id` é nulo só no instante entre gravar e a Meta devolver o id.
 */
#[ORM\Entity(repositoryClass: ModeloDoWhatsappRepository::class)]
#[ORM\Table(name: 'whatsapp_modelo')]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_modelo_meta', columns: ['tenant_id', 'meta_id'])]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_modelo_nome_idioma', columns: ['tenant_id', 'nome', 'idioma'])]
class ModeloDoWhatsapp implements TenantAware, Auditavel
{
    /** As variáveis do texto, como a Meta escreve: `{{1}}`, `{{2}}`... */
    public const VARIAVEL = '/\{\{(\d+)\}\}/';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
    private Tenant $tenant;

    #[ORM\Column(name: 'meta_id', length: 32, nullable: true)]
    private ?string $metaId = null;

    #[ORM\Column(length: 512)]
    private string $nome;

    #[ORM\Column(length: 10)]
    private string $idioma;

    #[ORM\Column(length: 16, enumType: CategoriaDoModelo::class)]
    private CategoriaDoModelo $categoria;

    #[ORM\Column(length: 16, enumType: SituacaoDoModelo::class)]
    private SituacaoDoModelo $situacao;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $qualidade = null;

    #[ORM\Column(type: 'text')]
    private string $corpo;

    /** @var array<mixed> Os componentes como a Meta devolve (cabeçalho, corpo, rodapé, botões). */
    #[ORM\Column(type: 'json')]
    private array $componentes = [];

    #[ORM\Column(name: 'sincronizado_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $sincronizadoEm = null;

    /**
     * Momento (da Meta) do último aviso de situação aplicado: o aviso mais velho que este é descartado (mesmo padrão da
     * conexão, na 1.1). Só o aviso grava a marca: a edição e a sincronização usam o relógio do servidor, que não se
     * compara com o da Meta.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $situacaoDaMetaEm = null;

    /** @var list<string>|null Um exemplo para cada variável, na ordem. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $exemplos = null;

    #[ORM\Column(name: 'motivo_da_rejeicao', length: 255, nullable: true)]
    private ?string $motivoDaRejeicao = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'criado_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $criadoPor = null;

    #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $criadoEm;

    #[ORM\Column(name: 'atualizado_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $atualizadoEm;

    /** @param list<string> $exemplos */
    private function __construct(
        Tenant $tenant,
        string $nome,
        string $idioma,
        CategoriaDoModelo $categoria,
        SituacaoDoModelo $situacao,
        string $corpo,
        ?array $exemplos,
        \DateTimeImmutable $agora,
    ) {
        $this->tenant = $tenant;
        $this->nome = $nome;
        $this->idioma = $idioma;
        $this->categoria = $categoria;
        $this->situacao = $situacao;
        $this->corpo = $corpo;
        $this->exemplos = $exemplos;
        $this->criadoEm = $agora;
        $this->atualizadoEm = $agora;
    }

    /**
     * Criado no BlueJus pelo primário (B8): fica pendente até a Meta avaliar.
     *
     * @param list<string> $exemplos
     */
    public static function criadoNoBluejus(
        Tenant $tenant,
        string $nome,
        string $idioma,
        CategoriaDoModelo $categoria,
        string $corpo,
        array $exemplos,
        ?User $por,
        \DateTimeImmutable $agora,
    ): self {
        $modelo = new self($tenant, $nome, $idioma, $categoria, SituacaoDoModelo::Pendente, $corpo, $exemplos, $agora);
        $modelo->criadoPor = $por;

        return $modelo;
    }

    /**
     * Um modelo que só existia na Meta (criado no WhatsApp Manager) e chegou pela sincronização.
     *
     * @param array<mixed> $componentes
     */
    public static function daMeta(
        Tenant $tenant,
        string $metaId,
        string $nome,
        string $idioma,
        CategoriaDoModelo $categoria,
        SituacaoDoModelo $situacao,
        string $corpo,
        array $componentes,
        \DateTimeImmutable $agora,
    ): self {
        $modelo = new self($tenant, $nome, $idioma, $categoria, $situacao, $corpo, self::exemplosDosComponentes($componentes), $agora);
        $modelo->metaId = $metaId;
        $modelo->componentes = $componentes;
        $modelo->sincronizadoEm = $agora;

        return $modelo;
    }

    /** A Meta aceitou o pedido de criação e devolveu o id e a primeira situação. */
    public function registrarNaMeta(string $metaId, SituacaoDoModelo $situacao, \DateTimeImmutable $agora): void
    {
        $this->metaId = $metaId;
        $this->situacao = $situacao;
        $this->sincronizadoEm = $agora;
        $this->atualizadoEm = $agora;
    }

    /**
     * O primário mudou o texto ou a categoria (B8): a Meta avalia de novo, então volta a pendente e o motivo de uma
     * rejeição anterior sai.
     *
     * @param list<string> $exemplos
     */
    public function editar(CategoriaDoModelo $categoria, string $corpo, array $exemplos, \DateTimeImmutable $agora): void
    {
        $this->categoria = $categoria;
        $this->corpo = $corpo;
        $this->exemplos = $exemplos;
        $this->situacao = SituacaoDoModelo::Pendente;
        $this->motivoDaRejeicao = null;
        $this->atualizadoEm = $agora;
    }

    /**
     * O que a Meta diz do modelo agora, pela sincronização.
     *
     * @param array<mixed> $componentes
     */
    public function sincronizar(
        CategoriaDoModelo $categoria,
        SituacaoDoModelo $situacao,
        ?string $qualidade,
        string $corpo,
        array $componentes,
        ?string $motivoDaRejeicao,
        \DateTimeImmutable $agora,
    ): void {
        $this->categoria = $categoria;
        $this->situacao = $situacao;
        $this->qualidade = $qualidade;
        $this->corpo = $corpo;
        $this->componentes = $componentes;
        // A Meta devolve os exemplos no componente BODY: o que ela diz vale; sem exemplo nos componentes, fica o que havia.
        $this->exemplos = self::exemplosDosComponentes($componentes) ?? $this->exemplos;
        $this->motivoDaRejeicao = SituacaoDoModelo::Rejeitado === $situacao ? $motivoDaRejeicao : null;
        $this->sincronizadoEm = $agora;
    }

    /** O aviso `message_template_status_update` da Meta. */
    public function mudarSituacao(SituacaoDoModelo $situacao, ?string $motivo, \DateTimeImmutable $agora): void
    {
        $this->situacao = $situacao;
        $this->motivoDaRejeicao = SituacaoDoModelo::Rejeitado === $situacao && null !== $motivo && 'NONE' !== $motivo
            ? mb_substr($motivo, 0, 255)
            : null;
        $this->sincronizadoEm = $agora;
    }

    /**
     * O aviso `message_template_status_update`, que chega fora de ordem: o mais velho que a última situação que valeu é
     * descartado, para um PENDING atrasado não desfazer o APPROVED. Aviso sem momento (a Meta sempre manda `time`) vale
     * sem mexer na marca. Devolve se a situação mudou.
     */
    public function aplicarAvisoDaMeta(SituacaoDoModelo $situacao, ?string $motivo, ?\DateTimeImmutable $avisoEm, \DateTimeImmutable $agora): bool
    {
        if (null !== $avisoEm && null !== $this->situacaoDaMetaEm && $avisoEm <= $this->situacaoDaMetaEm) {
            return false;
        }
        if (null !== $avisoEm) {
            $this->situacaoDaMetaEm = $avisoEm;
        }
        if ($situacao === $this->situacao) {
            return false;
        }
        $this->mudarSituacao($situacao, $motivo, $agora);

        return true;
    }

    public function getSituacaoDaMetaEm(): ?\DateTimeImmutable
    {
        return $this->situacaoDaMetaEm;
    }

    /**
     * O modelo só tem o texto (componente `BODY`), sem cabeçalho, rodapé nem botões. Só esse o BlueJus edita: a edição
     * manda à Meta apenas o texto, e o resto seria apagado. Modelo criado aqui (sem componentes guardados) conta como só texto.
     */
    public function temSoCorpo(): bool
    {
        foreach ($this->componentes as $componente) {
            if (!\is_array($componente) || 'BODY' !== strtoupper((string) ($componente['type'] ?? ''))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Os exemplos das variáveis, como a Meta os devolve no `BODY` (`example.body_text[0]`); nulo quando não vieram.
     *
     * @param array<mixed> $componentes
     *
     * @return list<string>|null
     */
    public static function exemplosDosComponentes(array $componentes): ?array
    {
        foreach ($componentes as $componente) {
            if (!\is_array($componente) || 'BODY' !== strtoupper((string) ($componente['type'] ?? ''))) {
                continue;
            }
            $linha = $componente['example']['body_text'][0] ?? null;
            if (!\is_array($linha) || [] === $linha) {
                return null;
            }
            $exemplos = array_values(array_filter($linha, '\is_string'));

            return \count($exemplos) === \count($linha) ? $exemplos : null;
        }

        return null;
    }

    /** Quantas variáveis `{{n}}` o texto tem (a maior delas: a Meta numera de 1 sem pular). */
    public function quantidadeDeVariaveis(): int
    {
        return self::contarVariaveis($this->corpo);
    }

    public static function contarVariaveis(string $corpo): int
    {
        preg_match_all(self::VARIAVEL, $corpo, $achadas);

        return [] === $achadas[1] ? 0 : max(array_map('intval', $achadas[1]));
    }

    /**
     * O texto com as variáveis trocadas pelos valores, na ordem (`{{1}}` pelo primeiro). É o que fica guardado na
     * mensagem enviada e o que a prévia mostra.
     *
     * @param list<string> $valores
     */
    public function preencher(array $valores): string
    {
        return (string) preg_replace_callback(
            self::VARIAVEL,
            static fn (array $m): string => $valores[(int) $m[1] - 1] ?? $m[0],
            $this->corpo,
        );
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function getMetaId(): ?string
    {
        return $this->metaId;
    }

    public function getNome(): string
    {
        return $this->nome;
    }

    public function getIdioma(): string
    {
        return $this->idioma;
    }

    public function getCategoria(): CategoriaDoModelo
    {
        return $this->categoria;
    }

    public function getSituacao(): SituacaoDoModelo
    {
        return $this->situacao;
    }

    public function getQualidade(): ?string
    {
        return $this->qualidade;
    }

    public function getCorpo(): string
    {
        return $this->corpo;
    }

    /** @return array<mixed> */
    public function getComponentes(): array
    {
        return $this->componentes;
    }

    public function getSincronizadoEm(): ?\DateTimeImmutable
    {
        return $this->sincronizadoEm;
    }

    /** @return list<string>|null */
    public function getExemplos(): ?array
    {
        return $this->exemplos;
    }

    public function getMotivoDaRejeicao(): ?string
    {
        return $this->motivoDaRejeicao;
    }

    public function getCriadoPor(): ?User
    {
        return $this->criadoPor;
    }

    public function getCriadoEm(): \DateTimeImmutable
    {
        return $this->criadoEm;
    }

    public function getAtualizadoEm(): \DateTimeImmutable
    {
        return $this->atualizadoEm;
    }
}
