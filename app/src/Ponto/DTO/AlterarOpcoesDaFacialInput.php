<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/**
 * Pedido de mudar as opções da facial do escritório (M19.1): "Uso da facial" (obrigatória ou opcional), "Guardar foto
 * de cada batida facial" e "Guardar fotos por". Cada campo grava ao mudar, então o pedido costuma trazer só um; o que
 * não vem fica como está. O escritório é o da sessão de quem pede, nunca um id que venha no pedido.
 */
final class AlterarOpcoesDaFacialInput
{
    public const OBRIGATORIA = 'obrigatoria';
    public const FOTO = 'foto';
    public const MESES_DA_FOTO = 'fotoMeses';

    public function __construct(
        public readonly User $quem,
        public readonly Tenant $tenant,
        public readonly ?bool $obrigatoria,
        public readonly ?bool $guardaFoto,
        public readonly ?int $mesesDaFoto,
    ) {
    }

    /**
     * Corpo JSON `{obrigatoria?: bool, foto?: bool, fotoMeses?: int}`. Null quando não vem nenhum dos três, ou quando
     * um que veio tem outro tipo: as opções dos meses é o caso de uso que confere.
     *
     * @param array<mixed> $corpo
     */
    public static function doJson(User $quem, Tenant $tenant, array $corpo): ?self
    {
        $obrigatoria = $corpo[self::OBRIGATORIA] ?? null;
        $foto = $corpo[self::FOTO] ?? null;
        $meses = $corpo[self::MESES_DA_FOTO] ?? null;
        $veio = array_intersect_key($corpo, array_flip([self::OBRIGATORIA, self::FOTO, self::MESES_DA_FOTO]));
        if ($veio === [] || \count(array_filter($veio, static fn (mixed $valor): bool => $valor === null)) > 0) {
            return null;
        }
        if (($obrigatoria !== null && !\is_bool($obrigatoria)) || ($foto !== null && !\is_bool($foto)) || ($meses !== null && !\is_int($meses))) {
            return null;
        }

        return new self($quem, $tenant, $obrigatoria, $foto, $meses);
    }
}
