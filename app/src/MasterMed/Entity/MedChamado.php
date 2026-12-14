<?php

declare(strict_types=1);

namespace App\MasterMed\Entity;

use App\MasterMed\DTO\RetratoDoChamado;
use App\MasterMed\Enum\SituacaoDoChamado;
use App\MasterMed\Enum\TipoDoChamado;
use App\MasterMed\Repository\MedChamadoRepository;
use App\MasterMed\Service\InstanteDoMed;
use App\Shared\Attribute\SemIsolamentoDeTenant;
use Doctrine\ORM\Mapping as ORM;

/**
 * Espelho de um chamado da conta do médico no Med (spec master-med 4 regra 11 e 8). Só metadados: o ÚNICO texto que
 * entra é o assunto (até 120 caracteres); o corpo do chamado e a resposta nunca vêm para cá.
 *
 * O orçamento é `minutos` e `valorDaHoraCentavos` (o Med manda minutos); `aprovadoEm` é quando o médico aceitou. O Med
 * não manda a data da conclusão. `ultimaOrdem` liga o chamado ao último pedido do Master sobre ele (a ordem não diz de
 * que chamado é, porque os dados dela são cifrados).
 *
 * GLOBAL, sem tenant (não implementa TenantAware): o Med não é escritório do BlueJus. O acesso é restrito ao Master
 * Med, nunca a uma rota de escritório.
 */
#[SemIsolamentoDeTenant('Espelho global do Med no Prime, só para o painel do Master; o Med é outro sistema e não tem escritório do BlueJus')]
#[ORM\Entity(repositoryClass: MedChamadoRepository::class)]
#[ORM\Table(name: 'med_chamado')]
#[ORM\UniqueConstraint(name: 'uniq_med_chamado_id_no_med', columns: ['id_no_med'])]
#[ORM\Index(name: 'idx_med_chamado_conta', columns: ['conta_id'])]
class MedChamado
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: MedOrdem::class)]
    #[ORM\JoinColumn(name: 'ultima_ordem_id', nullable: true, onDelete: 'SET NULL')]
    private ?MedOrdem $ultimaOrdem = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MedConta::class)]
        #[ORM\JoinColumn(name: 'conta_id', nullable: false, onDelete: 'CASCADE')]
        private MedConta $conta,
        #[ORM\Column(name: 'id_no_med', type: 'integer')]
        private int $idNoMed,
        #[ORM\Column(name: 'tipo', type: 'string', length: 25, enumType: TipoDoChamado::class)]
        private TipoDoChamado $tipo,
        #[ORM\Column(name: 'assunto', type: 'string', length: 120)]
        private string $assunto,
        #[ORM\Column(name: 'aberto_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $abertoEm,
        #[ORM\Column(name: 'situacao', type: 'string', length: 25, enumType: SituacaoDoChamado::class)]
        private SituacaoDoChamado $situacao,
        #[ORM\Column(name: 'instante_do_ultimo_fato', type: 'datetime_immutable')]
        private \DateTimeImmutable $instanteDoUltimoFato,
        #[ORM\Column(name: 'criado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $criadoEm,
        #[ORM\Column(name: 'atualizado_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $atualizadoEm,
        #[ORM\Column(name: 'minutos', type: 'integer', nullable: true)]
        private ?int $minutos = null,
        #[ORM\Column(name: 'valor_da_hora_centavos', type: 'bigint', nullable: true)]
        private ?int $valorDaHoraCentavos = null,
        #[ORM\Column(name: 'aprovado_em', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $aprovadoEm = null,
    ) {
    }

    /** O chamado novo no espelho, já com o retrato do primeiro fato que chegou dele. */
    public static function doRetrato(MedConta $conta, RetratoDoChamado $retrato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): self
    {
        $chamado = new self($conta, $retrato->idNoMed, $retrato->tipo, $retrato->assunto, $retrato->abertoEm, $retrato->situacao, $instanteDoFato, $agora, $agora);
        $chamado->aplicarRetrato($retrato, $instanteDoFato, $agora);

        return $chamado;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getConta(): MedConta
    {
        return $this->conta;
    }

    public function getIdNoMed(): int
    {
        return $this->idNoMed;
    }

    public function getTipo(): TipoDoChamado
    {
        return $this->tipo;
    }

    public function getAssunto(): string
    {
        return $this->assunto;
    }

    public function getAbertoEm(): \DateTimeImmutable
    {
        return $this->abertoEm;
    }

    public function getSituacao(): SituacaoDoChamado
    {
        return $this->situacao;
    }

    public function getMinutos(): ?int
    {
        return $this->minutos;
    }

    public function getValorDaHoraCentavos(): ?int
    {
        return $this->valorDaHoraCentavos;
    }

    public function getAprovadoEm(): ?\DateTimeImmutable
    {
        return $this->aprovadoEm;
    }

    public function getUltimaOrdem(): ?MedOrdem
    {
        return $this->ultimaOrdem;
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

    /** Tem orçamento lançado (horas e valor da hora maiores que zero)? */
    public function temOrcamento(): bool
    {
        return $this->minutos !== null && $this->minutos > 0 && $this->valorDaHoraCentavos !== null && $this->valorDaHoraCentavos > 0;
    }

    /**
     * O valor do orçamento em centavos (minutos x valor da hora / 60, arredondado ao centavo); nulo sem orçamento.
     * Em float: com números fora do que o Master lança o produto passaria do inteiro.
     */
    public function valorDoOrcamentoEmCentavos(): ?float
    {
        if (!$this->temOrcamento()) {
            return null;
        }

        return round((float) $this->minutos * (float) $this->valorDaHoraCentavos / 60);
    }

    /** O orçamento ainda pode ser lançado ou revisado: ajuste personalizado, não concluído e não aprovado pelo médico. */
    public function aceitaOrcamento(): bool
    {
        return $this->tipo === TipoDoChamado::AjustePersonalizado
            && $this->situacao !== SituacaoDoChamado::Concluido
            && $this->aprovadoEm === null;
    }

    /**
     * Troca o chamado pelo retrato do fato (spec master-med 7.1). Fato mais velho que o último aplicado é descartado
     * e devolve falso; igual ou mais novo aplica tudo.
     */
    public function aplicarRetrato(RetratoDoChamado $retrato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): bool
    {
        if ($instanteDoFato < $this->instanteDoUltimoFato) {
            return false;
        }
        $this->tipo = $retrato->tipo;
        $this->assunto = $retrato->assunto;
        $this->abertoEm = $retrato->abertoEm;
        $this->situacao = $retrato->situacao;
        $this->minutos = $retrato->minutos;
        $this->valorDaHoraCentavos = $retrato->valorDaHoraCentavos;
        $this->aprovadoEm = $retrato->aprovadoEm;
        $this->instanteDoUltimoFato = $instanteDoFato;
        $this->atualizadoEm = $agora;

        return true;
    }

    /**
     * O médico respondeu ao orçamento (`orcamento.respondido`): aceito grava a data da aprovação, não aceito a zera. O
     * fato só diz isso, então não mexe no resto, mas avança o instante do último fato: um retrato tirado antes da resposta
     * que chegue atrasado não apaga a aprovação. O `chamado.atualizado` que o Med manda na mesma gravação, com o retrato
     * completo, tem instante igual ou maior e ainda aplica. Fato mais velho é descartado e devolve falso.
     */
    public function aplicarRespostaDoOrcamento(bool $aceito, \DateTimeImmutable $respondidoEm, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): bool
    {
        if ($instanteDoFato < $this->instanteDoUltimoFato) {
            return false;
        }
        $this->aprovadoEm = $aceito ? $respondidoEm : null;
        $this->instanteDoUltimoFato = $instanteDoFato;
        $this->atualizadoEm = $agora;

        return true;
    }

    /** Guarda o último pedido do Master sobre este chamado (na mesma gravação da ordem). */
    public function ligarAOrdem(MedOrdem $ordem): void
    {
        $this->ultimaOrdem = $ordem;
    }

    /** O instante do contrato (UTC), para comparar com o `abertoEm` e o `aprovadoEm` do retrato do Med. */
    public static function noFormatoDoContrato(?\DateTimeImmutable $instante): ?string
    {
        return $instante?->setTimezone(new \DateTimeZone('UTC'))->format(InstanteDoMed::FORMATO_DO_INSTANTE);
    }
}
