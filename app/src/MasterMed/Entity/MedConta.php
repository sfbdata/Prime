<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\Enum\ModalidadeDoAtendimento;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoSite;
use App\MasterMed\Repository\MedContaRepository;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Espelho da conta de um médico no Med (spec master-med-p1-tabelas, seção 1). Uma linha por conta, chave natural (produto, id_no_med). Quando a conta é eliminada o Prime zera o dado pessoal e a linha fica como lápide.
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedContaRepository::class)]
#[ORM\Table(name: 'med_conta')]
#[ORM\UniqueConstraint(name: 'uniq_med_conta_produto_id_no_med', columns: ['produto', 'id_no_med'])]
#[ORM\Index(name: 'idx_med_conta_situacao', columns: ['situacao'])]
#[ORM\Index(name: 'idx_med_conta_situacao_do_site', columns: ['situacao_do_site'])]
#[ORM\Index(name: 'idx_med_conta_uf', columns: ['uf'])]
#[ORM\Index(name: 'idx_med_conta_ultimo_acesso_em', columns: ['ultimo_acesso_em'])]
class MedConta
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'especialidade', type: 'string', length: 120, nullable: true)]
    private ?string $especialidade = null;

    #[ORM\Column(name: 'cidade', type: 'string', length: 120, nullable: true)]
    private ?string $cidade = null;

    #[ORM\Column(name: 'modalidade', type: 'string', length: 20, enumType: ModalidadeDoAtendimento::class, nullable: true)]
    private ?ModalidadeDoAtendimento $modalidade = null;

    #[ORM\Column(name: 'agenda', type: 'string', length: 10, enumType: SituacaoDaAgenda::class, nullable: true)]
    private ?SituacaoDaAgenda $agenda = null;

    #[ORM\Column(name: 'endereco_do_site', type: 'string', length: 190, nullable: true)]
    private ?string $enderecoDoSite = null;

    #[ORM\Column(name: 'situacao_do_site', type: 'string', length: 20, enumType: SituacaoDoSite::class, options: ['default' => 'fora_do_ar'])]
    private SituacaoDoSite $situacaoDoSite = SituacaoDoSite::ForaDoAr;

    #[ORM\Column(name: 'questionario', type: 'smallint', nullable: true)]
    private ?int $questionario = null;

    #[ORM\Column(name: 'ultimo_acesso_em', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $ultimoAcessoEm = null;

    #[ORM\Column(name: 'limite_de_armazenamento', type: 'bigint', nullable: true)]
    private ?int $limiteDeArmazenamento = null;

    #[ORM\Column(name: 'limite_de_usuarios', type: 'smallint', nullable: true)]
    private ?int $limiteDeUsuarios = null;

    public function __construct(
        #[ORM\Column(name: 'id_no_med', type: 'integer')]
        private int $idNoMed,
        #[ORM\Column(name: 'criada_em', type: 'date_immutable')]
        private \DateTimeImmutable $criadaEm,
        #[ORM\Column(name: 'instante_do_ultimo_fato', type: 'datetime_immutable')]
        private \DateTimeImmutable $instanteDoUltimoFato,
        #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $criadoEm,
        #[ORM\Column(name: 'atualizado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $atualizadoEm,
        #[ORM\Column(name: 'produto', type: 'string', length: 20, options: ['default' => 'med'])]
        private string $produto = 'med',
        #[ORM\Column(name: 'nome_do_medico', type: 'string', length: 160, nullable: true)]
        private ?string $nomeDoMedico = null,
        #[ORM\Column(name: 'uf', type: 'string', length: 2, options: ['fixed' => true], nullable: true)]
        private ?string $uf = null,
        #[ORM\Column(name: 'motivos_do_site', type: 'json', options: ['default' => '[]'])]
        private array $motivosDoSite = [],
        #[ORM\Column(name: 'situacao', type: 'string', length: 30, enumType: SituacaoDaConta::class, options: ['default' => 'em_teste'])]
        private SituacaoDaConta $situacao = SituacaoDaConta::EmTeste,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIdNoMed(): int
    {
        return $this->idNoMed;
    }

    public function getCriadaEm(): \DateTimeImmutable
    {
        return $this->criadaEm;
    }

    public function getInstanteDoUltimoFato(): \DateTimeImmutable
    {
        return $this->instanteDoUltimoFato;
    }

    public function getCriadoEm(): \DateTimeImmutable
    {
        return $this->criadoEm;
    }

    public function getAtualizadoEm(): \DateTimeImmutable
    {
        return $this->atualizadoEm;
    }

    public function getProduto(): string
    {
        return $this->produto;
    }

    public function getNomeDoMedico(): ?string
    {
        return $this->nomeDoMedico;
    }

    public function getEspecialidade(): ?string
    {
        return $this->especialidade;
    }

    public function getCidade(): ?string
    {
        return $this->cidade;
    }

    public function getUf(): ?string
    {
        return $this->uf;
    }

    public function getModalidade(): ?ModalidadeDoAtendimento
    {
        return $this->modalidade;
    }

    public function getAgenda(): ?SituacaoDaAgenda
    {
        return $this->agenda;
    }

    public function getEnderecoDoSite(): ?string
    {
        return $this->enderecoDoSite;
    }

    public function getSituacaoDoSite(): SituacaoDoSite
    {
        return $this->situacaoDoSite;
    }

    public function getMotivosDoSite(): array
    {
        return $this->motivosDoSite;
    }

    public function getSituacao(): SituacaoDaConta
    {
        return $this->situacao;
    }

    public function getQuestionario(): ?int
    {
        return $this->questionario;
    }

    public function getUltimoAcessoEm(): ?\DateTimeImmutable
    {
        return $this->ultimoAcessoEm;
    }

    public function getLimiteDeArmazenamento(): ?int
    {
        return $this->limiteDeArmazenamento;
    }

    public function getLimiteDeUsuarios(): ?int
    {
        return $this->limiteDeUsuarios;
    }

    /** A conta nova no espelho, já com o retrato do primeiro fato que chegou dela. */
    public static function doRetrato(RetratoDaConta $retrato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): self
    {
        $conta = new self($retrato->idNoMed, $retrato->criadaEm, $instanteDoFato, $agora, $agora);
        $conta->aplicarRetrato($retrato, $instanteDoFato, $agora);

        return $conta;
    }

    /**
     * Troca a conta inteira pelo retrato do fato (spec master-med 7.1). Fato mais velho que o último aplicado é
     * descartado e devolve falso; igual ou mais novo aplica tudo.
     */
    public function aplicarRetrato(RetratoDaConta $retrato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): bool
    {
        if ($instanteDoFato < $this->instanteDoUltimoFato) {
            return false;
        }
        $this->nomeDoMedico = $retrato->nomeDoMedico;
        $this->especialidade = $retrato->especialidade;
        $this->cidade = $retrato->cidade;
        $this->uf = $retrato->uf;
        $this->modalidade = $retrato->modalidade;
        $this->agenda = $retrato->agenda;
        $this->enderecoDoSite = $retrato->enderecoDoSite;
        $this->situacaoDoSite = $retrato->situacaoDoSite;
        $this->motivosDoSite = $retrato->motivosDoSite;
        $this->situacao = $retrato->situacao;
        $this->questionario = $retrato->questionario;
        $this->criadaEm = $retrato->criadaEm;
        $this->ultimoAcessoEm = $retrato->ultimoAcessoEm;
        $this->instanteDoUltimoFato = $instanteDoFato;
        $this->atualizadoEm = $agora;

        return true;
    }

    /** Os limites de armazenamento (bytes) e de usuários, que chegam no consumo do mês mais recente da conta. */
    public function definirLimites(?int $armazenamento, ?int $usuarios, \DateTimeImmutable $agora): void
    {
        $this->limiteDeArmazenamento = $armazenamento;
        $this->limiteDeUsuarios = $usuarios;
        $this->atualizadoEm = $agora;
    }
}
