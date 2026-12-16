<?php

declare(strict_types=1);

namespace App\Voto\Entity;

use App\Entity\Tenant\Tenant;
use App\Shared\Contract\Auditavel;
use App\Shared\Contract\TenantAware;
use App\Voto\Enum\BaseDaDecisao;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Enum\EstadoDaPauta;
use App\Voto\Enum\OrdemDasCandidaturas;
use App\Voto\Enum\RegraDeDecisao;
use App\Voto\Enum\SigiloDoVoto;
use App\Voto\Enum\TipoDaPauta;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Pauta da assembleia de condomínio (spec docs/specs/voto-assembleia-condominio.md, seções 1 e 3): cada pauta é uma
 * votação com estado próprio, aberta e encerrada pela mesa (aguardando, aberta, encerrada).
 *
 * As regras da pauta (critério, base, dígitos, vagas e quórum de cada convocação) ficam definidas no rascunho e param
 * de mudar quando a assembleia é publicada; o padrão é o de sempre (mais votos, válidos, 1 dígito, 1 vaga, quórum
 * 50% na 1ª e 0% na 2ª). Abrir grava a convocação e o quórum exigido dela. O prazo é opcional; vencido, a pauta deixa de
 * aceitar voto e é encerrada na primeira leitura depois dele com o motivo "Prazo definido pela mesa"
 * ({@see encerrarSePrazoVenceu()}).
 *
 * O tenant vem da assembleia (nunca de fora), para a pauta não poder nascer em outro escritório. É `Auditavel`: abrir e
 * encerrar ficam no audit_log; nada aqui liga unidade a opção.
 */
#[ORM\Entity(repositoryClass: PautaDaAssembleiaRepository::class)]
#[ORM\Table(name: 'assembleia_pauta', schema: 'voto')]
class PautaDaAssembleia implements TenantAware, Auditavel
{
    /** Motivo quando a mesa encerra sem escrever um. */
    public const MOTIVO_DA_MESA = 'Determinação da mesa';
    /** Motivo do encerramento pelo prazo vencido. */
    public const MOTIVO_DO_PRAZO = 'Prazo definido pela mesa';
    /** Mínimo de caracteres do motivo de suspender, cancelar, retirar e arquivar (regra do núcleo do desenho). */
    public const MOTIVO_MINIMO = 5;
    /** Motivo do encerramento de quem foi aberta pela programação, quando o horário de encerrar chega. */
    public const MOTIVO_PROGRAMADO = 'Encerramento programado';
    /** Nome de quem abriu a pauta pela programação de horário (ninguém da mesa). */
    public const ABERTA_POR_PROGRAMACAO = 'Programado';
    /** Os mesmos espaços que o SQL de grupos tira (BTRIM): PHP e banco comparam igual. */
    public const ESPACOS = " \t\r\n";
    public const GRUPOS_MAXIMO = 50;
    public const MENSAGEM_CANCELADA_SEM_APURACAO = 'Votação cancelada: as cédulas ficam lacradas e não são apuradas.';

    // Contadores agregados mudam só por SQL direto, sem auditoria ou vínculo com a unidade.
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $nulosUnidades = 0;

    #[ORM\Column(type: 'decimal', precision: 14, scale: 6, options: ['default' => 0])]
    private string $nulosPeso = '0.000000';

    public const VAGAS_MAXIMO = 9;
    public const DIGITOS_MAXIMO = 5;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\Column(length: 12, enumType: EstadoDaPauta::class)]
    private EstadoDaPauta $estado = EstadoDaPauta::Aguardando;

    #[ORM\Column(length: 12, enumType: RegraDeDecisao::class, options: ['default' => 'mais'])]
    private RegraDeDecisao $criterio = RegraDeDecisao::Mais;

    #[ORM\Column(length: 12, enumType: BaseDaDecisao::class, options: ['default' => 'validos'])]
    private BaseDaDecisao $base = BaseDaDecisao::Validos;

    #[ORM\Column(type: 'smallint', options: ['default' => 1])]
    private int $digitos = 1;

    #[ORM\Column(type: 'smallint', options: ['default' => 1])]
    private int $vagas = 1;

    /** Quórum da 1ª convocação (% do peso apto). */
    #[ORM\Column(type: 'decimal', precision: 5, scale: 2, options: ['default' => 50])]
    private string $quorumPrimeira = '50.00';

    /** Quórum da 2ª convocação; nulo repete o da 1ª (como o desenho). */
    #[ORM\Column(type: 'decimal', precision: 5, scale: 2, nullable: true, options: ['default' => 0])]
    private ?string $quorumSegunda = '0.00';

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $convocacao = null;

    #[ORM\Column(type: 'decimal', precision: 5, scale: 2, nullable: true)]
    private ?string $quorumExigido = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $abertaEm = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $abertaPorNome = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $prazoAte = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $encerradaEm = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $encerradaPorNome = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $motivoEncerramento = null;

    /** Suspensão em andamento (a pauta segue aberta, mas sem aceitar voto e com o prazo congelado). */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $suspensaEm = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $suspensaMotivo = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $suspensaPorNome = null;

    /** Cancelamento (irreversível): a pauta fica encerrada, as cédulas lacradas e sem apuração. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $canceladaEm = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $canceladaMotivo = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $canceladaPorNome = null;

    /** Retirada de pauta: a pauta publicada, ainda não aberta, sai da ordem do dia e nunca mais abre. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $retiradaEm = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $retiradaMotivo = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $retiradaPorNome = null;

    /** Programação (desenho 18, "Programados no horário"): a pauta abre e encerra sozinha. Os dois ou nenhum. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $abreEm = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $encerraEm = null;

    /**
     * Grupos (blocos) das unidades aptas a votar nesta pauta; vazio vale para todos (desenho 18, "Grupos aptos").
     *
     * @var list<string>
     */
    #[ORM\Column(type: 'json', options: ['default' => '[]'])]
    private array $grupos = [];

    #[ORM\Column(length: 10, enumType: OrdemDasCandidaturas::class, options: ['default' => 'fixa'])]
    private OrdemDasCandidaturas $ordemDasCandidaturas = OrdemDasCandidaturas::Fixa;

    #[ORM\Column(length: 12, enumType: SigiloDoVoto::class, options: ['default' => 'secreto'])]
    private SigiloDoVoto $sigilo = SigiloDoVoto::Secreto;

    /**
     * A última versão da lista de unidades que vale nesta pauta; nula = a lista inteira. Quem a grava é a INCLUSÃO de
     * participante, nas pautas já encerradas, e não o encerramento ({@see Assembleia::registrarInclusao()}).
     */
    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $versaoDaLista = null;

    /** @var Collection<int, OpcaoDaPauta> */
    #[ORM\OneToMany(mappedBy: 'pauta', targetEntity: OpcaoDaPauta::class, cascade: ['persist'])]
    #[ORM\OrderBy(['abstencao' => 'ASC', 'numero' => 'ASC', 'id' => 'ASC'])]
    private Collection $opcoes;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Assembleia::class, inversedBy: 'pautas')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Assembleia $assembleia,
        #[ORM\Column(type: 'smallint')]
        private int $ordem,
        #[ORM\Column(length: 200)]
        private string $titulo,
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $descricao = null,
        #[ORM\Column(length: 20, enumType: TipoDaPauta::class, options: ['default' => 'deliberacao'])]
        private TipoDaPauta $tipo = TipoDaPauta::Deliberacao,
    ) {
        $this->tenant = $assembleia->getTenant();
        $this->titulo = self::tituloValido($titulo);
        $this->opcoes = new ArrayCollection();
        $assembleia->registrarPauta($this);
    }

    /** Título e descrição só mudam com a assembleia em rascunho. */
    public function editar(string $titulo, ?string $descricao, ?TipoDaPauta $tipo = null): void
    {
        $this->assembleia->exigirPautasAlteraveis();
        $this->titulo = self::tituloValido($titulo);
        $this->descricao = $descricao;
        $this->tipo = $tipo ?? $this->tipo;
    }

    /** Posição da pauta na assembleia (só em rascunho): quem move ou duplica renumera a lista inteira de 1 em diante. */
    public function reposicionar(int $ordem): void
    {
        $this->assembleia->exigirPautasAlteraveis();
        $this->ordem = $ordem;
    }

    /**
     * Define as regras da pauta (só em rascunho): critério, base, dígitos dos números (1 a 5), vagas (1 a 9) e quórum
     * de 0 a 100% na 1ª e, opcional, na 2ª convocação (nulo: repete o da 1ª).
     */
    public function configurar(
        RegraDeDecisao $criterio,
        BaseDaDecisao $base,
        int $digitos,
        int $vagas,
        int $quorumPrimeira,
        ?int $quorumSegunda,
    ): void {
        $this->assembleia->exigirPautasAlteraveis();
        self::exigirEntre($digitos, 1, self::DIGITOS_MAXIMO, 'Os dígitos do número vão de 1 a ' . self::DIGITOS_MAXIMO . '.');
        self::exigirEntre($vagas, 1, self::VAGAS_MAXIMO, 'As vagas vão de 1 a ' . self::VAGAS_MAXIMO . '.');
        self::exigirEntre($quorumPrimeira, 0, 100, 'O quórum vai de 0 a 100%.');
        if (null !== $quorumSegunda) {
            self::exigirEntre($quorumSegunda, 0, 100, 'O quórum vai de 0 a 100%.');
        }
        $this->criterio = $criterio;
        $this->base = $base;
        $this->digitos = $digitos;
        $this->vagas = $vagas;
        $this->quorumPrimeira = self::percentual($quorumPrimeira);
        $this->quorumSegunda = null === $quorumSegunda ? null : self::percentual($quorumSegunda);
    }

    /**
     * Define a programação, os grupos aptos, a ordem das candidaturas e o sigilo (só em rascunho; depois de publicar
     * ficam fixos). Horário: os dois ou nenhum (nenhum = conduzida pela mesa), encerramento depois da abertura e no
     * futuro. Grupos: até 50, sem repetir (maiúsculas e minúsculas contam igual); vazio = todos.
     *
     * @param list<string> $grupos
     */
    public function definirParticipacao(
        ?\DateTimeImmutable $abreEm,
        ?\DateTimeImmutable $encerraEm,
        array $grupos,
        OrdemDasCandidaturas $ordem,
        SigiloDoVoto $sigilo,
        ?\DateTimeImmutable $agora = null,
    ): void {
        $this->assembleia->exigirPautasAlteraveis();
        if ((null === $abreEm) !== (null === $encerraEm)) {
            throw new OperacaoInvalidaNaAssembleiaException('Informe a abertura e o encerramento, ou deixe os dois vazios.');
        }
        if (null !== $abreEm && null !== $encerraEm) {
            if ($encerraEm <= $abreEm) {
                throw new OperacaoInvalidaNaAssembleiaException('Confira a abertura e o encerramento: o encerramento vem depois.');
            }
            $mudou = $abreEm != $this->abreEm || $encerraEm != $this->encerraEm;
            if ($mudou && $encerraEm <= ($agora ?? new \DateTimeImmutable())) {
                throw new OperacaoInvalidaNaAssembleiaException('O encerramento precisa ser depois de agora.');
            }
        }
        $this->abreEm = $abreEm;
        $this->encerraEm = $encerraEm;
        $this->grupos = self::gruposValidos($grupos);
        $this->ordemDasCandidaturas = $ordem;
        $this->sigilo = $sigilo;
    }

    /** Programada para abrir e encerrar sozinha no horário. */
    public function programada(): bool
    {
        return null !== $this->abreEm && null !== $this->encerraEm;
    }

    /**
     * A programação abre a pauta no horário: publicada, aguardando, não retirada, não arquivada e dentro da janela
     * (abertura chegou e o encerramento não). Convocação 1. Quem abriu fica como "Programado".
     */
    public function abrirPorProgramacao(\DateTimeImmutable $agora): void
    {
        if (!$this->programada() || null === $this->abreEm || null === $this->encerraEm) {
            throw new OperacaoInvalidaNaAssembleiaException('Esta pauta não tem horário programado.');
        }
        if ($agora < $this->abreEm || $agora >= $this->encerraEm) {
            throw new OperacaoInvalidaNaAssembleiaException('Fora do horário programado desta pauta.');
        }
        $this->abrir(self::ABERTA_POR_PROGRAMACAO, 1, $this->encerraEm, $agora);
    }

    /** A programação deve abrir esta pauta agora (as mesmas condições de {@see abrirPorProgramacao()}, sem lançar). */
    public function deveAbrirPorProgramacaoEm(\DateTimeImmutable $agora): bool
    {
        return $this->programada()
            && null !== $this->abreEm && null !== $this->encerraEm
            && EstadoDaAssembleia::Publicada === $this->assembleia->getEstado()
            && !$this->assembleia->arquivada()
            && !$this->retirada()
            && EstadoDaPauta::Aguardando === $this->estado
            && $agora >= $this->abreEm
            && $agora < $this->encerraEm;
    }

    /**
     * A mesa abre a pauta: assembleia publicada e pauta aguardando. Convocação 1 ou 2 (o quórum é o da pauta para ela); prazo
     * opcional, sempre no futuro.
     */
    public function abrir(string $nome, int $convocacao, ?\DateTimeImmutable $prazoAte, ?\DateTimeImmutable $agora = null): void
    {
        $this->assembleia->exigirHistoricoPresente();
        $agora ??= new \DateTimeImmutable();
        if (EstadoDaAssembleia::Publicada !== $this->assembleia->getEstado()) {
            throw new OperacaoInvalidaNaAssembleiaException('Publique a assembleia antes de abrir a votação.');
        }
        $this->assembleia->exigirNaoArquivada('Votação arquivada: desarquive antes de abrir.');
        if ($this->retirada()) {
            throw new OperacaoInvalidaNaAssembleiaException('Pauta retirada: não pode mais ser aberta.');
        }
        $this->exigirEstado(EstadoDaPauta::Aguardando, 'Esta pauta já foi aberta.');
        $this->exigirPrazoNoFuturo($prazoAte, $agora);
        $this->assembleia->travarLista($agora);
        $this->quorumExigido = $this->quorumDaConvocacao($convocacao);
        $this->convocacao = $convocacao;
        $this->estado = EstadoDaPauta::Aberta;
        $this->abertaEm = $agora;
        $this->abertaPorNome = $nome;
        $this->prazoAte = $prazoAte;
    }

    /** Define ("Definir prazo") ou retira ("Sem prazo", null) o prazo da pauta aberta. */
    public function definirPrazo(?\DateTimeImmutable $prazoAte, ?\DateTimeImmutable $agora = null): void
    {
        $this->assembleia->exigirHistoricoPresente();
        $this->exigirEstado(EstadoDaPauta::Aberta, 'Só a pauta aberta tem prazo.');
        if ($this->suspensa()) {
            throw new OperacaoInvalidaNaAssembleiaException('Retome a votação antes de mudar o prazo.');
        }
        $this->exigirPrazoNoFuturo($prazoAte, $agora ?? new \DateTimeImmutable());
        $this->prazoAte = $prazoAte;
    }

    /**
     * A mesa encerra a pauta aberta. Motivo vazio vira "Determinação da mesa". Se o prazo já tinha vencido, vale o
     * encerramento pelo prazo (hora do prazo e motivo do prazo): nenhum voto foi aceito depois dele.
     */
    public function encerrar(string $nome, string $motivo, ?\DateTimeImmutable $agora = null): void
    {
        $agora ??= new \DateTimeImmutable();
        $this->exigirEstado(EstadoDaPauta::Aberta, 'Só a pauta aberta pode ser encerrada.');
        if ($this->encerrarSePrazoVenceu($agora)) {
            return;
        }
        $motivo = trim($motivo);
        $this->fechar($agora, $nome, '' === $motivo ? self::MOTIVO_DA_MESA : $motivo);
    }

    /**
     * Encerra a pauta aberta cujo prazo venceu, com a hora do prazo e o motivo "Prazo definido pela mesa". Devolve
     * true se encerrou agora; false se não estava aberta ou o prazo não venceu. Quem lê a pauta (painel, cédula) chama
     * antes de mostrar.
     */
    public function encerrarSePrazoVenceu(\DateTimeImmutable $agora): bool
    {
        if (!$this->prazoVencidoEm($agora)) {
            return false;
        }
        \assert(null !== $this->prazoAte);
        $this->fechar($this->prazoAte, null, self::ABERTA_POR_PROGRAMACAO === $this->abertaPorNome ? self::MOTIVO_PROGRAMADO : self::MOTIVO_DO_PRAZO);

        return true;
    }

    /** Aberta, não suspensa e (sem prazo ou antes do prazo). */
    public function aceitaVotoEm(\DateTimeImmutable $agora): bool
    {
        return EstadoDaPauta::Aberta === $this->estado
            && !$this->suspensa()
            && (null === $this->prazoAte || $agora < $this->prazoAte);
    }

    /**
     * Aberta, com prazo, e o prazo já passou (o instante do prazo conta como vencido). Suspensa não vence: o prazo
     * fica congelado até a retomada.
     */
    public function prazoVencidoEm(\DateTimeImmutable $agora): bool
    {
        return EstadoDaPauta::Aberta === $this->estado
            && !$this->suspensa()
            && null !== $this->prazoAte
            && $agora >= $this->prazoAte;
    }

    /**
     * A mesa suspende a pauta aberta: ela para de aceitar voto e o prazo congela até a retomada. Os votos já dados
     * ficam intactos. Motivo com 5 ou mais caracteres.
     */
    public function suspender(string $motivo, string $por, ?\DateTimeImmutable $agora = null): void
    {
        $this->assembleia->exigirHistoricoPresente();
        $agora ??= new \DateTimeImmutable();
        if (EstadoDaPauta::Aberta !== $this->estado || $this->prazoVencidoEm($agora)) {
            throw new OperacaoInvalidaNaAssembleiaException('Só votação aberta pode ser suspensa.');
        }
        if ($this->suspensa()) {
            throw new OperacaoInvalidaNaAssembleiaException('A votação já está suspensa.');
        }
        $motivo = self::motivoValido($motivo, 'Informe o motivo da suspensão.');
        $this->suspensaEm = $agora;
        $this->suspensaMotivo = $motivo;
        $this->suspensaPorNome = mb_substr($por, 0, 180);
    }

    /**
     * Volta a aceitar voto. O prazo anda o tempo que a pauta ficou suspensa (quem retomou fica na trilha de
     * auditoria, pelo usuário logado).
     */
    public function retomar(string $por, ?\DateTimeImmutable $agora = null): void
    {
        $agora ??= new \DateTimeImmutable();
        if (!$this->suspensa()) {
            throw new OperacaoInvalidaNaAssembleiaException('A votação não está suspensa.');
        }
        \assert(null !== $this->suspensaEm);
        if (null !== $this->prazoAte && $agora > $this->suspensaEm) {
            // Soma por segundos (timestamp), não por DateInterval: atravessar horário de verão não muda o tempo parado.
            $this->prazoAte = $this->prazoAte->modify(sprintf('+%d seconds', $agora->getTimestamp() - $this->suspensaEm->getTimestamp()));
        }
        $this->limparSuspensao();
    }

    /**
     * Cancelamento, sem volta: a pauta aberta é encerrada com o motivo "Votação cancelada: ..." e as cédulas ficam
     * lacradas, sem apuração. Pauta já encerrada já está apurada e não se cancela. Antes de abrir, cancelar equivale
     * a retirar de pauta.
     */
    public function cancelar(string $motivo, string $por, ?\DateTimeImmutable $agora = null): void
    {
        $this->assembleia->exigirHistoricoPresente();
        $agora ??= new \DateTimeImmutable();
        if ($this->cancelada()) {
            throw new OperacaoInvalidaNaAssembleiaException('Votação já cancelada.');
        }
        $motivo = self::motivoValido($motivo, 'Informe o motivo do cancelamento.');
        if (EstadoDaAssembleia::Publicada !== $this->assembleia->getEstado()) {
            throw new OperacaoInvalidaNaAssembleiaException('Rascunho não se cancela: pode ser excluído.');
        }
        $this->encerrarSePrazoVenceu($agora);
        if (EstadoDaPauta::Aguardando === $this->estado) {
            $this->retirarDePauta('Cancelada antes da abertura: ' . $motivo, $por, $agora);

            return;
        }
        if (EstadoDaPauta::Encerrada === $this->estado) {
            throw new OperacaoInvalidaNaAssembleiaException('Votação já apurada não pode ser cancelada: arquive se quiser tirá-la das listas.');
        }
        $this->fechar($agora, $por, 'Votação cancelada: ' . $motivo);
        $this->canceladaEm = $agora;
        $this->canceladaMotivo = $motivo;
        $this->canceladaPorNome = mb_substr($por, 0, 180);
    }

    /**
     * Tira da ordem do dia a pauta de assembleia publicada que ainda não foi aberta: some da cédula, não abre e não
     * recebe voto. Configuração e lista de aptos ficam guardadas.
     */
    public function retirarDePauta(string $motivo, string $por, ?\DateTimeImmutable $agora = null): void
    {
        $this->assembleia->exigirHistoricoPresente();
        if (EstadoDaAssembleia::Publicada !== $this->assembleia->getEstado()) {
            throw new OperacaoInvalidaNaAssembleiaException('Rascunho não se retira de pauta: a pauta pode ser removida.');
        }
        if ($this->retirada()) {
            throw new OperacaoInvalidaNaAssembleiaException('Pauta já retirada.');
        }
        if (EstadoDaPauta::Aguardando !== $this->estado) {
            throw new OperacaoInvalidaNaAssembleiaException(
                EstadoDaPauta::Aberta === $this->estado ? 'A votação já está aberta: suspenda ou cancele.' : 'Só pauta publicada e ainda não aberta pode ser retirada.',
            );
        }
        $this->assembleia->exigirNaoArquivada('Votação arquivada: desarquive antes de retirar a pauta.');
        $motivo = self::motivoValido($motivo, 'Informe o motivo da retirada.');
        $this->retiradaEm = $agora ?? new \DateTimeImmutable();
        $this->retiradaMotivo = $motivo;
        $this->retiradaPorNome = mb_substr($por, 0, 180);
    }

    /** Desfaz a retirada de pauta: a pauta volta a aguardando a abertura (a assembleia não pode estar arquivada). */
    public function devolverAPauta(string $por): void
    {
        $this->assembleia->exigirHistoricoPresente();
        if (!$this->retirada()) {
            throw new OperacaoInvalidaNaAssembleiaException('A pauta não está retirada.');
        }
        $this->assembleia->exigirNaoArquivada('Votação arquivada: desarquive antes de devolver a pauta.');
        $this->retiradaEm = null;
        $this->retiradaMotivo = null;
        $this->retiradaPorNome = null;
    }

    /** Aberta e suspensa pela mesa. */
    public function suspensa(): bool
    {
        return EstadoDaPauta::Aberta === $this->estado && null !== $this->suspensaEm;
    }

    /** Cancelada pela comissão (encerrada, com as cédulas lacradas). */
    public function cancelada(): bool
    {
        return null !== $this->canceladaEm;
    }

    /** Retirada da ordem do dia (nunca foi aberta). */
    public function retirada(): bool
    {
        return null !== $this->retiradaEm;
    }

    public function getSuspensaEm(): ?\DateTimeImmutable
    {
        return $this->suspensa() ? $this->suspensaEm : null;
    }

    public function getSuspensaMotivo(): ?string
    {
        return $this->suspensa() ? $this->suspensaMotivo : null;
    }

    public function getSuspensaPorNome(): ?string
    {
        return $this->suspensa() ? $this->suspensaPorNome : null;
    }

    public function getCanceladaEm(): ?\DateTimeImmutable
    {
        return $this->canceladaEm;
    }

    public function getCanceladaMotivo(): ?string
    {
        return $this->canceladaMotivo;
    }

    public function getCanceladaPorNome(): ?string
    {
        return $this->canceladaPorNome;
    }

    public function getRetiradaEm(): ?\DateTimeImmutable
    {
        return $this->retiradaEm;
    }

    public function getRetiradaMotivo(): ?string
    {
        return $this->retiradaMotivo;
    }

    public function getRetiradaPorNome(): ?string
    {
        return $this->retiradaPorNome;
    }

    /** @internal Chamado só pelo construtor da OpcaoDaPauta, para a coleção em memória acompanhar o banco. */
    public function registrarOpcao(OpcaoDaPauta $opcao): void
    {
        if (!$this->opcoes->contains($opcao)) {
            $this->opcoes->add($opcao);
        }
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

    public function getOrdem(): int
    {
        return $this->ordem;
    }

    public function getTitulo(): string
    {
        return $this->titulo;
    }

    public function getDescricao(): ?string
    {
        return $this->descricao;
    }

    public function getTipo(): TipoDaPauta
    {
        return $this->tipo;
    }

    /** Verifica as candidaturas próprias antes da pauta eleitoral ser publicada. */
    public function exigirCandidaturasParaPublicacao(): void
    {
        $opcoes = $this->getOpcoesDeVoto();
        if (\count($opcoes) < 2) {
            throw new OperacaoInvalidaNaAssembleiaException(sprintf('Inclua ao menos duas candidaturas em %s.', $this->titulo));
        }
        foreach ($opcoes as $opcao) {
            if (\in_array(mb_strtolower(trim($opcao->getRotulo())), ['sim', 'não', 'nao'], true)) {
                throw new OperacaoInvalidaNaAssembleiaException(sprintf('Substitua Sim e Não pelos nomes dos candidatos em %s.', $this->titulo));
            }
        }
    }

    public function getEstado(): EstadoDaPauta
    {
        return $this->estado;
    }

    public function getConvocacao(): ?int
    {
        return $this->convocacao;
    }

    public function getCriterio(): RegraDeDecisao
    {
        return $this->criterio;
    }

    public function getBase(): BaseDaDecisao
    {
        return $this->base;
    }

    /** Quantos dígitos tem o número de cada opção (1 a 5). */
    public function getDigitos(): int
    {
        return $this->digitos;
    }

    /** Quantos nomes a pauta elege (1 a 9); com mais de um, o eleitor escolhe até esse tanto. */
    public function getVagas(): int
    {
        return $this->vagas;
    }

    public function getQuorumPrimeira(): string
    {
        return $this->quorumPrimeira;
    }

    /** Nulo quando a 2ª convocação repete o quórum da 1ª. */
    public function getQuorumSegunda(): ?string
    {
        return $this->quorumSegunda;
    }

    /** Percentual do peso apto com duas casas ("50.00", "0.00"); null enquanto aguardando. */
    public function getQuorumExigido(): ?string
    {
        return $this->quorumExigido;
    }

    public function getAbertaEm(): ?\DateTimeImmutable
    {
        return $this->abertaEm;
    }

    public function getAbertaPorNome(): ?string
    {
        return $this->abertaPorNome;
    }

    public function getPrazoAte(): ?\DateTimeImmutable
    {
        return $this->prazoAte;
    }

    public function getEncerradaEm(): ?\DateTimeImmutable
    {
        return $this->encerradaEm;
    }

    /** Null quando a pauta foi encerrada pelo prazo. */
    public function getEncerradaPorNome(): ?string
    {
        return $this->encerradaPorNome;
    }

    public function getMotivoEncerramento(): ?string
    {
        return $this->motivoEncerramento;
    }

    public function getAbreEm(): ?\DateTimeImmutable
    {
        return $this->abreEm;
    }

    public function getEncerraEm(): ?\DateTimeImmutable
    {
        return $this->encerraEm;
    }

    /** @return list<string> os grupos aptos como foram digitados; vazio = todos */
    public function getGrupos(): array
    {
        return $this->grupos;
    }

    /** A unidade do bloco pode votar nesta pauta (sem grupos, todas podem; a comparação ignora caixa e espaços das pontas). */
    public function aceitaBloco(string $bloco): bool
    {
        if ([] === $this->grupos) {
            return true;
        }
        $bloco = mb_strtolower(trim($bloco, self::ESPACOS));
        foreach ($this->grupos as $grupo) {
            if (mb_strtolower($grupo) === $bloco) {
                return true;
            }
        }

        return false;
    }

    /**
     * A unidade faz parte desta pauta: é de um bloco apto ({@see aceitaBloco()}) e já estava na lista quando a pauta
     * encerrou. É a regra que todo leitor usa; a mesma conta em SQL está em
     * {@see \App\Voto\Repository\UnidadeDaAssembleiaRepository::totaisAptos()}.
     */
    public function aceitaUnidade(UnidadeDaAssembleia $unidade): bool
    {
        return $this->jaEstavaNaLista($unidade) && $this->aceitaBloco($unidade->getBloco());
    }

    /** A unidade já estava na lista quando a pauta encerrou (sem olhar o bloco); na pauta não encerrada, sempre. */
    public function jaEstavaNaLista(UnidadeDaAssembleia $unidade): bool
    {
        return null === $this->versaoDaLista || $unidade->getVersaoDaLista() <= $this->versaoDaLista;
    }

    public function getVersaoDaLista(): ?int
    {
        return $this->versaoDaLista;
    }

    /** @internal Chamado só por {@see Assembleia::registrarInclusao()}. A pauta encerrada fica com a versão da 1ª inclusão depois dela. */
    public function fixarVersaoDaLista(int $versao): void
    {
        if (EstadoDaPauta::Encerrada === $this->estado) {
            $this->versaoDaLista ??= $versao;
        }
    }

    public function getOrdemDasCandidaturas(): OrdemDasCandidaturas
    {
        return $this->ordemDasCandidaturas;
    }

    public function getSigilo(): SigiloDoVoto
    {
        return $this->sigilo;
    }

    /** Voto aberto: a pauta guarda o registro nominal (e só ela). */
    public function votoAberto(): bool
    {
        return $this->sigilo->aberto();
    }

    /** @return Collection<int, OpcaoDaPauta> as opções de voto pelo número e, por último, a abstenção */
    public function getOpcoes(): Collection
    {
        return $this->opcoes;
    }

    /** @return list<OpcaoDaPauta> só as opções de voto (sem a abstenção), pelo número */
    public function getOpcoesDeVoto(): array
    {
        $opcoes = array_values($this->opcoes->filter(static fn (OpcaoDaPauta $o): bool => !$o->isAbstencao())->toArray());
        // Recém-criadas ainda não passaram pelo OrderBy do banco: ordena aqui também.
        usort($opcoes, static fn (OpcaoDaPauta $a, OpcaoDaPauta $b): int => $a->getNumero() <=> $b->getNumero());

        return $opcoes;
    }

    public function getNulosUnidades(): int
    {
        return $this->nulosUnidades;
    }

    public function getNulosPeso(): string
    {
        return $this->nulosPeso;
    }

    public function getAbstencao(): ?OpcaoDaPauta
    {
        foreach ($this->opcoes as $opcao) {
            if ($opcao->isAbstencao()) {
                return $opcao;
            }
        }

        return null;
    }

    /**
     * Volta a pauta de uma simulação ao estado de antes de abrir (reiniciar). Configuração, opções e programação ficam;
     * abertura, prazo, encerramento, suspensão, cancelamento, retirada e os nulos saem. Os contadores das opções e da
     * pauta são zerados por SQL no UseCase; aqui só o espelho em memória dos nulos.
     */
    public function reiniciar(): void
    {
        $this->assembleia->exigirSimulacao('Só votação de simulação pode ser reiniciada.');
        $this->estado = EstadoDaPauta::Aguardando;
        $this->convocacao = null;
        $this->quorumExigido = null;
        $this->abertaEm = null;
        $this->abertaPorNome = null;
        $this->prazoAte = null;
        $this->encerradaEm = null;
        $this->encerradaPorNome = null;
        $this->motivoEncerramento = null;
        $this->limparSuspensao();
        $this->canceladaEm = null;
        $this->canceladaMotivo = null;
        $this->canceladaPorNome = null;
        $this->retiradaEm = null;
        $this->retiradaMotivo = null;
        $this->retiradaPorNome = null;
        $this->versaoDaLista = null;
        $this->nulosUnidades = 0;
        $this->nulosPeso = '0.000000';
    }

    private function fechar(\DateTimeImmutable $quando, ?string $nome, string $motivo): void
    {
        $this->limparSuspensao();
        $this->estado = EstadoDaPauta::Encerrada;
        $this->encerradaEm = $quando;
        $this->encerradaPorNome = $nome;
        $this->motivoEncerramento = mb_substr($motivo, 0, 200);
    }

    private function limparSuspensao(): void
    {
        $this->suspensaEm = null;
        $this->suspensaMotivo = null;
        $this->suspensaPorNome = null;
    }

    /**
     * @param list<string> $grupos
     *
     * @return list<string>
     */
    private static function gruposValidos(array $grupos): array
    {
        $vistos = [];
        foreach ($grupos as $grupo) {
            $grupo = mb_substr(trim($grupo, self::ESPACOS), 0, 40);
            if ('' !== $grupo) {
                $vistos[mb_strtolower($grupo)] ??= $grupo;
            }
        }
        if (\count($vistos) > self::GRUPOS_MAXIMO) {
            throw new OperacaoInvalidaNaAssembleiaException('Informe no máximo ' . self::GRUPOS_MAXIMO . ' grupos.');
        }

        return array_values($vistos);
    }

    private static function motivoValido(string $motivo, string $mensagem): string
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < self::MOTIVO_MINIMO) {
            throw new OperacaoInvalidaNaAssembleiaException($mensagem);
        }

        return mb_substr($motivo, 0, 200);
    }

    private function exigirEstado(EstadoDaPauta $esperado, string $mensagem): void
    {
        if ($esperado !== $this->estado) {
            throw new OperacaoInvalidaNaAssembleiaException($mensagem);
        }
    }

    private function exigirPrazoNoFuturo(?\DateTimeImmutable $prazoAte, \DateTimeImmutable $agora): void
    {
        if (null !== $prazoAte && $prazoAte <= $agora) {
            throw new OperacaoInvalidaNaAssembleiaException('O prazo precisa ser depois de agora.');
        }
    }

    private function quorumDaConvocacao(int $convocacao): string
    {
        return match ($convocacao) {
            1 => $this->quorumPrimeira,
            2 => $this->quorumSegunda ?? $this->quorumPrimeira,
            default => throw new OperacaoInvalidaNaAssembleiaException('Escolha a 1ª ou a 2ª convocação.'),
        };
    }

    private static function exigirEntre(int $valor, int $minimo, int $maximo, string $mensagem): void
    {
        if ($valor < $minimo || $valor > $maximo) {
            throw new OperacaoInvalidaNaAssembleiaException($mensagem);
        }
    }

    private static function percentual(int $valor): string
    {
        return sprintf('%d.00', $valor);
    }

    private static function tituloValido(string $titulo): string
    {
        $titulo = trim($titulo);
        if ('' === $titulo) {
            throw new OperacaoInvalidaNaAssembleiaException('Informe o título da pauta.');
        }

        return mb_substr($titulo, 0, 200);
    }
}
