<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/**
 * O resultado de "Salvar este texto como modelo": o modelo salvo e, quando o escritório já tinha 30, o nome do mais
 * antigo, que saiu para dar lugar ao novo (como no desenho), para a tela avisar.
 */
final readonly class ModeloDeAlertaSalvoOutput
{
    public function __construct(
        public ModeloDeAlertaOutput $modelo,
        public ?string $maisAntigoSubstituido,
    ) {
    }
}
