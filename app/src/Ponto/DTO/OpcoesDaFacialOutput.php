<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Ponto\Entity\ConfiguracaoDoPonto;

/**
 * As opções da facial que valem no escritório depois da mudança (M19.1). A tela põe nos campos o que o servidor
 * devolveu. Sem a linha do escritório, os padrões: opcional, sem foto, 12 meses.
 */
final class OpcoesDaFacialOutput
{
    public function __construct(
        public readonly bool $obrigatoria,
        public readonly bool $guardaFoto,
        public readonly int $mesesDaFoto,
    ) {
    }

    public static function daConfiguracao(?ConfiguracaoDoPonto $configuracao): self
    {
        if ($configuracao === null) {
            return new self(false, false, ConfiguracaoDoPonto::MESES_DA_FOTO_FACIAL_PADRAO);
        }

        return new self($configuracao->facialObrigatoria(), $configuracao->guardaFotoFacial(), $configuracao->mesesDaFotoFacial());
    }

    /** @return array{obrigatoria: bool, foto: bool, fotoMeses: int} */
    public function paraJson(): array
    {
        return [
            AlterarOpcoesDaFacialInput::OBRIGATORIA => $this->obrigatoria,
            AlterarOpcoesDaFacialInput::FOTO => $this->guardaFoto,
            AlterarOpcoesDaFacialInput::MESES_DA_FOTO => $this->mesesDaFoto,
        ];
    }
}
