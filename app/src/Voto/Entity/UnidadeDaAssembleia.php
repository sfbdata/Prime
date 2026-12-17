<?php

declare(strict_types=1);

namespace App\Voto\Entity;

use App\Entity\Tenant\Tenant;
use App\Shared\Contract\TenantAware;
use App\Voto\DTO\LinhaDeUnidade;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use Doctrine\ORM\Mapping as ORM;

use function Symfony\Component\String\u;

/**
 * Unidade da assembleia de condomínio (spec docs/specs/voto-assembleia-condominio.md, seções 1, 3 e 4): quem vota, pelo
 * link pessoal `/votar/{token}`.
 *
 * Apta se a situação for vazia ou apto, apta, adimplente, regular, quite (sem acento e sem caixa; regra da importação
 * do desenho, N97). Inapta fica na lista e na ata e não vota.
 *
 * O link: o banco guarda a semente e o hash do token, nunca o token (App\Voto\Service\TokenDaUnidade). "Gerar novo
 * link" troca a semente ({@see trocarSemente()}) e o link anterior deixa de valer.
 *
 * Não é `Auditavel`: o cadastro da unidade (responsável, e-mail, telefone, semente) não vai para o audit_log. O tenant vem da
 * assembleia (nunca de fora).
 */
#[ORM\Entity(repositoryClass: UnidadeDaAssembleiaRepository::class)]
#[ORM\Table(name: 'assembleia_unidade', schema: 'voto')]
#[ORM\UniqueConstraint(name: 'uniq_voto_assembleia_unidade_token', columns: ['token_hash'])]
#[ORM\UniqueConstraint(name: 'uniq_voto_assembleia_unidade_identificacao', columns: ['assembleia_id', 'bloco', 'identificacao'])]
#[ORM\UniqueConstraint(name: 'uniq_voto_assembleia_unidade_versao', columns: ['assembleia_id', 'versao_da_lista'], options: ['where' => '(versao_da_lista > 1)'])]
class UnidadeDaAssembleia implements TenantAware
{
    /** Situações que permitem votar, já sem acento e em minúsculas. Vazia também permite. */
    private const SITUACOES_APTAS = ['apto', 'apta', 'adimplente', 'regular', 'quite'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\Column(type: 'boolean')]
    private bool $apta;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $linkEnviadoEm = null;

    /** A primeira vez que o link pessoal foi aberto. Não prova que uma pessoa leu: pode ter sido o antivírus do e-mail. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $linkAbertoEm = null;

    /**
     * O primeiro uso da cédula durante a assembleia (spec voto-presenca-1612). Presente é quem tem esta hora OU votou:
     * o voto não a grava. Para a equipe ela nunca aparece: só se a unidade está presente.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $presenteEm = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $codigoHash = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $codigoDesafioHash = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $codigoExpiraEm = null;

    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    private int $codigoTentativas = 0;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $codigoJanelaEm = null;

    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    private int $codigoPedidos = 0;

    /**
     * A versão da lista em que a unidade entrou: 1 é a lista travada na abertura; cada inclusão posterior cria a seguinte
     * (spec voto-incluir-participante-1612). A pauta encerrada antes da inclusão não conta a unidade
     * ({@see PautaDaAssembleia::aceitaUnidade()}).
     */
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $versaoDaLista = Assembleia::VERSAO_DA_ABERTURA;

    /** Só nas incluídas depois da abertura, como os três campos seguintes. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $incluidaEm = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $incluidaPorNome = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $inclusaoMotivo = null;

    /** Hash da lista inteira logo depois desta inclusão; o da abertura fica em {@see Assembleia::getHashDaLista()}. */
    #[ORM\Column(length: 64, nullable: true, options: ['fixed' => true])]
    private ?string $inclusaoHash = null;

    /** Chamado com a unidade travada. O sexto pedido na mesma hora não substitui o código vigente. */
    public function emitirCodigo(string $hash, string $desafioHash, \DateTimeImmutable $agora): bool
    {
        if ($this->codigoJanelaEm === null || $agora >= $this->codigoJanelaEm->modify('+1 hour')) {
            $this->codigoJanelaEm = $agora;
            $this->codigoPedidos = 0;
        }
        if ($this->codigoPedidos >= 5) {
            return false;
        }
        ++$this->codigoPedidos;
        $this->codigoHash = $hash;
        $this->codigoDesafioHash = $desafioHash;
        $this->codigoExpiraEm = $agora->modify('+10 minutes');
        $this->codigoTentativas = 0;

        return true;
    }

    /** Recusa retorna false para confirmar a transação com a contagem de erros; acerto consome o código. */
    public function confirmarCodigo(string $hash, string $desafioHash, \DateTimeImmutable $agora): bool
    {
        if ($this->codigoHash === null || $this->codigoExpiraEm === null || $agora >= $this->codigoExpiraEm || $this->codigoTentativas >= 5) {
            return false;
        }
        if (!hash_equals((string) $this->codigoDesafioHash, $desafioHash)) {
            return false;
        }
        ++$this->codigoTentativas;
        if (!hash_equals($this->codigoHash, $hash)) {
            return false;
        }
        $this->codigoHash = null;
        $this->codigoDesafioHash = null;
        $this->codigoExpiraEm = null;

        return true;
    }

    /**
     * @param string      $semente   32 hex (TokenDaUnidade::novaSemente())
     * @param string      $tokenHash 64 hex (TokenDaUnidade::hash(TokenDaUnidade::token($semente)))
     * @param string|null $fracao    decimal com ponto ("0.025000"); obrigatória quando o peso é a fração ideal
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Assembleia::class, inversedBy: 'unidades')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Assembleia $assembleia,
        #[ORM\Column(length: 80)]
        private string $identificacao,
        #[ORM\Column(length: 32, options: ['fixed' => true])]
        private string $semente,
        #[ORM\Column(length: 64, options: ['fixed' => true])]
        private string $tokenHash,
        #[ORM\Column(length: 40, options: ['default' => ''])]
        private string $bloco = '',
        #[ORM\Column(length: 40, nullable: true)]
        private ?string $situacao = null,
        #[ORM\Column(type: 'decimal', precision: 12, scale: 6, nullable: true)]
        private ?string $fracao = null,
        #[ORM\Column(length: 160, nullable: true)]
        private ?string $responsavel = null,
        #[ORM\Column(length: 180, nullable: true)]
        private ?string $email = null,
        #[ORM\Column(length: 20, nullable: true)]
        private ?string $telefone = null,
        /** Só os 11 dígitos, com dígitos verificadores válidos (a importação confere). Opcional: liga o portal por nome e CPF. */
        #[ORM\Column(length: 11, nullable: true)]
        private ?string $cpf = null,
        /**
         * Marca "Corrigir": o que a importação recusou por estar inválido, só as chaves `cpf` e/ou `email` com o valor
         * que veio na planilha (cortado). Nunca entra nas colunas cpf e email, que ficam nulas.
         *
         * @var array<string, string>|null
         */
        #[ORM\Column(name: 'marca_corrigir', type: 'json', nullable: true)]
        private ?array $marcaCorrigir = null,
    ) {
        $this->marcaCorrigir = self::marcaLimpa($marcaCorrigir);
        $this->tenant = $assembleia->getTenant();
        $this->apta = self::situacaoPermiteVotar($situacao);
        $assembleia->registrarUnidade($this);
    }

    /** Vazia ou apto, apta, adimplente, regular, quite, sem acento e sem caixa. */
    public static function situacaoPermiteVotar(?string $situacao): bool
    {
        $normalizada = u($situacao ?? '')->ascii()->lower()->trim()->toString();

        return '' === $normalizada || \in_array($normalizada, self::SITUACOES_APTAS, true);
    }

    /**
     * Decisão do conselho (spec voto-avaliacoes-do-conselho-1611): a unidade passa a ser apta, sem tocar em `situacao` (o
     * que veio da lista importada fica como está). Com peso por fração ideal, a unidade precisa ter fração: sem ela votaria
     * com peso zero sem ninguém perceber. Quem confere "nenhuma pauta encerrada" é o UseCase.
     */
    public function tornarAptaPeloConselho(): void
    {
        if (PesoDoVoto::Fracao === $this->assembleia->getPeso() && bccomp($this->fracao ?? '0', '0', 6) <= 0) {
            throw new OperacaoInvalidaNaAssembleiaException('Com peso por fração ideal, a unidade precisa de fração para ficar apta.');
        }
        $this->apta = true;
    }

    /**
     * Corrige o cadastro (o gestor, antes da abertura da votação). O link não muda. A aptidão só é recalculada se a
     * situação mudou: sem mudança, uma decisão do conselho (tornarAptaPeloConselho) continua valendo.
     */
    public function editarCadastro(LinhaDeUnidade $linha): void
    {
        if ($linha->situacao !== $this->situacao) {
            // Liberada pelo conselho (apta com situação que não vota): a decisão do conselho continua valendo.
            $peloConselho = $this->apta && !self::situacaoPermiteVotar($this->situacao);
            $this->apta = $peloConselho || self::situacaoPermiteVotar($linha->situacao);
        }
        $this->esquecerAberturaSeOEmailMudou($linha);
        $this->identificacao = $linha->identificacao;
        $this->bloco = $linha->bloco;
        $this->situacao = $linha->situacao;
        $this->fracao = $linha->fracao;
        $this->responsavel = $linha->responsavel;
        if ($linha->email !== $this->email) {
            $this->linkEnviadoEm = null;
        }
        $this->email = $linha->email;
        $this->telefone = $linha->telefone;
        $this->cpf = $linha->cpf;
        $this->marcaCorrigir = self::marcaLimpa($linha->corrigir);
    }

    /**
     * Correção do contato com a votação aberta: só responsável, e-mail, telefone e CPF. Unidade, bloco, situação, fração e
     * aptidão (o que entra no hash da lista) e o link não mudam. E-mail trocado: o link foi para o endereço antigo, então a
     * unidade volta a "ainda não recebeu" e entra no próximo "Enviar links por e-mail" (nada sai sozinho; o histórico do
     * envio antigo fica no `audit_log`). Quem confere se pode (votação acabada, unidade que já votou) é o UseCase.
     */
    public function corrigirContato(LinhaDeUnidade $linha): void
    {
        if ($linha->email !== $this->email) {
            // O código de acesso pendente foi para o e-mail antigo: some. O limite de tentativas e pedidos fica como está.
            $this->codigoHash = null;
            $this->codigoDesafioHash = null;
            $this->codigoExpiraEm = null;
            $this->linkEnviadoEm = null;
        }
        $this->esquecerAberturaSeOEmailMudou($linha);
        $this->responsavel = $linha->responsavel;
        $this->email = $linha->email;
        $this->telefone = $linha->telefone;
        $this->cpf = $linha->cpf;
        $this->marcaCorrigir = self::marcaLimpa($linha->corrigir);
    }

    /** A abertura provava a chegada do convite ao e-mail antigo. A presença fica: o link continua o mesmo. */
    private function esquecerAberturaSeOEmailMudou(LinhaDeUnidade $linha): void
    {
        if ($linha->email !== $this->email) {
            $this->linkAbertoEm = null;
        }
    }

    /** "Gerar novo link": o anterior deixa de valer e a unidade volta a "ainda não recebeu" o link por e-mail. */
    public function trocarSemente(string $semente, string $tokenHash): void
    {
        $this->semente = $semente;
        $this->tokenHash = $tokenHash;
        $this->linkEnviadoEm = null;
        $this->linkAbertoEm = null;
        $this->codigoHash = null;
        $this->codigoDesafioHash = null;
        $this->codigoExpiraEm = null;
    }

    /**
     * Reiniciar a simulação: link novo (o antigo deixa de valer) e a unidade volta a "ainda não recebeu", sem código
     * pendente nem presença. A incluída depois da abertura passa a fazer parte da lista inicial: a próxima abertura trava todas.
     */
    public function reiniciarAcesso(string $semente, string $tokenHash): void
    {
        $this->trocarSemente($semente, $tokenHash);
        $this->codigoTentativas = 0;
        $this->codigoJanelaEm = null;
        $this->codigoPedidos = 0;
        $this->versaoDaLista = Assembleia::VERSAO_DA_ABERTURA;
        $this->incluidaEm = null;
        $this->incluidaPorNome = null;
        $this->inclusaoMotivo = null;
        $this->inclusaoHash = null;
        $this->presenteEm = null;
    }

    /** @internal Chamado só por {@see Assembleia::registrarInclusao()}, que confere as regras e conhece a versão. */
    public function marcarInclusao(int $versao, string $motivo, string $porNome, \DateTimeImmutable $em, string $hash): void
    {
        $this->versaoDaLista = $versao;
        $this->inclusaoMotivo = $motivo;
        $this->incluidaPorNome = mb_substr($porNome, 0, 180);
        $this->incluidaEm = $em;
        $this->inclusaoHash = $hash;
    }

    public function registrarEnvioDoLink(?\DateTimeImmutable $em = null): void
    {
        $this->linkEnviadoEm = $em ?? new \DateTimeImmutable();
    }

    /**
     * Peso do voto desta unidade, decimal com 6 casas em string: a fração (0 se faltar) quando a assembleia vota por
     * fração ideal; 1 quando é uma unidade, um voto.
     */
    public function pesoDoVoto(): string
    {
        if (PesoDoVoto::Unidade === $this->assembleia->getPeso()) {
            return '1.000000';
        }

        return bcadd($this->fracao ?? '0', '0', 6);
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

    public function getIdentificacao(): string
    {
        return $this->identificacao;
    }

    public function getBloco(): string
    {
        return $this->bloco;
    }

    public function getSituacao(): ?string
    {
        return $this->situacao;
    }

    public function isApta(): bool
    {
        return $this->apta;
    }

    public function getFracao(): ?string
    {
        return $this->fracao;
    }

    public function getResponsavel(): ?string
    {
        return $this->responsavel;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    /** Só dígitos (com DDD, e DDI se vier), para o link do WhatsApp do "Lembrar quem não votou". */
    public function getTelefone(): ?string
    {
        return $this->telefone;
    }

    /** Só dígitos. Dado pessoal: nunca vai para tela, log nem ata; serve só para o eleitor se localizar no portal. */
    public function getCpf(): ?string
    {
        return $this->cpf;
    }

    /**
     * O que a importação recusou (chaves `cpf` e `email` com o valor da planilha). Vazio quando nada precisa de correção.
     * Dado inválido: só a tela de unidades o mostra, nunca link, portal, ata, lista, relatório, comprovante, log nem auditoria.
     *
     * @return array<string, string>
     */
    public function getMarcaCorrigir(): array
    {
        return $this->marcaCorrigir ?? [];
    }

    public function precisaCorrigir(): bool
    {
        return [] !== $this->getMarcaCorrigir();
    }

    /**
     * Só as chaves cpf e email, só texto, vazio vira null (a coluna fica nula, nunca "[]").
     *
     * @param array<array-key, mixed>|null $marca
     *
     * @return array<string, string>|null
     */
    private static function marcaLimpa(?array $marca): ?array
    {
        $limpa = [];
        foreach (['cpf', 'email'] as $chave) {
            if (isset($marca[$chave]) && \is_string($marca[$chave]) && '' !== $marca[$chave]) {
                $limpa[$chave] = $marca[$chave];
            }
        }

        return [] === $limpa ? null : $limpa;
    }

    public function getVersaoDaLista(): int
    {
        return $this->versaoDaLista;
    }

    public function incluidaDepoisDaAbertura(): bool
    {
        return $this->versaoDaLista > Assembleia::VERSAO_DA_ABERTURA;
    }

    public function getIncluidaEm(): ?\DateTimeImmutable
    {
        return $this->incluidaEm;
    }

    public function getIncluidaPorNome(): ?string
    {
        return $this->incluidaPorNome;
    }

    public function getInclusaoMotivo(): ?string
    {
        return $this->inclusaoMotivo;
    }

    public function getInclusaoHash(): ?string
    {
        return $this->inclusaoHash;
    }

    public function getSemente(): string
    {
        return $this->semente;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getLinkEnviadoEm(): ?\DateTimeImmutable
    {
        return $this->linkEnviadoEm;
    }

    public function getLinkAbertoEm(): ?\DateTimeImmutable
    {
        return $this->linkAbertoEm;
    }

    /** Só a cédula da própria unidade mostra a hora; lista, ata e telas da equipe dizem apenas "presente". */
    public function getPresenteEm(): ?\DateTimeImmutable
    {
        return $this->presenteEm;
    }
}
