<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/**
 * Uma linha da lista de presença: a unidade que participou da votação, como está no cadastro. Sem o voto e sem a hora.
 * Dado que o cadastro não tem vem '' e sai como célula em branco.
 */
final readonly class PresenteNaLista
{
    public function __construct(
        public string $identificacao,
        public string $nome,
        public string $cpf,
    ) {
    }

    /** "123.456.789-09" a partir dos 11 dígitos; outro tamanho volta como veio. */
    public static function formatarCpf(string $digitos): string
    {
        return (string) preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $digitos);
    }
}
