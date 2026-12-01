<?php

declare(strict_types=1);

namespace App\Indicacao\DTO;

/** O texto do e-mail de convite no painel do Master: o que vale agora, o padrão do catálogo e se foi trocado. */
final class TextoDoConviteOutput
{
    public function __construct(
        public readonly string $texto,
        public readonly string $padrao,
        public readonly bool $personalizado,
        public readonly int $limite,
    ) {
    }

    /** @return array{texto: string, padrao: string, personalizado: bool, limite: int} */
    public function paraJson(): array
    {
        return ['texto' => $this->texto, 'padrao' => $this->padrao, 'personalizado' => $this->personalizado, 'limite' => $this->limite];
    }
}
