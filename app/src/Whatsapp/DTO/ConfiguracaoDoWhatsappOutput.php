<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;

/** Horário de atendimento e mensagens automáticas do escritório (C07 a C12 do desenho), como a tela os mostra. */
final readonly class ConfiguracaoDoWhatsappOutput
{
    public function __construct(
        public string $dias,
        public string $inicio,
        public string $fim,
        public bool $boasVindasLigada,
        public string $boasVindasTexto,
        public bool $ausenciaLigada,
        public string $ausenciaTexto,
    ) {
    }

    public static function de(ConfiguracaoDoWhatsapp $configuracao): self
    {
        return new self(
            $configuracao->getDias()->value,
            $configuracao->getHoraInicio()->format('H:i'),
            $configuracao->getHoraFim()->format('H:i'),
            $configuracao->isBoasVindasLigada(),
            $configuracao->getBoasVindasTexto(),
            $configuracao->isAusenciaLigada(),
            $configuracao->getAusenciaTexto(),
        );
    }

    /**
     * @return array{dias: string, inicio: string, fim: string, boasVindasLigada: bool, boasVindasTexto: string, ausenciaLigada: bool, ausenciaTexto: string}
     */
    public function paraArray(): array
    {
        return [
            'dias' => $this->dias,
            'inicio' => $this->inicio,
            'fim' => $this->fim,
            'boasVindasLigada' => $this->boasVindasLigada,
            'boasVindasTexto' => $this->boasVindasTexto,
            'ausenciaLigada' => $this->ausenciaLigada,
            'ausenciaTexto' => $this->ausenciaTexto,
        ];
    }
}
