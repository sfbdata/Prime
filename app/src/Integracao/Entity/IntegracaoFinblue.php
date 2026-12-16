<?php

declare(strict_types=1);

namespace App\Integracao\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Shared\Contract\Auditavel;
use App\Shared\Contract\TenantAware;
use Doctrine\ORM\Mapping as ORM;

/**
 * O vínculo do escritório com o FinBlue (spec configuracoes-m8-secoes-e-finblue §4 e §4.1; decisão do Samuel de
 * 02/12/2026). Uma linha por escritório, criada na primeira vez que o primário gera um código.
 *
 * Código e token nunca ficam em claro: guardamos só o resumo SHA-256 de cada um (`codigoResumo`, `tokenResumo`). O
 * código vale 10 minutos e uma vez só; o token nasce na troca do código e morre quando o vínculo é desfeito ou quando
 * outro código é trocado (o resumo novo substitui o anterior).
 *
 * Auditável: cada mudança de estado vai ao registro de auditoria, e o "Histórico da integração" do modal é lido de lá
 * pelo `ultimoEvento`. Os dois resumos, a validade do código e a última consulta do FinBlue ficam fora da auditoria
 * (AuditLogSubscriber::IGNORED_FIELDS_POR_CLASSE): o resumo de um código curto se adivinha por força bruta, e a
 * consulta, que acontece a cada busca do FinBlue, só faria ruído.
 */
#[ORM\Entity(repositoryClass: IntegracaoFinblueRepository::class)]
#[ORM\Table(name: 'integracao_finblue')]
#[ORM\UniqueConstraint(name: 'uniq_integracao_finblue_tenant', columns: ['tenant_id'])]
#[ORM\UniqueConstraint(name: 'uniq_integracao_finblue_codigo', columns: ['codigo_resumo'])]
#[ORM\UniqueConstraint(name: 'uniq_integracao_finblue_token', columns: ['token_resumo'])]
#[ORM\Index(name: 'idx_integracao_finblue_codigo_gerado_por', columns: ['codigo_gerado_por_id'])]
#[ORM\Index(name: 'idx_integracao_finblue_vinculado_por', columns: ['vinculado_por_id'])]
class IntegracaoFinblue implements Auditavel, TenantAware
{
    public const VALIDADE_DO_CODIGO = '+10 minutes';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: EstadoDaIntegracaoFinblue::class)]
    private EstadoDaIntegracaoFinblue $estado = EstadoDaIntegracaoFinblue::Desligado;

    #[ORM\Column(name: 'codigo_resumo', length: 64, nullable: true)]
    private ?string $codigoResumo = null;

    #[ORM\Column(name: 'codigo_valido_ate', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $codigoValidoAte = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'codigo_gerado_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $codigoGeradoPor = null;

    #[ORM\Column(name: 'token_resumo', length: 64, nullable: true)]
    private ?string $tokenResumo = null;

    #[ORM\Column(name: 'organizacao_id', length: 100, nullable: true)]
    private ?string $organizacaoId = null;

    #[ORM\Column(name: 'organizacao_nome', length: 255, nullable: true)]
    private ?string $organizacaoNome = null;

    #[ORM\Column(name: 'vinculado_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $vinculadoEm = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'vinculado_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $vinculadoPor = null;

    #[ORM\Column(name: 'ultima_consulta_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $ultimaConsultaEm = null;

    #[ORM\Column(name: 'ultima_consulta_pastas', type: 'integer', nullable: true)]
    private ?int $ultimaConsultaPastas = null;

    #[ORM\Column(name: 'envia_contrato', type: 'boolean', options: ['default' => false])]
    private bool $enviaContrato = false;

    #[ORM\Column(name: 'envia_identificacao', type: 'boolean', options: ['default' => false])]
    private bool $enviaIdentificacao = false;

    #[ORM\Column(name: 'modo_dos_documentos', length: 10, enumType: ModoDosDocumentosFinblue::class, options: ['default' => 'referencia'])]
    private ModoDosDocumentosFinblue $modoDosDocumentos = ModoDosDocumentosFinblue::Referencia;

    #[ORM\Column(name: 'ultimo_evento', length: 40, nullable: true, enumType: EventoDaIntegracaoFinblue::class)]
    private ?EventoDaIntegracaoFinblue $ultimoEvento = null;

    #[ORM\Column(name: 'ultimo_evento_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $ultimoEventoEm = null;

    #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
    private \DateTimeImmutable $criadoEm;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(name: 'tenant_id', nullable: false, onDelete: 'CASCADE')]
        private Tenant $tenant,
    ) {
        $this->criadoEm = new \DateTimeImmutable();
    }

    /**
     * Código novo (o anterior, se havia, deixa de valer). Com vínculo em uso, o token continua valendo até o FinBlue
     * trocar este código: aí o token novo substitui o anterior (contrato §4.1, item 1).
     */
    public function gerarCodigo(string $resumo, User $por, \DateTimeImmutable $agora): void
    {
        $this->codigoResumo = $resumo;
        $this->codigoValidoAte = $agora->modify(self::VALIDADE_DO_CODIGO);
        $this->codigoGeradoPor = $por;
        if ($this->tokenResumo === null) {
            $this->estado = EstadoDaIntegracaoFinblue::Aguardando;
        }
        $this->marcar(EventoDaIntegracaoFinblue::CodigoGerado, $agora);
    }

    public function cancelarCodigo(\DateTimeImmutable $agora): void
    {
        if ($this->codigoResumo === null) {
            throw new \DomainException('Não há código de vínculo para cancelar.');
        }
        $this->esquecerCodigo();
        $this->estado = $this->tokenResumo === null ? EstadoDaIntegracaoFinblue::Desligado : EstadoDaIntegracaoFinblue::Vinculado;
        $this->marcar(EventoDaIntegracaoFinblue::CodigoCancelado, $agora);
    }

    /** O FinBlue trocou o código pelo token: só com código que ainda vale. O código morre aqui (uso único). */
    public function vincular(string $tokenResumo, string $organizacaoId, string $organizacaoNome, \DateTimeImmutable $agora): void
    {
        if (!$this->codigoValeEm($agora)) {
            throw new \DomainException('O código de vínculo não vale mais.');
        }
        $this->tokenResumo = $tokenResumo;
        $this->organizacaoId = $organizacaoId;
        $this->organizacaoNome = $organizacaoNome;
        $this->vinculadoEm = $agora;
        $this->vinculadoPor = $this->codigoGeradoPor;
        $this->ultimaConsultaEm = null;
        $this->ultimaConsultaPastas = null;
        // Vínculo novo começa desligado: o código pode ligar outra conta do FinBlue, e contrato ou RG não saem sem nova escolha.
        $this->enviaContrato = false;
        $this->enviaIdentificacao = false;
        $this->modoDosDocumentos = ModoDosDocumentosFinblue::Referencia;
        $this->esquecerCodigo();
        $this->estado = EstadoDaIntegracaoFinblue::Vinculado;
        $this->marcar(EventoDaIntegracaoFinblue::Vinculado, $agora);
    }

    /**
     * Desfaz o vínculo (pelo primário ou pelo FinBlue): o resumo do token sai e o token morre na hora. O código
     * pendente, se havia, também.
     */
    public function desvincular(EventoDaIntegracaoFinblue $evento, \DateTimeImmutable $agora): void
    {
        $this->exigirVinculo();
        $this->tokenResumo = null;
        $this->organizacaoId = null;
        $this->organizacaoNome = null;
        $this->vinculadoEm = null;
        $this->vinculadoPor = null;
        $this->ultimaConsultaEm = null;
        $this->ultimaConsultaPastas = null;
        $this->esquecerCodigo();
        $this->estado = EstadoDaIntegracaoFinblue::Desligado;
        $this->marcar($evento, $agora);
    }

    /** "Sincronizar agora": só registra o pedido no histórico; o FinBlue não recebe aviso (desenho bj-config.js). */
    public function pedirSincronizacao(\DateTimeImmutable $agora): void
    {
        $this->exigirVinculo();
        $this->marcar(EventoDaIntegracaoFinblue::SincronizacaoPedida, $agora);
    }

    /**
     * Liga ou desliga o envio dos contratos de honorários da pasta (desenho: padrão desligado). Só com vínculo. Sem
     * mudança, nada é gravado nem entra no histórico.
     */
    public function enviarContrato(bool $enviar, \DateTimeImmutable $agora): void
    {
        $this->exigirVinculo();
        if ($this->enviaContrato === $enviar) {
            return;
        }
        $this->enviaContrato = $enviar;
        $this->marcar($enviar ? EventoDaIntegracaoFinblue::ContratoLigado : EventoDaIntegracaoFinblue::ContratoDesligado, $agora);
    }

    /** O mesmo para o documento de identificação do cliente. */
    public function enviarIdentificacao(bool $enviar, \DateTimeImmutable $agora): void
    {
        $this->exigirVinculo();
        if ($this->enviaIdentificacao === $enviar) {
            return;
        }
        $this->enviaIdentificacao = $enviar;
        $this->marcar($enviar ? EventoDaIntegracaoFinblue::IdentificacaoLigada : EventoDaIntegracaoFinblue::IdentificacaoDesligada, $agora);
    }

    /** Por referência ou por cópia (padrão: referência). Só com vínculo; sem mudança, nada é gravado. */
    public function escolherModoDosDocumentos(ModoDosDocumentosFinblue $modo, \DateTimeImmutable $agora): void
    {
        $this->exigirVinculo();
        if ($this->modoDosDocumentos === $modo) {
            return;
        }
        $this->modoDosDocumentos = $modo;
        $this->marcar($modo === ModoDosDocumentosFinblue::Copia ? EventoDaIntegracaoFinblue::DocsPorCopia : EventoDaIntegracaoFinblue::DocsPorReferencia, $agora);
    }

    /**
     * Uma página lida pelo FinBlue. A primeira página de uma busca (sem cursor) recomeça a contagem; as seguintes
     * somam, e o modal mostra o total da última busca.
     */
    public function registrarConsulta(int $pastas, bool $continuacao, \DateTimeImmutable $agora): void
    {
        $this->ultimaConsultaEm = $agora;
        $this->ultimaConsultaPastas = ($continuacao ? (int) $this->ultimaConsultaPastas : 0) + $pastas;
    }

    /** O estado que vale agora: o código vencido sem uso volta a "desligado" sem precisar gravar nada. */
    public function estadoEm(\DateTimeImmutable $agora): EstadoDaIntegracaoFinblue
    {
        if ($this->estado === EstadoDaIntegracaoFinblue::Aguardando && !$this->codigoValeEm($agora)) {
            return EstadoDaIntegracaoFinblue::Desligado;
        }

        return $this->estado;
    }

    public function codigoValeEm(\DateTimeImmutable $agora): bool
    {
        return $this->codigoResumo !== null && $this->codigoValidoAte !== null && $this->codigoValidoAte > $agora;
    }

    /** Comparação em tempo constante, mesmo depois de achar a linha pelo resumo. */
    public function codigoConfere(string $resumo): bool
    {
        return $this->codigoResumo !== null && hash_equals($this->codigoResumo, $resumo);
    }

    /** Comparação em tempo constante, mesmo depois de achar a linha pelo resumo. */
    public function tokenConfere(string $resumo): bool
    {
        return $this->tokenResumo !== null && hash_equals($this->tokenResumo, $resumo);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    /** Rótulo do registro de auditoria. */
    public function getNome(): string
    {
        return 'Integração com o FinBlue';
    }

    public function getCodigoValidoAte(): ?\DateTimeImmutable
    {
        return $this->codigoValidoAte;
    }

    public function getOrganizacaoNome(): ?string
    {
        return $this->organizacaoNome;
    }

    public function estaVinculada(): bool
    {
        return $this->tokenResumo !== null;
    }

    public function getVinculadoEm(): ?\DateTimeImmutable
    {
        return $this->vinculadoEm;
    }

    public function getVinculadoPor(): ?User
    {
        return $this->vinculadoPor;
    }

    public function getUltimaConsultaEm(): ?\DateTimeImmutable
    {
        return $this->ultimaConsultaEm;
    }

    public function enviaContrato(): bool
    {
        return $this->enviaContrato;
    }

    public function enviaIdentificacao(): bool
    {
        return $this->enviaIdentificacao;
    }

    /** @return list<TipoDeDocumentoDoFinblue> os documentos da pasta que o escritório deixou sair (vazia: nenhum) */
    public function tiposDeDocumentoLigados(): array
    {
        $ligados = [];
        if ($this->enviaContrato) {
            $ligados[] = TipoDeDocumentoDoFinblue::ContratoDeHonorarios;
        }
        if ($this->enviaIdentificacao) {
            $ligados[] = TipoDeDocumentoDoFinblue::Identificacao;
        }

        return $ligados;
    }

    public function getModoDosDocumentos(): ModoDosDocumentosFinblue
    {
        return $this->modoDosDocumentos;
    }

    public function getUltimaConsultaPastas(): ?int
    {
        return $this->ultimaConsultaPastas;
    }

    private function exigirVinculo(): void
    {
        if ($this->tokenResumo === null) {
            throw new \DomainException('O escritório não está vinculado ao FinBlue.');
        }
    }

    private function esquecerCodigo(): void
    {
        $this->codigoResumo = null;
        $this->codigoValidoAte = null;
    }

    private function marcar(EventoDaIntegracaoFinblue $evento, \DateTimeImmutable $agora): void
    {
        $this->ultimoEvento = $evento;
        $this->ultimoEventoEm = $agora;
    }
}
