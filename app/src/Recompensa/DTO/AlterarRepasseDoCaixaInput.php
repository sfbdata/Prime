<?php

declare(strict_types=1);

namespace App\Recompensa\DTO;

use App\Entity\Auth\User;
use App\Recompensa\Exception\RecompensaRecusada;

/** O percentual do repasse automático (POST /master/recompensas/caixa/repasse): inteiro de 0 a 100. */
final readonly class AlterarRepasseDoCaixaInput
{
    public const MENSAGEM = 'Informe um percentual inteiro de 0 a 100.';

    public function __construct(
        /** Quem altera: o Master (ROLE_SUPER_ADMIN, exigido no controller). */
        public ?User $ator,
        public int $percentual,
    ) {
    }

    /**
     * @param array<mixed> $corpo `{percentual}` em número ou texto só com dígitos
     *
     * @throws RecompensaRecusada ausente, negativo, decimal, texto ou acima de 100
     */
    public static function doJson(?User $ator, array $corpo): self
    {
        $valor = $corpo['percentual'] ?? null;
        $texto = is_int($valor) ? (string) $valor : (is_string($valor) ? trim($valor) : '');
        if (preg_match('/^\d{1,3}$/', $texto) !== 1 || (int) $texto > 100) {
            throw new RecompensaRecusada(self::MENSAGEM);
        }

        return new self($ator, (int) $texto);
    }
}
