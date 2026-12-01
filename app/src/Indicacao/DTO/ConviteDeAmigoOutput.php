<?php

declare(strict_types=1);

namespace App\Indicacao\DTO;

/**
 * Uma linha de "Convites enviados" na tela Convidar Amigos (desenho 19 VS 30.11.26). A situação é calculada (decisão
 * de 01/12/2026): Cancelado (cancelado por quem indicou), Aceito (conta com o e-mail criada depois do convite, dentro
 * da validade, e-mail confirmado), Expirado (passou a validade do último envio) ou Enviado (em aberto).
 */
final class ConviteDeAmigoOutput
{
    public const ENVIADO = 'Enviado';
    public const ACEITO = 'Aceito';
    public const EXPIRADO = 'Expirado';
    public const CANCELADO = 'Cancelado';

    public function __construct(
        public readonly int $id,
        public readonly string $email,
        public readonly ?string $nome,
        public readonly string $situacao,
        public readonly \DateTimeImmutable $enviadoEm,
        public readonly \DateTimeImmutable $expiraEm,
        public readonly int $reenvios,
    ) {
    }

    public static function situacao(bool $cancelada, bool $aceito, \DateTimeImmutable $expiraEm, \DateTimeImmutable $agora): string
    {
        return match (true) {
            $cancelada => self::CANCELADO,
            $aceito => self::ACEITO,
            $expiraEm <= $agora => self::EXPIRADO,
            default => self::ENVIADO,
        };
    }

    public function aceito(): bool
    {
        return $this->situacao === self::ACEITO;
    }

    public function emAberto(): bool
    {
        return $this->situacao === self::ENVIADO;
    }
}
