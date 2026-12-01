<?php

declare(strict_types=1);

namespace App\Recompensa\DTO;

use App\Entity\Auth\User;
use App\Recompensa\Entity\MovimentoDoCaixa;
use App\Recompensa\Exception\RecompensaRecusada;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Aporte no caixa de recompensas (POST /master/recompensas/caixa/aporte). O valor vem em REAIS, como o Master digita
 * no campo ("1.234,56" ou "1234.56"; o {@see LeitorDeValoresDeRecompensa} lê os dois); a origem é opcional e, vazia,
 * vale "Aporte do Master".
 */
final readonly class AportarNoCaixaInput
{
    public function __construct(
        /** Quem aporta: o Master (ROLE_SUPER_ADMIN, exigido no controller). */
        public ?User $ator,
        public int $valorCentavos,
        #[Assert\Length(max: MovimentoDoCaixa::DESCRICAO_MAXIMA, maxMessage: 'A origem deve ter até 255 caracteres.')]
        public ?string $descricao,
    ) {
    }

    /**
     * @param array<mixed> $corpo `{valor ("1.234,56"), descricao}`
     *
     * @throws RecompensaRecusada valor que não é número, zero, negativo ou acima do teto
     */
    public static function doJson(?User $ator, array $corpo): self
    {
        $texto = is_string($corpo['valor'] ?? null) ? trim($corpo['valor']) : $corpo['valor'] ?? null;
        $centavos = is_string($texto) && str_starts_with($texto, '-') ? 0 : (LeitorDeValoresDeRecompensa::centavos($texto) ?? 0);
        if ($centavos < 1 || $centavos > MovimentoDoCaixa::VALOR_MAXIMO) {
            throw new RecompensaRecusada('Informe o valor do aporte (maior que zero e até R$ 9.999.999,99).');
        }
        $descricao = is_string($corpo['descricao'] ?? null) ? trim($corpo['descricao']) : null;

        return new self($ator, $centavos, $descricao === '' ? null : $descricao);
    }
}
