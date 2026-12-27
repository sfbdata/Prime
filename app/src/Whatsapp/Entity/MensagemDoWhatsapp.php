<?php

declare(strict_types=1);

namespace App\Whatsapp\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Contract\TenantAware;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Uma mensagem da conversa: recebida do cliente, enviada pelo escritório ou nota interna (que nunca sai do BlueJus).
 * `wamid` é o id da Meta, único quando existe: é por ele que o carimbo de entregue ou lida acha a mensagem.
 *
 * Não é `Auditavel` de propósito: o `audit_log` sobrevive à purga do escritório e copiaria o texto. Apagar a mensagem
 * limpa o texto aqui e deixa só o registro na trilha do WhatsApp.
 */
#[ORM\Entity(repositoryClass: MensagemDoWhatsappRepository::class)]
#[ORM\Table(name: 'whatsapp_mensagem')]
#[ORM\UniqueConstraint(name: 'uniq_whatsapp_mensagem_wamid', columns: ['wamid'])]
#[ORM\Index(name: 'idx_whatsapp_mensagem_conversa_momento', columns: ['conversa_id', 'momento'])]
#[ORM\Index(name: 'idx_whatsapp_mensagem_tenant', columns: ['tenant_id'])]
class MensagemDoWhatsapp implements TenantAware
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(name: 'tenant_id', nullable: false)]
    private Tenant $tenant;

    #[ORM\ManyToOne(targetEntity: ConversaDoWhatsapp::class)]
    #[ORM\JoinColumn(name: 'conversa_id', nullable: false, onDelete: 'CASCADE')]
    private ConversaDoWhatsapp $conversa;

    #[ORM\ManyToOne(targetEntity: AtendimentoDoWhatsapp::class)]
    #[ORM\JoinColumn(name: 'atendimento_id', nullable: true, onDelete: 'SET NULL')]
    private ?AtendimentoDoWhatsapp $atendimento;

    #[ORM\Column(length: 8, enumType: DirecaoDaMensagem::class)]
    private DirecaoDaMensagem $direcao;

    #[ORM\Column(length: 12, enumType: TipoDeMensagem::class)]
    private TipoDeMensagem $tipo;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $texto;

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $wamid;

    /** Só nas que o escritório envia; as recebidas e as notas não têm situação. */
    #[ORM\Column(length: 10, nullable: true, enumType: SituacaoDaMensagem::class)]
    private ?SituacaoDaMensagem $situacao = null;

    #[ORM\Column(name: 'erro_codigo', type: 'integer', nullable: true)]
    private ?int $erroCodigo = null;

    #[ORM\Column(name: 'erro_texto', length: 200, nullable: true)]
    private ?string $erroTexto = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'autor_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $autor = null;

    /** A hora da mensagem: a do WhatsApp nas recebidas, a do envio nas nossas. */
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $momento;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'responde_a_id', nullable: true, onDelete: 'SET NULL')]
    private ?self $respondeA = null;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'encaminhada_de_id', nullable: true, onDelete: 'SET NULL')]
    private ?self $encaminhadaDe = null;

    /** @var list<array{nome: string, telefones: list<string>}>|null */
    #[ORM\Column(name: 'contato_compartilhado', type: 'json', nullable: true)]
    private ?array $contatoCompartilhado = null;

    /**
     * O lugar que o cliente mandou (B10), para o cartão com "Abrir no mapa".
     *
     * @var array{latitude: float, longitude: float, nome: ?string, endereco: ?string}|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $localizacao = null;

    /** Na reação, o wamid da mensagem a que ela se refere (B10): a ligação vale mesmo sem a mensagem no BlueJus. */
    #[ORM\Column(name: 'reage_a_wamid', length: 128, nullable: true)]
    private ?string $reageAWamid = null;

    #[ORM\Column(type: 'boolean')]
    private bool $importante = false;

    /** "Destacar em amarelo" (F69): o balão fica marcado para a equipe toda (PR 2.4a, migration M8). */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $destacada = false;

    #[ORM\Column(name: 'de_seguranca', type: 'boolean')]
    private bool $deSeguranca = false;

    #[ORM\Column(name: 'apagada_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $apagadaEm = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'apagada_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $apagadaPor = null;

    #[ORM\Column(name: 'criada_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $criadaEm;

    /** O modelo aprovado que a mensagem usou (fora da janela, só modelo: §9 O2). O texto guardado é o já preenchido. */
    #[ORM\ManyToOne(targetEntity: ModeloDoWhatsapp::class)]
    #[ORM\JoinColumn(name: 'modelo_id', nullable: true, onDelete: 'SET NULL')]
    private ?ModeloDoWhatsapp $modelo = null;

    private function __construct(
        ConversaDoWhatsapp $conversa,
        ?AtendimentoDoWhatsapp $atendimento,
        DirecaoDaMensagem $direcao,
        TipoDeMensagem $tipo,
        ?string $texto,
        ?string $wamid,
        \DateTimeImmutable $momento,
        \DateTimeImmutable $criadaEm,
    ) {
        $tenant = $conversa->getTenant();
        \assert($tenant instanceof Tenant);
        if (null !== $atendimento && $atendimento->getConversa() !== $conversa) {
            throw new \InvalidArgumentException('O atendimento é de outra conversa.');
        }
        $this->tenant = $tenant;
        $this->conversa = $conversa;
        $this->atendimento = $atendimento;
        $this->direcao = $direcao;
        $this->tipo = $tipo;
        $this->texto = $texto;
        $this->wamid = $wamid;
        $this->momento = $momento;
        $this->criadaEm = $criadaEm;
    }

    /**
     * Uma mensagem que o cliente mandou, como veio da Meta.
     *
     * @param list<array{nome: string, telefones: list<string>}>|null                      $contatoCompartilhado
     * @param array{latitude: float, longitude: float, nome: ?string, endereco: ?string}|null $localizacao
     */
    public static function recebida(
        ConversaDoWhatsapp $conversa,
        ?AtendimentoDoWhatsapp $atendimento,
        string $wamid,
        TipoDeMensagem $tipo,
        ?string $texto,
        \DateTimeImmutable $momento,
        \DateTimeImmutable $agora,
        ?self $respondeA = null,
        ?array $contatoCompartilhado = null,
        ?array $localizacao = null,
        ?string $reageAWamid = null,
    ): self {
        $mensagem = new self($conversa, $atendimento, DirecaoDaMensagem::Entrada, $tipo, $texto, $wamid, $momento, $agora);
        $mensagem->respondeA = $respondeA;
        $mensagem->contatoCompartilhado = $contatoCompartilhado;
        $mensagem->localizacao = $localizacao;
        $mensagem->reageAWamid = $reageAWamid;

        return $mensagem;
    }

    /** O maior texto que a Cloud API aceita numa mensagem de texto. */
    public const MAX_TEXTO = 4096;

    /**
     * Uma resposta do escritório, digitada na central: nasce `pendente`, sem wamid, e vai para a fila de envio. O wamid
     * e o carimbo `enviada` chegam quando a Meta aceita ({@see confirmarEnvio()}).
     */
    public static function enviada(
        ConversaDoWhatsapp $conversa,
        ?AtendimentoDoWhatsapp $atendimento,
        string $texto,
        User $autor,
        \DateTimeImmutable $agora,
        ?self $respondeA = null,
    ): self {
        $mensagem = new self($conversa, $atendimento, DirecaoDaMensagem::Saida, TipoDeMensagem::Texto, self::textoValido($texto), null, $agora, $agora);
        $mensagem->situacao = SituacaoDaMensagem::Pendente;
        $mensagem->autor = $autor;
        $mensagem->respondeA = $respondeA;

        return $mensagem;
    }

    /** A maior legenda que a Cloud API aceita num documento ou numa imagem. */
    public const MAX_LEGENDA = 1024;

    /**
     * Um arquivo que o escritório envia (F90, F92): documento ou imagem, com legenda opcional. Nasce `pendente`; o
     * arquivo vai no anexo e a fila sobe para a Meta antes de enviar.
     */
    public static function comArquivo(
        ConversaDoWhatsapp $conversa,
        ?AtendimentoDoWhatsapp $atendimento,
        TipoDeMensagem $tipo,
        ?string $legenda,
        User $autor,
        \DateTimeImmutable $agora,
        ?self $encaminhadaDe = null,
    ): self {
        if (!$tipo->enviavelComArquivo()) {
            throw new \InvalidArgumentException('Este tipo de arquivo não pode ser enviado.');
        }
        $legenda = null === $legenda || !$tipo->aceitaLegenda() ? null : trim($legenda);
        if (null !== $legenda && mb_strlen($legenda) > self::MAX_LEGENDA) {
            throw new \InvalidArgumentException('A legenda passa de 1024 caracteres.');
        }
        $mensagem = new self($conversa, $atendimento, DirecaoDaMensagem::Saida, $tipo, '' === $legenda ? null : $legenda, null, $agora, $agora);
        $mensagem->situacao = SituacaoDaMensagem::Pendente;
        $mensagem->autor = $autor;
        $mensagem->encaminhadaDe = $encaminhadaDe;

        return $mensagem;
    }

    /**
     * Mensagem automática (boas-vindas ou aviso de ausência, C10 e C11): sai como texto do escritório, sem autor, e
     * segue para a Meta pela mesma fila das respostas.
     */
    public static function automatica(ConversaDoWhatsapp $conversa, ?AtendimentoDoWhatsapp $atendimento, string $texto, \DateTimeImmutable $agora): self
    {
        $mensagem = new self($conversa, $atendimento, DirecaoDaMensagem::Saida, TipoDeMensagem::Texto, self::textoValido($texto), null, $agora, $agora);
        $mensagem->situacao = SituacaoDaMensagem::Pendente;

        return $mensagem;
    }

    /**
     * Um cartão de contato que o escritório envia (F91) ou encaminha: nome e telefones, sem texto.
     *
     * @param list<array{nome: string, telefones: list<string>}> $cartoes
     */
    public static function contatoEnviado(
        ConversaDoWhatsapp $conversa,
        ?AtendimentoDoWhatsapp $atendimento,
        array $cartoes,
        User $autor,
        \DateTimeImmutable $agora,
        ?self $encaminhadaDe = null,
    ): self {
        if ([] === $cartoes) {
            throw new \InvalidArgumentException('Escolha um contato com telefone.');
        }
        foreach ($cartoes as $cartao) {
            if ('' === trim($cartao['nome']) || [] === $cartao['telefones']) {
                throw new \InvalidArgumentException('Escolha um contato com telefone.');
            }
        }
        $mensagem = new self($conversa, $atendimento, DirecaoDaMensagem::Saida, TipoDeMensagem::Contato, null, null, $agora, $agora);
        $mensagem->situacao = SituacaoDaMensagem::Pendente;
        $mensagem->autor = $autor;
        $mensagem->contatoCompartilhado = $cartoes;
        $mensagem->encaminhadaDe = $encaminhadaDe;

        return $mensagem;
    }

    /** Um texto encaminhado de outra conversa (F93): vai como "Encaminhado: {texto}", como mensagem de quem encaminhou. */
    public static function textoEncaminhado(
        ConversaDoWhatsapp $conversa,
        ?AtendimentoDoWhatsapp $atendimento,
        self $original,
        User $autor,
        \DateTimeImmutable $agora,
    ): self {
        $texto = mb_substr(self::PREFIXO_DO_ENCAMINHADO . (string) $original->getTexto(), 0, self::MAX_TEXTO);
        $mensagem = self::enviada($conversa, $atendimento, $texto, $autor, $agora);
        $mensagem->encaminhadaDe = $original;

        return $mensagem;
    }

    /** O começo do texto encaminhado, como no desenho (`enc`). */
    public const PREFIXO_DO_ENCAMINHADO = 'Encaminhado: ';

    /** Estrela "importante" (F67, F69): vale para a equipe. Mensagem apagada não muda. */
    public function marcarImportante(bool $importante): void
    {
        if (null === $this->apagadaEm) {
            $this->importante = $importante;
        }
    }

    /** "Destacar em amarelo" (F69): vale para a equipe toda. Mensagem apagada não muda. */
    public function destacar(bool $destacada): void
    {
        if (null === $this->apagadaEm) {
            $this->destacada = $destacada;
        }
    }

    /**
     * "Apagar aqui, para a equipe" (F68, F69; B7: a Meta não apaga no celular do contato) e o apagamento a pedido do
     * contato (B6): o conteúdo some (texto, cartão de contato, lugar), a estrela e o destaque também; fica quem apagou e
     * quando. Devolve falso se já estava apagada.
     */
    public function apagarNoSistema(?User $por, \DateTimeImmutable $em): bool
    {
        if (null !== $this->apagadaEm) {
            return false;
        }
        $this->texto = null;
        $this->contatoCompartilhado = null;
        $this->localizacao = null;
        $this->importante = false;
        $this->destacada = false;
        $this->apagadaEm = $em;
        $this->apagadaPor = $por;

        return true;
    }

    /** Nota interna (F65): só a equipe vê, nunca vai para a Meta e não tem carimbo. */
    public static function nota(
        ConversaDoWhatsapp $conversa,
        ?AtendimentoDoWhatsapp $atendimento,
        string $texto,
        User $autor,
        \DateTimeImmutable $agora,
    ): self {
        $mensagem = new self($conversa, $atendimento, DirecaoDaMensagem::Nota, TipoDeMensagem::Texto, self::textoValido($texto), null, $agora, $agora);
        $mensagem->autor = $autor;

        return $mensagem;
    }

    /** A Meta aceitou o envio: guarda o wamid (uma vez só) e a mensagem pendente vira `enviada`. */
    public function confirmarNaMeta(string $wamid): void
    {
        if (DirecaoDaMensagem::Saida !== $this->direcao || null !== $this->wamid) {
            return;
        }
        $this->wamid = mb_substr($wamid, 0, 128);
        $this->aplicarSituacao(SituacaoDaMensagem::Enviada);
    }

    /**
     * O envio não saiu (recusa da guarda, da Meta, ou a fila desistiu): `falha`, com o código da Meta quando houver e a
     * frase para a tela. Não mexe numa mensagem que a Meta já confirmou.
     */
    public function falharNoEnvio(?int $codigo, string $texto): void
    {
        if (null === $this->wamid) {
            $this->aplicarSituacao(SituacaoDaMensagem::Falha, $codigo, $texto);
        }
    }

    /**
     * O texto que a equipe escreveu, sem espaço nas pontas. Público para o UseCase recusar antes de abrir a transação:
     * a exceção dentro dela fecharia o EntityManager da requisição.
     *
     * @throws \InvalidArgumentException vazio ou com mais de 4096 caracteres
     */
    public static function textoValido(string $texto): string
    {
        $texto = trim($texto);
        if ('' === $texto) {
            throw new \InvalidArgumentException('A mensagem está vazia.');
        }
        if (mb_strlen($texto) > self::MAX_TEXTO) {
            throw new \InvalidArgumentException('A mensagem passa de 4096 caracteres.');
        }

        return $texto;
    }

    /**
     * Um modelo que o escritório manda ao cliente, pendente até a Meta aceitar. `texto` é o corpo já preenchido, para
     * a conversa mostrar o que o cliente recebeu.
     */
    public static function modeloEnviado(
        ConversaDoWhatsapp $conversa,
        ?AtendimentoDoWhatsapp $atendimento,
        ModeloDoWhatsapp $modelo,
        string $texto,
        ?User $autor,
        \DateTimeImmutable $agora,
    ): self {
        if ($modelo->getTenant() !== $conversa->getTenant()) {
            throw new \InvalidArgumentException('O modelo é de outro escritório.');
        }
        $mensagem = new self($conversa, $atendimento, DirecaoDaMensagem::Saida, TipoDeMensagem::Modelo, $texto, null, $agora, $agora);
        $mensagem->modelo = $modelo;
        $mensagem->autor = $autor;
        $mensagem->situacao = SituacaoDaMensagem::Pendente;

        return $mensagem;
    }

    /**
     * Aplica o carimbo que a Meta mandou (enviada, entregue, lida, falha), só para a frente: o carimbo atrasado de
     * "entregue" não desfaz o "lida" que chegou antes. Devolve se mudou alguma coisa.
     */
    public function aplicarSituacao(SituacaoDaMensagem $nova, ?int $erroCodigo = null, ?string $erroTexto = null): bool
    {
        if (DirecaoDaMensagem::Saida !== $this->direcao) {
            return false;
        }
        if (null !== $this->situacao && !$this->situacao->podeIrPara($nova)) {
            return false;
        }
        $this->situacao = $nova;
        if (SituacaoDaMensagem::Falha === $nova) {
            $this->erroCodigo = $erroCodigo;
            $this->erroTexto = null === $erroTexto ? null : mb_substr($erroTexto, 0, 200);
        }

        return true;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function getConversa(): ConversaDoWhatsapp
    {
        return $this->conversa;
    }

    public function getAtendimento(): ?AtendimentoDoWhatsapp
    {
        return $this->atendimento;
    }

    public function getDirecao(): DirecaoDaMensagem
    {
        return $this->direcao;
    }

    public function getTipo(): TipoDeMensagem
    {
        return $this->tipo;
    }

    public function getTexto(): ?string
    {
        return $this->texto;
    }

    public function getWamid(): ?string
    {
        return $this->wamid;
    }

    public function getSituacao(): ?SituacaoDaMensagem
    {
        return $this->situacao;
    }

    public function isDestacada(): bool
    {
        return $this->destacada;
    }

    public function estaApagada(): bool
    {
        return null !== $this->apagadaEm;
    }

    public function getErroCodigo(): ?int
    {
        return $this->erroCodigo;
    }

    public function getErroTexto(): ?string
    {
        return $this->erroTexto;
    }

    public function getAutor(): ?User
    {
        return $this->autor;
    }

    public function getMomento(): \DateTimeImmutable
    {
        return $this->momento;
    }

    public function getRespondeA(): ?self
    {
        return $this->respondeA;
    }

    public function getEncaminhadaDe(): ?self
    {
        return $this->encaminhadaDe;
    }

    /** @return list<array{nome: string, telefones: list<string>}>|null */
    public function getContatoCompartilhado(): ?array
    {
        return $this->contatoCompartilhado;
    }

    /** @return array{latitude: float, longitude: float, nome: ?string, endereco: ?string}|null */
    public function getLocalizacao(): ?array
    {
        return $this->localizacao;
    }

    public function getReageAWamid(): ?string
    {
        return $this->reageAWamid;
    }

    public function isImportante(): bool
    {
        return $this->importante;
    }

    public function isDeSeguranca(): bool
    {
        return $this->deSeguranca;
    }

    /**
     * Mensagem de segurança: a recebida traz um código com cara de código do dia (F64); a enviada é a orientação ou o
     * aviso do modal do código do dia (F120).
     */
    public function marcarDeSeguranca(): void
    {
        $this->deSeguranca = true;
    }

    public function getApagadaEm(): ?\DateTimeImmutable
    {
        return $this->apagadaEm;
    }

    public function getApagadaPor(): ?User
    {
        return $this->apagadaPor;
    }

    public function getModelo(): ?ModeloDoWhatsapp
    {
        return $this->modelo;
    }

    public function getCriadaEm(): \DateTimeImmutable
    {
        return $this->criadaEm;
    }
}
