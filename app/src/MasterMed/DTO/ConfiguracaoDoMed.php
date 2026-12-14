<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\MasterMed\Entity\MedConfiguracao;
use App\MasterMed\Enum\ModeloDeFabrica;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Service\DominioDosSites;

/** Os sete valores das configurações globais do Med (aba 8), já conferidos. Armazenamento em GB inteiros (1, 2 ou 5). */
final readonly class ConfiguracaoDoMed
{
    public const BYTES_POR_GB = 1073741824;
    public const ARMAZENAMENTOS_EM_GB = [1, 2, 5];
    public const USUARIOS_POR_CONTA = [2, 3, 5];

    public function __construct(
        public string $dominio,
        public ModeloDeFabrica $modelo,
        public int $armazenamentoEmGb,
        public int $usuariosPorConta,
        public SituacaoDaAgenda $agenda,
        public bool $exigeQuestionario,
        public bool $exigeConferenciaDeCrm,
    ) {
    }

    /** O padrão sugerido, enquanto nada foi salvo (spec master-med 12, item 7: domínio `bluejus.com.br`). */
    public static function padrao(): self
    {
        return new self(DominioDosSites::PADRAO, ModeloDeFabrica::Fabrica, 2, 3, SituacaoDaAgenda::Fechada, true, true);
    }

    public static function daEntidade(MedConfiguracao $configuracao): self
    {
        return new self(
            $configuracao->getDominio(),
            $configuracao->getModelo(),
            intdiv($configuracao->getArmazenamentoPadrao(), self::BYTES_POR_GB),
            $configuracao->getUsuariosPorConta(),
            $configuracao->getAgendaPadrao(),
            $configuracao->exigeQuestionario(),
            $configuracao->exigeConferenciaDeCrm(),
        );
    }

    public function igualA(self $outra): bool
    {
        return $this->dominio === $outra->dominio
            && $this->modelo === $outra->modelo
            && $this->armazenamentoEmGb === $outra->armazenamentoEmGb
            && $this->usuariosPorConta === $outra->usuariosPorConta
            && $this->agenda === $outra->agenda
            && $this->exigeQuestionario === $outra->exigeQuestionario
            && $this->exigeConferenciaDeCrm === $outra->exigeConferenciaDeCrm;
    }

    /**
     * Os `dados` da ordem `configuracao.definir` (proposta do BlueJus, a confirmar com o PR do Med; spec master-med 7.3).
     *
     * @return array<string, mixed>
     */
    public function dadosDaOrdem(): array
    {
        return [
            'dominio' => $this->dominio,
            'modelo' => $this->modelo->value,
            'armazenamentoPadraoBytes' => $this->armazenamentoEmGb * self::BYTES_POR_GB,
            'usuariosPorConta' => $this->usuariosPorConta,
            'agendaPadrao' => $this->agenda->value,
            'exigeQuestionario' => $this->exigeQuestionario,
            'exigeConferenciaDeCrm' => $this->exigeConferenciaDeCrm,
        ];
    }
}
