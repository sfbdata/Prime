<?php

declare(strict_types=1);

namespace App\Ponto\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Ponto\Service\FuncoesDoPonto;
use App\Shared\Contract\Auditavel;
use App\Shared\Contract\TenantAware;
use Doctrine\ORM\Mapping as ORM;

/**
 * A configuração do Ponto de UM escritório (spec docs/specs/ponto-desenho-0811.md, E7 e seção 6): a camada
 * "Escritório" das chaves de função e os ajustes que as etapas seguintes leem daqui (raio da sede nova, P70; limite e
 * prazo do banco, P73; trabalho externo, P74). Nenhuma tela da E7 edita os ajustes: só o mapa de chaves.
 *
 * Uma linha por escritório, criada só no primeiro salvamento. Sem linha valem os padrões das constantes abaixo, e
 * toda chave vale ligada (P96: chave sem registro nasce ligada), menos as de {@see self::NASCEM_DESLIGADAS} (M16.1, M19.1). A unicidade
 * é uma constraint NOMEADA em `tenant_id` (molde de ConfiguracaoDeInteligencia), e não `OneToOne`, cujo índice nasceria
 * com nome de hash.
 *
 * O mapa de chaves guarda também as opções do reconhecimento facial do escritório (M19.1, spec
 * facial-sem-fornecedor-m19-1, seção 4), sem coluna: "Uso da facial" (`ponto-facial-obrigatoria`), "Guardar foto de cada
 * batida facial" (`ponto-facial-foto`), as duas booleanas e desligadas sem registro, e "Guardar fotos por"
 * (`ponto-facial-foto-meses`), o único inteiro do mapa (6, 12 ou 24; sem registro, 12), com leitura e escrita próprias.
 *
 * O valor efetivo de uma função é o Global (Master, `recurso_estado`) E o Escritório (este mapa): quem junta as duas
 * camadas é {@see \App\Ponto\Service\FuncoesDoPonto}. Auditável: cada mudança vai para o `audit_log`.
 */
#[ORM\Entity(repositoryClass: ConfiguracaoDoPontoRepository::class)]
#[ORM\Table(name: 'ponto_config_escritorio')]
#[ORM\UniqueConstraint(name: 'uniq_ponto_config_escritorio_tenant', columns: ['tenant_id'])]
#[ORM\Index(name: 'idx_ponto_config_escritorio_atualizado_por', columns: ['atualizado_por_id'])]
class ConfiguracaoDoPonto implements TenantAware, Auditavel
{
    /** P70 (a): a sede nova nasce com 150 m; as sedes que já existem ficam com o raio delas. */
    public const RAIO_PADRAO_METROS = 150;
    /** P73: limite do banco de horas (desenho, `bancoLim`). */
    public const BANCO_LIMITE_HORAS_PADRAO = 120;
    /** P73: prazo de compensação do banco (desenho, `bancoMeses`); a faixa de 1 a 24 é validada na E17. */
    public const BANCO_PRAZO_MESES_PADRAO = 6;
    /** P74: "Permitir trabalho externo, com motivo e análise" nasce ligado no desenho. */
    public const PERMITE_TRABALHO_EXTERNO_PADRAO = true;
    /** M19.1: "Uso da facial" obrigatória (ligada) ou opcional (desligada, o padrão do desenho). */
    public const FACIAL_OBRIGATORIA = 'ponto-facial-obrigatoria';
    /** M19.1 (P1): "Guardar foto de cada batida facial", desligada de padrão. */
    public const FACIAL_FOTO = 'ponto-facial-foto';
    /** M19.1: "Guardar fotos por", em meses. O único valor inteiro do mapa de chaves. */
    public const FACIAL_FOTO_MESES = 'ponto-facial-foto-meses';
    /** As opções de "Guardar fotos por" no desenho 16. */
    public const MESES_DA_FOTO_FACIAL = [6, 12, 24];
    public const MESES_DA_FOTO_FACIAL_PADRAO = 12;

    /**
     * As chaves que, sem registro no escritório, valem DESLIGADAS (exceção ao P96): a assinatura da folha com selfie e
     * localização (desenho de 01/12, L445; spec ponto-folha-code128-e-selfie, M16.1, §3) e as opções booleanas da
     * facial (M19.1), que o desenho 16 traz como "Opcional" e sem guardar foto.
     */
    public const NASCEM_DESLIGADAS = [FuncoesDoPonto::ASSINATURA_COM_SELFIE, self::FACIAL_OBRIGATORIA, self::FACIAL_FOTO];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    /**
     * Chave da função => ligada no escritório. Chave ausente vale o padrão dela ({@see padraoDa()}). A única chave com
     * valor inteiro é {@see self::FACIAL_FOTO_MESES}, lida só por {@see mesesDaFotoFacial()}.
     *
     * @var array<string, bool|int>
     */
    #[ORM\Column(type: 'json')]
    private array $chaves = [];

    #[ORM\Column(type: 'integer', options: ['default' => self::RAIO_PADRAO_METROS])]
    private int $raioPadraoMetros = self::RAIO_PADRAO_METROS;

    #[ORM\Column(type: 'integer', options: ['default' => self::BANCO_LIMITE_HORAS_PADRAO])]
    private int $bancoLimiteHoras = self::BANCO_LIMITE_HORAS_PADRAO;

    #[ORM\Column(type: 'smallint', options: ['default' => self::BANCO_PRAZO_MESES_PADRAO])]
    private int $bancoPrazoMeses = self::BANCO_PRAZO_MESES_PADRAO;

    #[ORM\Column(type: 'boolean', options: ['default' => self::PERMITE_TRABALHO_EXTERNO_PADRAO])]
    private bool $permiteTrabalhoExterno = self::PERMITE_TRABALHO_EXTERNO_PADRAO;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $atualizadoEm;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $atualizadoPor = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(nullable: false)]
        private Tenant $tenant,
    ) {
        $this->atualizadoEm = new \DateTimeImmutable();
    }

    /**
     * A função está ligada NESTE escritório? Chave sem registro vale o padrão dela ({@see padraoDa()}). O inteiro dos
     * meses da foto facial não é chave de ligar e desligar: lido aqui, vale desligado.
     */
    public function estaLigada(string $chave): bool
    {
        return ($this->chaves[$chave] ?? self::padraoDa($chave)) === true;
    }

    /** O valor da chave sem registro: ligada (P96), menos as de {@see NASCEM_DESLIGADAS}. */
    public static function padraoDa(string $chave): bool
    {
        return !\in_array($chave, self::NASCEM_DESLIGADAS, true);
    }

    /** M19.1: a facial é obrigatória no escritório? Sem registro, opcional. */
    public function facialObrigatoria(): bool
    {
        return ($this->chaves[self::FACIAL_OBRIGATORIA] ?? false) === true;
    }

    /** M19.1 (P1): o escritório guarda a foto de cada batida facial? Sem registro, não. */
    public function guardaFotoFacial(): bool
    {
        return ($this->chaves[self::FACIAL_FOTO] ?? false) === true;
    }

    /** M19.1: por quantos meses a foto da batida facial fica guardada. Sem registro (ou fora das opções), 12. */
    public function mesesDaFotoFacial(): int
    {
        $meses = $this->chaves[self::FACIAL_FOTO_MESES] ?? null;

        return \is_int($meses) && \in_array($meses, self::MESES_DA_FOTO_FACIAL, true) ? $meses : self::MESES_DA_FOTO_FACIAL_PADRAO;
    }

    /**
     * M19.1: as três opções da facial do escritório, com quem e quando. Os meses precisam ser uma das opções do desenho.
     *
     * @throws \InvalidArgumentException meses fora de {@see self::MESES_DA_FOTO_FACIAL}
     */
    public function definirOpcoesDaFacial(bool $obrigatoria, bool $guardaFoto, int $mesesDaFoto, User $por, \DateTimeImmutable $em): void
    {
        if (!\in_array($mesesDaFoto, self::MESES_DA_FOTO_FACIAL, true)) {
            throw new \InvalidArgumentException(sprintf('Meses da foto facial fora das opções: %d.', $mesesDaFoto));
        }
        $this->chaves[self::FACIAL_OBRIGATORIA] = $obrigatoria;
        $this->chaves[self::FACIAL_FOTO] = $guardaFoto;
        $this->chaves[self::FACIAL_FOTO_MESES] = $mesesDaFoto;
        $this->atualizadoPor = $por;
        $this->atualizadoEm = $em;
    }

    /** Liga ou desliga a função no escritório e carimba quem e quando. */
    public function definir(string $chave, bool $ligada, User $por, \DateTimeImmutable $em): void
    {
        $this->chaves[$chave] = $ligada;
        $this->atualizadoPor = $por;
        $this->atualizadoEm = $em;
    }

    /** P74 (E12): permite ou não o trabalho externo no escritório e carimba quem e quando. */
    public function definirTrabalhoExterno(bool $permite, User $por, \DateTimeImmutable $em): void
    {
        $this->permiteTrabalhoExterno = $permite;
        $this->atualizadoPor = $por;
        $this->atualizadoEm = $em;
    }

    /**
     * P73 (E17): o limite e o prazo do banco de horas do escritório, com quem e quando. A faixa (limite de 1 a 9999
     * horas, prazo de 1 a 24 meses) é conferida antes, no caso de uso.
     */
    public function definirLimitesDoBanco(int $limiteHoras, int $prazoMeses, User $por, \DateTimeImmutable $em): void
    {
        $this->bancoLimiteHoras = $limiteHoras;
        $this->bancoPrazoMeses = $prazoMeses;
        $this->atualizadoPor = $por;
        $this->atualizadoEm = $em;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    /** @return array<string, bool|int> */
    public function getChaves(): array
    {
        return $this->chaves;
    }

    public function getRaioPadraoMetros(): int
    {
        return $this->raioPadraoMetros;
    }

    public function getBancoLimiteHoras(): int
    {
        return $this->bancoLimiteHoras;
    }

    public function getBancoPrazoMeses(): int
    {
        return $this->bancoPrazoMeses;
    }

    public function permiteTrabalhoExterno(): bool
    {
        return $this->permiteTrabalhoExterno;
    }

    public function getAtualizadoEm(): \DateTimeImmutable
    {
        return $this->atualizadoEm;
    }

    public function getAtualizadoPor(): ?User
    {
        return $this->atualizadoPor;
    }
}
